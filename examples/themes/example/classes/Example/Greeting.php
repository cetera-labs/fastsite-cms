<?php
/**
 * Класс темы: PHP-код, который нужен шаблонам.
 *
 * Каталог classes/ темы ставят в автозагрузку без префикса (cms/fo.php), поэтому
 * Example\Greeting ищут в classes/Example/Greeting.php: имя namespace повторяет путь
 * внутри classes/, как и у плагинов.
 *
 * Такие классы подключают страницы темы (default.php, quotes.php) и bootstrap.php, когда
 * регистрирует из них функции Twig. В шаблонах их вызывают через эти функции, а не напрямую:
 * тогда шаблон не зависит от имени класса.
 */

namespace Example;

class Greeting
{
    /**
     * Приветствие главной страницы.
     *
     * @param string|null $serverName название сервера из админки
     */
    public static function text($serverName = null)
    {
        if (!$serverName) return 'Добро пожаловать!';

        return 'Добро пожаловать на «' . $serverName . '»!';
    }
}
