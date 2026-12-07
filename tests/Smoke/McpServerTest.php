<?php
namespace Cetera\Tests\Smoke;

use Cetera\Tests\Support\Cms;
use Cetera\Mcp\Api;
use Cetera\Mcp\Protocol;
use Cetera\Mcp\Tools;
use Cetera\User;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

/**
 * MCP-сервер сайта (CCTM-1633): адрес /mcp, транспорт JSON-RPC и инструменты контента.
 *
 * Проверка держит то, на чём стоит работа ИИ-агента: вход по тому же токену, что у REST
 * API, список инструментов с inputSchema, dry_run перед записью и ошибку поля в результате,
 * а не кодом протокола. Правила транспорта тоже свои: только POST, уведомление без тела,
 * версию протокола из заголовка сервер проверяет.
 *
 * Реестр инструментов плагинов проверяют в процессе теста: над site-процессом властен
 * только config.php установленного модуля, а на dev-сайте модулей нет.
 *
 * Тест создаёт разделы и материалы и удаляет их за собой - dev-сайт остаётся как был.
 */
final class McpServerTest extends TestCase
{
    /** Инструменты, которые сервер показывает всегда */
    private const CORE_TOOLS = [
        'get_site_schema', 'list_sections', 'find_materials', 'get_material',
        'create_material', 'update_material', 'copy_material',
        'create_section', 'rename_section', 'move_section', 'delete_section',
        'get_widget_docs', 'render_widget',
    ];

    /** Инструменты разработки: их видно только при включённой настройке mcp_dev_tools */
    private const DEV_TOOLS = ['seed_demo_content', 'page_html', 'screenshot'];

    /** Токен пользователя agent из группы API */
    private static ?string $token = null;

    private static int $seq = 0;

    /** Разделы теста: материалы в них уходят вместе с разделом */
    private array $created = [];

    private function client(): Client
    {
        return new Client([
            'base_uri' => Cms::url(),
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 60,
        ]);
    }

    private function token(): string
    {
        if (self::$token === null) {
            $response = $this->client()->post('/api/getToken', [
                'json' => [
                    'login'    => getenv('DEV_API_LOGIN') ?: 'agent',
                    'password' => getenv('DEV_API_PASSWORD') ?: 'agent',
                ],
            ]);
            $data = json_decode((string)$response->getBody(), true);

            $this->assertSame(200, $response->getStatusCode(), 'Пользователь agent не получил токен');
            self::$token = $data['data']['token'];
        }

        return self::$token;
    }

    /**
     * Сообщение JSON-RPC на /mcp.
     *
     * @return array{0:int,1:?array,2:string} код ответа, разобранный ответ и его текст
     */
    private function send(array $message, array $headers = [], bool $withToken = true): array
    {
        if ($withToken) {
            $headers['Authorization'] = 'Bearer ' . $this->token();
        }

        $response = $this->client()->post('/mcp', ['headers' => $headers, 'json' => $message]);
        $text = (string)$response->getBody();
        $data = json_decode($text, true);

        return [$response->getStatusCode(), is_array($data) ? $data : null, $text];
    }

    /**
     * @return array{0:int,1:?array,2:string}
     */
    private function rpc(string $method, array $params = []): array
    {
        $message = ['jsonrpc' => '2.0', 'id' => ++self::$seq, 'method' => $method];

        if ($params !== []) {
            $message['params'] = $params;
        }

        return $this->send($message);
    }

    /**
     * Вызов инструмента: транспорт обязан отработать, иначе тест падает на тексте ответа.
     *
     * @return array{0:array,1:string} результат tools/call и текст ответа
     */
    private function tool(string $name, array $args): array
    {
        [$code, $answer, $text] = $this->rpc('tools/call', ['name' => $name, 'arguments' => $args]);

        $this->assertSame(200, $code, $text);
        $this->assertIsArray($answer, $text);
        $this->assertArrayHasKey('result', $answer, 'В ответе нет результата: ' . $text);

        return [$answer['result'], $text];
    }

    /** Первый сервер сайта: под корнем сайта разделы не создают */
    private function serverRow(): array
    {
        static $row = null;

        if ($row === null) {
            $response = $this->client()->get('/api/catalog', ['headers' => ['Authorization' => 'Bearer ' . $this->token()]]);
            $data = json_decode((string)$response->getBody(), true);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertNotEmpty($data['data'], 'На dev-сайте нет серверов: разделам негде стоять');

            $row = $data['data'][0];
        }

        return $row;
    }

    private function server(): int
    {
        return (int)$this->serverRow()['id'];
    }

    /** Alias сервера: с него начинаются пути разделов от корня */
    private function serverAlias(): string
    {
        return (string)$this->serverRow()['alias'];
    }

    /** Создаёт раздел штатным API и записывает его в удаление */
    private function newSection(string $title): array
    {
        $alias = 'mcp-' . substr(md5(uniqid('', true)), 0, 8);

        $response = $this->client()->post('/api/catalog/create', [
            'headers' => ['Authorization' => 'Bearer ' . $this->token()],
            'json'    => ['parent' => $this->server(), 'name' => $title, 'alias' => $alias, 'typ' => 'materials'],
        ]);
        $data = json_decode((string)$response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $this->created[] = (int)$data['data']['id'];

        return $data['data'];
    }

    private function countRows(string $table): int
    {
        return (int)Cms::app()->getConn()->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    /**
     * Имена инструментов из tools/list.
     *
     * @return string[]
     */
    private function toolNames(): array
    {
        [$code, $answer, $text] = $this->rpc('tools/list');

        $this->assertSame(200, $code, $text);
        $this->assertArrayHasKey('tools', $answer['result'] ?? [], $text);

        return array_column($answer['result']['tools'], 'name');
    }

    protected function tearDown(): void
    {
        // подраздел удаляют раньше родителя: у родителя в поддереве оказался бы чужой узел
        foreach (array_reverse($this->created) as $id) {
            $this->client()->post('/api/catalog/delete', [
                'headers' => ['Authorization' => 'Bearer ' . $this->token()],
                'json'    => ['id' => $id],
            ]);
        }
        $this->created = [];

        parent::tearDown();
    }

    public function testInitializeDescribesServer(): void
    {
        // константа VERSION появляется, когда тест подключил сайт
        Cms::app();

        [$code, $answer, $text] = $this->rpc('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities'    => new \stdClass(),
            'clientInfo'      => ['name' => 'phpunit', 'version' => '1'],
        ]);

        $this->assertSame(200, $code, $text);
        $result = $answer['result'] ?? [];
        $this->assertSame('2025-06-18', $result['protocolVersion'] ?? null, $text);
        $this->assertSame('fastsite-cms', $result['serverInfo']['name'] ?? null);
        $this->assertSame(VERSION, $result['serverInfo']['version'] ?? null, 'Версия ядра в ответе не та');
        $this->assertFalse($result['capabilities']['tools']['listChanged'] ?? null);
        $this->assertMatchesRegularExpression('/[а-яё]/iu', (string)($result['instructions'] ?? ''), $text);
        $this->assertStringContainsString('get_site_schema', (string)$result['instructions']);

        // версию, которой нет среди поддерживаемых, сервер меняет на свою
        [, $answer, $text] = $this->rpc('initialize', ['protocolVersion' => '1999-01-01']);
        $this->assertSame('2025-11-25', $answer['result']['protocolVersion'] ?? null, $text);

        // ping отвечает пустым объектом
        [$code, $answer, $text] = $this->rpc('ping');
        $this->assertSame(200, $code, $text);
        $this->assertArrayHasKey('result', $answer, $text);
    }

    public function testToolsListDescribesEveryTool(): void
    {
        [$code, $answer, $text] = $this->rpc('tools/list');

        $this->assertSame(200, $code, $text);
        $tools = $answer['result']['tools'] ?? [];
        $names = array_column($tools, 'name');

        foreach (self::CORE_TOOLS as $name) {
            $this->assertContains($name, $names, 'Сервер не обещает инструмент ' . $name);
        }

        $byName = array_column($tools, null, 'name');

        foreach ($tools as $tool) {
            $this->assertNotEmpty($tool['description'] ?? '', 'У инструмента нет описания: ' . json_encode($tool));
            $this->assertMatchesRegularExpression('/[а-яё]/iu', (string)$tool['description']);
            $this->assertSame('object', $tool['inputSchema']['type'] ?? null, $tool['name']);
        }

        // обязательные аргументы и q для поиска - то, на чём держится вызов агента
        $this->assertSame(['catalog', 'fields'], $byName['create_material']['inputSchema']['required'] ?? []);
        $this->assertSame(['id'], $byName['update_material']['inputSchema']['required'] ?? []);
        $this->assertSame(['id', 'catalog'], $byName['copy_material']['inputSchema']['required'] ?? []);
        $this->assertSame(['parent', 'name', 'alias'], $byName['create_section']['inputSchema']['required'] ?? []);
        $this->assertSame(['id', 'name'], $byName['rename_section']['inputSchema']['required'] ?? []);
        $this->assertSame(['id'], $byName['delete_section']['inputSchema']['required'] ?? []);
        $this->assertArrayHasKey('q', $byName['find_materials']['inputSchema']['properties'] ?? []);
        $this->assertArrayHasKey('dry_run', $byName['create_material']['inputSchema']['properties'] ?? []);
        $this->assertArrayHasKey('dry_run', $byName['copy_material']['inputSchema']['properties'] ?? []);
        $this->assertArrayHasKey('dry_run', $byName['delete_section']['inputSchema']['properties'] ?? []);

        // удаление раздела обратимо быть не может: по аннотации ассистент и просит подтверждение
        $this->assertTrue($byName['delete_section']['annotations']['destructiveHint'] ?? null,
            'Удаление раздела не помечено разрушающей командой');
        $this->assertFalse($byName['rename_section']['annotations']['readOnlyHint'] ?? true,
            'Переименование раздела сочли читающей командой');
    }

    /**
     * Инструменты разработки появляются и исчезают вместе с настройкой сайта: на рабочих
     * сайтах они выключены, поэтому и в tools/list их быть не должно.
     */
    public function testDevToolsFollowPreference(): void
    {
        $application = Cms::app();
        $was = $application->getVar('mcp_dev_tools');

        try {
            $application->setVar('mcp_dev_tools', 0);
            $names = $this->toolNames();

            foreach (self::DEV_TOOLS as $name) {
                $this->assertNotContains($name, $names, 'Инструмент разработки виден при mcp_dev_tools=0');
            }

            [$code, $answer, $text] = $this->rpc('tools/call', ['name' => 'page_html', 'arguments' => ['path' => '/']]);
            $this->assertSame(200, $code, $text);
            $this->assertSame(-32602, $answer['error']['code'] ?? null, 'Вызов скрытого инструмента прошёл: ' . $text);

            $application->setVar('mcp_dev_tools', 1);
            $names = $this->toolNames();

            foreach (self::DEV_TOOLS as $name) {
                $this->assertContains($name, $names, 'Инструмент разработки скрыт при mcp_dev_tools=1');
            }

            // разметку страницы инструмент отдаёт этим же сайтом, а не чужим адресом
            [$result, $text] = $this->tool('page_html', ['path' => '/', 'max_length' => 400]);
            $this->assertFalse($result['isError'], $text);
            $this->assertSame(200, $result['structuredContent']['status'] ?? null, $text);
            $this->assertStringStartsWith(Cms::url(), (string)$result['structuredContent']['url']);
            $this->assertTrue($result['structuredContent']['truncated'] ?? null, 'Обрезка по max_length не работает');

            [$result, $text] = $this->tool('page_html', ['path' => '//evil.example/x']);
            $this->assertTrue($result['isError'], 'Чужой домен в адресе страницы приняли: ' . $text);
        }
        finally {
            $application->setVar('mcp_dev_tools', $was === false ? null : $was);
        }
    }

    public function testSchemaToolSaysWhatWrites(): void
    {
        [$result, $text] = $this->tool('get_site_schema', ['type' => 'materials']);

        $this->assertFalse($result['isError'], $text);
        $schema = $result['structuredContent'];
        $this->assertCount(1, $schema['materialTypes'] ?? [], 'Фильтр по типу не сработал: ' . $text);
        $this->assertSame('materials', $schema['materialTypes'][0]['alias'] ?? null);

        $fields = array_column($schema['materialTypes'][0]['fields'] ?? [], null, 'name');

        $this->assertArrayHasKey('name', $fields, $text);
        $this->assertArrayHasKey('alias', $fields, $text);
        $this->assertTrue($fields['name']['writable'] ?? null, 'Поле name не помечено записываемым');
        $this->assertTrue($fields['alias']['required'] ?? null, 'Обязательный alias схема не помечает');
        $this->assertArrayNotHasKey('editor', $fields['name'], 'Без detailed редактор поля ушёл в ответ');

        // detailed добавляет то, что нужно для правки полей, и события сайта
        [$result, $text] = $this->tool('get_site_schema', ['type' => 'materials', 'detailed' => 1]);
        $schema = $result['structuredContent'];
        $fields = array_column($schema['materialTypes'][0]['fields'] ?? [], null, 'name');

        $this->assertArrayHasKey('editor', $fields['name'] ?? [], 'detailed не добавил редактор поля: ' . $text);
        $this->assertArrayHasKey('events', $schema, 'detailed не добавил события сайта');

        // дерево разделов схема тоже пересчитывает
        [$result, $text] = $this->tool('list_sections', []);
        $this->assertFalse($result['isError'], $text);
        $this->assertNotEmpty($result['structuredContent']['sections'] ?? [], 'Серверы сайта не перечислены: ' . $text);
    }

    /**
     * Полный цикл работы агента: dry_run, запись, чтение полей, правка, поиск q и ошибка
     * поля. Всё - инструментами, без второго HTTP-запроса к API.
     */
    public function testMaterialRoundTrip(): void
    {
        $section = $this->newSection('Раздел MCP');
        $alias = 'material-' . substr(md5(uniqid('', true)), 0, 8);
        $fields = ['name' => 'Материал MCP', 'alias' => $alias, 'text' => 'Текст материала', 'short' => 'Кратко'];
        $before = $this->countRows('materials');

        [$result, $text] = $this->tool('create_material', ['catalog' => $section['id'], 'fields' => $fields, 'dry_run' => 1]);

        $this->assertFalse($result['isError'], $text);
        $this->assertTrue($result['structuredContent']['dry_run'] ?? null, 'dry_run не отмечен: ' . $text);
        $this->assertNotEmpty($result['structuredContent']['changes'] ?? [], 'Список изменений пуст: ' . $text);
        $this->assertSame($before, $this->countRows('materials'), 'dry_run создал материал');

        [$result, $text] = $this->tool('create_material', ['catalog' => $section['id'], 'fields' => $fields]);

        $this->assertFalse($result['isError'], $text);
        $material = $result['structuredContent']['material'] ?? [];
        $id = (int)($material['id'] ?? 0);

        $this->assertGreaterThan(0, $id, 'Созданный материал вернулся без id: ' . $text);
        $this->assertStringContainsString($alias, (string)$material['url'], 'В ответе нет адреса материала на сайте');
        $this->assertStringContainsString('_preview_', (string)$material['preview_url'], 'Нет ссылки предпросмотра');
        $this->assertSame($before + 1, $this->countRows('materials'), 'Материал не записан');

        [$result, $text] = $this->tool('get_material', ['id' => $id]);

        $this->assertFalse($result['isError'], $text);
        $this->assertSame('Текст материала', $result['structuredContent']['fields']['text'] ?? null, $text);
        $this->assertSame('Кратко', $result['structuredContent']['fields']['short'] ?? null, $text);

        [$result, $text] = $this->tool('update_material', [
            'id' => $id, 'fields' => ['name' => 'Материал MCP после правки'], 'dry_run' => 1,
        ]);

        $changes = array_column($result['structuredContent']['changes'] ?? [], null, 'field');

        $this->assertArrayHasKey('name', $changes, 'Правка не показала изменение name: ' . $text);
        $this->assertSame('Материал MCP', $changes['name']['from'] ?? null, $text);
        $this->assertSame('Материал MCP после правки', $changes['name']['to'] ?? null, $text);
        $this->assertSame($before + 1, $this->countRows('materials'), 'dry_run правки добавил материал');

        [$result, $text] = $this->tool('update_material', ['id' => $id, 'fields' => ['name' => 'Материал MCP после правки']]);

        $this->assertFalse($result['isError'], $text);
        $this->assertSame('Материал MCP после правки', $result['structuredContent']['material']['name'] ?? null, $text);

        [$result, $text] = $this->tool('find_materials', ['catalog' => $section['id'], 'q' => 'после правки']);

        $this->assertFalse($result['isError'], $text);
        $this->assertContains($id, array_column($result['structuredContent']['materials'] ?? [], 'id'), $text);

        [$result, $text] = $this->tool('find_materials', ['catalog' => $section['id'], 'q' => 'нет-такой-строки']);
        $this->assertSame(0, $result['structuredContent']['total'] ?? null, 'Поиск q не отфильтровал список: ' . $text);

        [$result, $text] = $this->tool('list_sections', ['parent' => $this->server()]);
        $sections = array_column($result['structuredContent']['sections'] ?? [], null, 'alias');

        $this->assertArrayHasKey($section['alias'], $sections, 'Раздела нет в списке: ' . $text);
        $this->assertSame(1, (int)($sections[$section['alias']]['materials'] ?? 0), 'Число материалов не посчитано');

        // публикацию снимают без полей: черновик остаётся по своей ссылке
        [$result, $text] = $this->tool('update_material', ['id' => $id, 'publish' => 0]);

        $this->assertFalse($result['isError'], $text);
        $this->assertFalse(!empty($result['structuredContent']['material']['published']), 'Материал остался опубликован: ' . $text);

        // занятой alias - ошибка поля в результате, чтобы агент повторил вызов другим значением
        [$result, $text] = $this->tool('create_material', [
            'catalog' => $section['id'], 'fields' => ['name' => 'Двойник', 'alias' => $alias],
        ]);

        $this->assertTrue($result['isError'], 'Занятый alias не назвали ошибкой: ' . $text);
        $this->assertArrayHasKey('alias', $result['structuredContent']['errors'] ?? [], $text);
        $this->assertMatchesRegularExpression('/[а-яё]/iu', (string)$result['structuredContent']['errors']['alias']);
        $this->assertSame($before + 1, $this->countRows('materials'), 'Ответ с ошибкой записал материал');
    }

    /**
     * Копия материала: сухой прогон называет раздел, адрес и публикацию, запись повторяет
     * поля оригинала, а занятый адрес копии дополняется «_copy».
     */
    public function testCopyMaterial(): void
    {
        $from   = $this->newSection('Откуда копируем');
        $to     = $this->newSection('Куда копируем');
        $alias  = 'material-' . substr(md5(uniqid('', true)), 0, 8);
        $before = $this->countRows('materials');

        [$result, $text] = $this->tool('create_material', [
            'catalog' => $from['id'],
            'fields'  => ['name' => 'Оригинал', 'alias' => $alias, 'text' => 'Текст оригинала'],
        ]);

        $this->assertFalse($result['isError'], $text);
        $id = (int)($result['structuredContent']['material']['id'] ?? 0);
        $this->assertGreaterThan(0, $id, 'Материал для копирования не создан: ' . $text);

        [$result, $text] = $this->tool('copy_material', ['id' => $id, 'catalog' => $to['id'], 'dry_run' => 1]);

        $this->assertFalse($result['isError'], $text);
        $answer  = (array)$result['structuredContent'];
        $changes = array_column((array)($answer['changes'] ?? []), null, 'field');

        $this->assertTrue($answer['dry_run'] ?? null, 'dry_run не отмечен: ' . $text);
        $this->assertSame(['catalog_id', 'alias', 'publish'], array_keys($changes), 'Пара «было -> станет» неполная: ' . $text);
        $this->assertStringContainsString($to['alias'], (string)($changes['catalog_id']['to'] ?? ''), 'Раздел копии не назван: ' . $text);
        $this->assertSame($alias, $changes['alias']['from'] ?? null, $text);
        $this->assertSame($alias, $changes['alias']['to'] ?? null, 'В свободный раздел копия идёт не со своим адресом: ' . $text);
        $this->assertSame('опубликован', $changes['publish']['from'] ?? null, 'Оригинал создали не опубликованным: ' . $text);
        $this->assertStringContainsString('сайт', (string)($changes['publish']['to'] ?? ''), 'Публикацию копии не описали: ' . $text);
        $this->assertSame($before + 1, $this->countRows('materials'), 'dry_run создал копию');

        [$result, $text] = $this->tool('copy_material', ['id' => $id, 'catalog' => $to['id']]);

        $this->assertFalse($result['isError'], $text);
        $copy   = (array)($result['structuredContent']['material'] ?? []);
        $copyId = (int)($copy['id'] ?? 0);

        $this->assertGreaterThan(0, $copyId, 'Копия вернулась без id: ' . $text);
        $this->assertSame($alias, $copy['alias'] ?? null, 'В свободном разделе копию переименовали: ' . $text);
        $this->assertTrue($copy['published'] ?? null, 'Копия опубликованного материала стала черновиком: ' . $text);
        $this->assertStringContainsString($to['alias'] . '/' . $alias, (string)($copy['url'] ?? ''), 'У копии чужой адрес: ' . $text);
        $this->assertSame($before + 2, $this->countRows('materials'), 'Копия не записана: ' . $text);

        [$result, $text] = $this->tool('get_material', ['id' => $copyId]);

        $this->assertFalse($result['isError'], $text);
        $this->assertSame('Оригинал', $result['structuredContent']['fields']['name'] ?? null, 'Копия не принесла название: ' . $text);
        $this->assertSame('Текст оригинала', $result['structuredContent']['fields']['text'] ?? null, 'Копия не принесла текст: ' . $text);

        // вторая копия встаёт рядом с первой: занятый адрес получает «_copy»
        [$result, $text] = $this->tool('copy_material', ['id' => $id, 'catalog' => $to['id']]);

        $this->assertFalse($result['isError'], $text);
        $this->assertSame($alias . '_copy', $result['structuredContent']['material']['alias'] ?? null, 'Вторая копия не переименована: ' . $text);

        [$result, $text] = $this->tool('copy_material', ['id' => $id, 'catalog' => $from['id'], 'dry_run' => 1]);

        $this->assertFalse($result['isError'], $text);
        $changes = array_column((array)$result['structuredContent']['changes'] ?? [], null, 'field');
        $this->assertSame($alias . '_copy', $changes['alias']['to'] ?? null, 'Копию в свой раздел не переименовали: ' . $text);

        // оригинал копия не трогает
        [$result, $text] = $this->tool('get_material', ['id' => $id]);

        $this->assertSame($alias, $result['structuredContent']['material']['alias'] ?? null, 'Копирование тронуло оригинал: ' . $text);
        $this->assertSame($before + 3, $this->countRows('materials'), $text);

        // раздел обязателен: без него копии негде встать
        [$result, $text] = $this->tool('copy_material', ['id' => $id]);

        $this->assertTrue($result['isError'], 'Копирование без catalog прошло: ' . $text);
        $this->assertStringContainsString('catalog', (string)($result['structuredContent']['error'] ?? ''), $text);

        [$result, $text] = $this->tool('copy_material', ['catalog' => $to['id']]);

        $this->assertTrue($result['isError'], 'Копирование без id прошло: ' . $text);
        $this->assertSame($before + 3, $this->countRows('materials'), 'Неисполнившаяся команда записала копию');
    }

    public function testMoveSectionChangesAddress(): void
    {
        $section = $this->newSection('Что переносим');
        $target  = $this->newSection('Куда переносим');

        [$result, $text] = $this->tool('move_section', [
            'id' => $section['id'], 'parent' => $target['id'], 'dry_run' => 1,
        ]);

        $this->assertFalse($result['isError'], $text);
        $this->assertTrue($result['structuredContent']['dry_run'] ?? null, $text);
        $this->assertStringNotContainsString($target['alias'], (string)$result['structuredContent']['section']['url'], $text);

        [$result, $text] = $this->tool('move_section', ['id' => $section['id'], 'parent' => $target['id']]);

        $this->assertFalse($result['isError'], $text);
        $url = (string)$result['structuredContent']['section']['url'];
        $this->assertStringContainsString($target['alias'] . '/' . $section['alias'], $url, 'Адрес раздела не пересчитан: ' . $text);

        // перенося раздел, материалы за ним идут по новому адресу
        [$result, $text] = $this->tool('find_materials', [
            'catalog' => $this->serverAlias() . '/' . $target['alias'] . '/' . $section['alias'],
        ]);
        $this->assertFalse($result['isError'], 'Перенесённый раздел не найден по новому пути: ' . $text);

        [$result, $text] = $this->tool('move_section', ['id' => $target['id'], 'parent' => $section['id']]);

        $this->assertTrue($result['isError'], 'Перенос в собственное поддерев прошёл: ' . $text);
        $this->assertNotEmpty($result['structuredContent']['error'] ?? null, $text);
    }

    /**
     * Разделы правят те же контроллеры, что и REST: создать, переименовать и удалить. Сухой
     * прогон ничего не пишет, удаление обязано назвать всё поддерево, которое уйдёт с разделом,
     * а сервер сайта и чужой тип материалов не пройти.
     */
    public function testSectionCommandsCreateRenameDelete(): void
    {
        $before = $this->countRows('dir_data');
        $alias  = 'sect-' . substr(md5(uniqid('', true)), 0, 8);

        // название и alias спрашивают на шаге инструмента: до записи дело не доходит
        [$result, $text] = $this->tool('create_section', ['parent' => $this->server(), 'name' => 'Без alias']);

        $this->assertTrue($result['isError'], 'Раздел без alias создали: ' . $text);
        $this->assertStringContainsString('alias', (string)($result['structuredContent']['error'] ?? ''), $text);

        [$result, $text] = $this->tool('create_section', [
            'parent' => $this->server(), 'name' => 'Ошибка типа', 'alias' => $alias . '-bad', 'type' => 'NoSuchType',
        ]);

        $this->assertTrue($result['isError'], 'Раздел с неизвестным типом создали: ' . $text);
        $this->assertArrayHasKey('type', (array)($result['structuredContent']['errors'] ?? []),
            'Ошибку типа назвали колонкой typ, а не аргументом команды: ' . $text);
        $this->assertSame($before, $this->countRows('dir_data'), 'Неисполнившаяся команда создала раздел');

        [$result, $text] = $this->tool('create_section', [
            'parent' => $this->server(),
            'name'   => 'Раздел команд',
            'alias'  => $alias,
            'type'   => 'materials',
            'fields' => ['meta_title' => 'Мета нового раздела'],
            'dry_run' => 1,
        ]);

        $this->assertFalse($result['isError'], $text);
        $dry     = (array)$result['structuredContent'];
        $changes = array_column((array)($dry['changes'] ?? []), null, 'field');

        $this->assertTrue($dry['dry_run'] ?? null, 'dry_run не отмечен: ' . $text);
        $this->assertArrayHasKey('name', $changes, 'Пара «было -> станет» неполная: ' . $text);
        $this->assertSame('Раздел команд', $dry['will_create']['name'] ?? null, 'Что появится - не названо: ' . $text);
        $this->assertSame('materials', $changes['type']['to'] ?? null, 'Тип материалов не назван alias: ' . $text);
        $this->assertSame($before, $this->countRows('dir_data'), 'dry_run создания добавил строку в dir_data');

        [$result, $text] = $this->tool('create_section', [
            'parent' => $this->server(),
            'name'   => 'Раздел команд',
            'alias'  => $alias,
            'type'   => 'materials',
            'fields' => ['meta_title' => 'Мета нового раздела'],
        ]);

        $this->assertFalse($result['isError'], $text);
        $section = (array)($result['structuredContent']['section'] ?? []);
        $id      = (int)($section['id'] ?? 0);

        $this->assertGreaterThan(0, $id, 'Раздел ответил без id: ' . $text);
        $this->created[] = $id;
        $this->assertSame('/' . $alias . '/', (string)($section['url'] ?? ''), 'Адрес нового раздела не верен: ' . $text);
        $this->assertStringStartsWith('catalog:', (string)($section['bo_url'] ?? ''), 'Ссылки в админке раздел не несёт: ' . $text);
        $this->assertSame($before + 1, $this->countRows('dir_data'), 'Раздел не создан: ' . $text);

        // тип унаследован у родителя: его можно не называть
        [$result, $text] = $this->tool('create_section', ['parent' => $id, 'name' => 'Подраздел', 'alias' => $alias . '-sub']);

        $this->assertFalse($result['isError'], $text);
        $sub = (array)($result['structuredContent']['section'] ?? []);
        $this->assertSame('materials', $sub['material_type'] ?? null, 'Подраздел не унаследовал тип: ' . $text);
        $this->assertSame($before + 2, $this->countRows('dir_data'), $text);

        [$result, $text] = $this->tool('rename_section', ['id' => $id, 'name' => 'Название из отчёта', 'dry_run' => 1]);

        $this->assertFalse($result['isError'], $text);
        $renamed = array_column((array)$result['structuredContent']['changes'] ?? [], null, 'field');

        $this->assertTrue($result['structuredContent']['dry_run'] ?? null, $text);
        $this->assertSame('Раздел команд', $renamed['name']['from'] ?? null, 'Прежнего названия не показали: ' . $text);
        $this->assertSame('Название из отчёта', $renamed['name']['to'] ?? null, $text);
        $this->assertArrayHasKey('section', (array)$result['structuredContent'], 'Раздел в ответе не назван: ' . $text);

        // alias правка не трогает: он остаётся адресом раздела
        [$result, $text] = $this->tool('rename_section', ['id' => $alias, 'name' => 'Переименованный раздел']);

        $this->assertFalse($result['isError'], $text);
        $section = (array)($result['structuredContent']['section'] ?? []);
        $this->assertSame('Переименованный раздел', $section['name'] ?? null, 'Раздел не переименован: ' . $text);
        $this->assertSame($alias, $section['alias'] ?? null, 'Переименование задело alias: ' . $text);
        $this->assertSame($before + 2, $this->countRows('dir_data'), 'Переименование добавило раздел');

        [$result, $text] = $this->tool('delete_section', ['id' => $id, 'dry_run' => 1]);

        $this->assertFalse($result['isError'], $text);
        $dry  = (array)$result['structuredContent'];
        $will = (array)($dry['will_delete'] ?? []);

        $this->assertCount(2, $will, 'Удаление назвало не всё поддерево: ' . $text);
        $this->assertSame($id, (int)($will[0]['id'] ?? 0), $text);
        $this->assertSame('Переименованный раздел', (string)($will[0]['name'] ?? ''), 'Удаление назвало не тот раздел: ' . $text);
        $this->assertArrayHasKey('materials', $will[0], 'Списка материалов в списке удаления нет: ' . $text);
        $this->assertCount(2, (array)($dry['changes'] ?? []), 'Подтверждение не показывает, что уйдёт: ' . $text);
        $this->assertStringStartsWith('удал', (string)($dry['changes'][0]['to'] ?? ''), 'Что уйдёт - не названо словами: ' . $text);
        $this->assertTrue($dry['dry_run'] ?? null, $text);
        $this->assertSame($before + 2, $this->countRows('dir_data'), 'dry_run удаления снял раздел');

        [$result, $text] = $this->tool('delete_section', ['id' => $id]);

        $this->assertFalse($result['isError'], $text);
        $deleted = (array)$result['structuredContent'];
        $this->assertSame($id, (int)($deleted['deleted'] ?? 0), 'Удалённый раздел не назвал себя: ' . $text);
        $this->assertCount(2, (array)($deleted['will_delete'] ?? []), 'Удаление не перечислило, что ушло: ' . $text);
        $this->assertSame($before, $this->countRows('dir_data'), 'Раздел остался в таблице: ' . $text);
        $this->created = array_values(array_diff($this->created, [$id]));

        // сервер сайта и корень раздела через команду удаления недоступны
        [$result, $text] = $this->tool('delete_section', ['id' => $this->server()]);

        $this->assertTrue($result['isError'], 'Сервер сайта удалили командой раздела: ' . $text);
        $this->assertStringContainsString('администратор', (string)($result['structuredContent']['error'] ?? ''), $text);
    }

    public function testWidgetTools(): void
    {
        [$result, $text] = $this->tool('get_widget_docs', ['name' => 'List']);

        $this->assertFalse($result['isError'], $text);
        $widget = $result['structuredContent'];
        $this->assertSame('List', $widget['name'] ?? null);
        $this->assertNotEmpty($widget['templates'] ?? [], 'У виджета нет шаблонов: ' . $text);
        $this->assertArrayHasKey('php', $widget['call'] ?? [], 'Нет примера вызова: ' . $text);

        [$result, $text] = $this->tool('get_widget_docs', ['name' => 'NoSuchWidget']);
        $this->assertTrue($result['isError'], 'Неизвестный виджет не назвали ошибкой: ' . $text);
        $this->assertStringContainsString('List', (string)$result['structuredContent']['errors']['name'], $text);

        [$result, $text] = $this->tool('render_widget', ['name' => 'Breadcrumbs']);

        $this->assertFalse($result['isError'], $text);
        $this->assertStringContainsString('<ul', (string)$result['content'][0]['text'], 'Виджет не отрисовался: ' . $text);
        $this->assertGreaterThan(0, (int)($result['structuredContent']['length'] ?? 0), $text);
    }

    /**
     * Реестр инструментов: модуль добавляет свой инструмент, и сервер его показывает и
     * выполняет. Имя без префикса модуля и имя инструмента ядра не проходят, а сбой
     * обработчика остаётся ошибкой инструмента.
     */
    public function testPluginToolsJoinTheRegistry(): void
    {
        Cms::app();

        $definition = static fn (string $name): array => [
            'name'        => $name,
            'title'       => 'Инструмент тестового модуля',
            'description' => 'Так реестр MCP-сервера показывает инструмент плагина.',
            'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
        ];

        $protocol = new Protocol(new Tools());
        $names = ['test_orders', 'test_bridge', 'test_boom', 'test_long'];

        try {
            $this->assertTrue(
                Tools::register('test', $definition('test_orders'),
                    static fn (array $args): array => Tools::result(['echo' => (int)($args['id'] ?? 0)])),
                'Описание с префиксом модуля не приняли: ' . json_encode(Tools::rejections(), JSON_UNESCAPED_UNICODE)
            );

            // мост к контроллерам API передают обработчику: правку ведут им, а не своим запросом
            $this->assertTrue(Tools::register('test', $definition('test_bridge'),
                static fn (array $args, Api $api): array => Tools::result([
                    'bridge' => get_class($api), 'host' => Api::host(),
                ])));

            $tools = $protocol->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['body']['result']['tools'];
            $byName = array_column($tools, null, 'name');

            $this->assertArrayHasKey('test_orders', $byName, 'Инструмента модуля нет в tools/list');
            $this->assertSame('test', $byName['test_orders']['_meta']['plugin'] ?? null, 'Ответ не назвал модуль');
            $this->assertFalse(
                $byName['test_orders']['annotations']['readOnlyHint'] ?? null,
                'Инструмент без аннотаций сочли читающим'
            );

            $call = $this->rpcInProcess($protocol, 'test_orders', ['id' => 7]);

            $this->assertFalse($call['isError'], json_encode($call, JSON_UNESCAPED_UNICODE));
            $this->assertSame(7, $call['structuredContent']['echo'] ?? null);

            $bridge = $this->rpcInProcess($protocol, 'test_bridge', []);
            $this->assertSame(Api::class, $bridge['structuredContent']['bridge'] ?? null, json_encode($bridge));
            $this->assertStringStartsWith('http', (string)($bridge['structuredContent']['host'] ?? ''));

            // имена без префикса модуля не принимают, и причину называют
            $this->assertFalse(Tools::register('test', $definition('orders'), static fn (): array => Tools::result([])));
            $this->assertStringContainsString('префикса', (string)(Tools::rejections()['orders'] ?? ''));

            // вторым тем же именем инструмент не перекрывают: иначе плагин подменил бы чужой
            $this->assertFalse(Tools::register('test', $definition('test_orders'), static fn (): array => Tools::result([])));
            $this->assertStringContainsString('уже зарегистрирован', (string)(Tools::rejections()['test_orders'] ?? ''));

            // имя инструмента ядра занято, даже если префикс подошёл
            $this->assertFalse(Tools::register('get', $definition('get_material'), static fn (): array => Tools::result([])));
            $this->assertStringContainsString('занято', (string)(Tools::rejections()['get_material'] ?? ''));

            // сбой обработчика - ошибка инструмента в ответе, а не код JSON-RPC
            Tools::register('test', $definition('test_boom'), static function (): array {
                throw new \Exception('модуль не справился');
            });
            $boom = $this->rpcInProcess($protocol, 'test_boom', []);

            $this->assertTrue($boom['isError'], 'Сбой модуля прошёл как успех');
            $this->assertStringContainsString('модуль не справился', (string)($boom['content'][0]['text'] ?? ''));

            // длинный ответ обрезают тем же лимитом, что и HTML виджетов
            Tools::register('test', $definition('test_long'), static fn (): array => Tools::result(
                ['text' => str_repeat('a', Tools::HTML_LIMIT + 100)]
            ));
            $long = $this->rpcInProcess($protocol, 'test_long', []);

            $this->assertTrue($long['structuredContent']['truncated'] ?? null, 'Длинный ответ модуля не обрезали');
            $this->assertLessThanOrEqual(Tools::HTML_LIMIT + 40, strlen((string)$long['content'][0]['text']));

            // живой сервер отвечает своим процессом: то, что добавил тест, к нему не попало
            $this->assertNotContains('test_orders', $this->toolNames(), 'Инструмент теста виден живому серверу');
        } finally {
            foreach ($names as $name) {
                Tools::unregister($name);
            }
        }

        $this->assertSame([], array_intersect_key(Tools::registered(), array_flip($names)), 'Инструменты теста остались в реестре');
    }

    /**
     * Реестр сущностей: модуль объявляет запись, которой нет среди материалов, и её начинает
     * показывать tools/list. Ищут её общей командой find_entities, а ссылка на карточку
     * строит ядро. Описания без префикса модуля и без {id} в ссылке не принимают.
     */
    public function testPluginEntitiesJoinTheRegistry(): void
    {
        Cms::app();

        $descriptor = static fn (string $name): array => [
            'name'        => $name,
            'title'       => 'Заказ',
            'description' => 'Заказы тестового модуля: ищут по номеру, телефону или дате.',
            'search'      => ['fields' => ['номер', 'телефон', 'дата'], 'example' => '8 999 123-45-67'],
            'states'      => [1 => 'новый', 2 => 'оплачен'],
            'link'        => '/admin/?page=test.orders&id={id}',
        ];

        $search = static fn (array $args): array => [[
            'id' => 412, 'title' => 'Заказ №412', 'query' => $args['query'], 'state' => 2,
        ]];

        $protocol = new Protocol(new Tools());
        $names = ['test_order', 'test_payment', 'test_boom'];

        try {
            $this->assertTrue(
                Tools::registerEntity('test', $descriptor('test_order'), $search),
                'Описание сущности не приняли: ' . json_encode(Tools::rejections(), JSON_UNESCAPED_UNICODE)
            );

            $tools = $protocol->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['body']['result']['tools'];
            $byName = array_column($tools, null, 'name');

            $this->assertArrayHasKey('find_entities', $byName, 'Команды поиска сущностей нет в tools/list');
            $this->assertContains('test_order', $byName['find_entities']['inputSchema']['properties']['entity']['enum'] ?? []);
            $this->assertStringContainsString(
                'ищут по: номер, телефон, дата',
                (string)($byName['find_entities']['description'] ?? ''),
                'Модели не сказано, как называют такую запись'
            );

            $call = $this->rpcInProcess($protocol, 'find_entities', ['entity' => 'test_order', 'query' => '8 999 123-45-67']);

            $this->assertFalse($call['isError'], json_encode($call, JSON_UNESCAPED_UNICODE));
            $this->assertSame('8 999 123-45-67', $call['structuredContent']['items'][0]['query'] ?? null, 'Поиск не дошёл до модуля');
            $this->assertSame(
                '/admin/?page=test.orders&id=412',
                (string)($call['structuredContent']['items'][0]['link'] ?? ''),
                'Ссылка на карточку не подставлена'
            );
            $this->assertSame([1 => 'новый', 2 => 'оплачен'], $call['structuredContent']['states'] ?? null, 'Состояния не отданы');

            // реестр читают get_site_schema и ассистент - обоим нужен один и тот же список
            $this->assertSame('test', Tools::entities()['test_order']['plugin'] ?? null, 'Модуль себя не назвал');
            $this->assertSame(
                ['номер', 'телефон', 'дата'],
                Tools::entities()['test_order']['search']['fields'] ?? null,
                'Поля поиска пропали из описания'
            );

            $schema = (new Tools(User::getByLogin(getenv('DEV_ADMIN_LOGIN') ?: 'admin')))
                ->call('get_site_schema', [])['structuredContent'] ?? [];
            $this->assertArrayHasKey('test_order', $schema['entities'] ?? [], 'В get_site_schema сущности нет');

            // имя общей команды не отдадут ни инструменту, ни сущности
            $this->assertFalse(Tools::register('find', ['name' => 'find_entities', 'description' => 'дубль', 'inputSchema' => ['type' => 'object']], $search));
            $this->assertStringContainsString('занято', (string)(Tools::rejections()['find_entities'] ?? ''));

            // имя без префикса модуля
            $this->assertFalse(Tools::registerEntity('test', $descriptor('order'), $search));
            $this->assertStringContainsString('префикса', (string)(Tools::rejections()['order'] ?? ''));

            // ссылка чужого сайта или без {id} не проходит: по ней редактор попадёт не туда
            $foreign = $descriptor('test_payment');
            $foreign['link'] = 'https://other.example/order?id=1';
            $this->assertFalse(Tools::registerEntity('test', $foreign, $search));
            $this->assertStringContainsString('{id}', (string)(Tools::rejections()['test_payment'] ?? ''));

            // сущность без полей поиска: модель не скажет, чем её называют
            $blind = $descriptor('test_blind');
            $blind['search'] = [];
            $this->assertFalse(Tools::registerEntity('test', $blind, $search));
            $this->assertStringContainsString('search.fields', (string)(Tools::rejections()['test_blind'] ?? ''));

            // сбой обработчика - ошибка инструмента, а не код JSON-RPC
            Tools::registerEntity('test', $descriptor('test_boom'), static function (): array {
                throw new \Exception('модуль не нашёл таблицу');
            });
            $boom = $this->rpcInProcess($protocol, 'find_entities', ['entity' => 'test_boom', 'query' => '412']);

            $this->assertTrue($boom['isError'], 'Сбой модуля прошёл как успех');
            $this->assertStringContainsString('модуль не нашёл таблицу', (string)($boom['content'][0]['text'] ?? ''));
        } finally {
            foreach (array_merge($names, ['test_blind']) as $name) {
                Tools::unregisterEntity($name);
            }
        }

        $this->assertSame([], array_intersect_key(Tools::entities(), array_flip($names)), 'Сущности теста остались в реестре');

        $tools = $protocol->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['body']['result']['tools'];
        $byName = array_column($tools, null, 'name');
        $this->assertNotContains('test_order', $byName['find_entities']['inputSchema']['properties']['entity']['enum'] ?? [],
            'Снятую сущность реестр всё ещё показывает');
    }

    /**
     * Вызов инструмента в процессе теста: тот же Protocol, что работает по адресу /mcp.
     *
     * @return array результат tools/call
     */
    private function rpcInProcess(Protocol $protocol, string $name, array $args): array
    {
        $answer = $protocol->handle([
            'jsonrpc' => '2.0',
            'id'      => ++self::$seq,
            'method'  => 'tools/call',
            'params'  => ['name' => $name, 'arguments' => $args],
        ]);

        $this->assertSame(200, $answer['status'], json_encode($answer, JSON_UNESCAPED_UNICODE));
        $this->assertArrayHasKey('result', $answer['body'] ?? [], 'В ответе нет результата: '.json_encode($answer));

        return $answer['body']['result'];
    }

    /**
     * Правила транспорта Streamable HTTP: уведомление без тела, только POST, проверка
     * версии протокола и токена, коды JSON-RPC для чужих методов и параметров.
     */
    public function testTransportRules(): void
    {
        // уведомление: id нет - отвечают 202 и пустым телом
        [$code, $answer, $text] = $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $this->assertSame(202, $code, $text);
        $this->assertSame('', $text, 'Уведомление вернуло тело');

        $response = $this->client()->get('/mcp', ['headers' => ['Authorization' => 'Bearer ' . $this->token()]]);
        $this->assertSame(405, $response->getStatusCode(), 'GET на /mcp ответил не 405');

        [$code, $answer, $text] = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [], false);
        $this->assertSame(401, $code, 'Без токена сервер ответил не 401: ' . $text);

        [$code, $answer, $text] = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
            'MCP-Protocol-Version' => '0000-00-00',
        ]);
        $this->assertSame(400, $code, 'Неизвестная версия протокола прошла: ' . $text);
        $this->assertSame(-32600, $answer['error']['code'] ?? null, $text);

        [$code, $answer, $text] = $this->rpc('no/such/method');
        $this->assertSame(200, $code, $text);
        $this->assertSame(-32601, $answer['error']['code'] ?? null, $text);

        [$code, $answer, $text] = $this->rpc('tools/call', ['name' => 'no_such_tool']);
        $this->assertSame(-32602, $answer['error']['code'] ?? null, $text);
        $this->assertStringContainsString('get_site_schema', (string)$answer['error']['message'], 'Список инструментов не подсказан: ' . $text);

        [$code, $answer, $text] = $this->rpc('tools/call');
        $this->assertSame(-32602, $answer['error']['code'] ?? null, 'Вызов без name прошёл: ' . $text);

        // поле jsonrpc обязательно: без него сообщение не считают запросом
        [$code, $answer, $text] = $this->send(['id' => 1, 'method' => 'tools/list']);
        $this->assertSame(-32600, $answer['error']['code'] ?? null, $text);

        [$code, $answer, $text] = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 42]);
        $this->assertSame(-32600, $answer['error']['code'] ?? null, $text);

        // ответ приходит с Content-Type application/json: на text/plain клиент его не прочтёт
        $response = $this->client()->post('/mcp', [
            'headers' => ['Authorization' => 'Bearer ' . $this->token()],
            'json'    => ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
        ]);
        $this->assertStringContainsString('application/json', (string)$response->getHeaderLine('content-type'),
            'Ответ сервера выдан не как JSON');
        $this->assertSame(1, json_decode((string)$response->getBody(), true)['id'] ?? null);
    }
}
