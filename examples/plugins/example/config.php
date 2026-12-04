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
