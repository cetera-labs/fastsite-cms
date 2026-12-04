<?php
/**
 * Bootstrap темы: выполняется до страницы, один раз на запрос.
 *
 * Файл подключает cms/fo.php перед обработкой маршрута, когда сервер и раздел уже найдены.
 * Здесь объявляют переменные для всех php-страниц темы, подключают стили и скрипты сайта,
 * регистрируют свои функции и фильтры Twig.
 *
 * Переменные bootstrap видят страницы темы: их подключают в том же пространстве имён.
 */

// Классы темы автозагружаются из classes/ без префикса, поэтому имя Example\Greeting
// здесь ищут прямо в этом каталоге.

$a = Cetera\Application::getInstance();

// Сервер
$s = $a->getServer();

// Активный раздел
$c = $a->getCatalog();

$twig = $a->getTwig();

// Глобальные переменные шаблонов. application, t, s и layout добавляет само getTwig().
$twig->addGlobal('server', $s);
$twig->addGlobal('catalog', $c);

// Свои функции Twig: имя в шаблоне -> вызов класса темы. Фильтры регистрируют так же,
// через \Twig\TwigFilter.
$twig->addFunction(new \Twig\TwigFunction(
    'example_greeting',
    static function () use ($s) {
        return Example\Greeting::text($s->name);
    }
));

// Ресурсы темы лежат рядом с её шаблонами: путь берут из URL-каталога темы, THEME_DIR.
$a->addCSS('/' . THEME_DIR . '/example/css/style.css');
