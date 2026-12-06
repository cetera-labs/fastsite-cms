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
 * ассистенту. Свободный ответ модели, SQL и PHP-код в этом классе не исполняют.
 *
 * Полномочия ассистент не придумывает: команду выполняет тот пользователь, который открыл
 * админку, а доступ к разделу проверяет контроллер API. Правка уходит в обычный журнал
 * аудита с автором и меткой команды - см. mark().
 *
 * Записывающую команду показывают до исполнения: сначала dry_run того же контроллера и
 * список изменений, затем подтверждение того же пользователя. Подтверждённую команду берут
 * из сеанса, а не из нового запроса: иначе клиент подставил бы то, что не показывали.
 *
 * @package FastsiteCMS
 */
class Assistant
{
    /** Сколько секунд ждут подтверждения команды */
    public const CONFIRM_TTL = 900;

    /** Настройка .prefs, включающая ассистента на сайте */
    public const PREF = 'ai_assistant';

    /** Ключ сеанса, в котором лежит ожидающая подтверждения команда */
    private const PENDING = 'ai_pending';

    /** @var User пользователь админки, от имени которого идут правки */
    private $user;

    /** @var Tools инструменты сайта */
    private $tools;

    /** @var array|null описания инструментов, прочитанные один раз на запрос */
    private $definitions;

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

        $answer = $this->execute($name, array_merge($args, ['dry_run' => 1]));

        if (!$answer['success']) {
            return $answer;
        }

        if (!$this->store($name, $args)) {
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

        if ($pending === null) {
            return ['success' => false, 'tool' => '', 'message' => 'Ни одна команда не ждёт подтверждения'];
        }

        $this->erase();

        if ((int) $pending['user'] !== (int) $this->user->id) {
            return ['success' => false, 'tool' => '', 'message' => 'Команду подготовил другой пользователь'];
        }

        if (time() - (int) $pending['at'] > self::CONFIRM_TTL) {
            return ['success' => false, 'tool' => '', 'message' => 'Команда устарела, назовите её заново'];
        }

        $answer = $this->execute((string) $pending['tool'], (array) $pending['args']);

        if ($answer['success']) {
            $answer['confirmed'] = true;
        }
        else {
            // команда не прошла при записи - показывать её снова незачем
            $answer['message'] = (string) ($answer['message'] ?? 'Команда не исполнилась');
        }

        return $answer;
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

        return ['success' => true, 'message' => $had ? 'Команда снята' : 'Ожидающих команд нет'];
    }

    /**
     * Команда, которая ждёт подтверждения: имя, аргументы и сколько времени осталось.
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
     * @param string $name
     * @param array $args
     * @return bool удалось ли сохранить
     */
    private function store(string $name, array $args): bool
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
