/**
 * Панель настройки виджета «Цитаты» в контейнере страницы.
 *
 * Класс указывает в registerWidget() как ui: его берёт Cetera.widget.Panel.getWidgetPanel,
 * когда добавляют или открывают виджет. Cetera.widget.Widget сам рисует поля «Отключен»
 * и «Заголовок» и кнопку «Сохранить» - в formfields только параметры виджета.
 *
 * Имена полей совпадают с ключами из initParams() класса Quotes: то, чего нет в форме,
 * пользователь не настроит, а лишнее поле затрёт параметры при сохранении.
 */
Ext.define('Plugin.example.Widgets.Quotes', {
    extend: 'Cetera.widget.Widget',

    requires: ['Cetera.field.WidgetTemplate'],

    formfields: [
        {
            xtype: 'numberfield',
            name: 'limit',
            fieldLabel: _('Сколько показывать'),
            minValue: 1,
            maxValue: 50,
            allowBlank: false
        },{
            name: 'css_class',
            fieldLabel: 'CSS класс',
            allowBlank: true
        },{
            // список шаблонов видит файлы ядра, плагинов и тем для этого виджета
            xtype: 'widgettemplate',
            widget: 'Quotes'
        },{
            xtype: 'panel',
            border: false,
            bodyStyle: 'background: none',
            html: '<p style="font-size:90%; margin: 0 0 0 140px">'
                + _('Цитаты заполняют во вкладке «Цитаты (пример)».')
                + '</p>'
        }
    ]

});
