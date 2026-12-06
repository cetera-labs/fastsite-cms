<?php
namespace Cetera\Tests\Smoke;

use Cetera\Application;
use Cetera\Tests\Support\Cms;
use Cetera\User;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * ИИ-ассистент админки (CCTM-1636): исполнение команды, названной моделью.
 *
 * Проверяют вход cms/include/action_ai.php и класс Cetera\Ai\Assistant. Важны четыре вещи:
 * исполняют только команды из реестра инструментов сайта, записывающую команду показывают
 * заранее (dry_run) и подтверждают из сеанса, права берут у пользователя админки без
 * требования группы API, а в журнале аудита остаётся метка команды ассистента.
 *
 * Команды передают готовым JSON - так их отдаёт модель. Разговор с моделью здесь не
 * проверяют: он в классе провайдера и зависит от внешнего сервиса.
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

    private function client(): Client
    {
        return new Client([
            'base_uri' => Cms::url(),
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 60,
        ]);
    }

    /** Включает ассистента на сайте настройкой .prefs */
    private function enableAssistant(bool $on = true): void
    {
        Cms::app()->setVar('ai_assistant', $on ? 1 : null);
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

    /** Публикует ли материал сейчас - читают строку таблицы, а не ответ */
    private function isPublished(int $id): bool
    {
        return (bool) ((int) Cms::app()->getConn()->fetchOne('SELECT type FROM materials WHERE id = ?', [$id]) & MATH_PUBLISHED);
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

        $this->enableAssistant(false);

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
}
