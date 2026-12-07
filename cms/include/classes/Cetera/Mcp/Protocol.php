<?php
/**
 * Fastsite CMS 3
 *
 * JSON-RPC часть MCP-сервера: initialize, ping, tools/list, tools/call.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Mcp;

/**
 * Читает сообщения MCP и собирает ответы.
 *
 * Сервер не ведёт состояний: сессий нет, событийный поток не открываем, поэтому на
 * каждое сообщение отвечаем одним JSON. Уведомление остаётся без ответа - транспорт
 * Streamable HTTP требует в этом случае 202 и пустое тело.
 *
 * Ошибки протокола отдает кодами JSON-RPC: неизвестный метод, неподходящие параметры,
 * сбой сервера. Ошибку самого инструмента такие коды не касаются - их инструмент
 * сообщает в результате, чтобы модель исправила аргументы и повторила вызов.
 *
 * @package FastsiteCMS
 */
class Protocol
{
    /** Редакции протокола, которые сервер понимает */
    private const REVISIONS = ['2025-11-25', '2025-06-18'];

    /** Ответ клиенту, если он запросил редакцию, которой нет в списке */
    private const LATEST = '2025-11-25';

    /** Тело запроса не разобралось как JSON */
    public const PARSE_ERROR = -32700;

    /** Пришло сообщение, не похожее на JSON-RPC */
    public const INVALID_REQUEST = -32600;

    /** Метода нет среди тех, что умеет сервер */
    public const METHOD_NOT_FOUND = -32601;

    /** Параметры метода не подходят */
    public const INVALID_PARAMS = -32602;

    /** Сервер не справился с запросом */
    public const INTERNAL_ERROR = -32603;

    /** Коды, которые сервер сообщает сам; остальные считают сбоем */
    private const CODES = [
        self::INVALID_REQUEST,
        self::METHOD_NOT_FOUND,
        self::INVALID_PARAMS,
        self::INTERNAL_ERROR,
    ];

    /**
     * @param Tools $tools инструменты, о которых спрашивает клиент
     */
    public function __construct(private Tools $tools)
    {
    }

    /**
     * Понимает ли сервер версию протокола из заголовка MCP-Protocol-Version.
     *
     * @param string $version
     * @return bool
     * @api
     */
    public static function supports(string $version): bool
    {
        return in_array($version, self::REVISIONS, true);
    }

    /**
     * Ответ об ошибке разбора: контроллер получает её до того, как появится Protocol.
     *
     * @param string $message
     * @return array
     * @api
     */
    public static function parseError(string $message): array
    {
        return self::error(null, self::PARSE_ERROR, $message);
    }

    /**
     * Обрабатывает одно сообщение или пакет сообщений.
     *
     * @param mixed $message уже разобранный JSON запроса
     * @return array{status:int, body:array|null} код ответа и его тело; тело null - отвечать не на что
     * @api
     */
    public function handle($message): array
    {
        if (is_array($message) && $message !== [] && array_is_list($message)) {
            $answers = [];

            foreach ($message as $item) {
                $answer = $this->one($item);
                if ($answer !== null) {
                    $answers[] = $answer;
                }
            }

            // пакет из одних уведомлений тоже оставляют без тела
            return $answers === [] ? $this->accepted() : ['status' => 200, 'body' => $answers];
        }

        $answer = $this->one($message);

        return $answer === null ? $this->accepted() : ['status' => 200, 'body' => $answer];
    }

    /**
     * Один запрос или одно уведомление.
     *
     * @param mixed $message
     * @return array|null ответ либо null, если отвечать не нужно
     */
    private function one($message): ?array
    {
        if (!is_array($message) || empty($message['method']) || !is_string($message['method'])) {
            return self::error(null, self::INVALID_REQUEST, 'Нужно сообщение JSON-RPC с полем method');
        }

        // уведомление: id в нем нет, и по протоколу на него не отвечают
        if (!array_key_exists('id', $message) || $message['id'] === null) {
            return null;
        }

        $id = $message['id'];

        if (($message['jsonrpc'] ?? '') !== '2.0') {
            return self::error($id, self::INVALID_REQUEST, 'Поле jsonrpc должно быть "2.0"');
        }

        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];

        try {
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->run($message['method'], $params)];
        }
        catch (\Throwable $e) {
            $code = (int)$e->getCode();

            // исключение ядра может нести код ошибки БД - в ответе остаётся сбой сервера
            if (!in_array($code, self::CODES, true)) {
                $code = self::INTERNAL_ERROR;
            }

            return self::error($id, $code, $e->getMessage());
        }
    }

    /**
     * Вызывает метод протокола.
     *
     * @param string $method
     * @param array $params
     * @return array|\stdClass результат ответа
     * @throws \Exception с кодом ошибки протокола
     */
    private function run(string $method, array $params)
    {
        switch ($method) {
            case 'initialize':
                return $this->initialize($params);

            case 'ping':
                // пустой объект: [] клиент прочтёт как массив, а не как результат
                return (object)[];

            case 'tools/list':
                return ['tools' => $this->tools->definitions()];

            case 'tools/call':
                return $this->call($params);
        }

        throw new \Exception(sprintf('Метод "%s" сервер не поддерживает', $method), self::METHOD_NOT_FOUND);
    }

    /**
     * Ответ на initialize: версия, возможности и короткая подсказка модель.
     *
     * @param array $params
     * @return array
     */
    private function initialize(array $params): array
    {
        $asked = (string)($params['protocolVersion'] ?? '');

        return [
            'protocolVersion' => in_array($asked, self::REVISIONS, true) ? $asked : self::LATEST,
            'capabilities' => [
                // список инструментов меняется настройкой mcp_dev_tools и тем, что
                // зарегистрировали плагины, - сообщений об этом сервер не рассылает
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name'    => 'fastsite-cms',
                'title'   => 'Fastsite CMS',
                'version' => defined('VERSION') ? (string)VERSION : '',
            ],
            'instructions' => $this->instructions(),
        ];
    }

    /**
     * Вызов инструмента.
     *
     * @param array $params
     * @return array
     * @throws \Exception когда имя или параметры не подходят
     */
    private function call(array $params): array
    {
        $name = $params['name'] ?? null;

        if (!is_string($name) || $name === '') {
            throw new \Exception('tools/call требует параметр name', self::INVALID_PARAMS);
        }

        if (!$this->tools->has($name)) {
            throw new \Exception(
                sprintf('Инструмент "%s" неизвестен серверу. Доступны: %s', $name, implode(', ', $this->tools->names())),
                self::INVALID_PARAMS
            );
        }

        $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

        return $this->tools->call($name, $args);
    }

    /**
     * С чего начать работу с сайтом - текст читает модель, а не программа.
     *
     * @return string
     */
    private function instructions(): string
    {
        $text = 'Контент сайта правят только инструментами: сначала get_site_schema, '
            . 'затем find_materials или list_sections, и после этого create_material, update_material, '
            . 'copy_material. Раздел создают (create_section), переименовывают (rename_section), '
            . 'переносят (move_section) и удаляют (delete_section) тоже инструментами. '
            . 'Значения полей принимаются те, что схема объявила writable. '
            . 'Перед записью проверьте намерение тем же вызовом с dry_run=1: ответ покажет, что изменится. '
            . 'Удаление раздела необратимо: его ответ называет список will_delete - всё, что уйдёт вместе с ним. '
            . 'Ошибку поля инструмент возвращает со списком полей - исправьте значение и повторите вызов.';

        $entities = array_keys(Tools::entities());

        if ($entities !== []) {
            // записей модулей нет среди материалов: без подсказки их ищут там же, где статьи
            $text .= ' Заказов, платежей и других записей модулей ('.implode(', ', $entities).') '
                . 'в материалах нет: их ищут инструментом find_entities.';
        }

        return $text;
    }

    /**
     * @return array{status:int, body:null}
     */
    private function accepted(): array
    {
        return ['status' => 202, 'body' => null];
    }

    /**
     * @param mixed $id
     * @param int $code
     * @param string $message
     * @return array
     * @api
     */
    public static function error($id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => ['code' => $code, 'message' => $message],
        ];
    }
}
