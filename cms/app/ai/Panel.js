/**
 * ИИ-ассистент админки: панель в правом сайдбаре, регион east у Cetera.Viewport.
 *
 * Панель только спрашивает вход cms/include/action_ai.php и выводит ответ: команду
 * подбирает и исполняет сервер, а интерфейс показывает список изменений, найденный
 * объект и кнопки подтверждения. Ссылки и текст чужих модулей попадают в историю
 * текстом, а не разметкой.
 *
 * Порядок как у AI-ассистентов: история ответов сверху и прокручивается, поле ввода
 * прикреплено снизу, отправка по Enter, перенос строки по Shift+Enter. Панель строят
 * из компонентов Ext: TextArea, Button, grid.Panel для таблиц, Container для истории.
 *
 * Панель появляется, только когда ассистента включили настройкой ai_assistant:
 * Cetera.Viewport смотрит на Config.ai, который кладёт cms/include/config.php.
 *
 * Кнопка «Только чтение» в футере переключает режим, который держит сервер: панель только
 * просит его поменять и встаёт на сторону ответа, а записывающую команду отклоняет
 * Cetera\Ai\Assistant - прямым запросом режим не обойти.
 *
 * Если модель не ответила по причине, которую редактор не правит, сервер помечает ответ флагом retry,
 * а панель кладёт строку с кнопкой «Повтор»: она шлёт модели ту же фразу, вводить её заново не нужно.
 */
Ext.define('Cetera.ai.Panel', {
    extend: 'Ext.panel.Panel',

    title: _('AI ассистент'),
    cls: 'ai-panel',
    layout: 'border',
    // рамка как у «Навигации» (Cetera.main.Navigation), без неё панель сливается с фоном
    border: true,
    collapsible: true,
    collapseDirection: 'right',
    split: true,
    stateful: true,
    stateId: 'stateAiPanel',
    width: 360,
    minWidth: 260,

    /** Идёт ли запрос: поле и кнопки заблокированы, чтобы ответы не перемешались */
    busy: false,

    /** Кадры спиннера строки ожидания, их крутят таймером, пока идёт запрос */
    waitFrames: ['|', '/', '-', '\\'],

    /** Строка подтверждения, у которой идёт отсчёт: её снимают с новой командой */
    confirming: null,

    /** Режим «Только чтение»: его флаг лежит в сеансе админки, панель только показывает его */
    readOnly: false,

    /** Фраза, отправленная модели последней: по ней и предлагают повтор */
    lastAsk: '',

    /** Живая строка с кнопкой «Повтор»: её снимают с новым ответом */
    repeating: null,

    initComponent: function() {

        // история ответов: id ai-answer и класс ai-msg нужны e2e-сценарию
        this.history = Ext.create('Ext.container.Container', {
            region: 'center',
            id: 'ai-answer',
            cls: 'ai-history',
            autoScroll: true,
            padding: '8 10'
        });

        // поле ввода: Enter отправляет, Shift+Enter переносит строку;
        // inputId оставляет id ai-phrase на самом textarea, по нему сценарий пишет фразу
        this.phrase = Ext.create('Ext.form.field.TextArea', {
            itemId: 'phrase',
            inputId: 'ai-phrase',
            flex: 1,
            grow: true,
            growMax: 120,
            enableKeyEvents: true,
            emptyText: _('Например: снять с публикации новость про выставку'),
            listeners: {
                keydown: function(field, e) {
                    if (e.getKey() === e.ENTER && !e.shiftKey) {
                        e.stopEvent();
                        this.send();
                    }
                },
                scope: this
            }
        });

        this.askBtn = Ext.create('Ext.Button', {
            itemId: 'ask',
            text: _('Выполнить'),
            margin: '0 0 0 6',
            handler: this.send,
            scope: this
        });

        this.input = Ext.create('Ext.panel.Panel', {
            region: 'south',
            border: false,
            cls: 'ai-input',
            bodyStyle: 'background: none',
            bodyPadding: '5',
            layout: { type: 'hbox', align: 'stretch' },
            items: [this.phrase, this.askBtn]
        });

        // переключатель режима и кнопка списка команд - в футере панели, под полем ввода
        this.readOnly = !!(Config.ai && Config.ai.read_only);

        this.readonlyBtn = Ext.create('Ext.Button', {
            itemId: 'readonly',
            text: _('Только чтение'),
            scale: 'small',
            enableToggle: true,
            pressed: this.readOnly,
            handler: this.toggleReadOnly,
            scope: this
        });

        this.dockedItems = [{
            xtype: 'toolbar',
            dock: 'bottom',
            border: false,
            items: [this.readonlyBtn, '->', {
                xtype: 'button',
                itemId: 'tools',
                text: _('Какие команды доступны'),
                scale: 'small',
                handler: this.tools,
                scope: this
            }]
        }];

        this.items = [this.history, this.input];

        this.callParent();

        this.on('afterrender', this.onAfterRender, this);
    },

    onAfterRender: function() {
        this.addMsg(_('Опишите задание словами: какую запись найти и что в ней поменять. Команду подбирает модель, а исполняет админка от вашего имени. Правку ассистент показывает до записи.'), 'ai-intro');
        this.restore();
    },

    /** Отправляет фразу ассистенту */
    send: function() {
        var phrase = Ext.String.trim(this.phrase.getValue());

        if (!phrase || this.busy) return;

        this.phrase.setValue('');
        this.phrase.focus();
        this.addUser(phrase);
        this.lastAsk = phrase;
        this.request({ action: 'ask', phrase: phrase }, this.showAnswer);
    },

    /** Повтор шлёт модели ту же фразу: её не нужно вводить заново */
    onRetry: function(phrase) {
        if (this.busy) return;

        this.resolveRetry();
        this.addUser(phrase);
        this.request({ action: 'ask', phrase: phrase }, this.showAnswer);
    },

    /** Показывает список команд и записей модулей */
    tools: function() {
        if (this.busy) return;
        this.request({ action: 'tools' }, this.showCommands);
    },

    /** Подтверждает отложенную команду: исполняют то, что лежит в сеансе */
    onConfirm: function() {
        if (this.busy) return;
        this.resolveConfirm();
        this.request({ action: 'confirm' }, this.showAnswer);
    },

    /** Снимает отложенную команду */
    onCancel: function() {
        if (this.busy) return;
        this.resolveConfirm();
        this.request({ action: 'cancel' }, this.canceled);
    },

    /** Просит сервер переключить режим «Только чтение»: новый режим - обратный включённому */
    toggleReadOnly: function(button) {
        var me = this;
        var on = !this.readOnly;

        // идёт запрос: сервер ответит позже, а кнопка уже переключилась - вернуть её на место
        if (this.busy) {
            button.toggle(this.readOnly);
            return;
        }

        this.request({ action: 'readonly', value: on ? 1 : 0 }, function(res) {
            // сервер отвечает своим режимом: отказ возвращает кнопку на прежнюю сторону
            me.setReadOnlyMode(res.read_only);
            me.addMsg(res.message || _('Админка не ответила'), res.success ? 'ai-ok' : 'ai-bad');
        });
    },

    /** Ставит переключатель по ответу сервера: отказ вернуть режим не оставляет кнопку нажатой */
    setReadOnlyMode: function(on) {
        this.readOnly = !!on;
        // toggle() не вызывает handler: кнопка просто встаёт на сторону сервера
        if (this.readonlyBtn) this.readonlyBtn.toggle(this.readOnly);
    },

    canceled: function(res) {
        this.addMsg(res.message || _('Админка не ответила'), 'ai-bad');
    },

    /** Запрос к входу action_ai.php; пока он идёт, поле и кнопки заблокированы */
    request: function(params, done) {
        var me = this;

        this.setBusy(true);
        this.addWait();

        Ext.Ajax.request({
            url: Config.ai.entry,
            params: params,
            success: function(r) {
                var d = false;
                try { d = Ext.decode(r.responseText); } catch (e) { d = false; }
                me.setBusy(false);
                me.removeWait();
                done.call(me, d && typeof d === 'object' ? d : { success: false, message: _('Админка не ответила') });
            },
            failure: function() {
                me.setBusy(false);
                me.removeWait();
                done.call(me, { success: false, message: _('Админка не ответила') });
            }
        });
    },

    setBusy: function(busy) {
        this.busy = busy;
        this.phrase.setDisabled(busy);
        this.askBtn.setDisabled(busy);
    },

    /** Что ждёт подтверждения после перезагрузки страницы */
    restore: function() {
        var me = this;

        Ext.Ajax.request({
            url: Config.ai.entry,
            params: { action: 'pending' },
            success: function(r) {
                var d = false;
                try { d = Ext.decode(r.responseText); } catch (e) { d = false; }
                if (!d) return;

                // режим могли переключить в другой вкладке - панель сверяется с сервером
                if (typeof d.read_only !== 'undefined') me.setReadOnlyMode(d.read_only);
                if (!d.pending || !d.pending.tool) return;

                var p = d.pending;
                var shown = p.shown || {};
                var left = Config.ai.ttl - (Math.floor(Date.now() / 1000) - (p.at || 0));

                me.showAnswer({
                    success: true,
                    needs_confirm: true,
                    message: shown.message || _('Команда ждёт подтверждения'),
                    changes: shown.changes,
                    target: shown.target,
                    expires_in: left > 0 ? left : 0
                });
            }
        });
    },

    /** Ответ модели и строки модулей попадают в историю текстом, а не разметкой */
    encode: function(v) {
        return Ext.util.Format.htmlEncode(v === undefined || v === null ? '' : String(v));
    },

    /** Значение в строку: объект - JSON, остальное - как есть */
    text: function(v) {
        return v && typeof v === 'object' ? Ext.encode(v) : String(v === undefined || v === null ? '' : v);
    },

    /** Ссылка только на свой сайт либо http(s): чужие схемы в адрес не берут */
    safeHref: function(v) {
        v = String(v || '');
        return v.charAt(0) === '/' || /^https?:\/\//i.test(v) ? v : '';
    },

    /** Сообщение в истории: своя фраза - справа, ответ ассистента - слева */
    addUser: function(text) {
        this.addMsg(text, 'ai-user');
    },

    addMsg: function(text, cls) {
        this.history.add(Ext.create('Ext.Component', {
            cls: 'ai-msg ' + (cls || ''),
            html: '<div class="ai-msg-inner">' + this.encode(text) + '</div>'
        }));
        this.scrollBottom();
    },

    /** Строка ожидания: текст без рамки и фона, его снимают, когда придёт ответ */
    addWait: function() {
        var me = this;

        this.removeWait();
        this.waitFrame = 0;
        this.waitMsg = Ext.create('Ext.Component', {
            cls: 'ai-thinking',
            html: '<span class="ai-thinking-spin">' + this.waitFrames[0] + '</span> ' + this.encode(_('Ассистент думает…'))
        });
        this.history.add(this.waitMsg);
        this.scrollBottom();

        this.waitTask = Ext.TaskManager.start({
            interval: 150,
            scope: me,
            run: function() {
                var spin = me.waitMsg && me.waitMsg.el ? me.waitMsg.el.down('.ai-thinking-spin') : null;
                // строку ещё не отрисовали либо её уже сняли - кадр пропускают
                if (!spin) return;
                me.waitFrame = (me.waitFrame + 1) % me.waitFrames.length;
                spin.update(me.waitFrames[me.waitFrame]);
            }
        });
    },

    removeWait: function() {
        this.stopWait();
        if (!this.waitMsg) return;
        this.history.remove(this.waitMsg);
        this.waitMsg = null;
    },

    /** Останавливает спиннер: без строки ожидания таймер не нужен */
    stopWait: function() {
        if (!this.waitTask) return;
        Ext.TaskManager.stop(this.waitTask);
        this.waitTask = null;
    },

    onDestroy: function() {
        this.stopWait();
        this.stopConfirm();
        this.callParent();
    },

    /** Готовый HTML: собирают только свои функции, чужие значения внутри закодированы */
    addRaw: function(html, cls) {
        this.history.add(Ext.create('Ext.Component', {
            cls: 'ai-block ' + (cls || ''),
            html: html
        }));
        this.scrollBottom();
    },

    scrollBottom: function() {
        var el = this.history.el;
        el.scrollTo('b', el.dom.scrollHeight, false);
    },

    /** Ссылка на запись: bo_url открывает карточку админки, href - страницу модуля */
    linkHtml: function(row) {
        var label = row.name || row.title || row.alias || row.id || '';
        var href = this.safeHref(row.href || row.link);

        if (row.bo_url) {
            return '<a href="#" class="ai-object" onclick="Cetera.getApplication().openBoLink(\'' + this.encode(row.bo_url) + '\');return false;">' + this.encode(label || row.bo_url) + '</a>';
        }
        if (!href) {
            return '';
        }
        return '<a href="' + this.encode(href) + '" class="ai-object" target="_blank">' + this.encode(label || href) + '</a>';
    },

    /** Ответ на команду: сообщение, изменения, найденный объект и кнопки подтверждения */
    showAnswer: function(res) {
        var me = this;

        // прежний «Повтор» сыгран: на экране уже другой ответ
        this.resolveRetry();

        this.addMsg(res.message || (res.success ? '' : _('Админка не ответила')),
            res.success ? 'ai-ok' : 'ai-bad');

        if (!res.success && res.retry) {
            this.retryRow(res.phrase || this.lastAsk);
        }

        if (res.errors) {
            this.history.add(this.errorsGrid(res.errors));
        }
        if (res.target) {
            var a = this.linkHtml(res.target);
            if (a) this.addRaw('<div class="ai-line"><b>' + this.encode(_('Найдено') + ': ') + '</b>' + a + '</div>');
        }
        if (res.changes && res.changes.length) {
            this.history.add(this.changesGrid(res.changes));
        }
        if (res.needs_confirm) {
            this.confirmRow(res);
        }
        if (res.command) {
            this.addRaw('<div class="ai-json">' + this.encode(res.command.tool + ' ' + Ext.encode(res.command.args || {})) + '</div>');
        }
        if (res.result) {
            this.showResult(res.result);
        }
        this.scrollBottom();
    },

    /** Список команд и сущностей модулей */
    showCommands: function(res) {
        var me = this;

        this.addMsg(_('Доступные команды'), 'ai-ok');

        var commands = res.commands || [];
        var store = Ext.create('Ext.data.Store', {
            fields: ['tool', 'title', 'read_only'],
            data: commands
        });
        this.history.add(Ext.create('Ext.grid.Panel', {
            cls: 'ai-changes',
            border: false,
            height: Math.min(commands.length * 26 + 30, 300),
            store: store,
            columns: [
                { header: _('Команда'), dataIndex: 'tool', width: 170, renderer: function(v) { return me.cell(v); } },
                {
                    header: _('Описание'), dataIndex: 'title', flex: 1,
                    renderer: function(v, md, record) {
                        return me.cell(v) + (record.get('read_only') ? '' : ' (' + me.encode(_('меняет данные')) + ')');
                    }
                }
            ]
        }));

        if (res.entities && res.entities.length) {
            var html = '<div class="ai-line"><b>' + this.encode(_('Записи модулей')) + '</b></div>';
            Ext.each(res.entities, function(e) {
                var fields = (e.search && e.search.fields) || [];
                html += '<div class="ai-line">' + me.encode(e.name) + ' - ' + me.encode((e.title || '') + (fields.length ? ': ' + fields.join(', ') : '')) + '</div>';
            });
            this.addRaw(html);
        }
        this.scrollBottom();
    },

    /** Результат читающей команды: списки строк и остальные значения */
    showResult: function(data) {
        var me = this;
        var html = '';

        // технические ключи ответа контроллера в диалог не пишут
        var skip = { message: 1, success: 1, changes: 1, dry_run: 1, errors: 1, tool: 1 };

        Ext.Object.each(data, function(name, value) {
            if (skip[name]) return;

            if (Ext.isArray(value)) {
                if (!value.length) return;
                html += '<div class="ai-line">' + me.encode(_('Записей') + ': ' + value.length) + '</div>';
                Ext.each(value.slice(0, 20), function(row) {
                    if (!row || typeof row !== 'object') return;
                    var line = me.linkHtml(row);
                    if (!line) line = me.encode(row.name || row.title || row.alias || row.id);
                    if (row.material_type) line += ' - ' + me.encode(row.material_type);
                    if (Ext.isDefined(row.materials)) line += ' - ' + me.encode(row.materials);
                    html += '<div class="ai-line">' + line + '</div>';
                });
                if (value.length > 20) html += '<div class="ai-wait">' + me.encode(Ext.String.format(_('и ещё {n}'), { n: value.length - 20 })) + '</div>';
                return;
            }
            if (Ext.isObject(value)) {
                var a = me.linkHtml(value);
                if (a) html += '<div class="ai-line">' + a + '</div>';
                return;
            }
            html += '<div class="ai-line">' + me.encode(name + ': ' + me.text(value)) + '</div>';
        });

        if (html) this.addRaw(html);
    },

    /** Кнопки подтверждения: исполняют ровно то, что лежит в сеансе */
    confirmRow: function(res) {
        var me = this;
        var left = res.expires_in || 0;
        var label = Ext.create('Ext.Component', {
            html: me.encode(me.waitText(left)),
            cls: 'ai-wait',
            margin: '0 0 0 10'
        });
        var ok = Ext.create('Ext.Button', { text: _('Подтвердить'), handler: me.onConfirm, scope: me });
        var no = Ext.create('Ext.Button', { text: _('Отменить'), margin: '0 0 0 6', handler: me.onCancel, scope: me });

        // в сеансе живёт одна команда: прежняя строка подтверждения сыграна
        this.resolveConfirm();

        this.history.add(Ext.create('Ext.container.Container', {
            cls: 'ai-actions',
            layout: { type: 'hbox', align: 'middle' },
            items: [ok, no, label]
        }));

        this.confirming = { label: label, buttons: [ok, no], left: left };
        if (left > 0) {
            this.confirming.task = Ext.TaskManager.start({ interval: 1000, scope: me, run: me.tickConfirm });
        } else {
            this.expireConfirm();
        }
        this.scrollBottom();
    },

    /** Фраза строки подтверждения: сколько секунд осталось либо о том, что срок вышел */
    waitText: function(left) {
        return left > 0
            ? _('Команда ждёт подтверждения') + ', ' + _('осталось секунд') + ': ' + left
            : _('Команда устарела, назовите её заново');
    },

    /** Секунда отсчёта: строка подтверждения живёт, пока не вышел её срок */
    tickConfirm: function() {
        if (!this.confirming) return;

        this.confirming.left--;
        if (this.confirming.left > 0) {
            if (this.confirming.label.el) this.confirming.label.update(this.encode(this.waitText(this.confirming.left)));
            return;
        }
        this.expireConfirm();
    },

    /** Срок вышел: сервер команду уже не исполнит, кнопки гаснут */
    expireConfirm: function() {
        var p = this.confirming;

        if (!p) return;
        this.stopConfirm();
        p.label.update(this.encode(this.waitText(0)));
        p.label.addCls('ai-expired');
        Ext.each(p.buttons, function(button) { button.setDisabled(true); });
    },

    /** Снимает отсчёт подтверждения, не трогая строку в истории */
    stopConfirm: function() {
        if (!this.confirming || !this.confirming.task) return;
        Ext.TaskManager.stop(this.confirming.task);
        this.confirming.task = null;
    },

    /** Команду подтвердили либо сняли: отсчёт больше не нужен, кнопки строки гаснут */
    resolveConfirm: function() {
        var p = this.confirming;

        if (!p) return;
        this.stopConfirm();
        Ext.each(p.buttons, function(button) { button.setDisabled(true); });
        this.confirming = null;
    },

    /** Строка «Повтор»: модель не ответила, и причину правит не редактор */
    retryRow: function(phrase) {
        var me = this;

        if (!phrase) return;

        this.resolveRetry();

        var again = Ext.create('Ext.Button', {
            text: _('Повтор'),
            handler: function() { me.onRetry(phrase); },
            scope: me
        });

        this.history.add(Ext.create('Ext.container.Container', {
            cls: 'ai-actions',
            layout: { type: 'hbox', align: 'middle' },
            items: [again]
        }));

        this.repeating = { button: again };
        this.scrollBottom();
    },

    /** Кнопку «Повтор» нажали либо пришёл другой ответ: строка больше не нужна */
    resolveRetry: function() {
        var p = this.repeating;

        if (!p) return;
        p.button.setDisabled(true);
        this.repeating = null;
    },

    /** Список изменений: Поле / Было / Станет */
    changesGrid: function(rows) {
        var me = this;
        var data = [];

        Ext.each(rows, function(row) {
            if (!row || typeof row !== 'object') return;
            // store ExtJS 4 связывает значения по именам полей, массив он не разбирает
            data.push({
                field: row.title || row.field || '',
                from: me.text(row.from),
                to: me.text(row.to)
            });
        });

        return Ext.create('Ext.grid.Panel', {
            cls: 'ai-changes',
            border: false,
            height: Math.min(data.length * 26 + 30, 170),
            store: Ext.create('Ext.data.Store', { fields: ['field', 'from', 'to'], data: data }),
            columns: [
                { header: _('Поле'), dataIndex: 'field', width: 120, renderer: function(v) { return me.cell(v); } },
                { header: _('Было'), dataIndex: 'from', width: 110, renderer: function(v) { return me.cell(v); } },
                { header: _('Станет'), dataIndex: 'to', flex: 1, renderer: function(v) { return me.cell(v); } }
            ]
        });
    },

    /** Ошибки команды: поле и что с ним не так */
    errorsGrid: function(map) {
        var me = this;
        var rows = [];

        Ext.Object.each(map, function(name, value) {
            rows.push({ field: name, error: Ext.isArray(value) ? value.join('; ') : me.text(value) });
        });

        return Ext.create('Ext.grid.Panel', {
            cls: 'ai-changes',
            border: false,
            height: Math.min(rows.length * 26 + 30, 150),
            store: Ext.create('Ext.data.Store', { fields: ['field', 'error'], data: rows }),
            columns: [
                { header: _('Поле'), dataIndex: 'field', width: 120, renderer: function(v) { return me.cell(v); } },
                { header: _('Сообщение'), dataIndex: 'error', flex: 1, renderer: function(v) { return me.cell(v); } }
            ]
        });
    },

    /** Значение ячейки таблицы: только текст, без разметки */
    cell: function(value) {
        return this.encode(value);
    }
});
