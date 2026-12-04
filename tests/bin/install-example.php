<?php
/**
 * Ставит и снимает эталонные примеры из examples/ на dev-сайте.
 *
 * Использование: php tests/bin/install-example.php install|cleanup
 * Запускает tests/Smoke/ExamplesTest.php. Проверки идут в отдельном процессе: приложение
 * запоминает найденное в статике, и после удаления примера Cetera\Plugin::enum() и
 * Cetera\Application::getTwig() в основном процессе PHPUnit остались бы с путями примера.
 * Скрипт грузит заново найденные каталоги и перестроенный шаблонизатор.
 *
 * Установка повторяет Cetera\Plugin::install() и активацию темы в админке, но без скачивания
 * с Marketplace: файлы берутся из репозитория.
 */

$mode = $argv[1] ?? '';
$site = getenv('CMS_TEST_SITE') ?: '/var/www/site';
$repo = dirname(__DIR__, 2);

$plugin_src = $repo . '/examples/plugins/example';
$theme_src = $repo . '/examples/themes/example';
$plugin_dir = $site . '/www/plugins/example';
$theme_dir = $site . '/www/themes/example';

/** Текст первой цитаты: им проверяют, что данные и шаблон дошли до страницы */
const SEED_QUOTE = 'Лучший способ предсказать будущее';

$_SERVER['DOCUMENT_ROOT'] = $site . '/www';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require_once $site . '/www/cms/include/common.php';

restore_error_handler();
restore_exception_handler();
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

$failures = [];

/** Печатает проверку и копит неудачные: по ним скрипт выходит с единицей */
$check = static function (string $what, bool $ok) use (&$failures): void {
    if ($ok) {
        echo "OK   {$what}\n";
        return;
    }
    $failures[] = $what;
    echo "FAIL {$what}\n";
};

/** Копирует каталог рекурсивно, сохраняя структуру подкаталогов */
function copy_dir(string $from, string $to): void
{
    if (!is_dir($to)) {
        mkdir($to, 0777, true);
    }
    $items = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($items as $item) {
        $target = $to . DIRECTORY_SEPARATOR . $items->getSubPathname();
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0777, true);
            }
            continue;
        }
        copy($item->getPathname(), $target);
    }
}

/** Сбрасывает кэш объектов разделов: в нём лежит и сервер с его templateDir */
function clean_catalog_cache(): void
{
    foreach (\Cetera\Server::enum() as $server) {
        (new \Cetera\Cache\Tag\CatalogID($server->id))->clean();
    }
    (new \Cetera\Cache\Tag\CatalogID(0))->clean();
}

$a = \Cetera\Application::getInstance();
$a->connectDb();
$conn = $a->getConn();

if ($mode === 'cleanup') {
    // Schema строит список модулей по каталогу плагина, поэтому таблицы снимают до удаления файлов.
    try {
        (new \Cetera\Schema())->dropSchema('plugin_example');
    } catch (\Throwable $e) {
        echo "FAIL dropSchema('plugin_example'): {$e->getMessage()}\n";
    }
    // Лишняя таблица роняет сверку БД со схемой, поэтому убирают её и без схемы.
    $conn->executeQuery('DROP TABLE IF EXISTS example_quotes');

    // Тему возвращает, даже если тест упал между активацией и восстановлением: иначе сайт
    // остался бы на удалённом каталоге.
    $conn->executeQuery("UPDATE dir_data SET templateDir='" . THEME_DIR . '/' . THEME_DEFAULT_DIR
        . "' WHERE templateDir='" . THEME_DIR . "/example'");

    \Cetera\Util::delTree($plugin_dir);
    \Cetera\Util::delTree($theme_dir);
    clean_catalog_cache();

    $left = (int)$conn->fetchColumn("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'example_quotes'")
        + (int)is_dir($plugin_dir) + (int)is_dir($theme_dir);
    echo $left ? "FAIL после уборки остались следы: {$left}\n" : "OK   пример снят\n";
    echo "DONE\n";
    exit($left ? 1 : 0);
}

if ($mode !== 'install') {
    echo "FAIL неизвестный режим '{$mode}': нужен install или cleanup\n";
    exit(2);
}

// Прошлый упавший прогон не должен мешать этому.
\Cetera\Util::delTree($plugin_dir);
\Cetera\Util::delTree($theme_dir);
$conn->executeQuery('DROP TABLE IF EXISTS example_quotes');

foreach ([$plugin_dir, $theme_dir] as $dir) {
    if (!is_dir(dirname($dir))) {
        mkdir(dirname($dir), 0777, true);
    }
}
copy_dir($plugin_src, $plugin_dir);
copy_dir($theme_src, $theme_dir);

$check('файлы плагина скопированы', file_exists($plugin_dir . '/info.json') && file_exists($plugin_dir . '/config.php'));
$check('файлы темы скопированы', file_exists($theme_dir . '/info.json') && file_exists($theme_dir . '/bootstrap.php'));

// Модуль БД плагина называют по имени каталога: plugin_example. Файл схемы Schema берёт сам
// из каталога плагина, если в info.json нет ключа schema: это schema.xml.
$schema = new \Cetera\Schema();
$check('схема плагина найдена', isset($schema->schemas['plugin_example']['schema']));
$schema->fixSchema('plugin_example');
$check('таблица example_quotes создана', (bool)$conn->fetchColumn(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'example_quotes'"
));

// Заполнение таблиц: этот же файл вызывает Plugin::install() после fixSchema().
include $plugin_dir . '/install.php';
$check('install.php заполнил цитаты', (int)$conn->fetchColumn('SELECT COUNT(*) FROM example_quotes') === 3);

// config.php плагина работает в двух режимах: админка добавляет скрипты и модули только
// когда объект BackOffice создан, поэтому для проверки его поднимают заранее.
$a->initBo();
$a->initPlugins();

$plugin = \Cetera\Plugin::find('example');
$check('плагин найден и включён', $plugin && $plugin->isEnabled());

$widgets = $a->getRegisteredWidgets();
$check(
    'виджет Quotes зарегистрирован своим классом',
    ($widgets['Quotes']['class'] ?? null) === '\Example\Widgets\Quotes'
);

$html = (string)$a->getWidget('Quotes', ['limit' => 2])->getHtml();
$check(
    'виджет вывел цитаты по шаблону плагина',
    str_contains($html, SEED_QUOTE) && str_contains($html, 'x-cetera-widget quotes')
);

$tools = \Cetera\Mcp\Tools::registered();
$check('реестр MCP принял инструмент', ($tools['example_quotes'] ?? null) === 'example');

$modules = $a->getBo()->getModules();
$check(
    'модуль админки добавлен с путём плагина',
    ($modules['example_quotes']['class'] ?? null) === 'Plugin.example.Quotes'
        && ($modules['example_quotes']['path'] ?? null) === '/plugins/example'
);

$scripts = $a->getBo()->getScripts();
$check(
    'скрипты ExtJS подключены',
    in_array('/plugins/example/ext/model/Quote.js', $scripts, true)
        && in_array('/plugins/example/ext/Quotes.js', $scripts, true)
        && in_array('/plugins/example/ext/Widgets/Quotes.js', $scripts, true)
);

// Класс темы подключают к автозагрузке тем же префиксом, что и классы плагина.
$check('класс темы находится через автозагрузку', class_exists('Example\\Greeting'));

// Шаблоны плагина и темы попадают в одно пространство @widget, где тема старше.
$loader = $a->getTwig()->getLoader();
$check(
    'шаблоны виджета доступны Twig',
    $loader->exists('@widget/quotes/default.twig') && $loader->exists('@widget/quotes/compact.twig')
);

if ($failures) {
    echo 'НЕУДАЧА: ' . implode('; ', $failures) . "\n";
    echo "DONE\n";
    exit(1);
}

echo "DONE\n";
exit(0);
