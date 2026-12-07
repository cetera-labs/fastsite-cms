/**
 * Экран модуля «Цитаты (пример)».
 *
 * Класс указывает в addModule() как config.php: админка создаёт его без параметров, когда
 * открывают вкладку. Cetera.grid.Abstract уже даёт кнопки «Добавить», «Изменить», «Удалить»
 * и контекстное меню - здесь только колонки, хранилище и ссылка на отдельную цитату.
 *
 * Перевод подписей колонок делает глобальная функция _(): она берёт словарь из
 * Config.Lang, который админка собирает из lang/ плагинов и ядра.
 */

// ----------------------------------------------------------------- ссылка на карточку
// Адрес карточки цитаты для реестра сущностей MCP собирает config.php:
// /cms/index.php#modules:example_quotes$quote:12. Ядро разбирает из хэша только свои токены
// и, открыв вкладку, перезаписывает хэш без остатка - в нём уже нет quote:<номер>. Скрипты,
// названные addScript() в config.php, админка грузит до сборки интерфейса, поэтому номер
// записи сохраняют здесь. Тот же файл приходит и вторично - как url модуля при открытии
// вкладки, - и тогда хэш уже другой: прочитанный номер не меняют.
Ext.ns('Plugin.example');

if (Plugin.example.quoteCard === undefined) {
    Plugin.example.quoteCard = (function () {
        var m = /[&$]quote:(\d+)/.exec(window.location.hash || '');

        return m ? parseInt(m[1], 10) : null;
    })();
}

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
    },

    /**
     * Ссылка на одну цитату открывает вкладку таблицы и сразу показывает правку записи.
     * Номер берут из Plugin.example.quoteCard: app.js перезаписывает хэш, открыв вкладку,
     * и экран читает то, что осталось от адреса на старте страницы.
     */
    initComponent: function () {
        this.callParent(arguments);

        // адрес карточки открывают один раз: иначе окно правки всплывало бы на каждой новой вкладке
        var id = Plugin.example.quoteCard;
        Plugin.example.quoteCard = null;

        if (!id) {
            return;
        }

        // хранилище грузит data.php асинхронно: запись ищут, когда строки уже пришли
        this.getStore().on('load', function (store) {
            var rec = store.findRecord('id', id);

            if (rec) {
                this.getSelectionModel().select(rec);
                this.edit(rec);
            }
        }, this, {single: true});
    }

});
