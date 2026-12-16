<?php
/**
 * Fastsite CMS 3
 *
 * ИИ-ассистент админки: обращение к языковой модели.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Ai;

use Cetera\Application;

/**
 * Переводит фразу редактора в команду сайта.
 *
 * Модель берут из настроек сайта: адрес, имя, ключ и таймаут лежат в .prefs, поэтому
 * на клиентском сайте поднимают свою и тексты не уходят наружу. Формат обмена -
 * chat/completions, его говорят и свои серверы, и внешние.
 *
 * Класс ничего не исполняет. Он отдаёт команду вида
 *
 *     {"tool": "update_material", "args": {"id": 12, "publish": 0}}
 *
 * а дальше её проверяет по реестру инструментов и исполняет Assistant. Свободный ответ
 * модели здесь не превращают ни в какой код: если команды в ответе нет, это ошибка, и
 * редактора просят уточнить задание.
 *
 * Транспорт подставляют конструктором (handler) - так тесты говорят с моделью, не выходя
 * в сеть. Ключ доступа не попадает ни в один ответ и ни одну запись журнала.
 *
 * @package FastsiteCMS
 */
class Provider
{
    /** Настройка .prefs: адрес эндпоинта языковой модели */
    public const PREF_ENDPOINT = 'ai_endpoint';

    /** Настройка .prefs: имя модели */
    public const PREF_MODEL = 'ai_model';

    /** Настройка .prefs: ключ доступа, если модель его требует */
    public const PREF_KEY = 'ai_key';

    /** Настройка .prefs: сколько секунд ждут ответа */
    public const PREF_TIMEOUT = 'ai_timeout';

    /** Таймаут по умолчанию: модель думает дольше, чем контроллер сайта */
    public const DEFAULT_TIMEOUT = 60;

    /** Сколько знаков ответа провайдера оставляют в сообщении об ошибке */
    private const BODY_LIMIT = 300;

    /** @var string адрес эндпоинта из настройки */
    private $endpoint = '';

    /** @var string имя модели из настройки */
    private $model = '';

    /** @var string ключ доступа; наружу не отдаётся */
    private $key = '';

    /** @var int секунд ждут ответа */
    private $timeout = self::DEFAULT_TIMEOUT;

    /** @var callable|\GuzzleHttp\HandlerStack|null транспорт: тест подставляют свой */
    private $handler;

    /**
     * @param array $config endpoint, model, key, timeout и handler; по умолчанию берут из .prefs
     */
    public function __construct(array $config = [])
    {
        $application = Application::getInstance();

        $this->endpoint = trim((string) ($config['endpoint'] ?? $application->getVar(self::PREF_ENDPOINT) ?? ''));
        $this->model    = trim((string) ($config['model'] ?? $application->getVar(self::PREF_MODEL) ?? ''));
        $this->key      = trim((string) ($config['key'] ?? $application->getVar(self::PREF_KEY) ?? ''));
        $this->timeout  = (int) ($config['timeout'] ?? $application->getVar(self::PREF_TIMEOUT) ?: self::DEFAULT_TIMEOUT);
        $this->handler  = $config['handler'] ?? null;

        if ($this->timeout < 1) {
            $this->timeout = self::DEFAULT_TIMEOUT;
        }
    }

    /**
     * Настроена ли модель: без адреса и имени просить нечего.
     *
     * Ключ не обязателен - свои серверы часто работают без него.
     *
     * @return bool
     * @api
     */
    public static function configured(): bool
    {
        $application = Application::getInstance();

        return trim((string) $application->getVar(self::PREF_ENDPOINT)) !== ''
            && trim((string) $application->getVar(self::PREF_MODEL)) !== '';
    }

    /**
     * Имя модели для журнала и интерфейса.
     *
     * @return string
     * @api
     */
    public function model(): string
    {
        return $this->model;
    }

    /**
     * Просит модель составить команду сайта по фразе редактора.
     *
     * @param string $phrase задание, написанное текстом
     * @param array $definitions описания инструментов сайта из Cetera\Mcp\Tools
     * @param array $context разделы, типы материалов и сущности, подходящие фразе (Cetera\Ai\Context)
     * @return array<string,mixed> success, command, text, model, reason, message, retry
     * @api
     */
    public function reply(string $phrase, array $definitions, array $context = []): array
    {
        $phrase = trim($phrase);

        if ($phrase === '') {
            return $this->failure('Нужно написать, что сделать');
        }

        if ($this->endpoint === '' || $this->model === '') {
            return $this->failure('Модель не настроена: укажите ' . self::PREF_ENDPOINT . ' и '
                . self::PREF_MODEL . ' в .prefs');
        }

        $sent = microtime(true);
        $answer = $this->request($phrase, $definitions, $context);

        $answer['elapsed'] = round(microtime(true) - $sent, 2);
        $answer['model']   = $this->model;

        return $answer;
    }

    // ----------------------------------------------------------------- internals

    /**
     * Делает запрос к эндпоинту и разбирает ответ.
     *
     * @param string $phrase
     * @param array $definitions
     * @param array $context
     * @return array<string,mixed>
     */
    private function request(string $phrase, array $definitions, array $context = []): array
    {
        $headers = ['Content-Type' => 'application/json'];

        if ($this->key !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->key;
        }

        $options = [
            'timeout'         => $this->timeout,
            'connect_timeout' => min(10, $this->timeout),
            'http_errors'     => false,
        ];

        if ($this->handler !== null) {
            $options['handler'] = $this->handler;
        }

        try {
            $client   = new \GuzzleHttp\Client($options);
            $response = $client->post($this->endpoint, [
                'headers' => $headers,
                'json'    => [
                    'model'       => $this->model,
                    'messages'    => [
                        ['role' => 'system', 'content' => $this->instructions($definitions, $context)],
                        ['role' => 'user', 'content' => $phrase],
                    ],
                    // команда нужна та же, что и в прошлый раз: температура тут мешает
                    'temperature' => 0,
                ],
            ]);
        }
        catch (\Throwable $e) {
            // guzzle называет причину: адрес не найден, ответ не пришёл, кончился таймаут
            return $this->failure('Модель не ответила: ' . $this->safe($e->getMessage()), true);
        }

        $code = (int) $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($code < 200 || $code >= 300) {
            // повтор предлагают при 429 и ошибках самой службы: она может освободиться,
            // а отказ по ключу или правам повтор не меняет
            return $this->failure(
                'Модель ответила ' . $code . ': ' . $this->excerpt($body),
                $code === 429 || $code >= 500
            );
        }

        if (trim($body) === '') {
            return $this->failure('Модель вернула пустой ответ', true);
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            return $this->failure('Модель ответила не JSON: ' . $this->excerpt($body), true);
        }

        $content = self::content($data);

        if ($content === null) {
            return $this->failure('В ответе модели нет текста: ' . $this->excerpt($body), true);
        }

        $command = self::command($content);

        if ($command === null) {
            return $this->failure('Модель не назвала команду сайта: ' . $this->excerpt($content), true);
        }

        if ($command['tool'] === '') {
            // модель посчитала, что её просят сделать невозможное - её объяснение показываем
            return $this->failure($command['reason'] !== ''
                ? 'Модель отказалась выполнить задание: ' . $command['reason']
                : 'Модель не нашла подходящую команду');
        }

        $out = [
            'success' => true,
            'command' => ['tool' => $command['tool'], 'args' => $command['args']],
            'text'    => $content,
        ];

        if ($command['reason'] !== '') {
            $out['reason'] = $command['reason'];
        }

        return $out;
    }

    /**
     * System-сообщение: какие команды есть, что известно о сайте и в каком виде отвечать.
     *
     * Команды кладут те же, что видит MCP-клиент: реестр сайта и есть белый список. Контекст
     * фразы собирает Cetera\Ai\Context - без него модель не знала бы ни id разделов, ни полей
     * типа, ни записей модулей, и просила бы уточнить на каждом шаге.
     *
     * @param array $definitions
     * @param array $context
     * @return string
     */
    private function instructions(array $definitions, array $context = []): string
    {
        $tools = [];

        foreach ($definitions as $tool) {
            $schema     = (array) ($tool['inputSchema'] ?? []);
            $properties = [];

            foreach ((array) ($schema['properties'] ?? []) as $name => $spec) {
                $properties[(string) $name] = array_filter([
                    'type'        => $spec['type'] ?? null,
                    'enum'        => $spec['enum'] ?? null,
                    'description' => $spec['description'] ?? null,
                ], static fn($v) => $v !== null);
            }

            $tools[] = array_filter([
                'tool'        => (string) ($tool['name'] ?? ''),
                'description' => (string) ($tool['description'] ?? ''),
                'args'        => $properties,
                'required'    => (array) ($schema['required'] ?? []),
                'read_only'   => !empty($tool['annotations']['readOnlyHint']) ? true : null,
            ], static fn($v) => $v !== null && $v !== [] && $v !== '');
        }

        $text = "Ты ассистент админки сайта на FastSite CMS. По заданию редактора выбери одну "
            . "команду из списка и верни строго один JSON-объект без пояснений и без разметки: "
            . "{\"tool\":\"имя команды\",\"args\":{...}}. Команду бери только из списка, аргументы "
            . "- только те, что есть в этой команде. Числовые id разделов и материалов выдумывать "
            . "нельзя: возьми их из контекста задания, из аргументов команды или попроси уточнить. "
            . "Если ни одна команда не подходит, верни {\"tool\":\"\",\"reason\":\"почему\"} - подменять "
            . "просимое действие частичным, обратимым или соседним нельзя. Ассистент не удаляет "
            . "материалы, не правит серверы сайта и не трогает права доступа групп: на \"удали "
            . "материал 12\" верни {\"tool\":\"\",\"reason\":\"удаления материала в списке команд нет\"}, "
            . "а не update_material со {\"publish\":0}."
            . "\n\nКоманды сайта: " . json_encode($tools, JSON_UNESCAPED_UNICODE);

        if ($context !== []) {
            // контекст называют последним: он ближе всех к заданию редактора
            $text .= "\n\nРазделы, типы материалов и сущности, которые подходят заданию: "
                . json_encode($context, JSON_UNESCAPED_UNICODE);
        }

        return $text;
    }

    /**
     * Текст ответа модели: chat/completions и его клоны говорят по-разному.
     *
     * @param array $data
     * @return string|null
     */
    private static function content(array $data): ?string
    {
        $choice = (array) ($data['choices'][0] ?? []);
        $text   = $choice['message']['content'] ?? $choice['text'] ?? $data['output_text'] ?? null;

        if (is_array($text)) {
            // у некоторых серверов содержимое - список блоков
            $text = implode(' ', array_map(static fn($b) => (string) (is_array($b) ? ($b['text'] ?? '') : $b), $text));
        }

        return is_string($text) && trim($text) !== '' ? $text : null;
    }

    /**
     * Команда из текста модели: её могут прислать и с пояснением или в блоке кода.
     *
     * @param string $content
     * @return array{tool:string,args:array,reason:string}|null null — JSON в ответе не найден
     */
    private static function command(string $content): ?array
    {
        $data = self::json($content);

        if ($data === null) {
            return null;
        }

        // модель иногда возвращает список: берут первую команду, остальное скажет проверка
        if (isset($data['commands']) && is_array($data['commands']) && $data['commands'] !== []) {
            $data = (array) reset($data['commands']);
        }

        if (!isset($data['tool'])) {
            return null;
        }

        $args = $data['args'] ?? [];

        if (is_string($args)) {
            $args = json_decode($args, true);
        }

        return [
            'tool'   => trim((string) $data['tool']),
            'args'   => is_array($args) ? $args : [],
            'reason' => trim((string) ($data['reason'] ?? '')),
        ];
    }

    /**
     * Первый JSON-объект в тексте ответа.
     *
     * @param string $content
     * @return array|null
     */
    private static function json(string $content): ?array
    {
        $text = trim($content);

        // модель часто оборачивает ответ в блок кода, хотя её просили этого не делать
        if (preg_match('/```(?:json)?\s*(.+?)\s*```/is', $text, $m)) {
            $text = trim($m[1]);
        }

        $data = json_decode($text, true);

        if (is_array($data)) {
            return $data;
        }

        $from = strpos($text, '{');
        $to   = strrpos($text, '}');

        if ($from !== false && $to !== false && $to > $from) {
            $data = json_decode(substr($text, $from, $to - $from + 1), true);

            return is_array($data) ? $data : null;
        }

        return null;
    }

    /**
     * Ответ модели, который не стал командой.
     *
     * Флаг retry говорит интерфейсу, что причину правит не пользователь: адрес не найден,
     * служба отвечает ошибкой или прислала непонятное. Такую фразу предлагают повторить.
     * Отказ модели и её ненастроенность повтором не снимаются, поэтому там флага нет.
     *
     * @param string $message
     * @param bool $retry повторять ли запрос
     * @return array<string,mixed>
     */
    private function failure(string $message, bool $retry = false): array
    {
        $out = ['success' => false, 'message' => $this->safe($message)];

        if ($retry) {
            $out['retry'] = true;
        }

        return $out;
    }

    /**
     * Обрезает длинный ответ и стирает ключ, если он куда-то попал.
     *
     * @param string $text
     * @return string
     */
    private function excerpt(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        if (mb_strlen($text) > self::BODY_LIMIT) {
            $text = rtrim(mb_substr($text, 0, self::BODY_LIMIT)) . '…';
        }

        return $this->safe($text);
    }

    /**
     * @param string $text
     * @return string
     */
    private function safe(string $text): string
    {
        if ($this->key !== '' && strlen($this->key) > 3) {
            $text = str_ireplace($this->key, '***', $text);
        }

        return $text;
    }
}
