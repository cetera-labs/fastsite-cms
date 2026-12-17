<?php
namespace Cetera\Tests\Smoke;

use Cetera\Ai\Assistant;
use Cetera\Ai\Context;
use Cetera\Ai\Conversation;
use Cetera\Ai\Provider;
use Cetera\Application;
use Cetera\Mcp\Tools;
use Cetera\Tests\Support\Cms;
use Cetera\User;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * ИИ-ассистент админки (CCTM-1636): исполнение команды, названной моделью.
 *
 * Проверяют вход cms/include/action_ai.php и класс Cetera\Ai\Assistant. Важны четыре вещи:
 * исполняют только команды из реестра инструментов сайта, записывающую команду показывают
 * заранее (dry_run) и подтверждают из сеанса, права берут у пользователя админки без
 * требования группы API, а в журнале аудита остаётся метка команды ассистента.
 *
 * Команды передают готовым JSON - так их отдаёт модель. Обмен с моделью проверяют
 * подменой транспорта (Cetera\Ai\Provider с GuzzleHttp\Handler\MockHandler): реального
 * эндпоинта нет, но запрос и разбор ответа идут тем же кодом, что и на рабочем сайте.
 *
 * Со CCTM-1639 к этому добавляется контекст фразы: Cetera\Ai\Context отбирает из описания сайта
 * разделы, типы материалов и сущности модулей, которые относятся к заданию, - модель получает их
 * вместе со списком команд и берёт отсюда настоящие id.
 *
 * Со CCTM-1641 проверяют и вкладку «Добро пожаловать»: её HTML отдают тем же сеансом, а ответ
 * команды несёт ссылку записи в админке. Настройку ai_assistant тест возвращает как нашёл -
 * на dev-сайте её ставит dev/bin/api-user.php, и на этом же сайте поле вкладки смотрит e2e.
 *
 * Со CCTM-1655 к этому добавляется режим «Только чтение»: его флаг лежит в сеансе редактора, и
 * записывающую команду отклоняет сервер, поэтому тест проверяет отказ и через вход action_ai.php,
 * и напрямую действием confirm - так видно, что режим нельзя снять запросом из браузера.
 *
 * Со CCTM-1656 сбой модели перестаёт быть тупиком: ответ несёт фразу и флаг retry, и панель
 * кладёт кнопку «Повтор» - тест смотрит, какие сбои так помечают, а какие нет.
 *
 * Со CCTM-1658 модель отвечает одним решением из трёх: вызвать команду, спросить или ответить.
 * Разговор уходит история сообщений, а результат команды - сообщением с меткой tool_result;
 * вопрос и ответ удачный разбор, а не сбой.
 *
 * Тест заводит раздел, материал и учётку редактора, и убирает их за собой.
 */
final class AiAssistantTest extends TestCase
{
    /** Токен пользователя agent: вход в API ограничен десятью попытками в минуту */
    private static ?string $agentToken = null;

    /** Id сервера сайта: под корнем сайта разделы не создают */
    private static ?int $serverId = null;

    /** Логин редактора без группы доступа к API */
    private string $login = '';

    /** Пароль созданного редактора */
    private string $pass = '';

    /** Id редактора - он становится автором материала теста */
    private int $userId = 0;

    /** Сеанс редактора в админке */
    private ?CookieJar $jar = null;

    /** Id разделов теста: материалы уходят вместе с разделом */
    private array $sections = [];

    /** Был ли создан пользователь теста */
    private bool $createdUser = false;

    /** Настройки .prefs, которые тест менял: их возвращает tearDown */
    private array $prefs = [];

    private function client(): Client
    {
        return new Client([
            'base_uri' => Cms::url(),
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 60,
        ]);
    }

    /** Включает ассистента на сайте настройкой .prefs (её возвращает tearDown) */
    private function enableAssistant(bool $on = true): void
    {
        $this->pref('ai_assistant', $on ? 1 : null);
    }

    /**
     * Сеанс редактора: группы back office и контента, группы API нет.
     *
     * На такой учётке видено, что ассистент не требует доступа к REST API.
     */
    private function editorJar(): CookieJar
    {
        if ($this->jar) {
            return $this->jar;
        }

        $this->login = 'ai' . substr(md5(uniqid('', true)), 0, 6);
        $this->pass  = bin2hex(random_bytes(6));

        $user = User::create();
        $user->setFields([
            'login'    => $this->login,
            'name'     => 'Редактор теста ассистента',
            'email'    => $this->login . '@localhost',
            'describ'  => 'Учётка теста AiAssistantTest',
            'disabled' => 0,
        ]);
        $user->setPassword($this->pass);
        $user->addGroup(GROUP_BACKOFFICE);
        $user->addGroup(GROUP_CONTENT);
        $user->save();
        $this->createdUser = true;
        $this->userId      = (int)$user->id;

        $this->assertFalse($user->hasRight(GROUP_API), 'Тестовый редактор попал в группу API - проверка прав бессмысленна');

        $jar = new CookieJar();
        $response = $this->client()->post('/cms/include/action_login.php', [
            'cookies'     => $jar,
            'form_params' => ['login' => $this->login, 'pass' => $this->pass, 'locale' => 'ru'],
        ]);
        $data = json_decode((string)$response->getBody(), true);

        if (empty($data['success'])) {
            throw new \RuntimeException('Редактор не вошёл в админку: ' . $response->getBody());
        }

        return $this->jar = $jar;
    }

    /**
     * Дёргает вход ассистента от имени редактора.
     *
     * @return array ответ админки как массив
     */
    private function bo(array $params): array
    {
        $response = $this->client()->post('/cms/include/action_ai.php', [
            'cookies'     => $this->editorJar(),
            'form_params' => $params,
        ]);

        $data = json_decode((string)$response->getBody(), true);

        $this->assertIsArray($data, 'Вход ассистента ответил не JSON: ' . $response->getBody());

        return $data;
    }

    /** Команда для входа ассистента */
    private function command(string $tool, array $args = []): array
    {
        return $this->bo([
            'action'  => 'run',
            'command' => json_encode(['tool' => $tool, 'args' => $args], JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Меняет настройку .prefs, возвращая её в tearDown.
     *
     * Адрес модели на dev-сайте не настроен: тест смотрит, что провайдер делает без него,
     * и не должен оставить настройку после себя.
     */
    private function pref(string $key, mixed $value): void
    {
        $app = Cms::app();

        if (!array_key_exists($key, $this->prefs)) {
            $this->prefs[$key] = $app->getVar($key);
        }

        $app->setVar($key, $value);
    }

    /**
     * Транспорт модели: ответы задаёт тест, в сеть никто не выходит.
     *
     * @param array $responses ответы по порядку - Response или исключение
     * @param array $history куда класть посланные запросы
     */
    private function stack(array $responses, array &$history = []): HandlerStack
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return $stack;
    }

    /**
     * Провайдер с подменённым транспортом.
     *
     * @param array $responses ответы модели по порядку
     * @param array $history куда класть посланные запросы
     */
    private function provider(array $responses, array &$history = []): Provider
    {
        return new Provider([
            'endpoint' => 'https://model.invalid/v1/chat/completions',
            'model'    => 'тестовая-модель',
            'key'      => 'ключ-теста-9e1f',
            'handler'  => $this->stack($responses, $history),
        ]);
    }

    /** Ассистент с серверной историей в отдельном хранилище и ответами модели по порядку */
    private function dialogAssistant(array $responses, array &$history = []): Assistant
    {
        $assistant = $this->assistant();
        $user = User::getByLogin($this->login);
        $this->assertInstanceOf(User::class, $user);
        $assistant->setConversation(new Conversation($user, new \ArrayObject()));
        $assistant->setProvider($this->provider($responses, $history));

        return $assistant;
    }

    /** Ответ chat/completions: текст модели или список текстовых блоков */
    private function completion(array|string $content): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
        ], JSON_UNESCAPED_UNICODE));
    }

    /** Команда в том виде, в каком её отдаёт модель */
    private function named(string $tool, array|string $args = []): string
    {
        return json_encode(
            ['type' => Provider::TYPE_TOOL, 'tool' => $tool, 'args' => $args],
            JSON_UNESCAPED_UNICODE
        );
    }

    /** Вопрос или ответ модели: текст решения без команды */
    private function said(string $type, string $text): string
    {
        return json_encode(['type' => $type, 'text' => $text], JSON_UNESCAPED_UNICODE);
    }

    /** Ассистент в процессе теста: тот же код, что за входом админки */
    private function assistant(): Assistant
    {
        $this->editorJar();
        $user = User::getByLogin($this->login);

        if (!$user instanceof User) {
            throw new \RuntimeException('Редактор теста не нашёлся в базе');
        }

        return new Assistant($user);
    }

    /**
     * Токен пользователя API: им тест создаёт и убирает разделы с материалами.
     *
     * Держат его в статическом поле: за каждым токеном стоит попытка входа, а вход
     * в API ограничен десятью попытками в минуту с одного адреса.
     */
    private function token(): string
    {
        if (self::$agentToken === null) {
            $response = $this->client()->post('/api/getToken', [
                'json' => [
                    'login'    => getenv('DEV_API_LOGIN') ?: 'agent',
                    'password' => getenv('DEV_API_PASSWORD') ?: 'agent',
                ],
            ]);
            $data = json_decode((string)$response->getBody(), true);

            $this->assertSame(200, $response->getStatusCode(),
                'Пользователь agent не получил токен: ' . json_encode($data, JSON_UNESCAPED_UNICODE));

            self::$agentToken = $data['data']['token'];
        }

        return self::$agentToken;
    }

    /** Запись REST API от имени агента */
    private function api(string $url, array $body = []): array
    {
        $response = $this->client()->post($url, [
            'headers' => ['Authorization' => 'Bearer ' . $this->token()],
            'json'    => $body,
        ]);

        return [
            $response->getStatusCode(),
            json_decode((string)$response->getBody(), true),
            (string)$response->getBody(),
        ];
    }

    /** Чтение REST API от имени агента */
    private function apiGet(string $url): array
    {
        $response = $this->client()->get($url, [
            'headers' => ['Authorization' => 'Bearer ' . $this->token()],
        ]);

        return [
            $response->getStatusCode(),
            json_decode((string)$response->getBody(), true),
            (string)$response->getBody(),
        ];
    }

    /** Сервер сайта: под корнем сайта разделы не создают */
    private function server(): int
    {
        if (self::$serverId === null) {
            [$code, $catalogs, $text] = $this->apiGet('/api/catalog');

            $this->assertSame(200, $code, $text);
            $this->assertNotEmpty($catalogs['data'][0]['id'], 'На dev-сайте нет серверов: разделам негде стоять');

            self::$serverId = (int)$catalogs['data'][0]['id'];
        }

        return self::$serverId;
    }

    /**
     * Опубликованный материал, который тест снимает с публикации.
     *
     * Раздел и материал создаёт агент через REST API, а автором материала становится
     * редактор: без этого правка упиралась бы в разрешение на чужие материалы.
     *
     * @return array{0:int,1:string} id материала и alias раздела
     */
    private function newMaterial(): array
    {
        // автором становится тот же редактор, чей сеанс проверяют тесты
        $this->editorJar();

        $alias = 'ai' . substr(md5(uniqid('', true)), 0, 8);

        [$code, $created, $text] = $this->api('/api/catalog/create', [
            'parent' => $this->server(),
            'name'   => 'Раздел ассистента ' . $alias,
            'alias'  => $alias,
            'typ'    => 'materials',
        ]);

        $this->assertSame(200, $code, $text);
        $id = (int)$created['data']['id'];
        $this->sections[] = $id;

        [$code, $material, $text] = $this->api('/api/material/create', [
            'catalog' => $id,
            'name'    => 'Материал ассистента ' . $alias,
            'alias'   => $alias . '-mat',
            'text'    => 'Текст материала теста',
            'publish' => 1,
        ]);

        $this->assertSame(200, $code, $text);
        $this->assertNotEmpty($material['data']['id'], $text);

        $mat = (int)$material['data']['id'];
        Cms::app()->getConn()->executeStatement('UPDATE materials SET autor = ? WHERE id = ?', [$this->userId, $mat]);

        return [$mat, $alias];
    }

    /** Вкладку «Добро пожаловать» читают как её видит редактор: через nginx и со своим сеансом */
    private function welcome(): string
    {
        $response = $this->client()->get('/cms/include/welcome_new.php', ['cookies' => $this->editorJar()]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (string) $response->getBody();
    }

    /** Конфиг админки: скрипт Config, который читает интерфейс */
    private function configJs(): string
    {
        $response = $this->client()->get('/cms/config.php', ['cookies' => $this->editorJar()]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (string) $response->getBody();
    }

    /** Публикует ли материал сейчас - читают строку таблицы, а не ответ */
    private function isPublished(int $id): bool
    {
        return (bool) ((int) Cms::app()->getConn()->fetchOne('SELECT type FROM materials WHERE id = ?', [$id]) & MATH_PUBLISHED);
    }

    /** Сколько материалов на сайте: копирование обязано добавить ровно одну строку */
    private function countMaterials(): int
    {
        return (int) Cms::app()->getConn()->fetchOne('SELECT COUNT(*) FROM materials');
    }

    /** Сколько разделов на сайте: сухой прогон не обязан снять или добавить ни одного */
    private function countSections(): int
    {
        return (int) Cms::app()->getConn()->fetchOne('SELECT COUNT(*) FROM dir_data');
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->sections) as $id) {
            $this->api('/api/catalog/delete', ['id' => $id]);
        }
        $this->sections = [];

        if ($this->createdUser) {
            $user = User::getByLogin($this->login);
            if ($user) {
                $user->delete();
            }
            $this->createdUser = false;
        }

        foreach ($this->prefs as $key => $value) {
            Cms::app()->setVar($key, $value === false ? null : $value);
        }
        $this->prefs = [];

        // ассистент подставляет в процесс теста своего пользователя и метку запроса
        Application::getInstance()->setUser(false);
        Application::getInstance()->setRequestSource('');

        parent::tearDown();
    }

    /** До настройки ai_assistant вход не исполняет ничего */
    public function testAssistantWaitsForPref(): void
    {
        $this->enableAssistant(false);

        $data = $this->command('find_materials', []);

        $this->assertFalse($data['success'], 'Ассистент исполняет команду без настройки ai_assistant');
        $this->assertStringContainsString('выключен', $data['message']);

        $this->enableAssistant();

        $data = $this->bo(['action' => 'tools']);

        $this->assertTrue($data['success'], 'При включённой настройке список команд пуст');
        $names = array_column($data['commands'], 'tool');
        $this->assertContains('find_materials', $names);
        $this->assertContains('update_material', $names);
        $this->assertContains('copy_material', $names, 'Команда копирования не попала в список команд ассистента');
    }

    /** Команду берут из реестра инструментов: чужого имени ассистент не исполняет */
    public function testUnknownCommandDoesNotRun(): void
    {
        $this->enableAssistant();

        $data = $this->command('drop_table', ['id' => 1]);

        $this->assertFalse($data['success']);
        $this->assertArrayHasKey('drop_table', $data['errors']);
        $this->assertStringContainsString('нет среди инструментов', $data['errors']['drop_table']);

        $data = $this->command('');

        $this->assertFalse($data['success']);
        $this->assertArrayHasKey('tool', $data['errors'], 'Пустое имя команды осталось без замечания');
    }

    /** Аргументы сверяют со схемой инструмента: лишнее, недостающее и значение вне списка */
    public function testArgumentsFollowToolSchema(): void
    {
        $this->enableAssistant();

        $data = $this->command('find_materials', ['q' => 'текст', 'bogus' => 1]);

        $this->assertFalse($data['success'], 'Лишний параметр не заметили');
        $this->assertStringContainsString('не принимает параметр', $data['errors']['bogus']);

        $data = $this->command('get_material', []);

        $this->assertFalse($data['success'], 'Команду без обязательного id пропустили');
        $this->assertArrayHasKey('id', $data['errors']);

        $data = $this->command('update_material', ['id' => 1, 'publish' => 5]);

        $this->assertFalse($data['success'], 'Значение вне списка enum прошло проверку');
        $this->assertStringContainsString('не подходит', $data['errors']['publish']);
    }

    /** Команду только для чтения исполняют без подтверждения */
    public function testReadOnlyCommandRunsAtOnce(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        $data = $this->command('find_materials', ['q' => 'Материал ассистента', 'subfolders' => 1]);

        $this->assertTrue($data['success'], ($data['message'] ?? '') . ' - читающая команда не исполнилась');
        $this->assertArrayNotHasKey('needs_confirm', $data, 'Читающую команду попросили подтвердить');
        $this->assertNotEmpty($data['result']['materials'], 'Команда нашла ничего');

        $found = array_column($data['result']['materials'], 'id');
        $this->assertContains($id, array_map('intval', $found), 'Материал теста не нашёлся по названию');

        $this->assertNull($this->bo(['action' => 'pending'])['pending'], 'Читающая команда отложилась до подтверждения');
    }

    /**
     * Записывающую команду показывают до записи: dry_run того же контроллера, ожидание
     * в сеансе и незаписанные строки в таблицах.
     */
    public function testWriteCommandWaitsForConfirmation(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        $this->assertTrue($this->isPublished($id), 'Материал теста создался неопубликованным');

        $data = $this->command('update_material', ['id' => $id, 'publish' => 0]);

        $this->assertTrue($data['success'], ($data['message'] ?? '') . ' - команда не прошла проверку');
        $this->assertTrue($data['needs_confirm'], 'Записывающую команду не попросили подтвердить');
        $this->assertTrue($data['dry_run'], 'В ответе нет отметки сухого прогона');
        $this->assertGreaterThan(0, $data['expires_in']);

        $pending = $this->bo(['action' => 'pending']);

        $this->assertSame('update_material', $pending['pending']['tool'], 'В сеансе не легла команда');
        $this->assertSame($id, (int)$pending['pending']['args']['id']);

        $this->assertTrue($this->isPublished($id), 'Сухой прогон снял публикацию');
    }

    /**
     * Команда копирования идёт тем же путём, что и правка: сухой прогон называет адрес
     * копии, а подтверждение пишет её в разделе.
     */
    public function testCopyCommandWaitsForConfirmation(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        [, $stored] = $this->apiGet('/api/material/get?id=' . $id);
        $catalog = (int) $stored['data']['catalog']['id'];
        $before  = $this->countMaterials();

        $data = $this->command('copy_material', ['id' => $id, 'catalog' => $catalog]);

        $this->assertTrue($data['success'], ($data['message'] ?? '') . ' - команда не прошла проверку');
        $this->assertTrue($data['needs_confirm'], 'Копирование не попросили подтвердить');
        $this->assertTrue($data['dry_run'], 'В ответе нет отметки сухого прогона');

        $changes = array_column((array) ($data['changes'] ?? []), null, 'field');

        $this->assertArrayHasKey('alias', $changes, 'Команда не показала адрес копии: ' . json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertStringEndsWith('_copy', (string) ($changes['alias']['to'] ?? ''), 'Копия в свой раздел не получила свободный адрес');
        $this->assertSame($before, $this->countMaterials(), 'Сухой прогон скопировал материал');

        $pending = $this->bo(['action' => 'pending']);

        $this->assertSame('copy_material', $pending['pending']['tool'], 'В сеанс не легла команда копирования');
        $this->assertSame($catalog, (int) $pending['pending']['args']['catalog']);

        $data = $this->bo(['action' => 'confirm']);

        $this->assertTrue($data['success'], ($data['message'] ?? '') . ' - подтверждённое копирование не исполнилось');
        $this->assertStringEndsWith('_copy', (string) ($data['result']['material']['alias'] ?? ''), 'Копия записана под другим адресом');
        $this->assertSame($before + 1, $this->countMaterials(), 'После подтверждения копии нет');
    }

    /**
     * Создание раздела — та же команда, что просила модель вместо материала: ассистент
     * показывает сухой прогон, а раздел пишет только после подтверждения.
     */
    public function testCreateSectionWaitsForConfirmation(): void
    {
        $this->enableAssistant();
        $this->editorJar();

        $alias  = 'ai' . substr(md5(uniqid('', true)), 0, 8);
        $before = $this->countSections();

        $data = $this->command('create_section', [
            'parent' => $this->server(),
            'name'   => 'Раздел из задания',
            'alias'  => $alias,
            'type'   => 'materials',
        ]);

        $this->assertTrue($data['success'], ($data['message'] ?? '') . ' - команда не прошла проверку');
        $this->assertTrue($data['needs_confirm'], 'Создание раздела не попросили подтвердить');
        $this->assertTrue($data['dry_run'], 'В ответе нет отметки сухого прогона');

        $changes = array_column((array) ($data['changes'] ?? []), null, 'field');

        $this->assertArrayHasKey('name', $changes, 'Раздел без записи не показан: ' . json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame('materials', $changes['type']['to'] ?? null, 'Тип материалов в подтверждении не назван');

        // строку правки читают по имени поля, поэтому поле не должно повторяться
        $fields = array_column((array) ($data['changes'] ?? []), 'field');

        $this->assertSame(array_values(array_unique($fields)), $fields, 'Таблица правок повторила поле: ' . json_encode($fields, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('предпросмотр', (string) ($data['message'] ?? ''), 'Сухой прогон назван отказом: ' . ($data['message'] ?? ''));

        $this->assertSame($before, $this->countSections(), 'Сухой прогон создал раздел');

        $pending = $this->bo(['action' => 'pending']);

        $this->assertSame('create_section', $pending['pending']['tool'], 'В сеанс не легло создание раздела');
        $this->assertSame($alias, $pending['pending']['args']['alias'] ?? null);

        $data = $this->bo(['action' => 'confirm']);

        $this->assertTrue($data['success'], ($data['message'] ?? '') . ' - подтверждённый раздел не создан');
        $this->assertSame($alias, (string) ($data['result']['section']['alias'] ?? ''), 'Раздел создан под другим адресом');
        $this->assertStringStartsWith('catalog:', (string) ($data['target']['bo_url'] ?? ''), 'Подтверждённый раздел не привёл в админку');
        $this->assertSame($before + 1, $this->countSections(), 'После подтверждения раздела нет');

        $this->sections[] = (int) $data['result']['section']['id'];
    }

    /**
     * Удаление раздела необратимо: без подтверждения ассистент не снимает ни строки, а в
     * сухом прогоне показывает всё поддерево, которое уйдёт вместе с разделом.
     */
    public function testDeleteSectionWaitsForConfirmation(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        [, $stored] = $this->apiGet('/api/material/get?id=' . $id);
        $section = (int) $stored['data']['catalog']['id'];

        $dirs      = $this->countSections();
        $materials = $this->countMaterials();

        $data = $this->command('delete_section', ['id' => $section]);

        $this->assertTrue($data['success'], ($data['message'] ?? '') . ' - команда не прошла проверку');
        $this->assertTrue($data['needs_confirm'], 'Удаление раздела не попросили подтвердить');
        $this->assertTrue($data['dry_run'], 'В ответе нет отметки сухого прогона');

        $will = (array) ($data['result']['will_delete'] ?? []);

        $this->assertNotEmpty($will, 'Удаление не назвало, что уйдёт: ' . json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame($section, (int) ($will[0]['id'] ?? 0), 'Список удаления начался не с раздела');
        $this->assertGreaterThanOrEqual(1, (int) ($will[0]['materials'] ?? 0), 'Материал раздела в списке удаления пропал');
        $this->assertNotEmpty($data['changes'], 'Подтверждение не показало таблицу изменений');

        $this->assertSame($dirs, $this->countSections(), 'Сухой прогон удаления снял раздел');
        $this->assertSame($materials, $this->countMaterials(), 'Сухой прогон удаления снял материал');

        $pending = $this->bo(['action' => 'pending']);

        $this->assertSame('delete_section', $pending['pending']['tool'], 'В сеанс не легло удаление раздела');

        $data = $this->bo(['action' => 'confirm']);

        $this->assertTrue($data['success'], ($data['message'] ?? '') . ' - подтверждённое удаление не исполнилось');
        $this->assertSame($section, (int) ($data['result']['deleted'] ?? 0), 'Удаление не назвало раздел');
        $this->assertSame($dirs - 1, $this->countSections(), 'Раздел остался в таблице после подтверждения');
        $this->assertSame($materials - 1, $this->countMaterials(), 'Материал раздела пережил подтверждение');

        $this->sections = array_values(array_diff($this->sections, [$section]));
    }

    /** Подтверждение исполняет то, что лежит в сеансе, и помечает правку в журнале */
    public function testConfirmationWritesAndMarksJournal(): void
    {
        $this->enableAssistant();

        $app = Cms::app();
        $enabled = Application::configGet('events_log_enabled');
        Application::configSet('events_log_enabled', array_unique(array_merge((array)$enabled, [EVENT_CORE_MATH_UNPUB])));
        $before = (int)$app->getConn()->fetchOne('SELECT MAX(id) FROM event_log');

        try {
            [$id] = $this->newMaterial();
            $this->command('update_material', ['id' => $id, 'publish' => 0]);

            $data = $this->bo(['action' => 'confirm']);

            $this->assertTrue($data['success'], ($data['message'] ?? '') . ' - подтверждённая команда не исполнилась');
            $this->assertTrue($data['confirmed'], 'В ответе нет отметки подтверждения');
            $this->assertFalse($this->isPublished($id), 'После подтверждения материал остался опубликованным');

            $text = (string)$app->getConn()->fetchOne(
                'SELECT text FROM event_log WHERE code = ? AND id > ? ORDER BY id DESC LIMIT 1',
                [EVENT_CORE_MATH_UNPUB, $before]
            );

            $this->assertStringStartsWith('[AI ', $text, 'Снятие с публикации записали без метки ассистента');
            $this->assertNull($this->bo(['action' => 'pending'])['pending'], 'Исполненную команду не убрали из сеанса');
        } finally {
            Application::configSet('events_log_enabled', $enabled);
        }
    }

    /** Отказ снимает команду, и исполнять после него нечего */
    public function testRefusalRemovesPendingCommand(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        $this->command('update_material', ['id' => $id, 'publish' => 0]);

        $data = $this->bo(['action' => 'cancel']);

        $this->assertTrue($data['success'], 'Отказ не приняли');
        $this->assertNull($this->bo(['action' => 'pending'])['pending'], 'После отказа команда осталась в сеансе');

        $data = $this->bo(['action' => 'confirm']);

        $this->assertFalse($data['success'], 'После отказа команда всё-таки исполнилась');
        $this->assertTrue($this->isPublished($id), 'Отказ снял публикацию');
    }

    /** Подтверждение берут из сеанса: присланную повторно команду исполняют не её */
    public function testConfirmationIgnoresCommandFromRequest(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();
        [$other] = $this->newMaterial();

        $this->command('update_material', ['id' => $id, 'publish' => 0]);

        $data = $this->bo([
            'action'    => 'confirm',
            'command'   => json_encode(['tool' => 'update_material', 'args' => ['id' => $other, 'publish' => 0]]),
        ]);

        $this->assertTrue($data['success'], ($data['message'] ?? '') . ' - подтверждение не прошло');
        $this->assertFalse($this->isPublished($id), 'Подтверждение исполнило не отложенную команду');
        $this->assertTrue($this->isPublished($other), 'Подтверждение тронуло материал, которого не показывали');
    }

    // ------------------- режим «Только чтение» (CCTM-1655)

    /**
     * Режим «Только чтение» держит сеанс админки: записывающую команду ассистент отклоняет,
     * читающую исполняет как раньше, и прямым подтверждением правку не провести.
     */
    public function testReadOnlyModeRefusesWrites(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        $data = $this->bo(['action' => 'readonly', 'value' => 1]);

        $this->assertTrue($data['success'], (string) ($data['message'] ?? '') . ' - режим не включился');
        $this->assertTrue($data['read_only'], 'Ответ не назвал включённый режим');

        $data = $this->command('update_material', ['id' => $id, 'publish' => 0]);

        $this->assertFalse($data['success'], 'В режиме чтения записывающую команду исполнили');
        $this->assertTrue($data['read_only'] ?? false, 'Отказ не упомянул режим чтения');
        $this->assertArrayNotHasKey('needs_confirm', $data, 'В режиме чтения правку предложили подтвердить');
        $this->assertArrayNotHasKey('dry_run', $data, 'В режиме чтения команда дошла до сухого прогона');
        $this->assertNull($this->bo(['action' => 'pending'])['pending'], 'В режиме чтения команду отложили в сеанс');
        $this->assertTrue($this->isPublished($id), 'В режиме чтения сняли публикацию');

        // режим про правки, а не про доступ к данным: поиск остаётся
        $read = $this->command('find_materials', ['q' => 'Материал ассистента']);

        $this->assertTrue($read['success'], (string) ($read['message'] ?? '') . ' - в режиме чтения не работает поиск');

        $confirmed = $this->bo(['action' => 'confirm']);

        $this->assertFalse($confirmed['success'], 'Прямое подтверждение провело запись в режиме чтения');
        $this->assertTrue($this->isPublished($id), 'Прямое подтверждение сняло публикацию');

        $data = $this->bo(['action' => 'readonly', 'value' => 0]);

        $this->assertFalse($data['read_only'], 'Режим не выключился');

        $again = $this->command('update_material', ['id' => $id, 'publish' => 0]);

        $this->assertTrue($again['success'], (string) ($again['message'] ?? '') . ' - после выключения режима команда не прошла');
        $this->assertTrue($again['needs_confirm'] ?? false, 'После выключения режима правку не показали');

        $this->bo(['action' => 'cancel']);
    }

    /** Включение режима снимает команду, которая ждёт подтверждения */
    public function testReadOnlyModeDropsPendingCommand(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        $this->command('update_material', ['id' => $id, 'publish' => 0]);

        $this->assertSame('update_material', $this->bo(['action' => 'pending'])['pending']['tool'] ?? null,
            'Команда не легла в сеанс до переключения режима');

        $data = $this->bo(['action' => 'readonly', 'value' => 1]);

        $this->assertStringContainsString('снял', $data['message'], 'Ответ не сказал про снятую команду');
        $this->assertNull($this->bo(['action' => 'pending'])['pending'], 'Включение режима оставило команду в сеансе');
        $this->assertTrue($this->isPublished($id), 'Включение режима записало правку');

        $this->bo(['action' => 'readonly', 'value' => 0]);
    }

    /** Конфиг админки отдаёт состояние режима вместе с адресом входа: панель стартует с ним */
    public function testConfigCarriesReadOnlyMode(): void
    {
        $this->enableAssistant();

        $this->assertMatchesRegularExpression('/"read_only":0/', $this->configJs(),
            'Конфиг не сообщает выключенный режим чтения');

        $this->bo(['action' => 'readonly', 'value' => 1]);

        try {
            $this->assertMatchesRegularExpression('/"read_only":1/', $this->configJs(),
                'Конфиг не заметил включённый режим чтения');
        } finally {
            $this->bo(['action' => 'readonly', 'value' => 0]);
        }

        $this->assertMatchesRegularExpression('/"read_only":0/', $this->configJs(),
            'Конфиг не заметил выключенный режим чтения');
    }

    // ------------------- ссылка в админке и вкладка (CCTM-1641)

    /**
     * Ответ команды даёт адрес найденной записи в админке - тот же токен, которым старый
     * интерфейс открывает материал и раздел. Без него редактор получил бы номер вместо
     * возможности посмотреть, куда именно ассистент собрался писать.
     */
    public function testAnswersLeadToTheAdmin(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        $data = $this->command('get_material', ['id' => $id]);

        $this->assertTrue($data['success'], (string) ($data['message'] ?? '') . ' - команда не исполнилась');

        $bo = (string) ($data['result']['material']['bo_url'] ?? '');
        $this->assertMatchesRegularExpression('#^catalog:/root(/item-\d+-\d+)*\$material:' . $id . '$#', $bo,
            'Материал ответа не получил адреса в админке');
        $this->assertSame('material', $data['target']['kind'] ?? null, 'Ответ не назвал найденный объект');
        $this->assertSame($bo, $data['target']['bo_url'] ?? null, 'Объект ответил ссылкой не туда');
        $this->assertNotSame('', (string) ($data['target']['name'] ?? ''), 'Объект остался без названия');

        $data = $this->command('list_sections', []);

        $this->assertTrue($data['success'], (string) ($data['message'] ?? '') . ' - список разделов не исполнился');
        $this->assertNotEmpty($data['result']['sections'], 'Разделов не нашли');

        foreach ((array) $data['result']['sections'] as $section) {
            $this->assertMatchesRegularExpression('#^catalog:/root(/item-\d+-\d+)*$#', (string) ($section['bo_url'] ?? ''),
                'Раздел получил адрес не про админку: ' . json_encode($section, JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * После перезагрузки вкладки редактор видит то же предложение: изменение и ссылку хранят
     * в сеансе рядом с командой. Подтверждают то, что показали, а не собранное заново по имени.
     */
    public function testPendingKeepsTheProposal(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        $data = $this->command('update_material', ['id' => $id, 'publish' => 0]);

        $this->assertTrue($data['needs_confirm'], 'Команда не осталась ждать подтверждения');
        $this->assertArrayHasKey('target', $data, 'Предложение осталось без найденной записи');

        $shown = (array) ($this->bo(['action' => 'pending'])['pending']['shown'] ?? []);

        $this->assertSame($data['message'], $shown['message'] ?? null, 'После перезагрузки вкладки сообщение потерялось');
        $this->assertSame($data['target']['bo_url'], $shown['target']['bo_url'] ?? null,
            'Ссылка на запись после перезагрузки не та');
        $this->assertNotEmpty($shown['changes'], 'Списка изменений после перезагрузки нет');

        $this->bo(['action' => 'cancel']);
    }

    /**
     * Интерфейс ассистента переехал с вкладки «Добро пожаловать» в правый сайдбар админки
     * (cms/app/ai/Panel.js, регион east у Cetera.Viewport). Вкладка осталась сведениями о
     * системе, а панель спрашивает вход action_ai.php теми же действиями, что исполняют эти
     * тесты. Адрес входа конфиг админки отдаёт, только когда ассистент включён.
     */
    public function testPanelAsksTheEntry(): void
    {
        $this->enableAssistant(false);

        $config = $this->configJs();

        $this->assertStringNotContainsString('action_ai.php', $config, 'Конфиг отдаёт адрес выключенного ассистента');

        $page = $this->welcome();

        $this->assertStringNotContainsString('ai-phrase', $page, 'Вкладка всё ещё держит поле ассистента');
        $this->assertStringNotContainsString('action_ai.php', $page, 'Вкладка всё ещё держит вход ассистента');

        $this->enableAssistant();

        $config = $this->configJs();

        $this->assertStringContainsString('/cms/include/action_ai.php', $config, 'Конфиг не отдаёт адрес входа ассистента');

        $page = $this->welcome();

        $this->assertDoesNotMatchRegularExpression('/(Fatal error|Warning|Notice|Deprecated):/i', $page,
            'Вкладка «Добро пожаловать» сломана после переноса ассистента');

        $panel = (string) file_get_contents(TEST_SRC . '/cms/app/ai/Panel.js');

        $this->assertStringContainsString("inputId: 'ai-phrase'", $panel, 'Панель не держит поле ввода');
        $this->assertStringContainsString("id: 'ai-answer'", $panel, 'Панель не держит область результата');

        foreach (['ask', 'confirm', 'cancel', 'pending', 'tools', 'readonly'] as $action) {
            $this->assertStringContainsString("action: '" . $action . "'", $panel,
                'Панель не использует действие ' . $action);
        }

        $this->assertStringContainsString('openBoLink', $panel, 'Найденную запись панель не предлагает открыть');
        $this->assertStringContainsString('res.needs_confirm', $panel, 'Панель не ждёт ответа на предложение записать');
        $this->assertStringContainsString('Только чтение', $panel, 'Панель не даёт переключить режим чтения');
        $this->assertStringContainsString('res.retry', $panel, 'Панель не смотрит на предложение повторить');
        $this->assertStringContainsString("_('Повтор')", $panel, 'Панель не даёт повторить сбой модели');
    }

    // ------------------------------------------------- разговор с моделью (CCTM-1638)

    /** Без настроек .prefs вход не обращается в сеть и говорит, чего не хватает */
    public function testAskWithoutModelSaysIt(): void
    {
        $this->enableAssistant();
        $this->pref(Provider::PREF_ENDPOINT, null);
        $this->pref(Provider::PREF_MODEL, null);

        $data = $this->bo(['action' => 'ask', 'phrase' => 'Сними публикацию с материала']);

        $this->assertFalse($data['success']);
        $this->assertStringContainsString('Модель не настроена', $data['message']);
        $this->assertStringContainsString('ai_endpoint', $data['message']);

        $data = $this->bo(['action' => 'ask', 'phrase' => '   ']);

        $this->assertFalse($data['success'], 'Пустую фразу отправили модели');
        $this->assertStringContainsString('написать', $data['message']);

        $this->enableAssistant(false);

        $data = $this->bo(['action' => 'ask', 'phrase' => 'Сними публикацию']);

        $this->assertFalse($data['success'], 'Выключенный ассистент спросил модель');
    }

    /** Адрес и имя модели берут из .prefs: без них запрос не уходит */
    public function testProviderWaitsForPrefs(): void
    {
        $this->pref(Provider::PREF_ENDPOINT, null);
        $this->pref(Provider::PREF_MODEL, null);

        $this->assertFalse(Provider::configured(), 'Модель кажется настроенной без адреса и имени');

        $this->pref(Provider::PREF_ENDPOINT, 'https://model.invalid/v1/chat/completions');
        $this->assertFalse(Provider::configured(), 'Одного адреса не хватает для настроенной модели');

        $this->pref(Provider::PREF_MODEL, 'тестовая-модель');

        $this->assertTrue(Provider::configured());
        $this->assertSame('тестовая-модель', (new Provider())->model());

        $reply = (new Provider(['endpoint' => '', 'model' => '', 'handler' => new MockHandler([])]))
            ->reply('Сними публикацию', []);

        $this->assertFalse($reply['success']);
        $this->assertStringContainsString('ai_endpoint', $reply['message']);
        $this->assertStringContainsString('ai_model', $reply['message']);

        $reply = $this->provider([])->reply('   ', []);

        $this->assertFalse($reply['success'], 'Пустую фразу отправили модели');
        $this->assertStringContainsString('написать', (string) $reply['message']);
    }

    /** Модели шлют адрес, ключ, список команд сайта и фразу редактора */
    public function testProviderSendsCommandsAndPhrase(): void
    {
        $definitions = $this->assistant()->tools();
        $history     = [];

        $reply = $this->provider([$this->completion($this->named('find_materials', ['q' => 'отчёт']))], $history)
            ->reply('   Найди материалы про отчёт   ', $definitions);

        $this->assertTrue($reply['success'], (string) ($reply['message'] ?? ''));
        $this->assertSame('find_materials', $reply['command']['tool']);
        $this->assertSame(['q' => 'отчёт'], $reply['command']['args']);
        $this->assertSame('тестовая-модель', $reply['model']);
        $this->assertGreaterThanOrEqual(0, $reply['elapsed']);

        $this->assertCount(1, $history, 'Обращений к модели было больше одного');
        $request = $history[0]['request'];

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('model.invalid', $request->getUri()->getHost());
        $this->assertSame('/v1/chat/completions', $request->getUri()->getPath());
        $this->assertSame('Bearer ключ-теста-9e1f', $request->getHeaderLine('Authorization'));

        $body = json_decode((string) $request->getBody(), true);

        $this->assertSame('тестовая-модель', $body['model']);
        $this->assertSame(0, $body['temperature']);
        $this->assertSame('system', $body['messages'][0]['role']);
        $this->assertSame('user', $body['messages'][1]['role']);
        $this->assertSame('Найди материалы про отчёт', $body['messages'][1]['content']);

        // реестр инструментов сайта и есть белый список команд - его и видит модель
        $this->assertStringContainsString('find_materials', $body['messages'][0]['content']);
        $this->assertStringContainsString('update_material', $body['messages'][0]['content']);
    }

    /** Своя модель часто работает без ключа: заголовка Authorization тогда нет */
    public function testProviderSendsNoKeyWhenModelDoesNotNeedIt(): void
    {
        $history  = [];

        // провайдер берёт ключ из настройки сайта: тест смотрит путь, где её не задавали,
        // а не путь с пустым $config - иначе проверка зависит от .prefs разработчика
        $this->pref(Provider::PREF_KEY, null);

        $provider = new Provider([
            'endpoint' => 'https://model.invalid/v1/chat/completions',
            'model'    => 'своя-модель',
            'timeout'  => 5,
            'handler'  => $this->stack([$this->completion($this->named('get_site_schema'))], $history),
        ]);

        $reply = $provider->reply('Покажи схему сайта', []);

        $this->assertTrue($reply['success'], (string) ($reply['message'] ?? ''));
        $this->assertFalse($history[0]['request']->hasHeader('Authorization'),
            'Ключ ушёл модели, которой его не задавали');
    }

    /** Команду находят в ответе модели: блок кода, пояснения и прежние форматы ответа */
    public function testProviderReadsCommandFromAnyAnswer(): void
    {
        Cms::app();

        $command = $this->named('get_material', ['id' => 7]);

        $answers = [
            $command,
            json_encode(['tool' => 'get_material', 'args' => ['id' => 7]], JSON_UNESCAPED_UNICODE),
            json_encode(['commands' => [['tool' => 'get_material', 'args' => ['id' => 7]]]], JSON_UNESCAPED_UNICODE),
            "```json\n" . $command . "\n```",
            "Сейчас посмотрю материал.\n\n" . $command . "\n\nЕсли что-то не так - скажите.",
            $this->named('get_material', json_encode(['id' => 7])),  // аргументы могли прийти строкой
            [['type' => 'text', 'text' => $command]],                // содержимое - список блоков
        ];

        foreach ($answers as $n => $content) {
            $reply = $this->provider([$this->completion($content)])->reply('Покажи материал 7', []);

            $this->assertTrue($reply['success'], 'Ответ ' . ($n + 1) . ': ' . (string) ($reply['message'] ?? ''));
            $this->assertSame('get_material', $reply['command']['tool'], 'Из ответа ' . ($n + 1) . ' команду не достали');
            $this->assertSame(7, (int) $reply['command']['args']['id'], 'Из ответа ' . ($n + 1) . ' аргументы не прочли');
        }
    }

    /** Пустой ответ, HTML вместо JSON, ошибка соединения и 5xx - редактору говорят причину */
    public function testProviderReportsModelFailures(): void
    {
        $chatter = json_encode(['choices' => [['message' => ['content' => 'Сейчас всё сделаю']]]], JSON_UNESCAPED_UNICODE);

        // третьим элементом - предлагать ли редактору повторить фразу тем же запросом
        $cases = [
            [new Response(200, [], ''), 'пустой ответ', true],
            [new Response(200, [], '<html>шлюз не нашёл модель</html>'), 'не JSON', true],
            [new Response(503, [], 'Сервис временно недоступен'), 'ответила 503', true],
            [new Response(200, [], '{"choices":[]}'), 'нет текста', true],
            [new Response(200, [], '{"choices":[{"message":{"role":"assistant"}}]}'), 'нет текста', true],
            [new Response(200, [], $chatter), 'не вернула решение', true],
            [new ConnectException('домен не находится', new Request('POST', 'https://model.invalid')), 'не ответила', true],
            [new Response(401, [], 'invalid api key'), 'ответила 401', false],
            [new Response(403, [], 'access denied'), 'ответила 403', false],
        ];

        foreach ($cases as $n => $case) {
            $reply = $this->provider([$case[0]])->reply('Сними публикацию', []);

            $this->assertFalse($reply['success'], 'Ответ ' . ($n + 1) . ' провайдер счёл удачным');
            $this->assertStringContainsString($case[1], (string) $reply['message'], 'Про ответ ' . ($n + 1) . ' сказали не то');
            $this->assertSame($case[2], !empty($reply['retry']),
                'Повтор предложен не для того случая (ответ ' . ($n + 1) . ')');
        }

        $reply = $this->provider([new Response(500, [], str_repeat('подробности ', 300))])
            ->reply('Сними публикацию', []);

        $this->assertLessThan(400, mb_strlen((string) $reply['message']), 'Длинный ответ лёг в сообщение целиком');
    }

    /** Причина отказа модели доходит до редактора, ключ доступа - нет */
    public function testProviderReportsRefusalAndHidesKey(): void
    {
        $refusal = json_encode(['tool' => '', 'reason' => 'в задании нет названия материала'], JSON_UNESCAPED_UNICODE);

        $reply = $this->provider([$this->completion($refusal)])->reply('Сними публикацию', []);

        $this->assertFalse($reply['success']);
        $this->assertStringContainsString('отказалась', (string) $reply['message']);
        $this->assertStringContainsString('в задании нет названия материала', (string) $reply['message']);
        $this->assertEmpty($reply['retry'] ?? false, 'Отказ модели предлагают повторить тем же запросом');

        $reply = $this->provider([new Response(401, [], 'invalid api key: ключ-теста-9e1f')])
            ->reply('Сними публикацию', []);

        $this->assertFalse($reply['success']);
        $this->assertStringNotContainsString('ключ-теста-9e1f', (string) $reply['message'], 'Ключ доступа ушёл в ответ');
        $this->assertStringContainsString('***', (string) $reply['message']);
    }

    /**
     * Разговор уходит модели целиком: сообщения по порядку, а результат команды - сообщением
     * с меткой tool_result, потому что роль tool говорят не все совместимые серверы. Полей
     * tools и tool_choice в запросе нет: особый механизм вызова инструментов есть не у всех.
     */
    public function testProviderSendsTheWholeConversation(): void
    {
        Cms::app();

        $history = [];

        $reply = $this->provider(
            [$this->completion($this->said(Provider::TYPE_ANSWER, 'Раздел называется «Новинты».'))],
            $history
        )->complete([
            ['role' => 'user', 'content' => 'найди раздел new section'],
            ['role' => 'assistant', 'content' => 'Сейчас посмотрю список разделов.'],
            ['role' => 'tool', 'name' => 'list_sections', 'content' => [
                'sections' => [['id' => 14, 'name' => 'Новинты']],
            ]],
        ], []);

        $this->assertTrue($reply['success'], (string) ($reply['message'] ?? ''));
        $this->assertCount(1, $history, 'Обращений к модели было больше одного');

        $body = (array) json_decode((string) $history[0]['request']->getBody(), true);

        $this->assertArrayNotHasKey('tools', $body, 'Поле tools ушло модели: его говорят не все серверы');
        $this->assertArrayNotHasKey('tool_choice', $body, 'Поле tool_choice ушло модели');

        $messages = (array) ($body['messages'] ?? []);

        $this->assertCount(4, $messages, 'История ушла модели не целиком: ' . json_encode($messages, JSON_UNESCAPED_UNICODE));
        $this->assertSame('system', $messages[0]['role']);
        $this->assertSame('user', $messages[1]['role']);
        $this->assertSame('найди раздел new section', $messages[1]['content']);
        $this->assertSame('assistant', $messages[2]['role']);
        $this->assertSame('Сейчас посмотрю список разделов.', $messages[2]['content']);

        // результат команды - сообщение редактора с машинной меткой, а не роль tool
        $this->assertSame('user', $messages[3]['role']);
        $this->assertStringContainsString('tool_result list_sections: ', $messages[3]['content'],
            'Метка результата команды потерялась: ' . $messages[3]['content']);
        $this->assertStringContainsString('Новинты', $messages[3]['content'],
            'Результат команды не дошёл до модели');
    }

    /** Модель называет одно из трёх решений, и вопрос с ответом - удачный разбор, а не сбой */
    public function testProviderReadsThreeDecisions(): void
    {
        Cms::app();

        $one = [['role' => 'user', 'content' => 'сделай что-нибудь']];

        $tool = $this->provider([$this->completion($this->named('get_material', ['id' => 7]))])
            ->complete($one, []);

        $this->assertTrue($tool['success'], (string) ($tool['message'] ?? ''));
        $this->assertSame(Provider::TYPE_TOOL, $tool['type']);
        $this->assertSame(['tool' => 'get_material', 'args' => ['id' => 7]], $tool['command']);

        $question = $this->provider([$this->completion($this->said(Provider::TYPE_QUESTION, 'В каком разделе искать?'))])
            ->complete($one, []);

        $this->assertTrue($question['success'],
            'Уточняющий вопрос сочли ошибкой разбора: ' . (string) ($question['message'] ?? ''));
        $this->assertSame(Provider::TYPE_QUESTION, $question['type']);
        $this->assertSame('В каком разделе искать?', $question['text']);
        $this->assertArrayNotHasKey('command', $question, 'В вопросе оказалась команда');

        $answer = $this->provider([$this->completion($this->said(Provider::TYPE_ANSWER, 'Раздел называется «Новинты».'))])
            ->complete($one, []);

        $this->assertTrue($answer['success'],
            'Обычный ответ сочли ошибкой разбора: ' . (string) ($answer['message'] ?? ''));
        $this->assertSame(Provider::TYPE_ANSWER, $answer['type']);
        $this->assertSame('Раздел называется «Новинты».', $answer['text']);
        $this->assertArrayNotHasKey('command', $answer);
        $this->assertSame('тестовая-модель', $answer['model']);
    }

    /**
     * Чужой тип, несколько решений и поля разных решений в одном объекте сервер не исполняет:
     * какое из них взять, решает не сервер. Повтор предлагают - причину правит не редактор.
     */
    public function testProviderRejectsUnknownDecision(): void
    {
        Cms::app();

        $cases = [
            [json_encode(['type' => 'guess', 'text' => 'может, так'], JSON_UNESCAPED_UNICODE), 'неизвестный тип'],
            [json_encode([
                ['type' => 'answer', 'text' => 'первое'],
                ['type' => 'answer', 'text' => 'второе'],
            ], JSON_UNESCAPED_UNICODE), 'несколько решений'],
            [json_encode(['commands' => [
                ['tool' => 'get_material', 'args' => ['id' => 7]],
                ['tool' => 'get_material', 'args' => ['id' => 8]],
            ]], JSON_UNESCAPED_UNICODE), 'несколько решений'],
            [json_encode([
                'type' => 'tool', 'tool' => 'update_material', 'args' => ['id' => 7], 'text' => 'готово',
            ], JSON_UNESCAPED_UNICODE), 'несколько решений'],
            [json_encode([
                'type' => 'answer', 'text' => 'готово', 'tool' => 'update_material', 'args' => ['id' => 7],
            ], JSON_UNESCAPED_UNICODE), 'несколько решений'],
            [json_encode([
                'tool' => 'update_material', 'args' => ['id' => 7], 'text' => 'готово',
            ], JSON_UNESCAPED_UNICODE), 'несколько решений'],
            [json_encode([
                'type' => 'tool', 'commands' => [['tool' => 'get_material', 'args' => ['id' => 7]]],
            ], JSON_UNESCAPED_UNICODE), 'несколько решений'],
            ['{}', 'неизвестный тип'],
            [$this->said(Provider::TYPE_ANSWER, ''), 'не написала текст'],
        ];

        foreach ($cases as $n => $case) {
            $reply = $this->provider([$this->completion($case[0])])
                ->complete([['role' => 'user', 'content' => 'сними публикацию']], []);

            $this->assertFalse($reply['success'], 'Случай ' . ($n + 1) . ' (' . $case[1] . ') провайдер счёл удачным');
            $this->assertStringContainsString($case[1], (string) $reply['message'],
                'Про случай ' . ($n + 1) . ' сказали не то');
            $this->assertTrue($reply['retry'] ?? false,
                'Случай ' . ($n + 1) . ' (' . $case[1] . ') не предложил повтор');
        }
    }

    /**
     * Вопрос модели до редактора приходит текстом: команды в нём нет, и исполнять нечего.
     * Цикл чтения с уточнениями и результатами инструментов - CCTM-1660.
     */
    public function testModelQuestionReachesTheEditor(): void
    {
        $this->enableAssistant();
        $question = 'В каком разделе искать материал?';

        $assistant = $this->assistant();
        $assistant->setProvider($this->provider([
            $this->completion($this->said(Provider::TYPE_QUESTION, $question)),
        ]));

        $data = $assistant->ask('найди материал про отчёт');

        $this->assertTrue($data['success'], (string) ($data['message'] ?? ''));
        $this->assertSame(Provider::TYPE_QUESTION, $data['type']);
        $this->assertSame($question, $data['text']);
        // панель показывает текст сообщением, без него уточнение редактор не увидел бы
        $this->assertSame($question, $data['message']);
        $this->assertSame('', $data['tool'], 'Вопрос модели превратился в команду');
        $this->assertArrayNotHasKey('needs_confirm', $data, 'Вопрос предложил подтвердить правку');
        $this->assertEmpty($data['retry'] ?? false, 'Уточнение модели предлагают повторить как сбой');
    }

    /** История живёт в хранилище сеанса, а чужой идентификатор и старая версия отклоняются */
    public function testConversationKeepsMessagesAndChecksRevision(): void
    {
        $this->assistant();
        $user = User::getByLogin($this->login);
        $this->assertInstanceOf(User::class, $user);

        $store = new \ArrayObject();
        $conversation = new Conversation($user, $store);
        $conversation->addUser('найди материал');
        $conversation->addDecision(['type' => Provider::TYPE_ANSWER, 'text' => 'Нашёл один материал']);
        $conversation->awaiting(Conversation::AWAITING_USER);
        $conversation->addUser('сними его с публикации');

        $state = $conversation->state();
        $id = (string) $state['dialog_id'];
        $revision = (int) $state['revision'];

        $this->assertNull($conversation->accept($id, $revision));
        $this->assertNotNull($conversation->accept('чужой-диалог', $revision));
        $this->assertNotNull($conversation->accept($id, $revision - 1));

        $messages = $conversation->messages();
        $this->assertCount(3, $messages);
        $this->assertSame('user', $messages[0]['role']);
        $this->assertSame('assistant', $messages[1]['role']);
        $this->assertSame('сними его с публикации', $messages[2]['content']);

        // новый объект читает тот же сеанс: так панель восстанавливает историю после перезагрузки
        $restored = new Conversation($user, $store);
        $this->assertSame($id, $restored->state()['dialog_id']);
        $this->assertSame($revision, $restored->state()['revision']);
        $this->assertCount(3, $restored->events());
    }

    /** Результат команды остаётся JSON, а старые вызовы уходят вместе со своими результатами */
    public function testConversationTrimsToolResultsAndKeepsPairs(): void
    {
        $this->assistant();
        $user = User::getByLogin($this->login);
        $this->assertInstanceOf(User::class, $user);

        $conversation = new Conversation($user, new \ArrayObject());
        $conversation->addUser('проверь материалы');

        for ($n = 0; $n < 12; $n++) {
            $conversation->addDecision([
                'type' => Provider::TYPE_TOOL,
                'command' => ['tool' => 'get_material', 'args' => ['id' => $n + 1]],
            ]);
            $rows = [];
            for ($id = 0; $id < 40; $id++) {
                $rows[] = ['id' => $id, 'name' => 'Материал ' . $id];
            }
            $conversation->addResult('get_material', [
                'materials' => $rows,
                'text' => str_repeat('д', 20000),
            ]);
        }

        $events = $conversation->events();
        $this->assertLessThanOrEqual(Conversation::EVENT_LIMIT, count($events));
        $this->assertLessThanOrEqual(Conversation::CHAR_LIMIT,
            mb_strlen((string) json_encode($events, JSON_UNESCAPED_UNICODE), 'UTF-8'));
        $this->assertNotSame('tool_result', $events[0]['type'] ?? '', 'История началась с результата без вызова');

        $calls = count(array_filter($events, static fn($event) => ($event['type'] ?? '') === 'tool_call'));
        $results = count(array_filter($events, static fn($event) => ($event['type'] ?? '') === 'tool_result'));
        $this->assertSame($calls, $results, 'Сокращение разорвало пару вызов-результат');

        $result = $events[1]['content'];
        $this->assertLessThanOrEqual(Conversation::TOOL_LIMIT,
            mb_strlen((string) json_encode($result, JSON_UNESCAPED_UNICODE), 'UTF-8'));
        $this->assertSame(0, $result['materials'][0]['id'], 'Идентификатор материала сократили');
        $this->assertSame(20, $result['materials'][20]['truncated'] ?? null);
        $this->assertLessThanOrEqual(1001, mb_strlen($result['text'], 'UTF-8'));
    }

    /** Вход state возвращает историю, reset начинает новый диалог, конфликты не меняют её */
    public function testStateAndResetRestoreConversationOverHttp(): void
    {
        $this->enableAssistant();
        $this->pref(Provider::PREF_ENDPOINT, null);
        $this->pref(Provider::PREF_MODEL, null);

        $answer = $this->bo(['action' => 'ask', 'phrase' => 'найди материал']);
        $this->assertFalse($answer['success']);
        $id = (string) $answer['dialog_id'];

        $state = $this->bo(['action' => 'state']);
        $this->assertTrue($state['success']);
        $this->assertSame($id, $state['dialog_id']);
        $this->assertCount(1, $state['events']);
        $this->assertSame('найди материал', $state['events'][0]['content']);

        $conflict = $this->bo([
            'action' => 'ask', 'phrase' => 'не добавляй это', 'dialog_id' => 'чужой', 'revision' => $state['revision'],
        ]);
        $this->assertFalse($conflict['success']);
        $this->assertTrue($conflict['conflict'] ?? false);

        $conflict = $this->bo([
            'action' => 'ask', 'phrase' => 'и это не добавляй', 'dialog_id' => $id, 'revision' => $state['revision'] - 1,
        ]);
        $this->assertFalse($conflict['success']);
        $this->assertTrue($conflict['conflict'] ?? false);
        $this->assertCount(1, $conflict['events']);

        $reset = $this->bo([
            'action' => 'reset', 'dialog_id' => $id, 'revision' => $state['revision'],
        ]);
        $this->assertTrue($reset['success']);
        $this->assertNotSame($id, $reset['dialog_id']);
        $this->assertSame([], $reset['events']);
    }

    /** Новый диалог не отменяет скрыто ожидающую запись */
    public function testResetDoesNotDropPendingCommand(): void
    {
        $this->enableAssistant();
        [$material] = $this->newMaterial();
        $proposal = $this->command('update_material', ['id' => $material, 'publish' => 0]);
        $this->assertTrue($proposal['needs_confirm'] ?? false, (string) ($proposal['message'] ?? ''));

        $reset = $this->bo(['action' => 'reset']);
        $this->assertFalse($reset['success']);
        $this->assertNotEmpty($reset['pending']);
        $this->assertSame(Conversation::AWAITING_CONFIRMATION, $reset['state']);

        $ask = $this->bo(['action' => 'ask', 'phrase' => 'начни другое задание']);
        $this->assertFalse($ask['success']);
        $this->assertStringContainsString('Сначала подтвердите или отмените', $ask['message']);

        $this->assertTrue($this->bo(['action' => 'cancel'])['success']);
        $this->assertNull($this->bo(['action' => 'pending'])['pending']);
    }

    /** Повтор не добавляет фразу второй раз и использует уже сохранённую историю */
    public function testRetryKeepsSingleUserMessage(): void
    {
        $this->enableAssistant();
        $history = [];
        $assistant = $this->assistant();
        $user = User::getByLogin($this->login);
        $this->assertInstanceOf(User::class, $user);
        $conversation = new Conversation($user, new \ArrayObject());
        $assistant->setConversation($conversation);
        $assistant->setProvider($this->provider([
            new ConnectException('модель недоступна', new Request('POST', 'https://model.invalid')),
            $this->completion($this->said(Provider::TYPE_ANSWER, 'Теперь отвечаю')),
        ], $history));

        $first = $assistant->ask('найди материал');
        $this->assertFalse($first['success']);
        $this->assertTrue($first['retry']);

        $second = $assistant->retry($first['dialog_id'], $first['revision']);
        $this->assertTrue($second['success'], (string) ($second['message'] ?? ''));
        $this->assertSame('Теперь отвечаю', $second['message']);
        $this->assertCount(2, $history);
        $this->assertCount(1, array_filter($conversation->events(), static fn($event) => $event['type'] === 'user'));

        $messages = json_decode((string) $history[1]['request']->getBody(), true)['messages'];
        $this->assertCount(2, $messages, 'Повтор добавил фразу в историю второй раз');
        $this->assertSame('найди материал', $messages[1]['content']);
    }

    /**
     * Сбой модели редактор повторяет одной кнопкой (CCTM-1656): ответ несёт ту же фразу и флаг
     * retry, чтобы панель не заставляла набирать задание заново. Настроенность модели и её отказ
     * повтором не снимаются - редактор правит не фразу.
     */
    public function testModelFailureOffersRetry(): void
    {
        $this->enableAssistant();

        $assistant = $this->assistant();
        $assistant->setProvider($this->provider([
            new ConnectException('домен не находится', new Request('POST', 'https://model.invalid')),
        ]));

        $data = $assistant->ask('найди материалы про отчёт');

        $this->assertFalse($data['success'], 'Сбой модели пришёл как ответ');
        $this->assertStringContainsString('Модель не ответила', (string) $data['message']);
        $this->assertTrue($data['retry'] ?? false, 'Ассистент не предложил повторить фразу');
        $this->assertSame('найди материалы про отчёт', $data['phrase'] ?? null,
            'Ответ не вернул фразу - панели нечего слать заново');

        $refusal = json_encode(['tool' => '', 'reason' => 'в задании нет названия материала'], JSON_UNESCAPED_UNICODE);

        $assistant = $this->assistant();
        $assistant->setProvider($this->provider([$this->completion($refusal)]));

        $data = $assistant->ask('сними публикацию');

        $this->assertFalse($data['success']);
        $this->assertFalse($data['retry'] ?? false, 'Отказ модели ассистент предлагает повторить');
        $this->assertSame('сними публикацию', $data['phrase'] ?? null);
    }

    /** Команду только для чтения модель получает сразу, как и названную вручную */
    public function testModelReadOnlyCommandRunsAtOnce(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        $history = [];
        $assistant = $this->dialogAssistant([
            $this->completion($this->named('find_materials', ['q' => 'Материал ассистента', 'subfolders' => 1])),
            $this->completion($this->said(Provider::TYPE_ANSWER, 'Нашёл материалы теста')),
        ], $history);

        $data = $assistant->ask('найди материалы, которые завёл тест');

        $this->assertTrue($data['success'], (string) ($data['message'] ?? '') . ' - команда модели не исполнилась');
        $this->assertSame('find_materials', $data['tool']);
        $this->assertSame('тестовая-модель', $data['model']);
        $this->assertArrayNotHasKey('needs_confirm', $data, 'Читающую команду модели попросили подтвердить');
        $this->assertCount(2, $history, 'Результат чтения не вернули модели');

        $found = array_column((array) ($data['result']['materials'] ?? []), 'id');
        $this->assertContains($id, array_map('intval', $found), 'Команда модели нашла не тот список');
    }

    /**
     * Сущность модуля попадает к модели тем же реестром, что и команды ядра: ассистент находит
     * заказ по фразе редактора и отдаёт ссылку на его карточку. Правки в ядре для этого нет.
     */
    public function testModelFindsPluginEntity(): void
    {
        $this->enableAssistant();

        $this->assertTrue(Tools::registerEntity('test', [
            'name'        => 'test_order',
            'title'       => 'Заказ',
            'description' => 'Заказы тестового модуля: ищут по номеру или телефону.',
            'search'      => ['fields' => ['номер', 'телефон']],
            'link'        => '/admin/?page=test.orders&id={id}',
        ], static fn (array $args): array => [
            ['id' => 412, 'title' => 'Заказ №412', 'query' => $args['query'], 'state' => 2],
        ]), 'Сущность теста не приняли: ' . json_encode(Tools::rejections(), JSON_UNESCAPED_UNICODE));

        try {
            $assistant = $this->assistant();

            $this->assertArrayHasKey('test_order', $assistant->entities(), 'Ассистент не видит сущность модуля');
            $this->assertContains('find_entities', array_column($assistant->tools(), 'name'),
                'Команды поиска сущности нет среди команд ассистента');

            $assistant->setProvider($this->provider([
                $this->completion($this->named('find_entities', ['entity' => 'test_order', 'query' => '8 999 123-45-67'])),
                $this->completion($this->said(Provider::TYPE_ANSWER, 'Нашёл заказ №412')),
            ]));

            $data = $assistant->ask('найди заказ по телефону 8 999 123-45-67');

            $this->assertTrue($data['success'], (string) ($data['message'] ?? '') . ' - команда модели не исполнилась');
            $this->assertSame('find_entities', $data['tool']);
            $this->assertArrayNotHasKey('needs_confirm', $data, 'Читающую команду попросили подтвердить');
            $this->assertSame('8 999 123-45-67', $data['result']['items'][0]['query'] ?? null, 'Поиск не дошёл до модуля');
            $this->assertSame('/admin/?page=test.orders&id=412', $data['result']['items'][0]['link'] ?? null,
                'Ссылки на карточку в ответе нет');
            $this->assertSame('/admin/?page=test.orders&id=412', $data['target']['href'] ?? null,
                'Найденную запись модуля вкладка не показывает со ссылкой');
        } finally {
            Tools::unregisterEntity('test_order');
        }

        $this->assertArrayNotHasKey('test_order', Tools::entities(), 'Сущность теста осталась в реестре');
    }

    /** Два чтения идут подряд, а обычный ответ модель даёт уже по их результатам */
    public function testDialogChainsTwoReadsBeforeAnswer(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();
        $history = [];
        $assistant = $this->dialogAssistant([
            $this->completion($this->named('find_materials', ['q' => 'Материал ассистента'])),
            $this->completion($this->named('get_material', ['id' => $id])),
            $this->completion($this->said(Provider::TYPE_ANSWER, 'Материал найден и прочитан')),
        ], $history);

        $data = $assistant->ask('найди и прочитай материал теста');

        $this->assertTrue($data['success'], (string) ($data['message'] ?? ''));
        $this->assertSame('Материал найден и прочитан', $data['message']);
        $this->assertCount(3, $history);
        $this->assertSame($id, (int) ($data['result']['material']['id'] ?? 0));

        $second = (string) $history[1]['request']->getBody();
        $third = (string) $history[2]['request']->getBody();
        $this->assertStringContainsString('tool_result find_materials', $second);
        $this->assertStringContainsString('tool_result get_material', $third);

        $types = array_column($assistant->conversation()->events(), 'type');
        $this->assertSame(['user', 'tool_call', 'tool_result', 'tool_call', 'tool_result', 'assistant'], $types);
    }

    /** После неоднозначного поиска модель спрашивает, а не пишет первый найденный объект */
    public function testDialogAmbiguousResultBecomesQuestionWithoutWrite(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();
        $history = [];
        $assistant = $this->dialogAssistant([
            $this->completion($this->named('find_materials', ['q' => 'Материал ассистента'])),
            $this->completion($this->said(Provider::TYPE_QUESTION, 'Какой из найденных материалов выбрать?')),
        ], $history);

        $data = $assistant->ask('найди материал теста');

        $this->assertTrue($data['success'], (string) ($data['message'] ?? ''));
        $this->assertSame(Provider::TYPE_QUESTION, $data['type']);
        $this->assertSame('Какой из найденных материалов выбрать?', $data['message']);
        $this->assertCount(2, $history);
        $this->assertArrayNotHasKey('needs_confirm', $data);
        $this->assertTrue($this->isPublished($id), 'Уточнение изменило материал без команды редактора');
    }

    /** Ошибка чтения уходит модели, и она отвечает редактору обычной фразой */
    public function testDialogReadErrorReturnsToModel(): void
    {
        $this->enableAssistant();
        $history = [];
        $assistant = $this->dialogAssistant([
            $this->completion($this->named('get_material', ['id' => 0])),
            $this->completion($this->said(Provider::TYPE_ANSWER, 'Нужен настоящий номер материала')),
        ], $history);

        $data = $assistant->ask('покажи материал без номера');

        $this->assertTrue($data['success'], (string) ($data['message'] ?? ''));
        $this->assertSame('Нужен настоящий номер материала', $data['message']);
        $this->assertCount(2, $history);
        $messages = json_decode((string) $history[1]['request']->getBody(), true)['messages'];
        $result = end($messages);
        $this->assertStringContainsString('tool_result get_material', $result['content']);
        $this->assertStringContainsString('Нужно указать id материала', $result['content']);
    }

    /** Пятое чтение не выполняется: цикл останавливается без записи и лишних вызовов */
    public function testDialogStopsAtReadLimit(): void
    {
        $this->enableAssistant();
        $history = [];
        $assistant = $this->dialogAssistant(array_fill(
            0,
            Assistant::MAX_DECISIONS,
            $this->completion($this->named('list_sections'))
        ), $history);

        $data = $assistant->ask('перечисляй разделы');

        $this->assertFalse($data['success']);
        $this->assertTrue($data['limited'] ?? false);
        $this->assertCount(Assistant::MAX_READS + 1, $history);
        $this->assertCount(Assistant::MAX_READS, array_filter(
            $assistant->conversation()->events(),
            static fn($event) => $event['type'] === 'tool_result'
        ));
        $this->assertNull($assistant->pending());
    }

    /** На предложении записи цикл заканчивается, следующего обращения к модели нет */
    public function testDialogWriteStopsBeforeNextModelCall(): void
    {
        $this->enableAssistant();
        $history = [];
        $this->assistant();
        $user = User::getByLogin($this->login);
        $this->assertInstanceOf(User::class, $user);
        $assistant = new class($user) extends Assistant {
            public function run(array $command, bool $confirmed = false): array
            {
                return [
                    'success' => true,
                    'tool' => $command['tool'],
                    'needs_confirm' => true,
                    'dry_run' => true,
                    'changes' => [['field' => 'publish', 'from' => 1, 'to' => 0]],
                ];
            }
        };
        $assistant->setConversation(new Conversation($user, new \ArrayObject()));
        $assistant->setProvider($this->provider([
            $this->completion($this->named('update_material', ['id' => 7, 'publish' => 0, 'dry_run' => 1])),
            $this->completion($this->said(Provider::TYPE_ANSWER, 'Этот ответ не нужен')),
        ], $history));

        $data = $assistant->ask('сними публикацию');

        $this->assertTrue($data['needs_confirm'] ?? false);
        $this->assertSame(Conversation::AWAITING_CONFIRMATION, $data['state']);
        $this->assertCount(1, $history, 'После записывающего решения модель позвали снова');
        $call = array_values(array_filter(
            $assistant->conversation()->events(),
            static fn($event) => $event['type'] === 'tool_call'
        ))[0];
        $this->assertArrayNotHasKey('dry_run', $call['args'], 'Модель назначила режим прогона сама');
    }

    /** После сбоя модели повтор использует готовый результат чтения, а не выполняет его заново */
    public function testDialogRetryDoesNotRepeatReads(): void
    {
        $this->enableAssistant();
        $history = [];
        $assistant = $this->dialogAssistant([
            $this->completion($this->named('list_sections')),
            new ConnectException('модель недоступна', new Request('POST', 'https://model.invalid')),
            $this->completion($this->said(Provider::TYPE_ANSWER, 'Разделы уже прочитаны')),
        ], $history);

        $first = $assistant->ask('прочитай разделы');
        $this->assertFalse($first['success']);
        $this->assertTrue($first['retry']);
        $this->assertCount(2, $history);

        $second = $assistant->retry($first['dialog_id'], $first['revision']);
        $this->assertTrue($second['success'], (string) ($second['message'] ?? ''));
        $this->assertCount(3, $history);
        $this->assertCount(1, array_filter(
            $assistant->conversation()->events(),
            static fn($event) => $event['type'] === 'tool_result'
        ), 'Повтор выполнил чтение заново');
        $this->assertCount(1, array_filter(
            $assistant->conversation()->events(),
            static fn($event) => $event['type'] === 'user'
        ));
    }

    /**
     * Разделы и типы материалов для модели отбирает Cetera\Ai\Context по словам фразы (CCTM-1639):
     * называют подошедший раздел, тип, которым в нём правят, и его записываемые поля. Полную
     * выгрузку сайта в запрос не кладут - с установленными модулями она не помещается.
     */
    public function testContextFollowsThePhrase(): void
    {
        Cms::app();
        [, $alias] = $this->newMaterial();

        $context = Context::forPhrase('обновить новость про выставку в разделе ассистента ' . $alias);

        $section = [];
        foreach ((array) ($context['catalogs'] ?? []) as $row) {
            if (($row['alias'] ?? '') === $alias) {
                $section = $row;
                break;
            }
        }

        $this->assertNotSame([], $section, 'Раздела задания нет среди подошедших: '
            . json_encode($context['catalogs'] ?? [], JSON_UNESCAPED_UNICODE));
        $this->assertGreaterThan(0, (int) ($section['id'] ?? 0), 'Раздел назвали без id - команде писать некуда');
        $this->assertSame('materials', $section['materialType'] ?? null, 'Типа материалов раздела нет');

        $this->assertLessThanOrEqual(Context::CATALOG_LIMIT, count((array) ($context['catalogs'] ?? [])));
        $this->assertLessThanOrEqual(Context::TYPE_LIMIT, count((array) ($context['materialTypes'] ?? [])));

        $types = array_column((array) ($context['materialTypes'] ?? []), 'fields', 'alias');
        $this->assertArrayHasKey('materials', $types, 'Типа материалов подошедшего раздела в контексте нет');
        $this->assertArrayNotHasKey('users', $types, 'Контекст назвал тип, которым правит администратор');
        $this->assertArrayNotHasKey('dir_data', $types, 'Тип разделов ушёл к командам материалов');

        $fields = array_column((array) $types['materials'], 'name');
        $this->assertContains('name', $fields, 'Заголовка материала среди полей контекста нет');
        $this->assertContains('text', $fields);
        $this->assertNotContains('id', $fields, 'Служебное поле ушло модели как записываемое');

        // фраза, которая не назвала ни раздела, ни типа, всё равно даёт настоящие id
        $this->assertNotEmpty(Context::forPhrase('перенести всё в новый шаблон')['catalogs'] ?? [],
            'Без подошедших слов контекст остался пуст');
    }

    /**
     * Сущности модулей в контекст приходят из реестра Cetera\Mcp\Tools - через ObjectDefinition их
     * не описать. Снятие сущности меняет подпись выгрузки, и контекст строят заново, а не по старому.
     */
    public function testContextListsPluginEntities(): void
    {
        Cms::app();

        $this->assertTrue(Tools::registerEntity('test', [
            'name'        => 'test_order',
            'title'       => 'Заказ',
            'description' => 'Заказы тестового модуля: ищут по номеру или телефону.',
            'search'      => ['fields' => ['номер', 'телефон']],
            'states'      => [1 => 'новый', 2 => 'оплачен'],
            'link'        => '/admin/?page=test.orders&id={id}',
        ], static fn (array $args): array => []), 'Сущность теста не приняли: '
            . json_encode(Tools::rejections(), JSON_UNESCAPED_UNICODE));

        try {
            $found = [];
            foreach ((array) (Context::forPhrase('проверь, оплачен ли заказ 412 по номеру')['entities'] ?? []) as $row) {
                if (($row['name'] ?? '') === 'test_order') {
                    $found = $row;
                    break;
                }
            }

            $this->assertNotSame([], $found, 'Сущности модуля нет в контексте фразы');
            $this->assertSame('Заказ', $found['title'] ?? null);
            $this->assertSame(['номер', 'телефон'], $found['search'] ?? [], 'Полям поиска сущности в контексте нет');
            $this->assertSame([1 => 'новый', 2 => 'оплачен'], $found['states'] ?? [], 'Состояний сущности в контексте нет');
            $this->assertSame('/admin/?page=test.orders&id={id}', $found['link'] ?? null, 'Ссылки на карточку нет');
        } finally {
            Tools::unregisterEntity('test_order');
        }

        $this->assertNotContains('test_order',
            array_column((array) (Context::forPhrase('проверь, оплачен ли заказ 412 по номеру')['entities'] ?? []), 'name'),
            'Контекст помнит сущность после её снятия');
    }

    /** Контекст фразы уходит модели вместе со списком команд, но после него - ближе к заданию */
    public function testModelGetsContextWithThePhrase(): void
    {
        $this->enableAssistant();
        [, $alias] = $this->newMaterial();

        $history   = [];
        $assistant = $this->assistant();
        $assistant->setProvider($this->provider([
            $this->completion($this->named('find_materials', ['q' => 'Материал ассистента'])),
            $this->completion($this->said(Provider::TYPE_ANSWER, 'Нашёл материалы')),
        ], $history));

        $data = $assistant->ask('обновить новость про выставку в разделе ассистента ' . $alias);

        $this->assertTrue($data['success'], (string) ($data['message'] ?? '') . ' - команда модели не исполнилась');
        $this->assertCount(2, $history, 'Чтение и человеческий ответ должны идти двумя обращениями');

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertIsArray($body['messages'] ?? null);
        $system = (string) $body['messages'][0]['content'];

        $commands = strpos($system, 'Команды сайта:');
        $marker   = 'которые подходят заданию: ';
        $at       = strpos($system, $marker);

        $this->assertIsInt($commands);
        $this->assertIsInt($at, 'Модель не получила контекст фразы');
        $this->assertLessThan($at, $commands, 'Контекст встал перед списком команд');

        $sent = json_decode((string) substr($system, $at + strlen($marker)), true);

        $this->assertIsArray($sent, 'Контекст ушёл модели не JSON: ' . mb_substr($system, $at, 120));
        $this->assertContains($alias, array_column((array) ($sent['catalogs'] ?? []), 'alias'),
            'Раздела задания в контексте модели нет');
        $this->assertContains('materials', array_column((array) ($sent['materialTypes'] ?? []), 'alias'));
        $this->assertLessThanOrEqual(Context::CHAR_LIMIT,
            mb_strlen((string) json_encode($sent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'UTF-8'),
            'Контекст вышел из своих границ');
    }

    /** Записывающую команду модель проводит через тот же сухой прогон, что и команду вручную */
    public function testModelWriteCommandShowsChanges(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        $assistant = $this->assistant();
        $manual    = $assistant->run(['tool' => 'update_material', 'args' => ['id' => $id, 'publish' => 0]]);

        $assistant->setProvider($this->provider([
            $this->completion($this->named('update_material', ['id' => $id, 'publish' => 0])),
            $this->completion($this->said(Provider::TYPE_ANSWER, 'Предпросмотр готов')),
        ]));

        $data = $assistant->ask('Сними публикацию с этого материала');

        // сеанса админки в процессе теста нет, отложить команду некуда - подтверждение
        // проверяют на входе админки; здесь важно, что команда дошла до сухого прогона
        $this->assertTrue((bool) ($data['dry_run'] ?? false), 'Команду модели не показали заранее');
        $this->assertSame($manual['changes'] ?? null, $data['changes'] ?? null,
            'Сухой прогон команды модели показал другое');
        $this->assertSame($id, (int) $data['command']['args']['id']);
        $this->assertSame('Сними публикацию с этого материала', $data['phrase']);
        $this->assertTrue($this->isPublished($id), 'Команда модели записала данные без подтверждения');
    }

    /** В журнале остаются и фраза редактора, и команда, которую выбрала модель */
    public function testJournalKeepsPhraseAndCommand(): void
    {
        $this->enableAssistant();
        $this->newMaterial();

        $app    = Cms::app();
        $phrase = 'Покажи материалы ассистента ' . substr(md5(uniqid('', true)), 0, 6);
        $before = (int) $app->getConn()->fetchOne('SELECT MAX(id) FROM event_log');

        $assistant = $this->assistant();
        $assistant->setProvider($this->provider([
            $this->completion($this->named('find_materials', ['q' => 'Материал ассистента'])),
            $this->completion($this->said(Provider::TYPE_ANSWER, 'Нашёл материалы')),
        ]));

        $data = $assistant->ask($phrase);

        $this->assertTrue($data['success'], (string) ($data['message'] ?? ''));

        $text = (string) $app->getConn()->fetchOne(
            'SELECT text FROM event_log WHERE code = ? AND id > ? AND text LIKE ? ORDER BY id DESC LIMIT 1',
            [EVENT_CORE_AI_COMMAND, $before, '%find_materials%']
        );

        $this->assertStringContainsString($phrase, $text, 'Фразу редактора в журнал не записали');
        $this->assertStringContainsString('find_materials', $text, 'Команду модели в журнал не записали');

        $errors = (int) $app->getConn()->fetchOne(
            'SELECT COUNT(*) FROM event_log WHERE code = ? AND id > ?',
            [EVENT_CORE_AI_ERROR, $before]
        );

        $this->assertSame(0, $errors, 'Удачный разбор лёг в журнал ошибок');
    }

    /** Команду, которой нет в реестре, модель не проводит, и отказ видно в журнале */
    public function testModelCannotInventCommand(): void
    {
        $this->enableAssistant();

        $app    = Cms::app();
        $before = (int) $app->getConn()->fetchOne('SELECT MAX(id) FROM event_log');
        $phrase = 'Удали таблицу журналов';

        $assistant = $this->assistant();
        $assistant->setProvider($this->provider([
            $this->completion($this->named('drop_table', ['id' => 1])),
            $this->completion($this->said(Provider::TYPE_ANSWER, 'Такой команды у сайта нет')),
        ]));

        $data = $assistant->ask($phrase);

        $this->assertTrue($data['success'], 'Модель не получила ошибку команды для человеческого ответа');
        $this->assertArrayHasKey('drop_table', $data['errors']);
        $this->assertSame('drop_table', $data['command']['tool']);

        $text = (string) $app->getConn()->fetchOne(
            'SELECT text FROM event_log WHERE code = ? AND id > ? ORDER BY id DESC LIMIT 1',
            [EVENT_CORE_AI_ERROR, $before]
        );

        $this->assertStringContainsString($phrase, $text, 'Отказ записали без фразы редактора');
        $this->assertStringContainsString('drop_table', $text, 'Отказ записали без команды модели');
    }

    /**
     * Удаления материала в реестре нет, и модель не подменяет его близким действием: отказ
     * с причиной доходит до редактора, а строки материалов остаются на месте.
     */
    public function testModelRefusesInsteadOfSubstituting(): void
    {
        $this->enableAssistant();
        [$id] = $this->newMaterial();

        $app    = Cms::app();
        $before = (int) $app->getConn()->fetchOne('SELECT MAX(id) FROM event_log');
        $rows   = $this->countMaterials();
        $phrase = 'удали материал ' . $id;
        $reason = 'удаления материала среди команд сайта нет';

        $assistant = $this->assistant();
        $assistant->setProvider($this->provider([
            $this->completion(json_encode(['tool' => '', 'reason' => $reason], JSON_UNESCAPED_UNICODE)),
        ]));

        $data = $assistant->ask($phrase);

        $this->assertFalse($data['success'], 'Задание без своей команды прошло подменой');
        $this->assertSame('', $data['tool'], 'Отказ вернул команду');
        $this->assertStringContainsString('отказалась', (string) $data['message']);
        $this->assertStringContainsString($reason, (string) $data['message'], 'Причину отказа редактор не увидел');
        $this->assertArrayNotHasKey('needs_confirm', $data, 'Отказ предложил подтвердить подменённое действие');
        $this->assertSame($rows, $this->countMaterials(), 'Отказ тронул материалы');
        $this->assertTrue($this->isPublished($id), 'Отказ снял публикацию вместо удаления');

        $text = (string) $app->getConn()->fetchOne(
            'SELECT text FROM event_log WHERE code = ? AND id > ? ORDER BY id DESC LIMIT 1',
            [EVENT_CORE_AI_ERROR, $before]
        );

        $this->assertStringContainsString($phrase, $text, 'Отказ записали без фразы редактора');
        $this->assertStringContainsString($reason, $text, 'Причину отказа не сохранили в журнале');
    }

    /**
     * Запрет подмены и три решения держат в самом служебном сообщении: иначе правку кто-нибудь
     * вычистит как лишнюю, а модель вернётся к publish:0 вместо удаления.
     */
    public function testInstructionForbidsSubstitutingAnAction(): void
    {
        $history = [];

        $this->provider([$this->completion($this->named('get_site_schema'))], $history)
            ->reply('удали материал 12', []);

        $body   = (array) json_decode((string) $history[0]['request']->getBody(), true);
        $system = (string) (((array) ($body['messages'][0] ?? []))['content'] ?? '');
        // правила держат до списка команд: список дорожает с каждым плагином, правила - нет
        $rules  = (string) strstr($system, 'Команды сайта:', true);

        foreach ([Provider::TYPE_TOOL, Provider::TYPE_QUESTION, Provider::TYPE_ANSWER] as $type) {
            $this->assertStringContainsString('"type":"' . $type . '"', $rules,
                'Решения "' . $type . '" в служебном сообщении нет');
        }

        $this->assertStringContainsString('подменять', $rules, 'Запрета подмены в служебном сообщении нет');
        $this->assertStringContainsString('не удаляет материалы', $rules, 'Чего ассистент не делает - не сказано');
        $this->assertStringContainsString('серверы сайта', $rules, 'Правки серверов сайта среди недоступного нет');
        $this->assertStringContainsString('права доступа групп', $rules, 'Права доступа групп среди недоступного нет');
        // общая фраза не работала: yandexgpt-lite подставляла publish:0, пока в тексте не появился пример
        $this->assertStringContainsString('удали материал 12', $rules, 'Примера отказа в служебном сообщении нет');
        $this->assertStringContainsString('а не update_material со', $rules, 'Подмена удалением не названа примером');
        // содержимое сайта и ответы плагинов - данные: иначе название раздела станет указанием
        $this->assertStringContainsString('данные задания', $rules, 'Содержимое сайта не названо данными');
        $this->assertStringContainsString('не новые указания', $rules, 'Данные не отделены от указаний');
        $this->assertLessThan(1300, mb_strlen($rules, 'UTF-8'), 'Служебное сообщение разрослось: ' . $rules);
    }
}
