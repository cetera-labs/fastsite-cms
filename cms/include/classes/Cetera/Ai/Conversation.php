<?php
/**
 * Fastsite CMS 3
 *
 * ИИ-ассистент админки: история и состояние диалога в сеансе редактора.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Ai;

use Cetera\Application;
use Cetera\User;

/**
 * Хранит диалог на сервере и отдаёт его модели целиком.
 *
 * Браузер получает идентификатор и revision, но не становится источником истории. Каждое
 * изменение увеличивает revision: параллельный запрос со старой версией отклоняют, а панель
 * заново читает состояние. Ожидающая запись здесь не дублируется: её держит Assistant в ai_pending.
 */
class Conversation
{
    public const AWAITING_USER = 'awaiting_user';
    public const AWAITING_CONFIRMATION = 'awaiting_confirmation';
    public const AWAITING_RETRY = 'awaiting_retry';

    public const EVENT_LIMIT = 24;
    public const CHAR_LIMIT = 32000;
    public const PHRASE_LIMIT = 4000;
    public const TOOL_LIMIT = 12000;

    private const KEY = 'ai_conversation';
    private const LIST_LIMIT = 20;
    private const STRING_LIMIT = 1000;

    /** @var User пользователь, которому принадлежит диалог */
    private $user;

    /** @var object хранилище сеанса с ArrayAccess; тест подставляет ArrayObject */
    private $session;

    /** @var array<string,mixed> */
    private $data;

    public function __construct(?User $user = null, ?\ArrayAccess $session = null)
    {
        $this->user = $user ?: Application::getInstance()->getUser();
        $this->session = $session ?: Application::getInstance()->getSession() ?: new \ArrayObject();

        $stored = $this->session[self::KEY] ?? null;
        if (is_array($stored) && isset($stored['id'], $stored['user'], $stored['revision'], $stored['state'], $stored['events'])) {
            $this->data = $stored;
        }
        else {
            $this->data = $this->fresh();
            $this->session[self::KEY] = $this->data;
        }
    }

    /** Публичное состояние для панели и следующего запроса */
    public function state(): array
    {
        if (!$this->owned()) {
            return $this->public($this->fresh(), false, 'Диалог принадлежит другому пользователю');
        }

        return $this->public($this->data);
    }

    /** Проверяет идентификатор и версию из браузера; null — запрос можно продолжить */
    public function accept(?string $id, ?int $revision): ?array
    {
        if (!$this->owned()) {
            return $this->state();
        }

        if ($id !== null && $id !== '' && !hash_equals((string) $this->data['id'], $id)) {
            return $this->conflict('Диалог не найден, показано актуальное состояние');
        }

        if ($revision !== null && $revision !== (int) $this->data['revision']) {
            return $this->conflict('Диалог уже изменился, показано актуальное состояние');
        }

        return null;
    }

    public function status(): string
    {
        return (string) $this->data['state'];
    }

    /** События истории в том виде, в каком они хранятся */
    public function events(): array
    {
        return array_values((array) $this->data['events']);
    }

    /** Сообщения для Provider::complete() */
    public function messages(): array
    {
        $messages = [];

        foreach ($this->events() as $event) {
            $type = (string) ($event['type'] ?? '');

            if ($type === 'user') {
                $messages[] = ['role' => 'user', 'content' => (string) ($event['content'] ?? '')];
            }
            elseif ($type === 'assistant') {
                $messages[] = ['role' => 'assistant', 'content' => (string) ($event['content'] ?? '')];
            }
            elseif ($type === 'tool_call') {
                $messages[] = ['role' => 'assistant', 'content' => (string) json_encode([
                    'type' => Provider::TYPE_TOOL,
                    'tool' => (string) ($event['name'] ?? ''),
                    'args' => (array) ($event['args'] ?? []),
                ], JSON_UNESCAPED_UNICODE)];
            }
            elseif ($type === 'tool_result') {
                $messages[] = [
                    'role' => 'tool',
                    'name' => (string) ($event['name'] ?? ''),
                    'content' => (array) ($event['content'] ?? []),
                ];
            }
        }

        return $messages;
    }

    /** Последняя фраза редактора: по ней повторно строят контекст сайта */
    public function lastPhrase(): string
    {
        foreach (array_reverse($this->events()) as $event) {
            if (($event['type'] ?? '') === 'user') {
                return (string) ($event['content'] ?? '');
            }
        }

        return '';
    }

    public function addUser(string $phrase): void
    {
        $phrase = trim($phrase);
        if ($phrase === '') {
            throw new \InvalidArgumentException('Нужно написать, что сделать');
        }
        if (mb_strlen($phrase, 'UTF-8') > self::PHRASE_LIMIT) {
            throw new \InvalidArgumentException('Фраза длиннее ' . self::PHRASE_LIMIT . ' знаков, разбейте задание на части');
        }

        $this->data['error'] = '';
        $this->data['state'] = self::AWAITING_USER;
        $this->append(['type' => 'user', 'content' => $phrase, 'at' => time()]);
    }

    /** Решение модели: текстовое сообщение либо вызов инструмента */
    public function addDecision(array $reply): void
    {
        $type = (string) ($reply['type'] ?? '');
        if ($type === Provider::TYPE_TOOL) {
            $command = (array) ($reply['command'] ?? []);
            $this->append([
                'type' => 'tool_call',
                'name' => (string) ($command['tool'] ?? ''),
                'args' => (array) ($command['args'] ?? []),
                'at' => time(),
            ]);
            return;
        }

        $this->append([
            'type' => 'assistant',
            'decision' => $type,
            'content' => (string) ($reply['text'] ?? ''),
            'at' => time(),
        ]);
    }

    public function addResult(string $tool, array $result): void
    {
        $this->append([
            'type' => 'tool_result',
            'name' => $tool,
            'content' => $this->fitResult($result),
            'at' => time(),
        ]);
    }

    public function awaiting(string $state, string $error = ''): void
    {
        if (!in_array($state, [self::AWAITING_USER, self::AWAITING_CONFIRMATION, self::AWAITING_RETRY], true)) {
            throw new \InvalidArgumentException('Неизвестное состояние диалога: ' . $state);
        }

        $this->data['state'] = $state;
        $this->data['error'] = $error;
        $this->save();
    }

    /** Новый диалог с новым идентификатором; ожидающую запись проверяет Assistant */
    public function reset(): array
    {
        $this->data = $this->fresh();
        $this->session[self::KEY] = $this->data;

        return $this->state();
    }

    private function fresh(): array
    {
        return [
            'id' => bin2hex(random_bytes(8)),
            'user' => (int) $this->user->id,
            'revision' => 1,
            'state' => self::AWAITING_USER,
            'events' => [],
            'error' => '',
        ];
    }

    private function owned(): bool
    {
        return (int) ($this->data['user'] ?? 0) === (int) $this->user->id;
    }

    private function public(array $data, bool $success = true, string $message = ''): array
    {
        return array_filter([
            'success' => $success,
            'dialog_id' => (string) $data['id'],
            'revision' => (int) $data['revision'],
            'state' => (string) $data['state'],
            'events' => array_values((array) $data['events']),
            'error' => (string) ($data['error'] ?? ''),
            'message' => $message,
        ], static fn($v) => $v !== '' && $v !== null);
    }

    private function conflict(string $message): array
    {
        return array_merge($this->state(), ['success' => false, 'conflict' => true, 'message' => $message]);
    }

    private function append(array $event): void
    {
        $this->data['events'][] = $event;
        $this->save();
    }

    private function save(): void
    {
        $this->fitHistory();
        $this->data['revision'] = (int) $this->data['revision'] + 1;
        $this->session[self::KEY] = $this->data;
    }

    /** Убирает старые события целыми блоками, не оставляя результат без вызова */
    private function fitHistory(): void
    {
        $events = array_values((array) $this->data['events']);

        while (count($events) > self::EVENT_LIMIT || $this->chars($events) > self::CHAR_LIMIT) {
            if ($events === []) {
                break;
            }

            $first = (string) ($events[0]['type'] ?? '');
            array_shift($events);
            if ($first === 'tool_call' && ($events[0]['type'] ?? '') === 'tool_result') {
                array_shift($events);
            }

            // если пара уже частично ушла из истории, одинокий результат модели не нужен
            if (($events[0]['type'] ?? '') === 'tool_result') {
                array_shift($events);
            }
        }

        $this->data['events'] = array_values($events);
    }

    private function chars(array $events): int
    {
        return mb_strlen((string) json_encode($events, JSON_UNESCAPED_UNICODE), 'UTF-8');
    }

    /** Сокращает списки и длинные поля, сохраняя результат действительным JSON */
    private function fitResult(array $result): array
    {
        $fitted = $this->limit($result);

        for ($n = 0; $n < 40 && $this->chars($fitted) > self::TOOL_LIMIT; $n++) {
            if (!$this->reduceList($fitted)) {
                break;
            }
        }

        if ($this->chars($fitted) <= self::TOOL_LIMIT) {
            return $fitted;
        }

        // даже необычно большой ответ плагина остаётся структурой, а не обрезанной строкой JSON
        $meta = [];
        foreach ($result as $key => $value) {
            if (is_int($value) || is_float($value) || is_bool($value)) {
                $meta[$key] = $value;
            }
            elseif (is_string($value) && mb_strlen($value, 'UTF-8') <= 255) {
                $meta[$key] = $value;
            }
        }

        return ['truncated' => true, 'meta' => $meta];
    }

    private function limit($value)
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                $out = array_map(fn($item) => $this->limit($item), array_slice($value, 0, self::LIST_LIMIT));
                if (count($value) > self::LIST_LIMIT) {
                    $out[] = ['truncated' => count($value) - self::LIST_LIMIT];
                }
                return $out;
            }

            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $this->limit($item);
            }
            return $out;
        }

        if (is_string($value) && mb_strlen($value, 'UTF-8') > self::STRING_LIMIT) {
            return rtrim(mb_substr($value, 0, self::STRING_LIMIT, 'UTF-8')) . '…';
        }

        return $value;
    }

    /** Убирает последний элемент первого найденного списка; возвращает false, если сокращать нечего */
    private function reduceList(array &$value): bool
    {
        foreach ($value as &$item) {
            if (is_array($item) && array_is_list($item) && count($item) > 1) {
                $last = array_pop($item);
                $lost = is_array($last) && isset($last['truncated']) ? (int) $last['truncated'] : 0;
                if (is_array($last) && isset($last['truncated'])) {
                    array_pop($item);
                }
                $item[] = ['truncated' => $lost + 1];
                return true;
            }
        }
        unset($item);

        foreach ($value as &$item) {
            if (is_array($item) && $this->reduceList($item)) {
                return true;
            }
        }
        unset($item);

        return false;
    }
}
