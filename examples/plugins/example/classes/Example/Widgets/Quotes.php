<?php
/**
 * Виджет «Цитаты» примера плагина.
 *
 * Класс лежит в classes/Example/Widgets/Quotes.php: initPlugins() добавляет к автозагрузке
 * префикс Example\ из каталога classes/ плагина, поэтому имя namespace обязано совпадать с
 * путём внутри него. Регистрирует виджет config.php через registerWidget().
 *
 * Наследование от Templateable даёт рендер Twig-шаблона. Шаблоны ищутся в пространстве
 * @widget: сначала в теме (themes/<тема>/widgets/quotes/), потом в плагине
 * (plugins/example/widgets/quotes/), потом в ядре. Поэтому тема может переопределить
 * шаблон плагина, не трогая его код.
 */

namespace Example\Widgets;

use Cetera\Widget\Templateable;

class Quotes extends Templateable
{
    /**
     * Значения по умолчанию для панели настройки виджета.
     *
     * Ключи совпадают с name полей в ext/Widgets/Quotes.js, иначе сохранённые параметры
     * потеряются. Метод вызывают и в админке, и во фронт-офисе, поэтому здесь только
     * константы.
     */
    protected function initParams()
    {
        $this->_params['limit']    = 5;
        $this->_params['template'] = 'default.twig';
    }

    /**
     * Активные цитаты.
     *
     * Метод публичный: шаблон обращается к нему как widget.quotes. Данные берут из своей
     * таблицы, создание которой описано в schema.xml.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getQuotes()
    {
        $limit = max(1, (int)$this->getParam('limit'));

        return self::getDbConnection()->fetchAll(
            'SELECT id, quote, author, tag FROM example_quotes WHERE active = 1 ORDER BY tag, id LIMIT ' . $limit
        );
    }

    /**
     * Заголовок блока: пустой виджет на странице не рисует рамку.
     */
    public function isEmpty()
    {
        return !count($this->getQuotes());
    }
}
