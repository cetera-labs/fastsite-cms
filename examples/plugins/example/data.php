<?php
/**
 * Данные и сохранение цитат для таблицы админки.
 *
 * ExtJS-хранилище (ext/model/Quote.js) обращается сюда с action=create|update|destroy,
 * тело запроса - JSON с полями записи. Без action приходят все строки для чтения.
 *
 * Файл лежит в каталоге плагина, а в веб его отдаёт cms/include/plugin_call.php: он
 * подключает common.php, но не соединяется с БД и не проверяет права. Поэтому common_bo.php
 * подключают явно - он же и не пустит анонима. Путь собирают от констаны CMSROOT,
 * относительно каталога плагина файл не найти.
 */

include_once CMSROOT . 'include/common_bo.php';

$a = \Cetera\Application::getInstance();
$connection = $a->getDbConnection();

/** Поля, которые принимает форма: всё остальное из запроса отбрасывают */
$allowed = ['quote', 'author', 'active', 'tag'];

if (isset($_GET['action']))
{
    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) $data = array();

    $row = array();
    foreach ($allowed as $field) {
        if (!array_key_exists($field, $data)) continue;
        $row[$field] = in_array($field, ['active', 'tag']) ? (int)$data[$field] : trim((string)$data[$field]);
    }

    try
    {
        switch ($_GET['action'])
        {
            case 'create':
                $connection->insert('example_quotes', $row);
                $row['id'] = (int)$connection->lastInsertId();
                break;

            case 'update':
                $connection->update('example_quotes', $row, array('id' => (int)$data['id']));
                $row['id'] = (int)$data['id'];
                break;

            case 'destroy':
                $connection->delete('example_quotes', array('id' => (int)$data['id']));
                $row = array('id' => (int)$data['id']);
                break;
        }

        echo json_encode(array('success' => true, 'rows' => array($row)));
    }
    catch (\Exception $e)
    {
        // Ответ 200 с success=false: хранилище покажет сообщение, а страница админки не упадёт
        $a->debug(DEBUG_COMMON, 'example_quotes: ' . $e->getMessage());
        echo json_encode(array('success' => false, 'message' => $e->getMessage(), 'rows' => array()));
    }
}
else
{
    $rows = $connection->fetchAll('SELECT * FROM example_quotes ORDER BY tag, id');

    echo json_encode(array('success' => true, 'rows' => $rows));
}
