<?php
/**
 * Подключение примера плагина.
 *
 * Файл включает Cetera\Application::initPlugins() для каждого включённого плагина, поэтому
 * код работает в методе приложения и обращается к нему через $this. Отсюда видят и фронт-офис,
 * и админка, и скрипты вроде cms/cron.php, - поэтому всё, что касается интерфейса,
 * проверяют через getBo(): вне админки объекта BackOffice нет.
 *
 * Здесь нет namespace и use: файл читают как обычный include.
 */

$t = $this->getTranslator();

// --------------------------------------------------------------------- виджет
// Класс виджета лежит в classes/Example/Widgets/Quotes.php: initPlugins() подключает к
// автозагрузке префикс <Имя плагина> из каталога classes/, для «example» это Example\.
// Шаблоны виджета - в widgets/quotes/, их добавляет к пространству @widget тот же initPlugins().
//
// 'ui' - класс интерфейса настройки виджета в админке; без него панель виджетов берёт
// Cetera.widget.<Name> и показывает только заголовок.
$this->registerWidget([
    'name'    => 'Quotes',
    'class'   => '\Example\Widgets\Quotes',
    'describ' => $t->_('Цитаты'),
    'icon'    => '/plugins/example/images/icon.svg',
    'ui'      => 'Plugin.example.Widgets.Quotes',
]);

// ------------------------------------------------------------------ админка
// getBo() возвращает null вне админки: проверка бережёт фронт-офис от лишних скриптов.
$bo = $this->getBo();
if ($bo) {
    // Путь считают от каталога плагина, а классы ExtJS ищут по Config.extLoaderPath:
    // Plugin.example -> /plugins/example/ext. Внутри каталога ext имя класса повторяет
    // путь к файлу: Plugin.example.model.Quote -> ext/model/Quote.js.
    // Модель и окно таблица использует через requires, но подключают их здесь: админка
    // создаёт классы сразу, как только открывают вкладку, и ждать загрузки скрипта не будет.
    $bo->addScript('ext/model/Quote.js');
    $bo->addScript('ext/QuoteEdit.js');
    $bo->addScript('ext/Quotes.js');
    // панель настройки виджета: её имя стоит в registerWidget как ui
    $bo->addScript('ext/Widgets/Quotes.js');

    $bo->addModule([
        'id'       => 'example_quotes',
        'position' => MENU_SITE,
        'name'     => $t->_('Цитаты (пример)'),
        'icon'     => 'images/icon.svg',
        'iconCls'  => 'x-fa fa-quote-left',
        'class'    => 'Plugin.example.Quotes',
    ]);
}

// --------------------------------------------------------------- MCP-сервер
// Инструмент появляется в списке POST /mcp tools/list, когда плагин включён. Имя обязано
// начинаться с имени плагина: иначе два плагина спорят за одно имя. Контент сайта правят
// мостом $api - тогда остаются права на раздел, проверка по схеме типа и журнал аудита.
// Свои таблицы плагин читает напрямую: их контроллеры API не знают.
$this->registerMcpTool([
    'name'        => 'example_quotes',
    'title'       => $t->_('Цитаты'),
    'description' => $t->_('Активные цитаты из таблицы плагина: текст, автор и порядок вывода. '
        . 'Данные сайта не меняет.'),
    'inputSchema' => [
        'type'       => 'object',
        'properties' => [
            'limit' => [
                'type'        => 'integer',
                'description' => $t->_('Сколько цитат отдать: по умолчанию 5, не больше 50'),
            ],
        ],
        'additionalProperties' => false,
    ],
    'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true],
], static function (array $args) {
    $limit = min(50, max(1, (int)($args['limit'] ?? 5)));

    $rows = \Cetera\Application::getInstance()->getConn()->fetchAll(
        'SELECT id, quote, author, tag FROM example_quotes WHERE active = 1 ORDER BY tag, id LIMIT ' . $limit
    );

    return \Cetera\Mcp\Tools::result([
        'total'   => count($rows),
        'quotes'  => $rows,
    ]);
});

// ------------------------------------------------------- сущность модуля
// Цитата живёт в своей таблице и материалом не является: ни схемы типов, ни контроллеров
// материалов у неё нет, и ядро по ней не ответит ни на один вопрос редактора. Реестр
// сущностей спрашивает именно их - как такую запись называет человек (search.fields), в
// каких состояниях она бывает (states) и как выглядит ссылка на неё в админке (link).
// По описанию ядро само добавляет общую команду find_entities: одной на все модули, ищет
// она этим обработчиком, а id строки подставляет в шаблон ссылки.
//
// Адрес карточки собирает модуль. Старая админка разбирает из ссылки только свои токены, и
// #modules: открывает вкладку таблицы; остаток - quote:<номер> - читает её же экран
// ext/Quotes.js, который грузится до сборки интерфейса. Ядро про цитаты не знает ничего,
// и править его ради ссылки не нужно.
$quoteLink = '/cms/index.php#modules:example_quotes$quote:{id}';

/** Как назвать цитату в списке найденного: автора может не быть, тогда виден только текст */
$quoteTitle = static function (array $row): string {
    $text = mb_strlen((string)$row['quote']) > 60 ? rtrim(mb_substr((string)$row['quote'], 0, 60)) . '…' : (string)$row['quote'];

    return trim((string)$row['author']) !== '' ? $row['author'] . ' - ' . $text : $text;
};

$this->registerMcpEntity([
    'name'        => 'example_quote',
    'title'       => $t->_('Цитата'),
    'description' => $t->_('Цитата плагина: текст, автор и видимость на сайте. Среди материалов её нет.'),
    'search'      => [
        // поля называет человек, а не колонка таблицы: по ним модель понимает, что спросить у редактора
        'fields'  => [$t->_('автор'), $t->_('текст'), $t->_('номер')],
        'example' => $t->_('Алан Кей'),
    ],
    'states'      => [1 => $t->_('активна'), 0 => $t->_('скрыта')],
    'link'        => $quoteLink,
], static function (array $args) use ($quoteTitle) {
    $query  = trim((string)($args['query'] ?? ''));
    $limit  = \Cetera\Mcp\Tools::limit($args['limit'] ?? null);
    $like   = '%' . addcslashes($query, '%_\\') . '%';
    $where  = 'author LIKE ? OR quote LIKE ?';
    $params = [$like, $like];

    // номер добавляют точным совпадением: редактор называет его, когда цитату уже видел на экране
    if (ctype_digit($query)) {
        $where .= ' OR id = ?';
        $params[] = $query;
    }

    // ищут и по скрытым цитатам: их как раз и приходят править
    $rows = \Cetera\Application::getInstance()->getConn()->fetchAll(
        'SELECT id, quote, author, active FROM example_quotes WHERE ' . $where . ' ORDER BY tag, id LIMIT ' . $limit,
        $params
    );

    // id обязателен: по нему ядро строит link, а state сверяют с states описания
    return array_map(static fn(array $row): array => [
        'id'     => (int)$row['id'],
        'title'  => $quoteTitle($row),
        'author' => (string)$row['author'],
        'state'  => (int)$row['active'],
    ], $rows);
});

// --------------------------------------------------- записывающая команда
// Команду, которая меняет данные, ассистент сначала прогоняет с dry_run=1 и показывает
// редактору: список изменений парами «было -> станет» и найденную запись со ссылкой. Сухой
// прогон затевает ядро, но описывает изменения модуль сам - своей таблицы ядро не знает.
// Найденной записью считают ключ items: его отдаёт find_entities, и по нему вкладка
// показывает, какую цитату правят. Ни одной правки в ядре для этого не нужно.
$this->registerMcpTool([
    'name'        => 'example_quote_activate',
    'title'       => $t->_('Показать или скрыть цитату'),
    'description' => $t->_('Делает цитату плагина видимой на сайте (active=1) либо скрывает её (active=0). '
        . 'Номер берут из find_entities. С dry_run=1 отвечает парой «было -> станет» и ничего не пишет.'),
    'inputSchema' => [
        'type'       => 'object',
        'properties' => [
            'id'      => ['type' => 'integer', 'description' => $t->_('Номер цитаты из find_entities')],
            'active'  => [
                'type'        => 'integer',
                'enum'        => [0, 1],
                'description' => $t->_('1 - цитата видна на сайте, 0 - скрыта'),
            ],
            'dry_run' => ['type' => 'boolean', 'description' => $t->_('1 - только показать изменения')],
        ],
        'required' => ['id', 'active'],
        'additionalProperties' => false,
    ],
    // readOnlyHint=false - по этой метке ассистент и ждёт подтверждения перед записью
    'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true],
], static function (array $args) use ($t, $quoteLink, $quoteTitle) {
    $id   = (int)($args['id'] ?? 0);
    $want = (int)($args['active'] ?? -1);

    if ($id < 1) {
        return \Cetera\Mcp\Tools::failure($t->_('Нужно указать id цитаты'),
            ['id' => $t->_('номер берут из find_entities')]);
    }

    if ($want !== 0 && $want !== 1) {
        return \Cetera\Mcp\Tools::failure($t->_('active ждёт 0 или 1'),
            ['active' => $t->_('1 - показать цитату, 0 - скрыть')]);
    }

    $connection = \Cetera\Application::getInstance()->getConn();
    $rows       = $connection->fetchAll('SELECT id, quote, author, active FROM example_quotes WHERE id = ?', [$id]);

    if (!$rows) {
        return \Cetera\Mcp\Tools::failure(sprintf($t->_('Цитаты %s в таблице плагина нет'), $id),
            ['id' => $t->_('её нужно сначала найти командой find_entities')]);
    }

    $row   = $rows[0];
    $was   = (int)$row['active'];
    $state = static fn(int $v): string => $v ? $t->_('активна') : $t->_('скрыта');

    // field - колонка таблицы, title - как поле видно в форме цитаты
    $changes = [[
        'field' => 'active',
        'title' => $t->_('Активна'),
        'from'  => $state($was),
        'to'    => $state($want),
    ]];

    $items = [[
        'id'    => $id,
        'title' => $quoteTitle($row),
        'state' => $want,
        'link'  => str_replace('{id}', (string)$id, $quoteLink),
    ]];

    if (!empty($args['dry_run'])) {
        return \Cetera\Mcp\Tools::result([
            'dry_run' => true,
            'message' => $t->_('Это предпросмотр (dry_run): цитату ещё не изменили'),
            'changes' => $changes,
            'items'   => $items,
        ]);
    }

    if ($was === $want) {
        return \Cetera\Mcp\Tools::result([
            'message' => sprintf($t->_('Цитата уже %s: менять нечего'), $state($want)),
            'items'   => $items,
        ]);
    }

    // свою таблицу модуль правит напрямую: контроллеров API у неё нет. Кто имеет право
    // позвать команду, решает тот, кто её исполняет, - /mcp требует токен API, вкладка
    // «Добро пожаловать» работает сеансом пользователя админки.
    $connection->update('example_quotes', ['active' => $want], ['id' => $id]);

    return \Cetera\Mcp\Tools::result([
        'message' => $want ? $t->_('Цитата снова видна на сайте') : $t->_('Цитата скрыта: на сайте её не видно'),
        'changes' => $changes,
        'items'   => $items,
    ]);
});
