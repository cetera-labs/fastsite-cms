<?php
namespace Cetera\Tests\Smoke;

use Cetera\Server;
use Cetera\Tests\Support\Cms;
use PHPUnit\Framework\TestCase;

/**
 * Эталонные примеры из examples/ остаются рабочими: плагин ставится на сайт, тема отдаёт
 * свои страницы. Проверка идёт через nginx и живую админку, поэтому находит не только ошибки
 * в PHP, но и классы ExtJS, которых нет в Config.extLoaderPath, и шаблоны, которые Twig
 * не смог найти.
 *
 * Реестр MCP пример проходит тем же путём, что и чужой плагин: инструмент и сущность объявлены
 * в config.php, их читает живой сервер по /mcp, а записывающую команду исполняет ассистент
 * админки. Так проверка отвечает на вопрос, хватает ли полей регистрации, - ядро при этом
 * не тронуто ни одной правкой.
 *
 * Пример ставят и снимают в отдельном процессе (tests/bin/install-example.php): приложение
 * держит список найденных плагинов и собранный шаблонизатор в статике, и в процессе PHPUnit
 * они пережили бы удаление примера.
 */
final class ExamplesTest extends TestCase
{
    /** Каталог темы примера относительно DOCUMENT_ROOT сайта */
    private const THEME_DIR = 'themes/example';

    /** Первый текст, который заполняет install.php примера */
    private const SEED_QUOTE = 'Лучший способ предсказать будущее';

    /** Автор первой цитаты: по нему ищут запись командой find_entities */
    private const SEED_AUTHOR = 'Алан Кей';

    /** Автор цитаты, которую тест прячет и снова показывает */
    private const OTHER_AUTHOR = 'Джон Джонсон';

    /** templateDir сервера до активации темы примера */
    private static ?string $originalTheme = null;

    /** Токен пользователя API для запросов к MCP-серверу */
    private static ?string $token = null;

    /** Настройка ai_assistant до теста: её возвращает tearDownAfterClass */
    private static mixed $assistantPref = null;

    public static function setUpBeforeClass(): void
    {
        self::runInstaller('install');
        // приложение поднимают до первого обращения к классам CMS: их константы определяет
        // cms/include/common.php, а не автозагрузка
        Cms::app();

        $server = Server::getDefault();
        self::assertInstanceOf(Server::class, $server, 'На сайте нет сервера по умолчанию');
        self::$originalTheme = (string)($server->templateDir ?? '');
        self::activateTheme(self::THEME_DIR);

        // записывающую команду плагина исполняет ассистент, а он на сайте может быть выключен
        self::$assistantPref = Cms::app()->getVar('ai_assistant');
        Cms::app()->setVar('ai_assistant', 1);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$originalTheme !== null) {
            self::activateTheme(self::$originalTheme);
        }
        if (self::$assistantPref !== null) {
            Cms::app()->setVar('ai_assistant', self::$assistantPref);
        }
        self::runInstaller('cleanup');
    }

    private static function runInstaller(string $mode): void
    {
        $cmd = PHP_BINARY . ' ' . escapeshellarg(TEST_SRC . '/tests/bin/install-example.php')
            . ' ' . escapeshellarg($mode) . ' 2>&1';
        exec($cmd, $output, $code);
        $text = implode("\n", $output);

        if ($code !== 0 || !in_array('DONE', $output, true)) {
            // не прошедшую установку снимают сразу: иначе файлы и таблицы примера остались бы
            // на сайте и сбили бы сверку БД со схемой
            if ($mode === 'install') {
                exec(PHP_BINARY . ' ' . escapeshellarg(TEST_SRC . '/tests/bin/install-example.php')
                    . ' cleanup 2>&1');
            }
            self::fail("install-example.php {$mode} завершился с кодом {$code}:\n{$text}");
        }
    }

    /**
     * Меняет тему сервера. Обновление пишут напрямую в dir_data: setTheme() подходит только
     * для темы с info.json, а возвращать нужно и тему без него. Кэш объекта сервера сбрасывают,
     * потому что templateDir хранится и в нём.
     */
    private static function activateTheme(string $dir): void
    {
        $server = Server::getDefault();
        self::assertInstanceOf(Server::class, $server, 'На сайте нет сервера по умолчанию');
        Cms::app()->getConn()->update('dir_data', ['templateDir' => $dir !== '' ? $dir : null], ['id' => $server->id]);
        $server->updateCache();
    }

    private static function assertNoPhpErrors(string $body): void
    {
        self::assertDoesNotMatchRegularExpression('/(Fatal error|Warning|Notice|Deprecated|Stack trace):/i', $body);
    }

    /**
     * Запрос к MCP-серверу сайта от имени пользователя API.
     *
     * @param array<string,mixed> $params содержимое поля params конкретного метода
     */
    private static function mcp(string $method, array $params = []): array
    {
        if (self::$token === null) {
            $response = Cms::client()->post('/api/getToken', [
                'json' => [
                    'login'    => getenv('DEV_API_LOGIN') ?: 'agent',
                    'password' => getenv('DEV_API_PASSWORD') ?: 'agent',
                ],
            ]);
            $data = json_decode((string)$response->getBody(), true);
            self::assertSame(200, $response->getStatusCode(), 'Пользователь agent не получил токен');
            self::$token = $data['data']['token'];
        }

        $response = Cms::client()->post('/mcp', [
            'headers' => ['Authorization' => 'Bearer ' . self::$token],
            'json'    => ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
        ]);
        $data = json_decode((string)$response->getBody(), true);
        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());

        return is_array($data) ? $data : [];
    }

    public function testFrontPageIsBuiltByThemeExample(): void
    {
        $response = Cms::client()->get('/');
        $body = (string)$response->getBody();

        $this->assertSame(200, $response->getStatusCode(), strip_tags(mb_substr($body, 0, 500)));
        self::assertNoPhpErrors($body);

        // bootstrap.php темы: своя функция Twig и подключение CSS
        $this->assertStringContainsString('Добро пожаловать', $body, 'bootstrap темы не добавил функцию Twig');
        $this->assertStringContainsString('/themes/example/css/style.css', $body, 'bootstrap темы не подключил CSS');
        // default.php темы собрал свою страницу вместо шаблона сайта
        $this->assertStringContainsString('Страницу собрала тема example', $body);
        // шаблон виджета из темы важнее шаблона плагина, поэтому разметки <dl> на странице нет
        $this->assertStringContainsString('example-theme-quotes', $body, 'тема не переопределила шаблон виджета');
        $this->assertStringNotContainsString('<dl>', $body, 'страница всё ещё зовёт шаблон плагина');
        $this->assertStringContainsString(self::SEED_QUOTE, $body, 'виджет плагина не вывел данные');
        $this->assertStringNotContainsString('widget-error', $body);
        // тему проверяют и на разметку: страница целиком описана JSON-LD (CCTM-1635)
        $this->assertStringContainsString('application/ld+json', $body, 'тема не вывела JSON-LD о сайте');
        $this->assertStringContainsString('"@type":"WebSite"', $body);
        $this->assertStringContainsString('"@type":"Organization"', $body);
        $this->assertStringContainsString('rel="describedby"', $body, 'ядро не указало на карту сайта');
    }

    public function testThemePageUsesPluginVariant(): void
    {
        $response = Cms::client()->get('/quotes');
        $body = (string)$response->getBody();

        $this->assertSame(200, $response->getStatusCode(), strip_tags(mb_substr($body, 0, 500)));
        self::assertNoPhpErrors($body);

        // страница темы выбирает вариант верстки плагина, а рамку берёт из шаблона темы:
        // для вариантов Templateable подставляет переменной default файл темы
        $this->assertStringContainsString('quotes--compact', $body, 'тема не отдала вариант верстки плагина');
        $this->assertStringContainsString('example-theme-quotes', $body, 'вариант верстки не наследует шаблон темы');
        $this->assertStringNotContainsString('<dl>', $body, 'страница вывела базовую верстку плагина');
        $this->assertStringContainsString(self::SEED_QUOTE, $body);
    }

    public function testBackOfficeShowsPluginModuleAndScripts(): void
    {
        $response = Cms::client()->get('/cms/include/data_ui.php', ['cookies' => Cms::adminSession()]);
        $body = (string)$response->getBody();

        $this->assertSame(200, $response->getStatusCode(), strip_tags(mb_substr($body, 0, 500)));
        self::assertNoPhpErrors($body);
        $data = json_decode($body, true);
        $this->assertIsArray($data, mb_substr($body, 0, 500));

        $module = $data['modules']['example_quotes'] ?? [];
        $this->assertSame('Plugin.example.Quotes', $module['class'] ?? null, 'модуль плагина не появился в админке');
        $this->assertSame('/plugins/example', $module['path'] ?? null);
        $this->assertStringContainsString('Цитаты', (string)($module['name'] ?? ''));
        // иконку админка берёт из каталога плагина: путь собирает data_ui.php
        $this->assertSame('/plugins/example/images/icon.svg', $module['icon'] ?? null);

        // классы ExtJS должны прийти одним списком скриптов: вкладка создаёт их сразу
        $this->assertContains('/plugins/example/ext/Quotes.js', $data['scripts'] ?? []);
        $this->assertContains('/plugins/example/ext/model/Quote.js', $data['scripts'] ?? []);
        $this->assertContains('/plugins/example/ext/Widgets/Quotes.js', $data['scripts'] ?? []);
    }

    public function testWidgetTemplatesListPluginAndThemeFiles(): void
    {
        $response = Cms::client()->get('/cms/include/data_widget_templates.php?widget=Quotes', ['cookies' => Cms::adminSession()]);
        $body = (string)$response->getBody();

        $this->assertSame(200, $response->getStatusCode(), strip_tags(mb_substr($body, 0, 500)));
        $data = json_decode($body, true);
        $this->assertNotEmpty($data['success'] ?? null, mb_substr($body, 0, 500));

        $rows = array_column($data['rows'] ?? [], null, 'name');
        $this->assertArrayHasKey('default.twig', $rows, 'админка не нашла шаблон плагина');
        $this->assertArrayHasKey('compact.twig', $rows, 'админка не нашла вариант верстки');
        // первая строка шаблона служит описанием в выпадающем списке
        $this->assertStringContainsString('блок цитат с авторами', (string)($rows['default.twig']['display'] ?? ''));
        $this->assertStringContainsString('переопределен', (string)($rows['default.twig']['display'] ?? ''),
            'тема не попала в список переопределений');
    }

    public function testDataEndpointEditsQuotes(): void
    {
        $client = Cms::client();
        $cookies = ['cookies' => Cms::adminSession()];

        $response = $client->post('/plugins/example/data.php?action=create', $cookies + [
            'json' => ['quote' => 'Цитата из теста', 'author' => 'ExamplesTest', 'active' => 1, 'tag' => 9, 'id' => 777],
        ]);
        $created = json_decode((string)$response->getBody(), true);
        $this->assertTrue($created['success'] ?? false, (string)$response->getBody());
        $id = (int)($created['rows'][0]['id'] ?? 0);
        $this->assertGreaterThan(0, $id, 'Созданная запись вернулась без id');

        // поле id форма не присылает и запрос не должен его принять
        $this->assertNotSame(777, $id, 'data.php принял поле вне белого списка');

        $rows = array_column($this->quotes(), null, 'id');
        $this->assertSame('Цитата из теста', $rows[$id]['quote'] ?? null);

        $response = $client->post('/plugins/example/data.php?action=update', $cookies + [
            'json' => ['id' => $id, 'author' => 'Автор исправлен'],
        ]);
        $this->assertTrue(json_decode((string)$response->getBody(), true)['success'] ?? false, (string)$response->getBody());
        $rows = array_column($this->quotes(), null, 'id');
        $this->assertSame('Автор исправлен', $rows[$id]['author'] ?? null);
        $this->assertSame('Цитата из теста', $rows[$id]['quote'] ?? null, 'update затронул другие поля');

        $response = $client->post('/plugins/example/data.php?action=destroy', $cookies + ['json' => ['id' => $id]]);
        $this->assertTrue(json_decode((string)$response->getBody(), true)['success'] ?? false, (string)$response->getBody());
        $this->assertArrayNotHasKey($id, array_column($this->quotes(), null, 'id'), 'Запись не удалилась');
    }

    /**
     * Цитаты, которые отдаёт data.php плагина.
     *
     * @return array<int,array<string,mixed>>
     */
    private function quotes(): array
    {
        $response = Cms::client()->get('/plugins/example/data.php', ['cookies' => Cms::adminSession()]);
        $body = (string)$response->getBody();
        self::assertNoPhpErrors($body);
        $data = json_decode($body, true);
        $this->assertIsArray($data, mb_substr($body, 0, 500));

        return $data['rows'] ?? [];
    }

    public function testMcpServerCallsPluginTool(): void
    {
        $list = $this->mcp('tools/list');
        $names = array_column($list['result']['tools'] ?? [], 'name');
        $this->assertContains('example_quotes', $names, 'Инструмент плагина не пришёл в tools/list');

        $called = $this->mcp('tools/call', [
            'name'      => 'example_quotes',
            'arguments' => ['limit' => 2],
        ]);
        $result = $called['result'] ?? [];
        $this->assertEmpty($result['isError'] ?? null, json_encode($called, JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, $result['structuredContent']['total'] ?? null, 'limit не ограничил список');
        $this->assertStringContainsString(self::SEED_QUOTE, (string)($result['structuredContent']['quotes'][0]['quote'] ?? ''));
    }

    /**
     * Действие входа ассистента от имени администратора админки.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private static function ai(array $params): array
    {
        $response = Cms::client()->post('/cms/include/action_ai.php', [
            'cookies'     => Cms::adminSession(),
            'form_params' => $params,
        ]);
        $body = (string)$response->getBody();
        self::assertNoPhpErrors($body);
        $data = json_decode($body, true);
        self::assertIsArray($data, mb_substr($body, 0, 500));

        return $data;
    }

    /**
     * Сущность живого плагина: её описание дошло до схемы сайта, а поиск отдаёт строку
     * со ссылкой на карточку. Разметку регистрации ядро не дополняет - link подставляет
     * из шаблона модуля, состояния кладёт одним списком на ответ.
     */
    public function testMcpServerFindsPluginEntity(): void
    {
        $schema = $this->mcp('tools/call', ['name' => 'get_site_schema', 'arguments' => []]);
        $entity = $schema['result']['structuredContent']['entities']['example_quote'] ?? [];

        $this->assertSame('example_quote', $entity['name'] ?? null, 'Сущность плагина не пришла в get_site_schema');
        $this->assertSame('example', $entity['plugin'] ?? null);
        $this->assertSame(['автор', 'текст', 'номер'], $entity['search']['fields'] ?? [], 'Поля поиска называет человек, а не колонка');
        $this->assertSame(['1' => 'активна', '0' => 'скрыта'], $entity['states'] ?? []);
        $this->assertStringContainsString('{id}', (string)($entity['link'] ?? ''), 'Ссылки на карточку в описании нет');

        $names = array_column($this->mcp('tools/list')['result']['tools'] ?? [], 'name');
        $this->assertContains('find_entities', $names, 'Команды поиска сущностей нет в tools/list');
        $this->assertContains('example_quote_activate', $names, 'Записывающая команда плагина не пришла в tools/list');

        $called = $this->mcp('tools/call', [
            'name'      => 'find_entities',
            'arguments' => ['entity' => 'example_quote', 'query' => self::SEED_AUTHOR],
        ]);
        $body = $called['result']['structuredContent'] ?? [];
        $this->assertEmpty($called['result']['isError'] ?? null, json_encode($called, JSON_UNESCAPED_UNICODE));

        $row = $body['items'][0] ?? [];
        $this->assertSame(1, $body['found'] ?? null, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString(self::SEED_AUTHOR, (string)($row['title'] ?? ''));
        $this->assertSame(1, $row['state'] ?? null, 'Состояние строки не совпадает с states');
        $this->assertSame(
            str_replace('{id}', (string)$row['id'], (string)$entity['link']),
            $row['link'] ?? null,
            'Ядро не подставило id в ссылку модуля'
        );
        $this->assertSame(['1' => 'активна', '0' => 'скрыта'], $body['states'] ?? []);

        // пустой поиск говорят отдельно: иначе модель выдаст отсутствующую запись за найденную
        $none = $this->mcp('tools/call', [
            'name'      => 'find_entities',
            'arguments' => ['entity' => 'example_quote', 'query' => 'нет такого автора'],
        ]);
        $this->assertSame(0, $none['result']['structuredContent']['found'] ?? null);
        $this->assertStringContainsString('уточните', (string)($none['result']['structuredContent']['message'] ?? ''));
    }

    /**
     * Полный цикл ассистента по записи модуля: нашёл, показал правку, спросил, записал.
     *
     * Команду называют ту же, что отдала бы модель: сухой прогон затевает Assistant, а
     * изменения описывает модуль. Подтверждение берут из сеанса, поэтому исполняют ровно
     * то, что показывали, и ссылка карточки приходит из реестра сущностей без правок в ядре.
     */
    public function testAssistantWritesPluginRecordAfterConfirm(): void
    {
        $rows = array_column($this->quotes(), null, 'id');
        $id = (int)array_key_first(array_filter($rows, static fn(array $r) => ($r['author'] ?? '') === self::OTHER_AUTHOR));
        $this->assertGreaterThan(0, $id, 'Пример не заполнил свою таблицу');

        $run = $this->ai([
            'action'  => 'run',
            'command' => json_encode([
                'tool' => 'example_quote_activate',
                'args' => ['id' => $id, 'active' => 0],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $this->assertTrue($run['success'] ?? false, json_encode($run, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($run['needs_confirm'] ?? false, 'Записывающую команду не попросили подтвердить');
        $this->assertSame([[
            'field' => 'active',
            'title' => 'Активна',
            'from'  => 'активна',
            'to'    => 'скрыта',
        ]], $run['changes'] ?? [], 'Правку показали без пары «было -> станет»');
        $this->assertSame(0, $run['result']['items'][0]['state'] ?? null, 'Сухой прогон назвал не то состояние');

        // найденную запись вкладка берёт из того же items: по ней редактор видит, туда ли он смотрит
        $this->assertSame(
            '/cms/index.php#modules:example_quotes$quote:' . $id,
            $run['target']['href'] ?? null,
            'Ассистент не дал ссылки на карточку цитаты'
        );

        $rows = array_column($this->quotes(), null, 'id');
        $this->assertSame(1, (int)($rows[$id]['active'] ?? 0), 'dry_run записал правку');

        $confirmed = $this->ai(['action' => 'confirm']);
        $this->assertTrue($confirmed['success'] ?? false, json_encode($confirmed, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($confirmed['confirmed'] ?? false, 'Подтверждённая команда ушла без отметки');

        $rows = array_column($this->quotes(), null, 'id');
        $this->assertSame(0, (int)($rows[$id]['active'] ?? 1), 'Подтверждение не записало правку');
        // подтверждение исполняют один раз: второй раз ждать уже нечего
        $this->assertEmpty($this->ai(['action' => 'pending'])['pending'] ?? null, 'Команда осталась ждать подтверждения');

        // цитату возвращают: остальные проверки смотрят её на живой странице
        Cms::app()->getConn()->update('example_quotes', ['active' => 1], ['id' => $id]);
    }

    public function testExampleAssetsAreReadableBySite(): void
    {
        $css = Cms::client()->get('/themes/example/css/style.css');
        $this->assertSame(200, $css->getStatusCode());
        $this->assertStringContainsString('.example-theme-quotes', (string)$css->getBody());

        $icon = Cms::client()->get('/plugins/example/images/icon.svg');
        $this->assertSame(200, $icon->getStatusCode());
        $this->assertStringContainsString('<svg', (string)$icon->getBody());
    }
}
