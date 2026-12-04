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

    /** templateDir сервера до активации темы примера */
    private static ?string $originalTheme = null;

    /** Токен пользователя API для запросов к MCP-серверу */
    private static ?string $token = null;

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
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$originalTheme !== null) {
            self::activateTheme(self::$originalTheme);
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
