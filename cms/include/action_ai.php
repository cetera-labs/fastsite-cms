<?php
namespace Cetera;
/**
 * Fastsite CMS 3
 *
 * ИИ-ассистент админки: команда, которую модель составила из фразы пользователя.
 *
 * Вход устроен как у остальных action_*: common_bo.php проверяет сеанс и доступ в back
 * office, ответ уходит JSON. Всю логику держит Cetera\Ai\Assistant - там сверка команды с
 * реестром инструментов, подтверждение записи и метка в журнале аудита.
 *
 * Действие ask отдаёт фразу модели: её в команду переводит Cetera\Ai\Provider, а исполняют
 * её тем же путем, что и команду, названную текстом JSON в действии run.
 *
 * Подтверждение берут из сеанса, а не из повторного запроса: исполняют ровно то, что
 * показали редактору вместе со списком изменений.
 *
 * Действие readonly переключает режим «Только чтение»: его флаг тоже лежит в сеансе, и
 * записывающую команду ассистент отклоняет на сервере, а не в интерфейсе.
 *
 * @package FastsiteCMS
 * @version $Id$
 * @copyright 2000-2026 Cetera labs (http://www.cetera.ru)
 * @author Roman Romanov <nicodim@mail.ru>
 **/
include('common_bo.php');

$res = ['success' => false, 'message' => $translator->_('Ассистент выключен на сайте')];

if (Ai\Assistant::enabled()) {
    $assistant = new Ai\Assistant($user);
    $action    = (string) ($_REQUEST['action'] ?? 'run');

    switch ($action) {
        // список доступных команд - его показывает интерфейс и по нему сверяются тесты
        case 'tools':
            $res = [
                'success'   => true,
                'commands'  => $assistant->summary(),
                // записи модулей вне материалов: их ищут командой find_entities
                'entities'  => array_values($assistant->entities()),
                'read_only' => Ai\Assistant::readOnly(),
            ];
            break;

        // что ждёт подтверждения после перезагрузки вкладки
        case 'pending':
            $res = [
                'success'   => true,
                'pending'   => $assistant->pending(),
                'read_only' => Ai\Assistant::readOnly(),
            ];
            break;

        // история и состояние диалога после перезагрузки панели
        case 'state':
            $res = $assistant->state();
            break;

        // новый диалог, если нет ожидающей записи
        case 'reset':
            $res = $assistant->reset(
                isset($_POST['dialog_id']) ? (string) $_POST['dialog_id'] : null,
                isset($_POST['revision']) ? (int) $_POST['revision'] : null
            );
            break;

        // повтор обращения к модели без новой фразы и повторного чтения
        case 'retry':
            $res = $assistant->retry(
                isset($_POST['dialog_id']) ? (string) $_POST['dialog_id'] : null,
                isset($_POST['revision']) ? (int) $_POST['revision'] : null
            );
            break;

        // переключатель режима «Только чтение» на тулбаре панели
        case 'readonly':
            $res = $assistant->setReadOnly(!empty($_REQUEST['value']) && $_REQUEST['value'] !== '0');
            break;

        case 'cancel':
            $res = $assistant->cancel();
            break;

        case 'confirm':
            $res = $assistant->confirm();
            break;

        case 'check':
        case 'run':
            $command = json_decode((string) ($_POST['command'] ?? ''), true);

            if (!is_array($command)) {
                $res = ['success' => false, 'message' => $translator->_('Команда не пришла как JSON')];
                break;
            }

            $res = $action === 'check' ? $assistant->check($command) : $assistant->run($command);
            break;

        // фразу редактора переводит в команду языковая модель (Cetera\Ai\Provider)
        case 'ask':
            $phrase = trim((string) ($_POST['phrase'] ?? ''));

            if ($phrase === '') {
                $res = ['success' => false, 'message' => $translator->_('Нужно написать, что сделать')];
                break;
            }

            $res = $assistant->ask(
                $phrase,
                isset($_POST['dialog_id']) ? (string) $_POST['dialog_id'] : null,
                isset($_POST['revision']) ? (int) $_POST['revision'] : null
            );
            break;

        default:
            $res = ['success' => false, 'message' => $translator->_('Неизвестное действие')];
            break;
    }
}

echo json_encode($res, JSON_UNESCAPED_UNICODE);
