<?php
/**
 * Fastsite CMS 3
 *
 * ИИ-ассистент админки: выполняет команду, которую модель составила из фразы пользователя.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Ai;

use Cetera\Application;
use Cetera\Event;
use Cetera\Mcp\Tools;
use Cetera\User;

/**
 * Прогоняет команду сайта, названную языковой моделью.
 *
 * Ассистент не исполняет текст модели. Команда приходит отдельным объектом с именем
 * инструмента и аргументами:
 *
 *     {"tool": "update_material", "args": {"id": 12, "publish": 0}}
 *
 * Имя обязано быть в реестре инструментов сайта (Cetera\Mcp\Tools) - там же лежат схема
 * аргументов и отметка, меняет ли инструмент данные. Поэтому новые команды приходят вместе
 * с модулем и без правок здесь: плагин регистрирует свой инструмент, и он сразу виден
 * ассистенту. Свои записи вне материалов (заказы, купоны) модуль объявляет тем же реестром -
 * Tools::registerEntity(), и их ассистент ищет командой find_entities. Свободный ответ модели,
 * SQL и PHP-код в этом классе не исполняют.
 *
 * Полномочия ассистент не придумывает: команду выполняет тот пользователь, который открыл
 * админку, а доступ к разделу проверяет контроллер API. Правка уходит в обычный журнал
 * аудита с автором и меткой команды - см. mark().
 *
 * Редактор может включить режим «Только чтение» (readOnly()): флаг держат в сеансе админки,
 * поэтому браузером его не снять. В этом режиме записывающую команду не исполняют и не
 * кладут её ждать подтверждения - читающие команды работают как работали.
 *
 * Записывающую команду показывают до исполнения: сначала dry_run того же контроллера и
 * список изменений, затем подтверждение того же пользователя. Подтверждённую команду берут
 * из сеанса, а не из нового запроса: иначе клиент подставил бы то, что не показывали.
 *
 * Фразу редактора в команду переводит Cetera\Ai\Provider - см. ask(). Команда модели идёт тот же
 * путь, что и названная вручную, а в журнале остаются и фраза, и выбранная команда. О сайте модель
 * судит по контексту фразы (Cetera\Ai\Context): он называет разделы, поля типа и сущности модулей,
 * которые подошли к её заданию.
 *
 * @package FastsiteCMS
 */
class Assistant
{
    /** Сколько секунд ждут подтверждения команды */
    public const CONFIRM_TTL = 900;

    /** Сколько решений модели, чтений и секунд допускает один цикл */
    public const MAX_DECISIONS = 6;
    public const MAX_READS = 4;
    public const LOOP_SECONDS = 120;

    /** Настройка .prefs, включающая ассистента на сайте */
    public const PREF = 'ai_assistant';

    /** Ключ сеанса, в котором лежит ожидающая подтверждения команда */
    private const PENDING = 'ai_pending';

    /** Ключ сеанса, в котором держат режим «Только чтение» */
    private const READONLY = 'ai_readonly';

    /** @var User пользователь админки, от имени которого идут правки */
    private $user;

    /** @var Tools инструменты сайта */
    private $tools;

    /** @var array|null описания инструментов, прочитанные один раз на запрос */
    private $definitions;

    /** @var Provider|null модель, переводящая фразу в команду; тест подставляют свою */
    private $provider;

    /** @var Conversation|null серверная история разговора */
    private $conversation;

    /**
     * @param User|null $user пользователь, чьи права проверяют; по умолчанию вошедший в админку
     */
    public function __construct(?User $user = null)
    {
        $this->user  = $user ?: Application::getInstance()->getUser();
        $this->tools = new Tools($this->user);
    }

    /**
     * Включён ли ассистент на сайте.
     *
     * По умолчанию выключен: без настроенной модели поле ввода только мешает редактору,
     * и включать его должен сам сайт настройкой ai_assistant.
     *
     * @return bool
     * @api
     */
    public static function enabled(): bool
    {
        return (bool) Application::getInstance()->getVar(self::PREF);
    }

    /**
     * Включён ли режим «Только чтение» в сеансе редактора.
     *
     * Флаг держат на сервере, а не в браузере: переключатель панели только просит его
     * поменять, и одним запросом режим нельзя ни снять, ни обойти.
     *
     * @return bool
     * @api
     */
    public static function readOnly(): bool
    {
        $session = Application::getInstance()->getSession();

        return $session ? !empty($session[self::READONLY]) : false;
    }

    /**
     * Команды, доступные ассистенту, в том же виде, что видит MCP-клиент.
     *
     * @return array<int,array<string,mixed>>
     * @api
     */
    public function tools(): array
    {
        return $this->definitions();
    }

    /**
     * Короткий список команд: имя, заголовок и меняет ли она данные сайта.
     *
     * @return array<int,array<string,mixed>>
     * @api
     */
    public function summary(): array
    {
        $rows = [];

        foreach ($this->definitions() as $tool) {
            $rows[] = [
                'tool'      => (string) ($tool['name'] ?? ''),
                'title'     => (string) ($tool['title'] ?? $tool['name'] ?? ''),
                'read_only' => !empty($tool['annotations']['readOnlyHint']),
            ];
        }

        return $rows;
    }

    /**
     * Сущности, которые объявили плагины: записи, которых нет среди материалов сайта.
     *
     * Их читают интерфейс (он показывает ссылку карточки) и контекст модели: по одному
     * только списку команд ассистент про заказы не узнал бы ничего.
     *
     * @return array<string,array<string,mixed>> имя сущности => описание
     * @api
     */
    public function entities(): array
    {
        return Tools::entities();
    }

    /**
     * Модель, которая переводит фразу в команду. По умолчанию берут настройки сайта из .prefs.
     *
     * @return Provider
     * @api
     */
    public function provider(): Provider
    {
        if ($this->provider === null) {
            $this->provider = new Provider();
        }

        return $this->provider;
    }

    /**
     * Подменить модель: нужна тесту и сайтам со своим способом обращения к модели.
     *
     * @param Provider $provider
     * @return void
     * @api
     */
    public function setProvider(Provider $provider): void
    {
        $this->provider = $provider;
    }

    /** Серверная история разговора текущего редактора */
    public function conversation(): Conversation
    {
        if ($this->conversation === null) {
            $this->conversation = new Conversation($this->user);
        }

        return $this->conversation;
    }

    /** Подменить хранилище разговора в тесте */
    public function setConversation(Conversation $conversation): void
    {
        $this->conversation = $conversation;
    }

    /** История и ожидающая запись для восстановления панели */
    public function state(): array
    {
        $pending = $this->pending();
        $state = array_merge($this->conversation()->state(), [
            'pending' => $pending,
            'read_only' => self::readOnly(),
        ]);

        // ai_pending главнее истории: команда могла появиться и прямым действием run
        if ($pending !== null) {
            $state['state'] = Conversation::AWAITING_CONFIRMATION;
        }

        return $state;
    }

    /** Новый диалог; ожидающую запись сначала подтверждают или отменяют */
    public function reset(?string $dialogId = null, ?int $revision = null): array
    {
        if ($conflict = $this->conversation()->accept($dialogId, $revision)) {
            return $conflict;
        }

        if ($this->pending() !== null) {
            return array_merge($this->state(), [
                'success' => false,
                'message' => 'Сначала подтвердите или отмените ожидающую правку',
            ]);
        }

        $state = $this->conversation()->reset();
        $state['pending'] = null;
        $state['read_only'] = self::readOnly();

        return $state;
    }

    /** Повторяет обращение к модели без новой фразы и повторного чтения */
    public function retry(?string $dialogId = null, ?int $revision = null): array
    {
        if ($conflict = $this->conversation()->accept($dialogId, $revision)) {
            return $conflict;
        }

        if ($this->conversation()->status() !== Conversation::AWAITING_RETRY) {
            return $this->dialog([
                'success' => false,
                'message' => 'Сейчас повторять нечего: ассистент ждёт новую фразу',
            ]);
        }

        return $this->continueDialog($this->conversation()->lastPhrase());
    }

    /**
     * Добавляет фразу в серверную историю и получает следующее решение модели.
     *
     * @param string $phrase задание, написанное текстом
     * @param string|null $dialogId идентификатор диалога из прошлого ответа
     * @param int|null $revision версия диалога из прошлого ответа
     * @return array<string,mixed>
     * @api
     */
    public function ask(string $phrase, ?string $dialogId = null, ?int $revision = null): array
    {
        $phrase = trim($phrase);
        if ($phrase === '') {
            return ['success' => false, 'tool' => '', 'message' => 'Нужно написать, что сделать'];
        }

        if ($conflict = $this->conversation()->accept($dialogId, $revision)) {
            return $conflict;
        }

        if ($this->pending() !== null) {
            return $this->dialog([
                'success' => false,
                'message' => 'Сначала подтвердите или отмените ожидающую правку',
            ]);
        }

        try {
            $this->conversation()->addUser($phrase);
        }
        catch (\InvalidArgumentException $e) {
            return $this->dialog(['success' => false, 'message' => $e->getMessage()]);
        }

        return $this->continueDialog($phrase);
    }

    /** Ограниченный цикл: чтение возвращается модели, запись останавливается на подтверждении */
    private function continueDialog(string $phrase): array
    {
        $started = microtime(true);
        $reads = 0;
        $lastAnswer = null;
        $lastCommand = null;

        for ($step = 0; $step < self::MAX_DECISIONS; $step++) {
            if (microtime(true) - $started >= self::LOOP_SECONDS) {
                return $this->limitDialog();
            }

            $reply = $this->provider()->complete(
                $this->conversation()->messages(),
                $this->tools(),
                Context::forPhrase($phrase)
            );

            if (empty($reply['success'])) {
                return $this->modelFailure($phrase, $reply);
            }

            if (!isset($reply['command'])) {
                $text = (string) ($reply['text'] ?? '');
                $this->conversation()->addDecision($reply);
                $this->conversation()->awaiting(Conversation::AWAITING_USER);
                $this->journal(EVENT_CORE_AI_COMMAND, 'Фраза "' . self::quote($phrase) . '" -> '
                    . self::quote((string) ($reply['type'] ?? '')) . ': ' . self::quote($text));

                $out = [
                    'success' => true,
                    'tool' => '',
                    'phrase' => $phrase,
                    'type' => (string) ($reply['type'] ?? ''),
                    'text' => $text,
                    'message' => $text,
                    'model' => (string) ($reply['model'] ?? ''),
                ];

                // до отдельной задачи на панель сохраняем результат последнего чтения:
                // старый интерфейс покажет его под человеческим ответом модели
                foreach (['tool', 'result', 'target', 'changes', 'errors', 'dry_run'] as $key) {
                    if (isset($lastAnswer[$key])) {
                        $out[$key] = $lastAnswer[$key];
                    }
                }
                if ($lastCommand !== null) {
                    $out['command'] = $lastCommand;
                }

                return $this->dialog($out);
            }

            $command = (array) $reply['command'];
            $command['args'] = $this->args($command);
            // режим прогона назначает только сервер, модели его не доверяют
            unset($command['args']['dry_run']);
            $reply['command'] = $command;
            $name = trim((string) ($command['tool'] ?? ''));
            $definition = $this->definition($name);
            $isRead = $definition !== null && !empty($definition['annotations']['readOnlyHint']);

            if ($isRead && $reads >= self::MAX_READS) {
                return $this->limitDialog();
            }
            if ($isRead) {
                $reads++;
            }

            $this->conversation()->addDecision($reply);
            $answer = $this->run($command);
            $lastAnswer = $answer;
            $lastCommand = $command;
            $this->conversation()->addResult($name, $answer);
            $this->journalCommand($phrase, $command, $answer);

            if (!empty($answer['needs_confirm'])) {
                $this->conversation()->awaiting(Conversation::AWAITING_CONFIRMATION);
                $answer['phrase'] = $phrase;
                $answer['command'] = $command;
                $answer['model'] = (string) ($reply['model'] ?? '');

                return $this->dialog($answer);
            }

            // успешное чтение и ошибка команды идут модели следующим сообщением: она может
            // уточнить аргументы, спросить редактора или дать обычный ответ
        }

        return $this->limitDialog();
    }

    /** Сбой модели: повтор продолжит уже сохранённую историю без повторных чтений */
    private function modelFailure(string $phrase, array $reply): array
    {
        $message = (string) ($reply['message'] ?? 'Модель не ответила');
        $retry = !empty($reply['retry']);
        $this->conversation()->awaiting(
            $retry ? Conversation::AWAITING_RETRY : Conversation::AWAITING_USER,
            $message
        );
        $this->journal(EVENT_CORE_AI_ERROR, 'Фраза "' . self::quote($phrase) . '": ' . $message);

        return $this->dialog([
            'success' => false,
            'tool' => '',
            'phrase' => $phrase,
            'message' => $message,
            'retry' => $retry,
        ]);
    }

    /** Остановка по лимиту: незавершённой записи при этом нет */
    private function limitDialog(): array
    {
        $message = 'Задание требует слишком много шагов. Уточните его или попросите продолжить';
        $this->conversation()->awaiting(Conversation::AWAITING_USER, $message);

        return $this->dialog([
            'success' => false,
            'tool' => '',
            'message' => $message,
            'limited' => true,
            'retry' => false,
        ]);
    }

    /** Фраза и результат каждой команды остаются в журнале аудита */
    private function journalCommand(string $phrase, array $command, array $answer): void
    {
        $text = 'Фраза "' . self::quote($phrase) . '" -> ' . trim((string) ($command['tool'] ?? ''))
            . ' ' . json_encode($this->args($command), JSON_UNESCAPED_UNICODE);

        if (empty($answer['success'])) {
            $this->journal(EVENT_CORE_AI_ERROR, $text . ': ' . (string) ($answer['message'] ?? 'команда не прошла'));
        }
        else {
            $this->journal(EVENT_CORE_AI_COMMAND, $text);
        }
    }

    /** Добавляет серверное состояние, не перекрывая ответ команды */
    private function dialog(array $answer): array
    {
        return array_merge($this->conversation()->state(), $answer);
    }

    /**
     * Проверяет команду, не исполняя её. Нужен, чтобы сообщить модели о неправильных
     * аргументах до того, как редактор увидит предложение.
     *
     * @param array $command вид {"tool":..., "args":...}
     * @return array<string,mixed> success и errors, где поле => сообщение
     * @api
     */
    public function check(array $command): array
    {
        $name = trim((string) ($command['tool'] ?? ''));
        $args = $this->args($command);

        $definition = $this->definition($name);
        [$errors, $clean] = $this->validate($name, $args, $definition);

        if ($errors) {
            return $this->failure($name, $errors);
        }

        return ['success' => true, 'tool' => $name, 'args' => $clean];
    }

    /**
     * Исполняет команду или предлагает её на подтверждение.
     *
     * Команду только для чтения выполняют сразу. Команду, которая меняет данные, сначала
     * прогоняют с dry_run и кладут в сеанс: ответ просит подтверждения, а повторный вызов
     * с $confirmed = true исполняет то, что лежит в сеансе, а не то, что прислали снова.
     *
     * В режиме «Только чтение» записывающую команду не исполняют: dry_run тоже не нужен,
     * потому что подтверждать после него было бы нечего.
     *
     * @param array $command вид {"tool":..., "args":...}
     * @param bool $confirmed 1 - подтвердить отложенную команду, $command не смотрят
     * @return array<string,mixed> success, tool, message, changes, needs_confirm, errors
     * @api
     */
    public function run(array $command, bool $confirmed = false): array
    {
        if ($confirmed) {
            return $this->confirm();
        }

        $name = trim((string) ($command['tool'] ?? ''));
        $args = $this->args($command);

        $definition = $this->definition($name);
        [$errors, $args] = $this->validate($name, $args, $definition);

        if ($errors) {
            return $this->failure($name, $errors);
        }

        if (!empty($definition['annotations']['readOnlyHint'])) {
            return $this->execute($name, $args);
        }

        if (self::readOnly()) {
            return $this->refused($name);
        }

        $answer = $this->execute($name, array_merge($args, ['dry_run' => 1]));

        if (!$answer['success']) {
            return $answer;
        }

        if (!$this->store($name, $args, $answer)) {
            $answer['success'] = false;
            $answer['message'] = 'Команда не записана: нет сеанса админки, в котором держат ожидание';

            return $answer;
        }

        $answer['needs_confirm'] = true;
        $answer['expires_in']    = self::CONFIRM_TTL;
        $answer['dry_run']       = true;

        return $answer;
    }

    /**
     * Исполняет команду, которую показали пользователю.
     *
     * @return array<string,mixed>
     * @api
     */
    public function confirm(): array
    {
        $pending = $this->pending();

        if (self::readOnly()) {
            $this->conversation()->awaiting(Conversation::AWAITING_USER);
            return $this->dialog($this->refused((string) ($pending['tool'] ?? '')));
        }

        if ($pending === null) {
            $this->conversation()->awaiting(Conversation::AWAITING_USER);
            return $this->dialog([
                'success' => false,
                'tool' => '',
                'message' => 'Ни одна команда не ждёт подтверждения',
            ]);
        }

        $this->erase();

        if ((int) $pending['user'] !== (int) $this->user->id) {
            $this->conversation()->awaiting(Conversation::AWAITING_USER);
            return $this->dialog([
                'success' => false,
                'tool' => '',
                'message' => 'Команду подготовил другой пользователь',
            ]);
        }

        if (time() - (int) $pending['at'] > self::CONFIRM_TTL) {
            $this->conversation()->awaiting(Conversation::AWAITING_USER);
            return $this->dialog([
                'success' => false,
                'tool' => '',
                'message' => 'Команда устарела, назовите её заново',
            ]);
        }

        $answer = $this->execute((string) $pending['tool'], (array) $pending['args']);

        if ($answer['success']) {
            $answer['confirmed'] = true;
        }
        else {
            // команда не прошла при записи - показывать её снова незачем
            $answer['message'] = (string) ($answer['message'] ?? 'Команда не исполнилась');
        }

        $this->conversation()->addResult((string) $pending['tool'], $answer);
        $this->conversation()->awaiting(Conversation::AWAITING_USER);

        return $this->dialog($answer);
    }

    /**
     * Отменяет ожидающую подтверждения команду.
     *
     * @return array<string,mixed>
     * @api
     */
    public function cancel(): array
    {
        $had = $this->erase();
        $this->conversation()->awaiting(Conversation::AWAITING_USER);

        return $this->dialog([
            'success' => true,
            'message' => $had ? 'Команда снята' : 'Ожидающих команд нет',
        ]);
    }

    /**
     * Команда, которая ждёт подтверждения: имя, аргументы и что показывали редактору.
     *
     * @return array<string,mixed>|null null — ничего не отложено
     * @api
     */
    public function pending(): ?array
    {
        $session = Application::getInstance()->getSession();
        $pending = $session ? $session[self::PENDING] : null;

        return is_array($pending) && isset($pending['tool']) ? $pending : null;
    }

    /**
     * Включает и выключает режим «Только чтение».
     *
     * Включение снимает команду, которая ждёт подтверждения: её показали в другом режиме,
     * и подтверждать её после переключения редактор уже не собирался.
     *
     * @param bool $on
     * @return array<string,mixed> success, read_only, message
     * @api
     */
    public function setReadOnly(bool $on): array
    {
        $session = Application::getInstance()->getSession();

        if (!$session) {
            return [
                'success'   => false,
                'read_only' => $this->readOnly(),
                'message'   => 'Режим не переключён: нет сеанса админки, в котором его держат',
            ];
        }

        if ($on) {
            $session[self::READONLY] = true;
        }
        else {
            unset($session[self::READONLY]);
        }

        $dropped = $on ? $this->erase() : false;
        if ($dropped) {
            $this->conversation()->awaiting(Conversation::AWAITING_USER);
        }

        $message = $on
            ? ($dropped
                ? 'Режим «Только чтение» включён: ожидающую команду снял'
                : 'Режим «Только чтение» включён: ассистент читает данные, но не меняет их')
            : 'Режим «Только чтение» выключен: правка снова просит подтверждения';

        $this->journal(EVENT_CORE_AI_COMMAND, $message);

        return ['success' => true, 'read_only' => $on, 'message' => $message];
    }

    /**
     * Отказ записывать в режиме «Только чтение».
     *
     * Команду не исполняют и в сеанс не кладут: кнопки подтверждения в ответ нет, и прямым
     * запросом confirm() такая команда тоже не пройдёт.
     *
     * @param string $name имя команды, которую не исполнили
     * @return array<string,mixed>
     */
    private function refused(string $name): array
    {
        return [
            'success'   => false,
            'tool'      => $name,
            'read_only' => true,
            'message'   => 'Режим «Только чтение» включён: данные сайта не меняю',
        ];
    }

    // ----------------------------------------------------------------- internals

    /**
     * Выполняет инструмент и сводит его ответ к виду, удобному для интерфейса.
     *
     * @param string $name имя инструмента из реестра
     * @param array $args аргументы вызова
     * @return array<string,mixed>
     */
    private function execute(string $name, array $args): array
    {
        $this->mark($name, $args);

        $answer = $this->tools->call($name, $args);
        $body   = (array) ($answer['structuredContent'] ?? []);
        $ok     = empty($answer['isError']);

        $out = ['success' => $ok, 'tool' => $name];

        if (isset($body['message'])) {
            $out['message'] = (string) $body['message'];
        }

        if (isset($body['changes']) && is_array($body['changes'])) {
            $out['changes'] = $body['changes'];
        }

        if (isset($body['dry_run'])) {
            $out['dry_run'] = (bool) $body['dry_run'];
        }

        if ($ok) {
            $out['result'] = $body;
            $target = self::target($body);

            if ($target !== null) {
                $out['target'] = $target;
            }
        }
        else {
            $out['message'] = (string) ($body['error'] ?? $out['message'] ?? 'Команда не прошла');

            if (!empty($body['errors']) && is_array($body['errors'])) {
                $out['errors'] = $body['errors'];
            }
        }

        return $out;
    }

    /**
     * Найденный командой объект: чем его назвать и где открыть в админке.
     *
     * Команды отдают материал, раздел и строку поиска модуля по-разному, а вкладка должна
     * показывать запись одним способом: по ней редактор проверяет, туда ли он смотрит.
     * Списки материалов и разделов одним объектом не сводятся — их выводит результат команды.
     *
     * @param array $body результат команды
     * @return array<string,mixed>|null null — объект не назван
     */
    private static function target(array $body): ?array
    {
        foreach (['material', 'section'] as $key) {
            $row = (array) ($body[$key] ?? []);

            if (!empty($row['bo_url'])) {
                return [
                    'kind'   => $key,
                    'name'   => (string) ($row['name'] ?? $row['alias'] ?? ''),
                    'bo_url' => (string) $row['bo_url'],
                ];
            }
        }

        // запись модуля: адрес карточки даёт реестр сущностей, он настоящий, а не токен админки
        $items = array_values((array) ($body['items'] ?? []));

        if (count($items) === 1 && !empty($items[0]['link'])) {
            $row = (array) $items[0];

            return [
                'kind' => (string) ($body['entity'] ?? ''),
                'name' => (string) ($row['title'] ?? $row['name'] ?? $row['id'] ?? ''),
                'href' => (string) $row['link'],
            ];
        }

        return null;
    }

    /**
     * Помечает в журнале аудита, что изменение сделал ассистент, и по какой команде.
     *
     * Метку берут из имени и аргументов, чтобы по ней найти все шаги одного задания:
     * dry_run и запись помечены одинаково.
     *
     * @param string $name
     * @param array $args
     * @return void
     */
    private function mark(string $name, array $args): void
    {
        unset($args['dry_run']);

        $application = Application::getInstance();
        $application->setUser($this->user);
        $application->setRequestSource('AI ' . substr(self::fingerprint($name, $args), 0, 8));
    }

    /**
     * @param string $name
     * @param array $args
     * @return string
     */
    private static function fingerprint(string $name, array $args): string
    {
        return sha1($name . ':' . json_encode($args, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Кладёт команду в сеанс пользователя до подтверждения.
     *
     * Вместе с командой хранят и то, что редактор увидел: список изменений и найденный
     * объект. Подтверждение приходит из сеанса, и после перезагрузки вкладки показывать
     * надо ровно ту же правку, а не собранную заново по имени команды.
     *
     * @param string $name
     * @param array $args
     * @param array $answer ответ dry_run, который показали
     * @return bool удалось ли сохранить
     */
    private function store(string $name, array $args, array $answer): bool
    {
        $session = Application::getInstance()->getSession();

        if (!$session) {
            return false;
        }

        $session[self::PENDING] = [
            'tool'  => $name,
            'args'  => $args,
            'at'    => time(),
            'user'  => (int) $this->user->id,
            'trace' => substr(self::fingerprint($name, $args), 0, 8),
            'shown' => array_filter([
                'message' => (string) ($answer['message'] ?? ''),
                'changes' => (array) ($answer['changes'] ?? []),
                'target'  => (array) ($answer['target'] ?? []),
            ], static fn($v) => $v !== '' && $v !== []),
        ];

        return true;
    }

    /**
     * Убирает команду из сеанса.
     *
     * @return bool была ли команда
     */
    private function erase(): bool
    {
        $session = Application::getInstance()->getSession();

        if (!$session || !isset($session[self::PENDING])) {
            return false;
        }

        unset($session[self::PENDING]);

        return true;
    }

    /**
     * Записывает в журнал аудита, как фраза превратилась в команду.
     *
     * События идут через общий обработчик: он же решает, сохранять ли запись, и подставляет
     * автора. Ошибка журнала не должна оставлять редактора без ответа.
     *
     * @param string|int $code EVENT_CORE_AI_COMMAND или EVENT_CORE_AI_ERROR
     * @param string $text
     * @return void
     */
    private function journal($code, string $text): void
    {
        try {
            Event::trigger($code, ['message' => $text]);
        }
        catch (\Throwable) {
            // журнал не оставляет редактора без ответа
        }
    }

    /**
     * Короткая цитата фразы: длинное задание в журнале только мешает.
     *
     * @param string $text
     * @return string
     */
    private static function quote(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_strlen($text) > 200 ? rtrim(mb_substr($text, 0, 200)) . '…' : $text;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function definitions(): array
    {
        if ($this->definitions === null) {
            $this->definitions = $this->tools->definitions();
        }

        return $this->definitions;
    }

    /**
     * Описание инструмента из реестра по его имени.
     *
     * @param string $name
     * @return array<string,mixed>|null null — такой команды сайт не знает
     */
    private function definition(string $name): ?array
    {
        if ($name === '' || !$this->tools->has($name)) {
            return null;
        }

        foreach ($this->definitions() as $tool) {
            if ((string) ($tool['name'] ?? '') === $name) {
                return (array) $tool;
            }
        }

        return null;
    }

    /**
     * Аргументы команды: их могут прислать и строкой JSON.
     *
     * @param array $command
     * @return array
     */
    private function args(array $command): array
    {
        $args = $command['args'] ?? [];

        if (is_string($args)) {
            $args = json_decode($args, true);
        }

        return is_array($args) ? $args : [];
    }

    /**
     * Сверяет аргументы со схемой инструмента и приводит их к типу из схемы.
     *
     * Из HTTP значения приходят строками, поэтому число и флаг сначала приводят, а потом
     * сравнивают с enum. Вложенные поля не проверяют: годность значений материалов решает
     * схема типа, которую знает контроллер API, - он и ответит ошибкой на поле.
     *
     * @param string $name
     * @param array $args
     * @param array|null $definition
     * @return array{0:array<string,string>,1:array} ошибки и приведённые аргументы
     */
    private function validate(string $name, array $args, ?array $definition): array
    {
        if ($definition === null) {
            if ($name === '') {
                return [['tool' => 'Нужно назвать команду'], []];
            }

            return [[$name => 'Команды "' . $name . '" нет среди инструментов сайта'], []];
        }

        $schema     = (array) ($definition['inputSchema'] ?? []);
        $properties = (array) ($schema['properties'] ?? []);
        $errors     = [];

        if (($schema['additionalProperties'] ?? true) === false) {
            $allowed = array_keys($properties);

            foreach (array_keys($args) as $key) {
                if (!in_array((string) $key, $allowed, true)) {
                    $errors[(string) $key] = 'Команда "' . $name . '" не принимает параметр "' . $key
                        . '"; доступны ' . self::enumerated($allowed);
                }
            }
        }

        foreach ((array) ($schema['required'] ?? []) as $key) {
            if (!isset($args[$key]) || $args[$key] === '') {
                $errors[(string) $key] = 'Нужно указать "' . $key . '"';
            }
        }

        $clean = [];

        foreach ($args as $key => $value) {
            $key = (string) $key;

            if (isset($errors[$key])) {
                continue;
            }

            $spec  = (array) ($properties[$key] ?? []);
            $type  = $spec['type'] ?? null;
            $value = self::cast($value, $type);

            if ($value === null && $type !== null) {
                $errors[$key] = 'Параметр "' . $key . '" ждёт ' . self::types($type);
                continue;
            }

            if (isset($spec['enum']) && is_array($spec['enum']) && !in_array($value, $spec['enum'], false)) {
                $errors[$key] = 'Значение "' . $key . '" не подходит: ждут ' . self::enumerated($spec['enum']);
                continue;
            }

            $clean[$key] = $value;
        }

        return [$errors, $clean];
    }

    /**
     * Приводит значение к типу из схемы инструмента; null — тип не подходит.
     *
     * @param mixed $value
     * @param string|array|null $type
     * @return mixed
     */
    private static function cast($value, $type)
    {
        if ($type === null) {
            return $value;
        }

        foreach ((array) $type as $one) {
            switch ($one) {
                case 'integer':
                    if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value))) {
                        return (int) $value;
                    }
                    break;

                case 'number':
                    if (is_numeric($value)) {
                        return $value + 0;
                    }
                    break;

                case 'boolean':
                    $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if ($bool !== null) {
                        return $bool;
                    }
                    break;

                case 'string':
                    if (is_scalar($value)) {
                        return (string) $value;
                    }
                    break;

                case 'array':
                case 'object':
                    if (is_array($value)) {
                        return $value;
                    }
                    break;
            }
        }

        return null;
    }

    /**
     * @param array $values
     * @return string
     */
    private static function enumerated(array $values): string
    {
        return implode(', ', array_map(static fn($v) => '"' . $v . '"', $values));
    }

    /**
     * @param string|array $type
     * @return string
     */
    private static function types($type): string
    {
        return implode(' или ', array_map('strval', (array) $type));
    }

    /**
     * @param string $name
     * @param array<string,string> $errors
     * @return array<string,mixed>
     */
    private function failure(string $name, array $errors): array
    {
        return [
            'success' => false,
            'tool'    => $name,
            'errors'  => $errors,
            'message' => 'Команда не прошла проверку',
        ];
    }
}
