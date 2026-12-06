<?php
/**
 * Fastsite CMS 3 
 * 
 * Информационной модуль "О системе". Показывает информацию о системе, лицензию и т.д.  
 *
 * @package FastsiteCMS
 * @version $Id$
 * @copyright 2000-2010 Cetera labs (http://www.cetera.ru) 
 * @author unknown 
 **/
 
include('common_bo.php');

try {
    if (file_exists(WWWROOT.UPGRADE_SCRIPT)) unlink(WWWROOT.UPGRADE_SCRIPT);
    if (file_exists(WWWROOT.INSTALL_SCRIPT)) unlink(WWWROOT.INSTALL_SCRIPT);
} catch (\Exception $e) {}

$setup_theme = false;

// поле ввода задания ассистенту показывают, только когда его включили настройкой ai_assistant:
// без настроенной модели оно бесполезно, а логику целиком держит вход action_ai.php
$ai = \Cetera\Ai\Assistant::enabled() ? [
    'entry'  => '/' . CMS_DIR . '/include/action_ai.php',
    'ttl'    => \Cetera\Ai\Assistant::CONFIRM_TTL,
    'labels' => [
        'ask'      => $translator->_('Выполнить'),
        'tools'    => $translator->_('Какие команды доступны'),
        'busy'     => $translator->_('Ассистент думает…'),
        'fail'     => $translator->_('Админка не ответила'),
        'confirm'  => $translator->_('Подтвердить'),
        'cancel'   => $translator->_('Отменить'),
        'waiting'  => $translator->_('Команда ждёт подтверждения'),
        'left'     => $translator->_('осталось секунд'),
        'field'    => $translator->_('Поле'),
        'was'      => $translator->_('Было'),
        'becomes'  => $translator->_('Станет'),
        'found'    => $translator->_('Найдено'),
        'more'     => $translator->_('и ещё'),
        'write'    => $translator->_('меняет данные'),
        'commands' => $translator->_('Доступные команды'),
        'entities' => $translator->_('Записи модулей'),
        'rows'     => $translator->_('Записей'),
    ],
] : false;

if ($user->allowAdmin()) {
	
	if ($application->getVar('setup_theme') && \Cetera\Server::getDefault())
		    $setup_theme = \Cetera\Server::getDefault()->getTheme()->name;
    
}

?>
<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.0 Transitional//EN">
<html xmlns:mpc>
<head>
    <style>
body {
    padding: 0px;
    background-color: window;
}

h1 {
    padding: 8px;
    font-size: 18px;
    color: inactivecaptiontext;
    font-family: Tahoma;
    margin: 0px;
}

h1 b {
    color: captiontext;
}

hr {
	color: buttonface;
	height: 1px;
}

p {
	margin-bottom: 10px;
	margin-top: 5px;
}

.content {
    padding: 10px;
}

.header {
    border-top: 1px solid window;
}

.about {
    width: 500px;
    font-weight: bold;
    font-size: 14px;
    line-height: 20px;
	padding-top: 20px;
}

.center {
    text-align: center;
}

.info {
	margin: 20px;
}

.info td {
	padding: 5px 5px 30px 5px;
}

.info td.icon {
	width: 20px;
}

.simple td {
	padding: 0;
}  

td {
    font-size: 12px;
}  

.new_version {
    padding: 10px;
    background: #ffefef;
    margin-top: 10px;
}

.latest {
    padding: 10px;
    background: #efffef;
    margin-top: 10px;
}

.big-button .x-btn-inner {
	font-size: 150%;
}

.ai-ask {
    width: 640px;
    margin: 0 auto 20px;
    text-align: left;
}

.ai-ask textarea {
    width: 100%;
    height: 54px;
    box-sizing: border-box;
    padding: 6px;
    font: 13px Tahoma;
}

.ai-actions {
    margin-top: 6px;
}

.ai-answer {
    margin-top: 10px;
}

.ai-msg {
    padding: 8px 10px;
    background: #efffef;
    font-size: 13px;
}

.ai-bad {
    background: #ffefef;
}

.ai-line {
    font-size: 12px;
    padding: 2px 0;
}

.ai-changes {
    border-collapse: collapse;
    margin: 6px 0;
}

.ai-changes td,
.ai-changes th {
    border: 1px solid buttonface;
    padding: 3px 6px;
    font-size: 12px;
    text-align: left;
    font-weight: normal;
}

.ai-json {
    margin: 4px 0;
    padding: 6px;
    background: #f6f6f6;
    font-size: 11px;
    white-space: pre-wrap;
}

.ai-wait {
    color: #999;
    font-size: 12px;
}
    </style>
	
<?php if ($setup_theme) : ?>
<script>
Ext.require('Cetera.model.Theme');

Ext.create('Ext.Button', {
	id: 'help-publish-btn',
	text: '<b><?=$translator->_('Как опубликовать материал?');?></b>',
    renderTo: 'publish_help',
	padding: '10 20',
	margin: 3,
	cls: 'big-button',
    handler: function() {
		
		Ext.create('Cetera.help.Publish');
	
	}
});

Ext.create('Ext.Button', {
	text: '<b><?=$translator->_('Настроить тему оформления');?></b>',
    renderTo: 'setup_theme',
	padding: '10 20',
	margin: 3,
	cls: 'big-button',
    handler: function() {

		Cetera.getApplication().loading.show();
		var Theme = Ext.ModelManager.getModel('Cetera.model.Theme');
		Theme.load('<?=$setup_theme;?>', {
			success: function(t) {
				Cetera.getApplication().loading.hide();
                Ext.create('Cetera.theme.Activate',{
                    theme: t
                });   
			},
			failure: function(t) {
				Cetera.getApplication().loading.hide();
			}
		});	
	
	}
});

Ext.create('Ext.Button', {
	text: '<?=$translator->_('Скрыть подсказки');?>',
    renderTo: 'setup_theme_cancel',
	margin: 3,
    handler: function() {
		
		Ext.Msg.show({
			title: '<?=$translator->_('Сообщение');?>',
			msg: '<?=$translator->_('Вы можете настроить тему в любое время в модуле "Темы"');?>',
			buttons: Ext.Msg.OK,
			icon: Ext.Msg.INFO
		});		
		
        Ext.Ajax.request({
            url: '/cms/include/action_prefs.php',
            params: {
				name: 'setup_theme',
                value: '0'
            },
            success: function(resp){
				Ext.get('theme_setup').hide(true);
			}
        }); 		
		
	}
});
</script>
<?php endif; ?>    	

<?php if ($ai) : ?>
<script>
(function () {
    var C = <?= json_encode($ai, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
    var L = C.labels;
    var out = Ext.get('ai-answer');
    var box = Ext.get('ai-phrase');

    // Вкладка только выводит: команду подбирает и исполняет вход action_ai.php.
    // Ответ модели и строки чужих модулей попадают на страницу текстом, а не разметкой:
    // узлы собирают createElement(), а адрес ссылки принимают только свой либо http.
    function node(tag, text, cls) {
        var n = document.createElement(tag);

        if (text !== undefined && text !== null && text !== '') {
            n.appendChild(document.createTextNode(String(text)));
        }
        if (cls) {
            n.className = cls;
        }
        return n;
    }

    function clear() {
        out.dom.innerHTML = '';
    }

    function text(v) {
        return v && typeof v === 'object' ? JSON.stringify(v) : String(v === undefined || v === null ? '' : v);
    }

    function safeHref(v) {
        v = String(v || '');
        return v.charAt(0) === '/' || /^https?:\/\//i.test(v) ? v : null;
    }

    function request(params, done, quiet) {
        if (!quiet) {
            clear();
            out.dom.appendChild(node('div', L.busy, 'ai-wait'));
        }

        Ext.Ajax.request({
            url: C.entry,
            params: params,
            success: function (r) {
                var d = false;
                try { d = Ext.decode(r.responseText); } catch (e) { d = false; }
                done(d && typeof d === 'object' ? d : { success: false, message: L.fail });
            },
            failure: function () {
                done({ success: false, message: L.fail });
            }
        });
    }

    /** Ссылка на запись: bo_url - токен админки, href и link - адрес страницы модуля */
    function linkOf(row) {
        var label = row.name || row.title || row.alias || row.id || '';
        var href = safeHref(row.href || row.link);
        var a;

        if (row.bo_url) {
            a = node('a', label || row.bo_url, 'ai-object');
            a.href = '#';
            a.onclick = function () {
                Cetera.getApplication().openBoLink(row.bo_url);
                return false;
            };
            return a;
        }
        if (!href) {
            return null;
        }
        a = node('a', label || href, 'ai-object');
        a.href = href;
        a.target = '_blank';
        return a;
    }

    function changesTable(rows) {
        var t = node('table', '', 'ai-changes');
        var head = node('tr');
        head.appendChild(node('th', L.field));
        head.appendChild(node('th', L.was));
        head.appendChild(node('th', L.becomes));
        t.appendChild(head);

        Ext.each(rows, function (row) {
            if (!row || typeof row !== 'object') {
                return;
            }
            var tr = node('tr');
            tr.appendChild(node('td', row.title || row.field || ''));
            tr.appendChild(node('td', text(row.from)));
            tr.appendChild(node('td', text(row.to)));
            t.appendChild(tr);
        });
        return t;
    }

    /** Ошибку показывают просьбой уточнить, а не молча: поле и что с ним не так */
    function errorsTable(map) {
        var t = node('table', '', 'ai-changes');

        Ext.Object.each(map, function (name, value) {
            var tr = node('tr');
            tr.appendChild(node('td', name));
            tr.appendChild(node('td', Ext.isArray(value) ? value.join('; ') : text(value)));
            t.appendChild(tr);
        });
        return t;
    }

    function rowLine(row) {
        var line = node('div', '', 'ai-line');
        var a = linkOf(row);

        if (a) {
            line.appendChild(a);
        }
        else {
            line.appendChild(node('span', text(row.name || row.title || row.alias || row.id)));
        }
        if (row.material_type) {
            line.appendChild(node('span', ' - ' + row.material_type, 'ai-wait'));
        }
        if (Ext.isDefined(row.materials)) {
            line.appendChild(node('span', ' - ' + row.materials, 'ai-wait'));
        }
        return line;
    }

    /** Результат читающей команды: списки строк и остальные значения одним абзацем */
    function showBody(data) {
        Ext.Object.each(data, function (name, value) {
            if (name === 'message' || name === 'success' || name === 'changes') {
                return;
            }
            if (Ext.isArray(value)) {
                if (!value.length) {
                    return;
                }
                out.dom.appendChild(node('div', L.rows + ': ' + value.length, 'ai-line'));
                Ext.each(value.slice(0, 20), function (row) {
                    if (row && typeof row === 'object') {
                        out.dom.appendChild(rowLine(row));
                    }
                });
                if (value.length > 20) {
                    out.dom.appendChild(node('div', L.more + ' ' + (value.length - 20), 'ai-wait'));
                }
                return;
            }
            if (Ext.isObject(value)) {
                var a = linkOf(value);
                if (a) {
                    var line = node('div', '', 'ai-line');
                    line.appendChild(a);
                    out.dom.appendChild(line);
                }
                return;
            }
            out.dom.appendChild(node('div', name + ': ' + text(value), 'ai-line'));
        });
    }

    /** Кнопки подтверждения: исполняют ровно то, что лежит в сеансе, а не присланный снова текст */
    function confirmRow() {
        var row = node('div', '', 'ai-actions');
        var yes = node('button', L.confirm);
        var no = node('button', L.cancel);

        yes.onclick = function () {
            request({ action: 'confirm' }, showAnswer);
            return false;
        };
        no.onclick = function () {
            request({ action: 'cancel' }, function (r) {
                clear();
                out.dom.appendChild(node('div', r.message || L.fail, 'ai-msg'));
            });
            return false;
        };
        row.appendChild(yes);
        row.appendChild(no);
        return row;
    }

    function showAnswer(res) {
        clear();

        out.dom.appendChild(node('div', res.message || (res.success ? '' : L.fail),
            'ai-msg' + (res.success ? '' : ' ai-bad')));

        if (res.errors) {
            out.dom.appendChild(errorsTable(res.errors));
        }
        if (res.target) {
            var a = linkOf(res.target);
            if (a) {
                var line = node('div', '', 'ai-line');
                line.appendChild(node('b', L.found + ': '));
                line.appendChild(a);
                out.dom.appendChild(line);
            }
        }
        if (res.changes && res.changes.length) {
            out.dom.appendChild(changesTable(res.changes));
        }
        if (res.needs_confirm) {
            var row = confirmRow();
            if (res.expires_in) {
                row.appendChild(node('span', ' ' + L.waiting + ', ' + L.left + ': ' + res.expires_in, 'ai-wait'));
            }
            out.dom.appendChild(row);
        }
        if (res.command) {
            out.dom.appendChild(node('div', text(res.command.tool) + ' ' + JSON.stringify(res.command.args || {}), 'ai-json'));
        }
        if (res.result) {
            showBody(res.result);
        }
    }

    function showCommands(res) {
        clear();

        out.dom.appendChild(node('div', L.commands, 'ai-msg'));
        Ext.each(res.commands || [], function (c) {
            var line = node('div', '', 'ai-line');
            line.appendChild(node('b', c.tool));
            line.appendChild(node('span', ' - ' + (c.title || c.tool) + (c.read_only ? '' : ' (' + L.write + ')')));
            out.dom.appendChild(line);
        });

        if (res.entities && res.entities.length) {
            out.dom.appendChild(node('div', L.entities, 'ai-line'));
            Ext.each(res.entities, function (e) {
                var line = node('div', '', 'ai-line');
                var fields = (e.search && e.search.fields) || [];
                line.appendChild(node('b', e.name));
                line.appendChild(node('span', ' - ' + (e.title || '') + (fields.length ? ': ' + fields.join(', ') : '')));
                out.dom.appendChild(line);
            });
        }
    }

    /** Что ждёт подтверждения после перезагрузки вкладки: те же изменения и та же ссылка */
    function restore() {
        request({ action: 'pending' }, function (res) {
            var p = res.pending;

            if (!p || !p.tool) {
                return;
            }
            var shown = p.shown || {};
            var left = C.ttl - (Math.floor(Date.now() / 1000) - (p.at || 0));

            showAnswer({
                success: true,
                needs_confirm: true,
                message: shown.message || L.waiting,
                changes: shown.changes,
                target: shown.target,
                expires_in: left > 0 ? left : 0
            });
        }, true);
    }

    function ask() {
        request({ action: 'ask', phrase: box.dom.value }, showAnswer);
    }

    Ext.create('Ext.Button', {
        text: '<b>' + L.ask + '</b>',
        renderTo: 'ai_ask_btn',
        padding: '8 16',
        margin: 3,
        cls: 'big-button',
        handler: ask
    });

    Ext.create('Ext.Button', {
        text: L.tools,
        renderTo: 'ai_tools_btn',
        margin: 3,
        handler: function () {
            request({ action: 'tools' }, showCommands);
        }
    });

    box.dom.onkeydown = function (e) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
            ask();
            return false;
        }
    };

    restore();
})();
</script>
<?php endif; ?>

</head>
<body class="inset" scroll="no">
<table width="100%" height="100%" cellpadding="0" cellspacing="0">
    <tr height="100%">
        <td style="padding: 10px">
        
            <table width="100%" height="100%" cellpadding="0">
			
<?php if ($setup_theme) : ?>
			<tr height="0">
			<td>
				<div id="theme_setup" class="theme_setup">
						<h2><?=$translator->_('Поздравляем с успешной установкой Fastsite CMS');?></h2>
						<div id="setup_theme"></div>
						<div id="publish_help"></div>
						<div id="setup_theme_cancel"></div>
				</div>
			</td>
			</tr>
<?php endif; ?>  	
			
            <tr height="100%"><td align="center">
                <div class="about">
                    <img src="/<?=CMS_DIR?>/images/logo-fastsite.svg" width="323" height="40" />
                    <br />
                    <?=$translator->_('Система контент-менеджмента веб-сайтов');?><br /><?=APP_NAME?> <?=VERSION?>
                </div>
            </td></tr>

<?php if ($ai) : ?>
            <tr height="0"><td>
                <div class="ai-ask">
                    <h1><b><?=$translator->_('Ассистент админки');?></b></h1>
                    <p><?=$translator->_('Опишите задание словами: какую запись найти и что в ней поменять. Команду подбирает модель, а исполняет админка от вашего имени. Правку ассистент показывает до записи.');?></p>
                    <textarea id="ai-phrase" placeholder="<?=$translator->_('Например: снять с публикации новость про выставку');?>"></textarea>
                    <div id="ai_ask_btn"></div>
                    <div id="ai_tools_btn"></div>
                    <div id="ai-answer" class="ai-answer"></div>
                </div>
            </td></tr>
<?php endif; ?>
			

            <tr height="0"><td>
                <hr noshade />
                <div align="left">
                &copy; 2000-<?=date('Y',time());?> <?=$translator->_('Компания')?> <a href="http://<?=APP_WWW?>" target="_blank">Cetera labs</a><br /><BR />
                <a href="https://github.com/cetera-labs/fastsite/blob/master/LICENSE">MIT License</a><br>

                </div>
            </td></tr>
            </table>
        
        </td>
    </tr>
</table>
</body>
</html>
