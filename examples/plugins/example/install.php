<?php
/**
 * Действия после установки (обновления) примера плагина.
 *
 * Файл включает Plugin::install() сразу после fixSchema('plugin_example'). Код читают как
 * include внутри статического метода, поэтому здесь нет $this - приложение берут через
 * Application::getInstance(). Таблиц к этому моменту уже созданы схемой schema.xml.
 *
 * Install запускают повторно при обновлении плагина, поэтому заполнение данных проверяют,
 * не затирая то, что добавил редактор сайта.
 */

use Cetera\Application;
use Cetera\Util;

$a = Application::getInstance();
$connection = $a->getConn();

$existing = (int)$connection->fetchColumn('SELECT COUNT(*) FROM example_quotes');

if (!$existing) {
    $demo = [
        ['quote' => 'Лучший способ предсказать будущее — изобрести его.', 'author' => 'Алан Кей', 'tag' => 1],
        ['quote' => 'Сначала решите задачу, а потом напишите код.', 'author' => 'Джон Джонсон', 'tag' => 2],
        ['quote' => 'Программа — это то, что понимает компьютер, а не то, что написал программист.', 'author' => '', 'tag' => 3],
    ];

    foreach ($demo as $row) {
        $connection->insert('example_quotes', [
            'quote'  => $row['quote'],
            'author' => $row['author'],
            'active' => 1,
            'tag'    => $row['tag'],
        ]);
    }
}

// После изменения БД сбрасывают кэш страниц: иначе сайт отдаёт старый HTML.
Util::clearAllCache();

$a->debug(DEBUG_COMMON, 'Plugin example installed');
