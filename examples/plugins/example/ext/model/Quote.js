/**
 * Модель цитаты для хранилища таблицы админки.
 *
 * Имя класса повторяет путь к файлу внутри ext/: Ext.Loader ищет Plugin.example.model.Quote
 * по /plugins/example/ext/model/Quote.js (адрес даёт Config.extLoaderPath в cms/include/config.php).
 * Классы самого фреймворка при этом берёт собранный bundle, поэтому здесь только Ext.define.
 */
Ext.define('Plugin.example.model.Quote', {
    extend: 'Ext.data.Model',

    fields: [
        {name: 'id',     type: 'int'},
        {name: 'quote',  type: 'string'},
        {name: 'author', type: 'string'},
        // tinyint(1) из БД приходит числом: поле объявляют boolean, чтобы чекбокс формы его понял
        {name: 'active', type: 'boolean', defaultValue: true},
        {name: 'tag',    type: 'int', defaultValue: 0}
    ],

    proxy: {
        type: 'ajax',
        api: {
            read   : '/plugins/example/data.php',
            create : '/plugins/example/data.php?action=create',
            update : '/plugins/example/data.php?action=update',
            destroy: '/plugins/example/data.php?action=destroy'
        },
        reader: {
            type: 'json',
            root: 'rows'
        }
    }

});
