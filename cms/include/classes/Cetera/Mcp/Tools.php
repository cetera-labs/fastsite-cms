<?php
/**
 * Fastsite CMS 3
 *
 * Инструменты MCP-сервера: что клиент видит в tools/list и что выполняется в tools/call.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Mcp;

use Cetera\Api\CatalogController;
use Cetera\Api\Content;
use Cetera\Api\MaterialController;
use Cetera\Api\StructureController;
use Cetera\Application;
use Cetera\User;

/**
 * Тринадцать инструментов для работы с контентом сайта.
 *
 * Каждый вызывает то же действие REST API, что открыто по адресу /api: проверку значений
 * по схеме типа, полномочия на раздел, dry_run и запись в журнал аудита делает
 * контроллер, а инструмент только собирает аргументы и сокращает ответ.
 *
 * Ответ инструмента - компактный JSON: модель видит id, alias, адрес и те поля, которые
 * ей нужны для следующего шага. Значения длинных полей отдаёт get_material, список их
 * не переносит. Ошибку поля сообщают в результате (isError), а не кодом JSON-RPC: так
 * клиент правит значение и повторяет вызов.
 *
 * Плагины добавляют свои инструменты в реестр Tools::register(): описания от них
 * идут в тот же tools/list, а вызываются они тем же кодом, что и инструменты ядра.
 *
 * Кроме инструментов модуль объявляет свои сущности - Tools::registerEntity(): заказы,
 * платежи, купоны. Ядро их не знает: у них нет полей в types_fields, привязки к разделу
 * и бита публикации, поэтому ни SiteSchema, ни MaterialController их не описывают. По этим
 * объявлениям работает единая команда find_entities.
 *
 * @package FastsiteCMS
 */
class Tools
{
    /** Больше этого числа символов HTML в ответ не кладём */
    public const HTML_LIMIT = 20000;

    /** Разделов и материалов в одном ответе не больше */
    private const PAGE_LIMIT = 100;

    /** Инструменты ядра: их имена заняты и не достанутся плагину */
    private const CORE_NAMES = [
        'get_site_schema', 'list_sections', 'find_materials', 'get_material',
        'create_material', 'update_material', 'copy_material',
        'create_section', 'rename_section', 'move_section', 'delete_section',
        'get_widget_docs', 'render_widget',
    ];

    /** Имя инструмента: строчные буквы, цифры и подчёркивание - как в инструментах ядра */
    private const NAME_PATTERN = '/^[a-z0-9_]{3,64}$/';

    /** Сколько инструментов может принести один плагин: список не должен разрастись без меры */
    private const PLUGIN_LIMIT = 20;

    /** Сколько сущностей объявляет один плагин: они попадают в контекст модели на каждый запрос */
    private const ENTITY_LIMIT = 10;

    /** Имя общей команды поиска сущностей: занято, как и имена инструментов ядра */
    private const ENTITY_TOOL = 'find_entities';

    /** @var array<string,array{description:array<string,mixed>,handler:callable,plugin:string}> инструменты плагинов */
    private static $registered = [];

    /** @var array<string,array{description:array<string,mixed>,handler:callable,plugin:string}> сущности плагинов */
    private static $entities = [];

    /** @var array<string,string> почему описание не приняли: имя => причина */
    private static $rejected = [];

    /** @var Api контроллеры API внутри процесса */
    private $api;

    /** @var Dev инструменты разработки */
    private $dev;

    /**
     * @param User|null $user пользователь токена, от имени которого работают инструменты
     */
    public function __construct(?User $user = null)
    {
        $this->api = new Api($user);
        $this->dev = new Dev($this->api);
    }

    /**
     * Описания инструментов для ответа tools/list.
     *
     * @return array<int,array<string,mixed>>
     * @api
     */
    public function definitions(): array
    {
        $tools = [
            $this->siteSchemaTool(),
            $this->sectionsTool(),
            $this->materialsTool(),
            $this->materialTool(),
            $this->createTool(),
            $this->updateTool(),
            $this->copyTool(),
            $this->createSectionTool(),
            $this->renameSectionTool(),
            $this->moveTool(),
            $this->deleteSectionTool(),
            $this->widgetDocsTool(),
            $this->renderTool(),
        ];

        if (Dev::allowed()) {
            $tools = array_merge($tools, $this->dev->definitions());
        }

        if (self::$entities !== []) {
            // команда появляется с первой объявленной сущностью: пустого перечисления модель не ждёт
            $tools[] = $this->entitiesTool();
        }

        foreach (self::$registered as $tool) {
            $description = $tool['description'];
            // по _meta агент видит, чей код правит сайт: у инструментов ядра его нет
            $description['_meta'] = ['plugin' => $tool['plugin']];
            $tools[] = $description;
        }

        return $tools;
    }

    /**
     * Имена инструментов, которые сервер готов выполнить.
     *
     * @return string[]
     * @api
     */
    public function names(): array
    {
        $names = self::CORE_NAMES;

        if (Dev::allowed()) {
            $names = array_merge($names, Dev::names());
        }

        if (self::$entities !== []) {
            $names[] = self::ENTITY_TOOL;
        }

        return array_merge($names, array_keys(self::$registered));
    }

    /**
     * Есть ли такой инструмент у сервера.
     *
     * @param string $name
     * @return bool
     * @api
     */
    public function has(string $name): bool
    {
        return in_array($name, $this->names(), true);
    }

    /**
     * Выполняет инструмент.
     *
     * @param string $name
     * @param array $args аргументы вызова
     * @return array{content:array, structuredContent?:array, isError:bool}
     * @api
     */
    public function call(string $name, array $args): array
    {
        if ($name === self::ENTITY_TOOL) {
            return $this->findEntities($args);
        }

        if (isset(self::$registered[$name])) {
            return $this->plugin($name, $args);
        }

        if ($this->dev->handles($name)) {
            return $this->dev->call($name, $args);
        }

        return match ($name) {
            'get_site_schema' => $this->siteSchema($args),
            'list_sections'   => $this->sections($args),
            'find_materials'  => $this->materials($args),
            'get_material'    => $this->materialArg($args),
            'create_material' => $this->write($args, 'create'),
            'update_material' => $this->write($args, 'update'),
            'copy_material'   => $this->copyMaterial($args),
            'create_section'  => $this->createSection($args),
            'rename_section'  => $this->renameSection($args),
            'move_section'    => $this->moveSection($args),
            'delete_section'  => $this->deleteSection($args),
            'get_widget_docs' => $this->widgetDocs($args),
            'render_widget'   => $this->renderWidget($args),
            default           => self::failure('Инструмент "'.$name.'" не выполняется на сервере'),
        };
    }

    // ----------------------------------------------------- инструменты плагинов

    /**
     * Добавляет инструмент плагина в список инструментов сервера.
     *
     * Плагин зовёт её из своего config.php через Application::registerMcpTool():
     * initPlugins() в cms/fo.php работает раньше, чем сервер читает сообщение, поэтому
     * инструмент попадает в tools/list сам. Напрямую Tools::register() зовут там, где
     * имя плагина известно вызывающему, - например темы сайта и тесты.
     *
     * Имя обязано начинаться с имени плагина и подчёркивания: иначе два плагина спорят
     * за одно имя, а по списку инструментов не видно, чей код правит сайт.
     *
     * Обработчик получает аргументы вызова и мост к контроллерам API. Запись ведут этим
     * мостом - тогда остаются проверка значений по схеме типа, полномочия на раздел,
     * dry_run и метка токена в журнале аудита. Ответ - Tools::result() или Tools::failure();
     * массив обработчик может вернуть как есть, сервер оформит его сам.
     *
     * @param string $plugin имя плагина из каталога plugins/ - оно же префикс имени инструмента
     * @param array{name:string,description:string,inputSchema:array} $description описание как в tools/list
     * @param callable(array $args, Api $api): array|string $handler
     * @return bool принято ли описание; при false инструмент в список не попадает
     * @api
     */
    public static function register(string $plugin, array $description, callable $handler): bool
    {
        // дефисы и точки в имени каталога становятся подчёркиваниями: в имени инструмента их нет
        $owner = preg_replace('/[^a-z0-9_]/', '_', strtolower(trim($plugin))) ?? '';
        $name = (string)($description['name'] ?? '');
        $key = $name !== '' ? $name : ($owner !== '' ? $owner : 'без имени');

        $reason = match (true) {
            $owner === '' => 'нужно имя плагина: оно же префикс имени инструмента',
            !preg_match(self::NAME_PATTERN, $name) => 'имя инструмента берут из строчных букв, цифр и подчёркивания, от 3 до 64 знаков',
            !str_starts_with($name, $owner.'_') => 'имя инструмента должно начинаться с префикса плагина "'.$owner.'_"',
            empty($description['description']) => 'нужно описание инструмента: его читает модель, а не программа',
            ($description['inputSchema']['type'] ?? '') !== 'object' => 'нужен inputSchema с type "object"',
            in_array($name, self::CORE_NAMES, true) || $name === self::ENTITY_TOOL || in_array($name, Dev::names(), true) => 'такое имя занято инструментом ядра',
            isset(self::$registered[$name]) => 'такой инструмент уже зарегистрирован плагином "'.self::$registered[$name]['plugin'].'"',
            count(self::ownedBy($owner, self::$registered)) >= self::PLUGIN_LIMIT => 'от одного плагина не больше '.self::PLUGIN_LIMIT.' инструментов',
            default => '',
        };

        if ($reason !== '') {
            self::$rejected[$key] = $reason;

            return false;
        }

        // клиент по аннотациям решает, можно ли звать инструмент без подтверждения
        $description['annotations'] = array_merge([
            'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false,
        ], (array)($description['annotations'] ?? []));

        self::$registered[$name] = ['description' => $description, 'handler' => $handler, 'plugin' => $owner];
        unset(self::$rejected[$key]);

        return true;
    }

    /**
     * Убирает инструмент плагина из списка.
     *
     * Нужен тестам и плагину, который выключает свою возможность.
     *
     * @param string $name
     * @return bool был ли инструмент в реестре
     * @api
     */
    public static function unregister(string $name): bool
    {
        $was = isset(self::$registered[$name]);

        unset(self::$registered[$name], self::$rejected[$name]);

        return $was;
    }

    /**
     * Какие инструменты добавили плагины.
     *
     * @return array<string,string> имя => имя плагина
     * @api
     */
    public static function registered(): array
    {
        $tools = [];
        foreach (self::$registered as $name => $tool) {
            $tools[$name] = $tool['plugin'];
        }

        return $tools;
    }

    /**
     * Почему описание не приняли: плагин молча остаётся без инструмента или сущности,
     * и причину смотрят здесь.
     *
     * @return array<string,string> имя => сообщение
     * @api
     */
    public static function rejections(): array
    {
        return self::$rejected;
    }

    /**
     * @param string $owner имя плагина в нормализованном виде
     * @param array $registry реестр инструментов или сущностей
     * @return string[]
     */
    private static function ownedBy(string $owner, array $registry): array
    {
        return array_keys(array_filter($registry, static fn(array $tool) => $tool['plugin'] === $owner));
    }

    /**
     * Выполняет инструмент плагина и следит за формой ответа.
     *
     * Сбой плагина - ошибка инструмента (isError), а не код JSON-RPC: клиент увидит её
     * рядом с остальными и не потеряет сеанс. Длинный текст обрезают тем же лимитом,
     * что и HTML виджетов, - ответ плагина не должен вытеснить из контекста остальное.
     *
     * @param string $name
     * @param array $args
     * @return array
     */
    private function plugin(string $name, array $args): array
    {
        $tool = self::$registered[$name] ?? null;

        if ($tool === null) {
            return self::failure('Инструмент "'.$name.'" не зарегистрирован на сервере');
        }

        try {
            $result = ($tool['handler'])($args, $this->api);
        }
        catch (\Throwable $e) {
            return self::failure('Инструмент "'.$name.'" не справился: '.$e->getMessage());
        }

        if (is_string($result)) {
            $result = self::result(['text' => $result]);
        }
        elseif (is_array($result) && !isset($result['content'])) {
            $result = self::result($result);
        }

        if (!is_array($result) || !isset($result['content']) || !is_array($result['content'])) {
            return self::failure(
                'Инструмент "'.$name.'" вернул не ответ MCP: ждём Tools::result(), Tools::failure() или массив'
            );
        }

        $result['isError'] = (bool)($result['isError'] ?? false);

        foreach ($result['content'] as $i => $block) {
            if (($block['type'] ?? '') !== 'text' || strlen((string)($block['text'] ?? '')) <= self::HTML_LIMIT) {
                continue;
            }

            $result['content'][$i]['text'] = substr((string)$block['text'], 0, self::HTML_LIMIT)."\n<!-- обрезано -->";

            if (isset($result['structuredContent']) && is_array($result['structuredContent'])) {
                $result['structuredContent']['truncated'] = true;
            }
        }

        return $result;
    }

    // ------------------------------------------------------- сущности плагинов

    /**
     * Добавляет сущность плагина в реестр: запись, которой нет среди материалов сайта.
     *
     * Плагин зовёт её из своего config.php через Application::registerMcpEntity(). Описание
     * отвечает на три вопроса: как люди называют эту запись (search.fields - номер, телефон
     * или дата), в каких состояниях она бывает (states) и как выглядит ссылка на неё в
     * админке (link). Отвечает на них ядро не умеет: заказ наследует DbObject напрямую,
     * минуя DynamicObject, поэтому ни схема типов, ни контроллеры материалов его не знают.
     *
     * Обработчик получает аргументы поиска ("query" и "limit") и мост к контроллерам API,
     * а возвращает список записей вида [["id" => ..., "title" => ...], ...]. Поле "id" нужно:
     * по нему подставляют значение в link. Строки обрабатывает код плагина - свою БД он
     * читает сам, чужих контроллеров у него нет.
     *
     * @param string $plugin имя плагина из каталога plugins/ - оно же префикс имени сущности
     * @param array{name:string,title?:string,description:string,search:array,states?:array,link?:string} $description
     * @param callable(array $args, Api $api): array $handler
     * @return bool принято ли описание; при false сущность в реестр не попадает
     * @api
     */
    public static function registerEntity(string $plugin, array $description, callable $handler): bool
    {
        $owner = preg_replace('/[^a-z0-9_]/', '_', strtolower(trim($plugin))) ?? '';
        $name = (string)($description['name'] ?? '');
        $key = $name !== '' ? $name : ($owner !== '' ? $owner : 'без имени');
        $link = trim((string)($description['link'] ?? ''));

        // поля поиска называет человек, а не колонка таблицы: этот список читает модель
        $fields = array_values(array_filter(
            array_map(static fn($v) => trim((string)$v), (array)($description['search']['fields'] ?? [])),
            static fn(string $v) => $v !== ''
        ));

        $states = [];
        foreach ((array)($description['states'] ?? []) as $value => $title) {
            $states[(string)$value] = trim((string)$title);
        }
        $states = array_filter($states, static fn(string $v) => $v !== '');

        $reason = match (true) {
            $owner === '' => 'нужно имя плагина: оно же префикс имени сущности',
            !preg_match(self::NAME_PATTERN, $name) => 'имя сущности берут из строчных букв, цифр и подчёркивания, от 3 до 64 знаков',
            !str_starts_with($name, $owner.'_') => 'имя сущности должно начинаться с префикса плагина "'.$owner.'_"',
            empty($description['description']) => 'нужно описание сущности: его читает модель, а не программа',
            $fields === [] => 'нужно указать search.fields: как называют такую запись - "номер", "телефон", "дата"',
            isset($description['states']) && !is_array($description['states']) => 'состояния задают списком "значение => название"',
            $link !== '' && (!str_starts_with($link, '/') || !str_contains($link, '{id}')) => 'ссылка в админке задаётся относительным адресом с {id}',
            in_array($name, self::CORE_NAMES, true) || $name === self::ENTITY_TOOL || in_array($name, Dev::names(), true) => 'такое имя занято инструментом ядра',
            isset(self::$registered[$name]) => 'такое имя занято инструментом плагина "'.self::$registered[$name]['plugin'].'"',
            isset(self::$entities[$name]) => 'такая сущность уже зарегистрирована плагином "'.self::$entities[$name]['plugin'].'"',
            count(self::ownedBy($owner, self::$entities)) >= self::ENTITY_LIMIT => 'от одного плагина не больше '.self::ENTITY_LIMIT.' сущностей',
            default => '',
        };

        if ($reason !== '') {
            self::$rejected[$key] = $reason;

            return false;
        }

        self::$entities[$name] = [
            'description' => array_filter([
                'name'        => $name,
                'title'       => trim((string)($description['title'] ?? '')) ?: $name,
                'description' => trim((string)$description['description']),
                'search'      => array_filter([
                    'fields'  => $fields,
                    'example' => trim((string)($description['search']['example'] ?? '')),
                ], static fn($v) => $v !== '' && $v !== []),
                'states'      => $states,
                'link'        => $link,
            ], static fn($v) => $v !== '' && $v !== []),
            'handler' => $handler,
            'plugin'  => $owner,
        ];
        unset(self::$rejected[$key]);

        return true;
    }

    /**
     * Убирает сущность плагина из реестра.
     *
     * @param string $name
     * @return bool была ли сущность в реестре
     * @api
     */
    public static function unregisterEntity(string $name): bool
    {
        $was = isset(self::$entities[$name]);

        unset(self::$entities[$name], self::$rejected[$name]);

        return $was;
    }

    /**
     * Что плагины объявили искать у себя: заказы, платежи, купоны.
     *
     * Список читают get_site_schema и Cetera\Ai\Assistant: по нему модель понимает, что на
     * сайте есть записи вне материалов, и как их назвать словами редактора. Обработчиков здесь
     * нет - описание уходит в ответ и в контекст запроса.
     *
     * @return array<string,array<string,mixed>> имя сущности => её описание
     * @api
     */
    public static function entities(): array
    {
        $out = [];

        foreach (self::$entities as $name => $entity) {
            $out[$name] = $entity['description'] + ['plugin' => $entity['plugin']];
        }

        return $out;
    }

    /**
     * Описание команды find_entities - его строят по реестру сущностей.
     *
     * Одной командой, а не по одной на каждый модуль: иначе список инструментов рос бы
     * вместе с числом плагинов, а модель выбирала бы между почти одинаковыми описаниями.
     *
     * @return array<string,mixed>
     */
    private function entitiesTool(): array
    {
        $hint = [];

        foreach (self::entities() as $entity) {
            $hint[] = $entity['name'].' - '.$entity['title'].', ищут по: '
                .implode(', ', $entity['search']['fields'] ?? []);
        }

        return [
            'name'        => self::ENTITY_TOOL,
            'title'       => 'Найти запись модуля',
            'description' => 'Записи плагинов, которых нет среди материалов сайта. query пишут словами '
                .'редактора - номер, телефон или дату, как его назвали. Каждая строка ответа получает '
                .'link - адрес карточки в админке. Данные сайта не меняет. Доступны: '
                .implode('; ', $hint).'.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'entity' => [
                        'type'        => 'string',
                        'enum'        => array_keys(self::$entities),
                        'description' => 'Сущность из get_site_schema',
                    ],
                    'query'  => [
                        'type'        => 'string',
                        'description' => 'Как назвали запись: номер, телефон, дата или часть текста',
                    ],
                    'limit'  => [
                        'type'        => 'integer',
                        'description' => 'Сколько строк отдать: не больше '.self::PAGE_LIMIT,
                    ],
                ],
                'required' => ['entity', 'query'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * Ищет сущность тем же обработчиком, которым её объявили.
     *
     * Сбой модуля - ошибка инструмента (isError), как у инструментов плагинов: сеанс клиента
     * не рвётся, а модель видит причину. Пустой ответ говорят отдельно: иначе модель
     * выдаёт отсутствующий результат за найденный.
     *
     * @param array $args
     * @return array
     */
    private function findEntities(array $args): array
    {
        if (self::$entities === []) {
            return self::failure('Ни один модуль не объявил свою сущность: на сайте ищут только материалы');
        }

        $name = (string)($args['entity'] ?? '');

        if (!isset(self::$entities[$name])) {
            return self::failure('Сущность "'.$name.'" не объявлена ни одним модулем',
                ['entity' => 'доступны: '.implode(', ', array_keys(self::$entities))]);
        }

        $query = trim((string)($args['query'] ?? ''));

        if ($query === '') {
            return self::failure('Нужно указать query: как назвали запись - номер, телефон или дату');
        }

        $entity = self::$entities[$name];
        $limit = self::limit($args['limit'] ?? null);

        try {
            $rows = ($entity['handler'])(['query' => $query, 'limit' => $limit], $this->api);
        }
        catch (\Throwable $e) {
            return self::failure('Модуль "'.$entity['plugin'].'" не нашёл сущность "'.$name.'": '.$e->getMessage());
        }

        if (!is_array($rows)) {
            return self::failure('Обработчик сущности "'.$name.'" вернул не список записей');
        }

        $items = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $items[] = self::entityRow((array)$row, $entity['description']);
            }
        }

        $body = [
            'entity' => $name,
            'title'  => $entity['description']['title'] ?? $name,
            'query'  => $query,
            'found'  => count($items),
            'items'  => $items,
        ];

        if (empty($items)) {
            $body['message'] = 'Запись "'.$query.'" не нашлась: уточните номер, телефон или дату у редактора';
        }

        if (!empty($entity['description']['states'])) {
            // состояния отдают один раз на ответ: по ним модель переведёт число из строки в название
            $body['states'] = $entity['description']['states'];
        }

        return self::result($body);
    }

    /**
     * Строка поиска: то, что вернул модуль, плюс готовая ссылка на карточку в админке.
     *
     * @param array $row
     * @param array $entity описание сущности
     * @return array
     */
    private static function entityRow(array $row, array $entity): array
    {
        $link = (string)($entity['link'] ?? '');
        $id = $row['id'] ?? '';

        if ($link !== '' && $id !== '' && $id !== null && !isset($row['link'])) {
            $row['link'] = str_replace('{id}', rawurlencode((string)$id), $link);
        }

        return $row;
    }

    // ------------------------------------------------------------- схема сайта

    /**
     * @return array<string,mixed>
     */
    private function siteSchemaTool(): array
    {
        return [
            'name'        => 'get_site_schema',
            'title'       => 'Схема сайта',
            'description' => 'Типы материалов с их полями, дерево разделов и сущности модулей. '
                . 'С него начинают работу: по схеме видно, какие поля пишут и какие значения принимают. '
                . 'Данные сайта не меняет.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'detailed' => [
                        'type'        => 'boolean',
                        'description' => '1 - добавить служебные поля, редакторы поля, события сайта и классы PHP',
                    ],
                    'type' => [
                        'type'        => 'string',
                        'description' => 'Оставить один тип материалов: его alias из схемы',
                    ],
                ],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function siteSchema(array $args): array
    {
        // действия "list" у StructureController нет: без него контроллер берёт getList
        // по методу HTTP, как это делает маршрут "/api/structure"
        $answer = $this->api->call(StructureController::class, '', [], 'GET');

        if (!self::succeeded($answer)) {
            return self::answered($answer);
        }

        $schema = $answer['body'];
        $detailed = !empty($args['detailed']);
        $only = isset($args['type']) ? (string)$args['type'] : '';

        $types = $this->schemaTypes($schema['materialTypes'] ?? [], $detailed, $only);

        $body = [
            'about'         => 'Схема контента сайта. Пишите поля с writable=true: остальные ведёт ядро.',
            'cmsVersion'    => $schema['site']['cmsVersion'] ?? null,
            'materialTypes' => $types,
            'catalogs'      => $this->schemaCatalogs($schema['catalogs'] ?? [], $detailed),
            // записи модулей: их нет среди материалов, и ядро их не описывает
            'entities'      => self::entities(),
        ];

        if ($detailed) {
            $body['events'] = $this->contentEvents();
        }

        return self::result(array_filter($body, static fn($v) => $v !== null && $v !== []));
    }

    /**
     * Типы материалов так, чтобы модель поняла, что писать.
     *
     * Без detailed остаются только записываемые поля: служебные ядро правит само, и
     * запрос на их запись отвергает.
     *
     * @param array $types описания типов из Cetera\SiteSchema
     * @param bool $detailed
     * @param string $only alias одного типа либо пустая строка
     * @return array
     */
    private function schemaTypes(array $types, bool $detailed, string $only = ''): array
    {
        $items = [];

        foreach ($types as $type) {
            $alias = (string)($type['alias'] ?? '');

            if ($only !== '' && $only !== $alias && (string)($type['id'] ?? '') !== $only) {
                continue;
            }

            // учётные записи правит администратор, в списке схем они только мешают
            if (!$detailed && !empty($type['adminOnly'])) {
                continue;
            }

            $fields = [];
            foreach ($type['fields'] ?? [] as $field) {
                if (!$detailed && empty($field['writable'])) {
                    continue;
                }
                $fields[] = self::schemaField($field, $detailed);
            }

            $item = [
                'alias'  => $alias,
                'title'  => (string)($type['title'] ?? ''),
                'fields' => $fields,
            ];

            if ($detailed) {
                $item['class'] = $type['class'] ?? null;
                $item['table'] = $type['table'] ?? null;
            }

            $items[] = array_filter($item, static fn($v) => $v !== null && $v !== '' && $v !== []);
        }

        return $items;
    }

    /**
     * Одно поле схемы: имя, подпись, вид значения и границы.
     *
     * Форму поля знает только это место: контекст фразы (Cetera\Ai\Context) берёт её так же,
     * чтобы модель видела поля одинаково в get_site_schema и в подсказке к заданию.
     *
     * @param array $field описание поля из Cetera\SiteSchema
     * @param bool $detailed
     * @return array<string,mixed>
     * @api
     */
    public static function schemaField(array $field, bool $detailed = false): array
    {
        $item = [
            'name'     => (string)($field['name'] ?? ''),
            'title'    => (string)($field['title'] ?? ''),
            'kind'     => (string)($field['kind'] ?? 'text'),
            'input'    => (string)($field['input'] ?? 'mixed'),
            'writable' => !empty($field['writable']) ? true : false,
        ];

        if (!empty($field['required'])) {
            $item['required'] = true;
        }

        if (!empty($field['options'])) {
            $item['options'] = $field['options'];
        }

        if (!empty($field['maxLength'])) {
            $item['maxLength'] = $field['maxLength'];
        }

        $link = $field['link'] ?? [];
        if (isset($link['targetType'])) {
            $item['targetType'] = $link['targetType'];
        }
        if (!empty($link['multiple'])) {
            $item['multiple'] = true;
        }

        if ($detailed) {
            foreach (['service', 'visible', 'storage', 'editor', 'page', 'default'] as $key) {
                if (isset($field[$key])) {
                    $item[$key] = $field[$key];
                }
            }
        }

        return $item;
    }

    /**
     * Дерево разделов: адрес, тип материалов и вложенность.
     *
     * @param array $nodes
     * @param bool $detailed
     * @return array
     */
    private function schemaCatalogs(array $nodes, bool $detailed): array
    {
        $items = [];

        foreach ($nodes as $node) {
            $item = [
                'id'           => (int)($node['id'] ?? 0),
                'alias'        => (string)($node['alias'] ?? ''),
                'name'         => (string)($node['name'] ?? ''),
                'url'          => (string)($node['url'] ?? ''),
                'materialType' => $node['materialType'] ?? null,
            ];

            if ($detailed) {
                $item['template'] = $node['effectiveTemplate'] ?? null;
                $item['server'] = $node['server'] ?? null;
                $item['linkOf'] = $node['linkOf'] ?? null;
            }
            elseif (!empty($node['hidden'])) {
                $item['hidden'] = true;
            }

            $item = array_filter($item, static fn($v) => $v !== null && $v !== '' && $v !== []);
            $item['children'] = $this->schemaCatalogs($node['children'] ?? [], $detailed);

            $items[] = $item;
        }

        return $items;
    }

    /**
     * События, которые касаются контента: на них держатся связанные правки.
     *
     * @return array
     */
    private function contentEvents(): array
    {
        $events = self::manifest('events.json', 'events');
        $items = [];

        foreach ($events as $event) {
            $name = (string)($event['name'] ?? '');

            if (!preg_match('/MATH|CATALOG|DIR/', $name)) {
                continue;
            }

            $items[] = array_filter([
                'name'  => $name,
                'title' => $event['title'] ?? null,
            ], static fn($v) => $v !== null && $v !== '');
        }

        return $items;
    }

    // --------------------------------------------------------------- разделы

    /**
     * @return array<string,mixed>
     */
    private function sectionsTool(): array
    {
        return [
            'name'        => 'list_sections',
            'title'       => 'Разделы сайта',
            'description' => 'Список разделов с адресами, типом материалов и числом записей. '
                . 'Данные сайта не меняет.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'parent' => [
                        'type'        => ['string', 'integer'],
                        'description' => 'Раздел, чьи подразделы перечислить: id или путь от корня ("default/news"). '
                            . 'Без него называют серверы сайта.',
                    ],
                    'hidden' => [
                        'type'        => 'integer',
                        'enum'        => [0, 1],
                        'description' => '1 - оставить только скрытые разделы, 0 - только видимые',
                    ],
                ],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function sections(array $args): array
    {
        $params = self::only($args, ['parent', 'hidden']);

        // число материалов и подразделов считают отдельно: на большом дереве это
        // десятки запросов, поэтому detailed включаем только здесь
        $params['detailed'] = 1;

        $answer = $this->api->call(CatalogController::class, 'list', $params);

        if (!self::succeeded($answer)) {
            return self::answered($answer);
        }

        $body = $answer['body'];
        $items = array_map([self::class, 'section'], $body['data'] ?? []);

        return self::result([
            'where'  => $body['catalog']['full_url'] ?? $body['catalog']['url'] ?? '',
            'total'  => count($items),
            'hidden_skipped' => $body['skipped'] ?? 0,
            'sections' => $items,
        ]);
    }

    /**
     * Адрес раздела или материала в админке.
     *
     * Тот же токен, что подставляют Section::getBoUrl() и Material::getBoUrl() в журнал
     * аудита: его раскрывает openBoLink() админки, превращая в переход к узлу дерева и
     * открытую форму записи. Ссылку дают и раздел, и материал - редактору мало номера,
     * ему надо показать запись. Вне дерева разделов адреса нет.
     *
     * @param string $treePath путь узла дерева из ответа Content::catalog()
     * @param int|null $materialId материал, если ссылку дают на него
     * @return string|null
     */
    public static function boUrl(string $treePath, ?int $materialId = null): ?string
    {
        if ($treePath === '') {
            return null;
        }

        return $materialId ? 'catalog:' . $treePath . '$material:' . $materialId : 'catalog:' . $treePath;
    }

    /**
     * Раздел в ответе: место, адрес и сколько в нём записей.
     *
     * @param array $section
     * @return array
     */
    public static function section(array $section): array
    {
        $id = (int)($section['id'] ?? 0);

        return array_filter([
            'id'            => $id,
            'alias'         => (string)($section['alias'] ?? ''),
            'name'          => (string)($section['name'] ?? ''),
            'url'           => $section['url'] ?? null,
            'full_url'      => $section['full_url'] ?? null,
            'bo_url'        => self::boUrl((string)($section['tree_path'] ?? '')),
            'material_type' => $section['material_type'] ?? null,
            'materials'     => $section['materials'] ?? null,
            'drafts'        => $section['drafts'] ?? null,
            'subsections'   => $section['subsections'] ?? null,
            'hidden'        => !empty($section['hidden']) ? true : null,
            'is_link'       => !empty($section['is_link']) ? true : null,
            'preview_url'   => $section['preview_url'] ?? null,
        ], static fn($v) => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * @return array<string,mixed>
     */
    private function moveTool(): array
    {
        return [
            'name'        => 'move_section',
            'title'       => 'Перенести раздел',
            'description' => 'Перемещает раздел в другой: адреса раздела и его подразделов пересчитывает ядро. '
                . 'С dry_run=1 показывает, что изменится.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id'     => ['type' => ['string', 'integer'], 'description' => 'Раздел: id или путь от корня'],
                    'parent' => ['type' => ['string', 'integer'], 'description' => 'Куда перенести: id или путь от корня'],
                    'dry_run' => ['type' => 'boolean', 'description' => '1 - только показать изменения'],
                ],
                'required' => ['id', 'parent'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function moveSection(array $args): array
    {
        $answer = $this->api->call(CatalogController::class, 'move', self::only($args, ['id', 'parent', 'dry_run']));

        return self::answered($answer, static function (array $body): array {
            return array_filter([
                'success' => $body['success'] ?? true,
                'dry_run' => $body['dry_run'] ?? null,
                'message' => $body['message'] ?? null,
                'section' => isset($body['data']) ? self::section($body['data']) : null,
                'changes' => $body['changes'] ?? null,
            ], static fn($v) => $v !== null && $v !== []);
        });
    }

    /**
     * @return array<string,mixed>
     */
    private function createSectionTool(): array
    {
        return [
            'name'        => 'create_section',
            'title'       => 'Создать раздел',
            'description' => 'Создаёт раздел внутри сервера или другого раздела: адрес раздела строит ядро. '
                . 'Тип материалов берут у родителя, а если у родителя он не задан - команда спрашивает тип. '
                . 'Поля раздела кладут в fields значениями из get_site_schema. С dry_run=1 отвечает, что '
                . 'появится, и не пишет. Сервер сайта этой командой не создают.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'parent' => [
                        'type'        => ['string', 'integer'],
                        'description' => 'Где создать раздел: id сервера или раздела либо путь от корня '
                            . '("default/news", как в адресе сайта).',
                    ],
                    'name'   => ['type' => 'string', 'description' => 'Название раздела: его видят в меню и в админке'],
                    'alias'  => [
                        'type'        => 'string',
                        'description' => 'Часть адреса на сайте: латинские буквы, цифры, дефис, '
                            . 'подчёркивание и точка',
                    ],
                    'type'   => ['type' => 'string', 'description' => self::TYPE_HINT],
                    'fields' => [
                        'type'        => 'object',
                        'description' => 'Поля раздела из get_site_schema (например meta_title). '
                            . 'Название, alias, тип и служебные колонки сюда не кладут.',
                        'additionalProperties' => true,
                    ],
                    'dry_run' => ['type' => 'boolean', 'description' => '1 - только показать изменения'],
                ],
                'required' => ['parent', 'name', 'alias'],
                'additionalProperties' => false,
            ],
            // второй вызов создаст ещё один раздел с тем же названием: адрес будет занят, и
            // результат выйдет другим
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function createSection(array $args): array
    {
        if (empty($args['parent'])) {
            return self::failure('Нужно указать parent: id сервера или раздела либо путь от корня');
        }

        if (trim((string)($args['name'] ?? '')) === '') {
            return self::failure('Нужно указать name: название раздела');
        }

        if (trim((string)($args['alias'] ?? '')) === '') {
            return self::failure('Нужно указать alias: часть адреса раздела на сайте');
        }

        $fields = isset($args['fields']) && is_array($args['fields']) ? $args['fields'] : [];

        $params = array_merge($fields, self::only($args, ['parent', 'name', 'alias', 'dry_run']));

        // колонку типа в API зовут typ, а аргумент команды называется так же, как у материалов
        if (isset($args['type']) && (string)$args['type'] !== '') {
            $params['typ'] = $args['type'];
        }

        $answer = $this->api->call(CatalogController::class, 'create', $params);

        if (!self::succeeded($answer)) {
            return self::retyped($answer);
        }

        $body = $answer['body'];

        return self::result(array_filter([
            'success'     => $body['success'] ?? true,
            'dry_run'     => $body['dry_run'] ?? null,
            'message'     => $body['message'] ?? null,
            'will_create' => $body['will_create'] ?? null,
            'section'     => isset($body['data']) ? self::section($body['data']) : null,
            'parent'      => $body['parent'] ?? null,
            'changes'     => self::creating((array)($body['will_create'] ?? [])) ?: null,
        ], static fn($v) => $v !== null && $v !== []));
    }

    /**
     * Ошибку правки раздела отвечают под именем колонки (typ), а команду просят называть тип
     * как у материалов: иначе модель правит аргумент, которого ей не присылали.
     *
     * @param array $answer ответ контроллера
     * @return array
     */
    private static function retyped(array $answer): array
    {
        $body   = (array)($answer['body'] ?? []);
        $errors = (array)($body['errors'] ?? []);

        if (!isset($errors['typ'])) {
            return self::answered($answer);
        }

        $errors['type'] = $errors['typ'];
        unset($errors['typ']);

        return self::failure(
            (string)($body['error']['message'] ?? $body['message'] ?? 'Запрос не прошёл (HTTP '.(int)($answer['status'] ?? 0).')'),
            $errors
        );
    }

    /**
     * Что появится в новом разделе: те же пары «было -> станет», что показывают остальные
     * записывающие команды. У новой записи «было» пустое.
     *
     * @param array $will свойства раздела из ответа dry_run
     * @return array
     */
    private static function creating(array $will): array
    {
        // эти колонки описывают следующие две строки или не описывают раздел вовсе
        $service = ['link', 'server', 'autoalias', 'autoalias_type', 'typ'];
        $changes = [];
        // поле уже названо строкой ниже: полный перебор не должен повторять его
        $named = [];

        foreach (['name' => 'Название', 'alias' => 'Alias'] as $field => $title) {
            if (isset($will[$field]) && $will[$field] !== '') {
                $changes[] = ['field' => $field, 'title' => $title, 'from' => null, 'to' => $will[$field]];
                $named[$field] = true;
            }
        }

        if (isset($will['typ'])) {
            $changes[] = [
                'field' => 'type',
                'title' => 'Тип материалов',
                'from'  => null,
                'to'    => Content::typeAlias((int)$will['typ']) ?: $will['typ'],
            ];
        }

        foreach ($will as $field => $value) {
            if (isset($named[$field]) || in_array($field, $service, true) || is_array($value) || (string)$value === '') {
                continue;
            }

            $changes[] = ['field' => (string)$field, 'title' => (string)$field, 'from' => null, 'to' => $value];
        }

        return $changes;
    }

    /**
     * @return array<string,mixed>
     */
    private function renameSectionTool(): array
    {
        return [
            'name'        => 'rename_section',
            'title'       => 'Переименовать раздел',
            'description' => 'Меняет название раздела. Присылают только его: alias, шаблон, тип материалов '
                . 'и скрытие раздела этой командой не правят - адреса разделов меняет перенос (move_section), '
                . 'остальное делает администратор. С dry_run=1 отвечает парой «было -> станет».',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id'     => ['type' => ['string', 'integer'], 'description' => self::CATALOG_HINT],
                    'name'   => ['type' => 'string', 'description' => 'Как назвать раздел'],
                    'dry_run' => ['type' => 'boolean', 'description' => '1 - только показать изменения'],
                ],
                'required' => ['id', 'name'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function renameSection(array $args): array
    {
        if (empty($args['id'])) {
            return self::failure('Нужно указать id раздела: его номер или путь от корня');
        }

        if (trim((string)($args['name'] ?? '')) === '') {
            return self::failure('Нужно указать name: новое название раздела');
        }

        // только название: правка alias и скрытия одной командой с переименованием превратила
        // бы «назови иначе» в перезапись раздела
        $answer = $this->api->call(CatalogController::class, 'update', self::only($args, ['id', 'name', 'dry_run']));

        return self::answered($answer, static function (array $body): array {
            return array_filter([
                'success' => $body['success'] ?? true,
                'dry_run' => $body['dry_run'] ?? null,
                'message' => $body['message'] ?? null,
                'section' => isset($body['data']) ? self::section($body['data']) : null,
                'changes' => $body['changes'] ?? null,
            ], static fn($v) => $v !== null && $v !== []);
        });
    }

    /**
     * @return array<string,mixed>
     */
    private function deleteSectionTool(): array
    {
        return [
            'name'        => 'delete_section',
            'title'       => 'Удалить раздел',
            'description' => 'Удаляет раздел вместе с его подразделами, материалами в них, правами групп '
                . 'и ссылками на раздел. Удаление необратимо: ответ начинается со списка will_delete - что '
                . 'уйдёт вместе с разделом, - и ассистент сначала показывает его и спрашивает подтверждение. '
                . 'Сервер сайта и корневой раздел этой командой не удаляют.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id'      => ['type' => ['string', 'integer'], 'description' => self::CATALOG_HINT],
                    'dry_run' => ['type' => 'boolean', 'description' => '1 - только показать, что будет удалено'],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            // удаление необратимо, и повторить его тем же результатом нельзя: раздела уже нет
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function deleteSection(array $args): array
    {
        if (empty($args['id'])) {
            return self::failure('Нужно указать id раздела: его номер или путь от корня');
        }

        $answer = $this->api->call(CatalogController::class, 'delete', self::only($args, ['id', 'dry_run']));

        return self::answered($answer, static function (array $body): array {
            // список того, что уйдёт, ставят первым: по нему судят о цене удаления
            $will = (array)($body['will_delete'] ?? $body['removed'] ?? []);

            return array_filter([
                'will_delete' => $will ?: null,
                'changes'     => self::deleting($will) ?: null,
                'dry_run'     => $body['dry_run'] ?? null,
                'deleted'     => $body['deleted'] ?? null,
                'message'     => $body['message'] ?? null,
                'success'     => $body['success'] ?? true,
            ], static fn($v) => $v !== null && $v !== []);
        });
    }

    /**
     * Удаление раздела строками «было -> станет»: подтверждение показывают таблицей изменений,
     * а рядом оставляют список will_delete с адресами и числом записей.
     *
     * @param array $will что уйдёт вместе с разделом
     * @return array
     */
    private static function deleting(array $will): array
    {
        $changes = [];

        foreach ($will as $row) {
            $row    = (array)$row;
            $gone   = [];
            $counts = (int)($row['materials'] ?? 0);
            $drafts = (int)($row['drafts'] ?? 0);
            $subs   = (int)($row['subsections'] ?? 0);

            if ($counts > 0) {
                $gone[] = 'материалов: ' . $counts;
            }

            if ($drafts > 0) {
                $gone[] = 'из них черновиков: ' . $drafts;
            }

            if ($subs > 0) {
                $gone[] = 'подразделов: ' . $subs;
            }

            $changes[] = [
                'field' => 'section:' . (int)($row['id'] ?? 0),
                'title' => (string)($row['name'] ?? ''),
                'from'  => (string)($row['url'] ?? ''),
                'to'    => $gone ? 'удалён (' . implode(', ', $gone) . ')' : 'удалён',
            ];
        }

        return $changes;
    }

    // ------------------------------------------------------------ материалы

    /**
     * @return array<string,mixed>
     */
    private function materialsTool(): array
    {
        return [
            'name'        => 'find_materials',
            'title'       => 'Найти материалы',
            'description' => 'Материалы раздела или всего сайта: id, alias, название, тип, адрес и раздел. '
                . 'Параметр q ищет подстроку в названии, alias, коротком и полном тексте. '
                . 'Данные сайта не меняет.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'q'       => ['type' => 'string', 'description' => 'Строка поиска: встречается в name, alias, short или text'],
                    'catalog' => ['type' => ['string', 'integer'], 'description' => self::CATALOG_HINT],
                    'type'    => ['type' => 'string', 'description' => self::TYPE_HINT],
                    'page'    => ['type' => 'integer', 'description' => 'Страница ответа, начиная с 1'],
                    'limit'   => ['type' => 'integer', 'description' => 'Сколько строк отдать: не больше '.self::PAGE_LIMIT],
                    'subfolders' => ['type' => 'boolean', 'description' => '1 - искать и в подразделах'],
                    'preview' => ['type' => 'boolean', 'description' => '1 - включить черновики; работает там, где есть право писать'],
                ],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function materials(array $args): array
    {
        $params = self::only($args, ['q', 'catalog', 'type', 'page', 'subfolders', 'preview']);
        $params['items_per_page'] = self::limit($args['limit'] ?? null);

        $answer = $this->api->call(MaterialController::class, 'list', $params);

        if (!self::succeeded($answer)) {
            return self::answered($answer);
        }

        $items = array_map([self::class, 'material'], $answer['body']['data'] ?? []);

        return self::result([
            'total' => $answer['body']['total'] ?? count($items),
            'page'  => $answer['body']['page'] ?? 1,
            'found' => count($items),
            'materials' => $items,
            'next'  => count($items) >= (int)($answer['body']['items_per_page'] ?? 0)
                ? (int)($answer['body']['page'] ?? 1) + 1
                : null,
        ]);
    }

    /**
     * Материал в ответе: чем его назвать и куда он ведёт.
     *
     * @param array $m
     * @return array
     */
    public static function material(array $m): array
    {
        $id = (int)($m['id'] ?? 0);

        return array_filter([
            'id'          => $id,
            'alias'       => (string)($m['alias'] ?? ''),
            'name'        => (string)($m['name'] ?? ''),
            'type'        => $m['type'] ?? null,
            'published'   => $m['published'] ?? null,
            'url'         => $m['url'] ?? null,
            'preview_url' => $m['preview_url'] ?? null,
            // ссылка в админке ведётся от раздела, в котором материал лежит сейчас
            'bo_url'      => self::boUrl((string)($m['catalog']['tree_path'] ?? ''), $id ?: null),
            'dat'         => $m['dat'] ?? null,
            'catalog'     => isset($m['catalog'])
                ? array_filter([
                    'id'    => (int)($m['catalog']['id'] ?? 0),
                    'alias' => (string)($m['catalog']['alias'] ?? ''),
                    'name'  => (string)($m['catalog']['name'] ?? ''),
                    'url'   => $m['catalog']['url'] ?? null,
                ], static fn($v) => $v !== null && $v !== '' && $v !== 0)
                : null,
        ], static fn($v) => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * @return array<string,mixed>
     */
    private function materialTool(): array
    {
        return [
            'name'        => 'get_material',
            'title'       => 'Материал с полями',
            'description' => 'Описание материала и значения его полей - то, что правят через update_material. '
                . 'Данные сайта не меняет.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id'   => ['type' => 'integer', 'description' => 'Номер материала'],
                    'type' => ['type' => 'string', 'description' => self::TYPE_HINT],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function materialArg(array $args): array
    {
        if (empty($args['id'])) {
            return self::failure('Нужно указать id материала');
        }

        $answer = $this->api->call(MaterialController::class, 'get', self::only($args, ['id', 'type']));

        return self::answered($answer, static function (array $body): array {
            $data = $body['data'] ?? [];

            return [
                'material' => self::trimMaterial($data),
                'fields'   => $data['fields'] ?? [],
            ];
        });
    }

    /**
     * Описание материала вместе со значениями полей.
     *
     * @param array $data
     * @return array
     */
    public static function trimMaterial(array $data): array
    {
        $short = self::material($data);
        $short['full_url'] = $data['full_url'] ?? null;
        $short['dat_update'] = $data['dat_update'] ?? null;

        return array_filter($short, static fn($v) => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * @return array<string,mixed>
     */
    private function createTool(): array
    {
        return [
            'name'        => 'create_material',
            'title'       => 'Создать материал',
            'description' => 'Создаёт материал в разделе. Значения полей берут из get_site_schema: '
                . 'пишутся только поля с writable=true, обязательные поля схема помечает required. '
                . 'С dry_run=1 отвечает списком изменений и ничего не пишет. '
                . 'Материал публикуют сразу; publish=0 создаёт черновик с preview_url.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'catalog' => ['type' => ['string', 'integer'], 'description' => self::CATALOG_HINT],
                    'type'    => ['type' => 'string', 'description' => self::TYPE_HINT],
                    'fields'  => [
                        'type'        => 'object',
                        'description' => 'Значения полей: name, alias, text, short и поля из схемы типа. '
                            . 'Служебные поля (dat, type, idcat, autor) не принимают.',
                        'additionalProperties' => true,
                    ],
                    'publish' => ['type' => 'integer', 'enum' => [0, 1], 'description' => '0 - создать черновик'],
                    'dry_run' => ['type' => 'boolean', 'description' => '1 - только показать изменения'],
                ],
                'required' => ['catalog', 'fields'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function updateTool(): array
    {
        return [
            'name'        => 'update_material',
            'title'       => 'Править материал',
            'description' => 'Меняет поля материала. Присылают только то, что правят: остальные значения '
                . 'остаются как были. С dry_run=1 отвечает парой «было -> станет». '
                . 'Каталог переносит материал в другой раздел.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id'      => ['type' => 'integer', 'description' => 'Номер материала'],
                    'catalog' => ['type' => ['string', 'integer'], 'description' => 'Раздел, куда перенести материал: id или путь от корня ("default/news").'],
                    'type'    => ['type' => 'string', 'description' => self::TYPE_HINT],
                    'fields'  => [
                        'type'        => 'object',
                        'description' => 'Поля, которые меняют, и их новые значения',
                        'additionalProperties' => true,
                    ],
                    'publish' => ['type' => 'integer', 'enum' => [0, 1], 'description' => '1 - опубликовать, 0 - снять с публикации'],
                    'dry_run' => ['type' => 'boolean', 'description' => '1 - только показать изменения'],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function copyTool(): array
    {
        return [
            'name'        => 'copy_material',
            'title'       => 'Скопировать материал',
            'description' => 'Создаёт в разделе копию материала: названия, тексты и связи переходят вместе с ним. '
                . 'Занятый alias дополняется "_copy", а публикация копии наследуется от оригинала. '
                . 'С dry_run=1 отвечает парой «было -> станет» и ничего не пишет.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id'      => ['type' => 'integer', 'description' => 'Номер материала, который копируют'],
                    'catalog' => ['type' => ['string', 'integer'], 'description' => 'Раздел, где появится копия: id или путь от корня ("default/news").'],
                    'type'    => ['type' => 'string', 'description' => self::TYPE_HINT],
                    'dry_run' => ['type' => 'boolean', 'description' => '1 - только показать изменения'],
                ],
                'required' => ['id', 'catalog'],
                'additionalProperties' => false,
            ],
            // каждый вызов создаёт ещё одну копию, поэтому повторить его тем же
            // результатом не получится
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false],
        ];
    }

    /**
     * Создание и правка идут одним шагом: поля кладут в запрос рядом со служебными параметрами.
     *
     * @param array $args
     * @param string $action "create" или "update"
     * @return array
     */
    private function write(array $args, string $action): array
    {
        $fields = isset($args['fields']) && is_array($args['fields']) ? $args['fields'] : [];

        if ($action === 'update' && empty($args['id'])) {
            return self::failure('Нужно указать id материала');
        }

        if ($action === 'create' && empty($args['catalog'])) {
            return self::failure('Нужно указать catalog: id раздела или путь от корня');
        }

        if ($action === 'create' && $fields === []) {
            return self::failure('Нужно хотя бы одно поле в params fields');
        }

        // правку допускают без полей: публикация и перенос material меняют только
        // служебные параметры, и агенту не нужно подставлять для этого name
        if ($action === 'update' && $fields === [] && !isset($args['publish']) && empty($args['catalog'])) {
            return self::failure('Нужно указать fields, publish или catalog: править без изменений нечего');
        }

        // служебные параметры важнее поля с тем же именем: type у API выбирает тип
        // материалов, а не поле "Тип публикации", которое ведёт ядро
        $params = array_merge($fields, self::only($args, ['catalog', 'type', 'id', 'publish', 'dry_run']));

        $answer = $this->api->call(MaterialController::class, $action, $params);

        return self::answered($answer, static function (array $body): array {
            $out = array_filter([
                'success' => $body['success'] ?? true,
                'dry_run' => $body['dry_run'] ?? null,
                'message' => $body['message'] ?? null,
                'material' => isset($body['data']) ? self::trimMaterial($body['data']) : null,
                'fields'  => $body['data']['fields'] ?? null,
                'changes' => $body['changes'] ?? null,
                'catalog' => $body['catalog'] ?? null,
                'deleted' => $body['deleted'] ?? null,
            ], static fn($v) => $v !== null && $v !== []);

            return $out;
        });
    }

    /**
     * Копию делает то же действие API, что и кнопка back office: Material::copy() со
     * своими правами на раздел и записью в журнал.
     *
     * @param array $args
     * @return array
     */
    private function copyMaterial(array $args): array
    {
        if (empty($args['id'])) {
            return self::failure('Нужно указать id материала');
        }

        if (empty($args['catalog'])) {
            return self::failure('Нужно указать catalog: id раздела или путь от корня');
        }

        $answer = $this->api->call(
            MaterialController::class, 'copy', self::only($args, ['id', 'catalog', 'type', 'dry_run'])
        );

        return self::answered($answer, static function (array $body): array {
            return array_filter([
                'success'  => $body['success'] ?? true,
                'dry_run'  => $body['dry_run'] ?? null,
                'message'  => $body['message'] ?? null,
                'material' => isset($body['data']) ? self::trimMaterial($body['data']) : null,
                'changes'  => $body['changes'] ?? null,
                'catalog'  => $body['catalog'] ?? null,
            ], static fn($v) => $v !== null && $v !== []);
        });
    }

    // -------------------------------------------------------------- виджеты

    /**
     * @return array<string,mixed>
     */
    private function widgetDocsTool(): array
    {
        return [
            'name'        => 'get_widget_docs',
            'title'       => 'Документация виджетов',
            'description' => 'Виджеты сайта: как их вызывают в PHP и Twig, какие параметры принимают и какие '
                . 'шаблоны у них есть. Без name перечисляет все виджеты коротко. Данные сайта не меняет.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => 'Имя виджета, например "List" или "Breadcrumbs"'],
                ],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function widgetDocs(array $args): array
    {
        $widgets = self::manifest('widgets.json', 'widgets');

        if (!$widgets) {
            return self::failure('Описание виджетов на сервере не найдено: manifests/widgets.json');
        }

        $found = [];
        foreach ($widgets as $widget) {
            $found[(string)($widget['name'] ?? '')] = self::widget($widget);
        }

        $name = isset($args['name']) ? (string)$args['name'] : '';

        if ($name === '') {
            return self::result([
                'total'   => count($found),
                'widgets' => array_values($found),
            ]);
        }

        if (isset($found[$name])) {
            return self::result($found[$name]);
        }

        // плагины регистрируют виджеты в процессе, и в манифесте их может не быть
        $live = self::liveWidget($name);
        if ($live) {
            return self::result($live);
        }

        return self::failure(
            'Виджет "'.$name.'" не зарегистрирован на сайте',
            ['name' => 'Есть: '.implode(', ', array_slice(array_keys($found), 0, 20))]
        );
    }

    /**
     * Виджет в описании: как позвать и что передать.
     *
     * @param array $widget
     * @return array
     */
    private static function widget(array $widget): array
    {
        return array_filter([
            'name'       => (string)($widget['name'] ?? ''),
            'title'      => $widget['title'] ?? null,
            'class'      => $widget['class'] ?? null,
            'placeable'  => $widget['placeable'] ?? null,
            'templates'  => $widget['templates'] ?? null,
            'call'       => $widget['call'] ?? null,
            'params'     => $widget['params'] ?? null,
        ], static fn($v) => $v !== null && $v !== []);
    }

    /**
     * Виджет, которого нет в манифесте: берут имя и класс из реестра приложения.
     *
     * @param string $name
     * @return array
     */
    private static function liveWidget(string $name): array
    {
        try {
            $registered = Application::getInstance()->getRegisteredWidgets();
        }
        catch (\Throwable $e) {
            return [];
        }

        if (!isset($registered[$name])) {
            return [];
        }

        return array_filter([
            'name'      => $name,
            'title'     => $registered[$name]['describ'] ?? null,
            'class'     => $registered[$name]['class'] ?? null,
            'placeable' => empty($registered[$name]['not_placeable']),
            'about'     => 'Виджет зарегистрирован плагином, описания параметров в манифесте нет',
        ], static fn($v) => $v !== null && $v !== '');
    }

    /**
     * @return array<string,mixed>
     */
    private function renderTool(): array
    {
        return [
            'name'        => 'render_widget',
            'title'       => 'Отрисовать виджет',
            'description' => 'Вызывает виджет тем же кодом, что шаблон сайта, и возвращает его HTML. '
                . 'Помогает проверить, как выглядит правка. Данные сайта не меняет.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'name'   => ['type' => 'string', 'description' => 'Имя виджета из get_widget_docs'],
                    'params' => [
                        'type'        => 'object',
                        'description' => 'Параметры виджета, например {"catalog":"news","count":5,"template":"default.twig"}',
                        'additionalProperties' => true,
                    ],
                ],
                'required' => ['name'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function renderWidget(array $args): array
    {
        $name = (string)($args['name'] ?? '');

        if ($name === '') {
            return self::failure('Нужно указать name виджета');
        }

        $params = isset($args['params']) && is_array($args['params']) ? $args['params'] : [];

        try {
            $widget = Application::getInstance()->getWidget($name, $params);
            $html = (string)$widget->getHtml();
        }
        catch (\Throwable $e) {
            return self::failure('Виджет "'.$name.'" не отрисовался: '.$e->getMessage());
        }

        $truncated = strlen($html) > self::HTML_LIMIT;

        return [
            'content' => [[
                'type' => 'text',
                'text' => $truncated ? substr($html, 0, self::HTML_LIMIT)."\n<!-- обрезано -->" : $html,
            ]],
            'structuredContent' => [
                'name'      => $name,
                'class'     => get_class($widget),
                'params'    => $params,
                'length'    => strlen($html),
                'truncated' => $truncated,
            ],
            'isError' => false,
        ];
    }

    // ------------------------------------------------------------ общее

    /**
     * Формы результата: структурированный JSON и тот же текст для клиента,
     * который читает только content.
     *
     * @param array $body
     * @return array
     */
    public static function result(array $body): array
    {
        return [
            'content' => [[
                'type' => 'text',
                'text' => self::json($body),
            ]],
            'structuredContent' => $body,
            'isError' => false,
        ];
    }

    /**
     * Инструмент не справился: код ответа остаётся 200, а модель видит isError и правку.
     *
     * @param string $message
     * @param array<string,string> $errors поле => сообщение
     * @return array
     */
    public static function failure(string $message, array $errors = []): array
    {
        $body = array_filter([
            'success' => false,
            'error'   => $message,
            'errors'  => $errors ?: null,
        ], static fn($v) => $v !== null && $v !== []);

        return [
            'content' => [[
                'type' => 'text',
                'text' => self::json($body),
            ]],
            'structuredContent' => $body,
            'isError' => true,
        ];
    }

    /**
     * Прошёл ли запрос контроллера API.
     *
     * @param array $answer
     * @return bool
     */
    public static function succeeded(array $answer): bool
    {
        $body = $answer['body'] ?? [];

        return (int)($answer['status'] ?? 0) < 400 && ($body['success'] ?? true) !== false;
    }

    /**
     * Ответ контроллера -> результат инструмента.
     *
     * @param array $answer
     * @param callable|null $transform как сократить тело успеха
     * @return array
     */
    public static function answered(array $answer, ?callable $transform = null): array
    {
        $body = $answer['body'] ?? [];

        if (!self::succeeded($answer)) {
            $errors = isset($body['errors']) && is_array($body['errors']) ? $body['errors'] : [];

            return self::failure(
                (string)($body['error']['message'] ?? $body['message'] ?? 'Запрос не прошёл (HTTP '.(int)($answer['status'] ?? 0).')'),
                $errors
            );
        }

        return self::result($transform ? $transform($body) : $body);
    }

    /**
     * Только названные аргументы, и только те, что прислали.
     *
     * @param array $args
     * @param string[] $names
     * @return array
     */
    public static function only(array $args, array $names): array
    {
        $params = [];

        foreach ($names as $name) {
            if (isset($args[$name]) && $args[$name] !== '') {
                $params[$name] = $args[$name];
            }
        }

        return $params;
    }

    /**
     * Сколько строк отдать: не меньше одной и не больше общей границы.
     *
     * @param mixed $limit
     * @return int
     */
    public static function limit($limit): int
    {
        $items = (int)$limit;

        if ($items < 1) {
            $items = 20;
        }

        return min($items, self::PAGE_LIMIT);
    }

    /**
     * Манифест из поставленного с CMS описания: events.json, widgets.json.
     *
     * @param string $file
     * @param string $key
     * @return array
     */
    public static function manifest(string $file, string $key): array
    {
        $path = dirname(__DIR__, 5) . '/manifests/' . $file;

        if (!is_file($path)) {
            return [];
        }

        $manifest = json_decode((string)file_get_contents($path), true);

        return is_array($manifest) && isset($manifest[$key]) && is_array($manifest[$key]) ? $manifest[$key] : [];
    }

    /**
     * @param array $body
     * @return string
     */
    public static function json(array $body): string
    {
        return (string)json_encode(
            $body,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /** Подсказка про раздел в описаниях инструментов */
    private const CATALOG_HINT = 'Раздел: id или путь от корня ("default/news", как в адресе сайта).';

    /** Подсказка про тип материалов в описаниях инструментов */
    private const TYPE_HINT = 'Тип материалов из get_site_schema. По умолчанию "materials".';
}
