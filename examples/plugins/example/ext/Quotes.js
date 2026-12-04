/**
 * Экран модуля «Цитаты (пример)».
 *
 * Класс указывает в addModule() как config.php: админка создаёт его без параметров, когда
 * открывают вкладку. Cetera.grid.Abstract уже даёт кнопки «Добавить», «Изменить», «Удалить»
 * и контекстное меню - здесь только колонки и хранилище.
 *
 * Перевод подписей колонок делает глобальная функция _(): она берёт словарь из
 * Config.Lang, который админка собирает из lang/ плагинов и ядра.
 */
Ext.define('Plugin.example.Quotes', {
    extend: 'Cetera.grid.Abstract',

    requires: [
        'Plugin.example.model.Quote',
        'Plugin.example.QuoteEdit'
    ],

    border: false,

    editWindowClass: 'Plugin.example.QuoteEdit',

    columns: [
        {text: 'ID', width: 60, dataIndex: 'id'},
        {text: _('Текст'), flex: 1, dataIndex: 'quote'},
        {text: _('Автор'), width: 180, dataIndex: 'author'},
        {text: _('Порядок'), width: 90, dataIndex: 'tag'},
        {
            text: _('Активна'),
            width: 90,
            dataIndex: 'active',
            renderer: function(value) {
                return value ? _('Да') : _('Нет');
            }
        }
    ],

    store: {
        model: 'Plugin.example.model.Quote',
        autoLoad: true,
        // правка и удаление из таблицы уходят на сервер сразу, без кнопки «Сохранить»
        autoSync: true,
        sorters: [{ property: 'tag', direction: 'ASC' }]
    }

});
