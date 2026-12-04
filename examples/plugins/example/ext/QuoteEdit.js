/**
 * Форма цитаты: окно, которое открывает кнопка «Изменить» таблицы.
 *
 * Cetera.grid.Abstract.edit() создаёт окно по editWindowClass и передаёт ему record.
 * Если record нет - окно создаёт новую модель; после сохранения оно испускает
 * recordcreated, и таблица добавляет запись в хранилище. Записывает данные autoSync
 * хранилища через proxy модели, то есть через data.php.
 */
Ext.define('Plugin.example.QuoteEdit', {
    extend: 'Ext.Window',

    requires: ['Plugin.example.model.Quote'],

    title: _('Цитата'),
    modal: true,
    autoShow: true,
    width: 600,
    resizable: false,

    items: [
        {
            xtype: 'form',
            itemId: 'form',
            border: false,
            bodyPadding: 10,
            defaultType: 'textfield',
            defaults: {
                anchor: '100%',
                labelWidth: 130,
                hideEmptyLabel: false
            },
            items: [
                {
                    fieldLabel: _('Текст цитаты'),
                    name: 'quote',
                    xtype: 'textarea',
                    height: 120,
                    allowBlank: false
                },{
                    fieldLabel: _('Автор'),
                    name: 'author',
                    allowBlank: true
                },{
                    fieldLabel: _('Порядок'),
                    name: 'tag',
                    xtype: 'numberfield',
                    minValue: 0,
                    maxValue: 9999,
                    allowBlank: false
                },{
                    fieldLabel: _('Активна'),
                    name: 'active',
                    xtype: 'checkboxfield'
                }
            ],
            buttons: [
                {
                    text: _('OK'),
                    scope: this,
                    handler: this.onSave
                },{
                    text: _('Отмена'),
                    handler: function() {
                        this.up('window').destroy();
                    }
                }
            ]
        }
    ],

    initComponent: function() {

        this.callParent();

        if (!this.record) {
            this.record = Ext.create('Plugin.example.model.Quote', { active: true });
        }

        this.getComponent('form').getForm().loadRecord(this.record);
    },

    onSave: function() {

        var form = this.getComponent('form').getForm();
        if (!form.isValid()) return;

        form.updateRecord(this.record);

        // новая запись ещё не имеет id: без события таблица её не увидит
        if (!this.record.getId()) this.fireEvent('recordcreated', this.record);

        this.destroy();
    }

});
