<?php
/**
 * Fastsite CMS 3
 *
 * Живые примеры ответов REST API для openapi.yaml (CCTM-1632).
 *
 * Сценарий проходит все открытые действия /api и /api/entity на запущенном dev-сайте и
 * записывает пары «запрос - ответ» в dev/spec-examples/*.json. Генератор openapi.yaml
 * берёт примеры оттуда, поэтому в описание попадают настоящие ответы, а не выдуманные.
 *
 * Сценарий работает с фиксированными alias (spec-*) и в конце удаляет за собой: список
 * разделов сайта не зависит от того, сколько раз его прогнать. Нормализатор убирает из
 * ответов то, что меняется от запуска к запуску, - номера объектов, даты, токены, адрес
 * сайта. Благодаря этому файл примера за прогоном не меняется, и его можно сверять байт в
 * байт.
 *
 * Запуск: sh dev/dev.sh spec
 *
 * @package FastsiteCMS
 */

namespace Cetera\Tools;

use GuzzleHttp\Client;

class SpecCapture
{
    /** Адрес сайта в dev-окружении: тесты и скрипт ходят в один и тот же nginx */
    public const SITE = 'http://nginx';

    /** Приставка alias, которые принадлежат сценарию */
    private const PREFIX = 'spec';

    /**
     * Даты примеров по имени поля. По порядку появления даты менять нельзя:
     * объекты создаются в разные секунды, и от прогона к прогону счёт сдвигается.
     */
    private const DATES = [
        'dat'        => '2026-01-15 10:20:30',
        'dat_update' => '2026-01-15 12:00:00',
        'date'       => '2026-01-15 10:20:30.000000',
        'created'    => '2026-01-15 10:20:30',
    ];

    /** Дату в другом формате подменяем такой же по виду строкой */
    private const DATE_ISO = '2026-01-15T10:20:30+00:00';
    private const DATE_PLAIN = '2026-01-15 10:20:30';

    /** Дата в ответе: с секундами, долями и часовым поясом */
    private const DATE_PATTERN = '~^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$~';

    /** Заменитель подписанного JWT: настоящий токен в описание не попадает */
    private const JWT = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.'
        . 'eyJpc3MiOiJodHRwOi8vbG9jYWxob3N0OjgwOTAiLCJzdWIiOiIyIiwianRpIjoiMDEyMzQ1Njc4OWFiY2RlZiI'
        . 'sJmlhdCI6MTc2ODQ1MjgzMCwiZXhwIjoxNzY4NDU2NDMwfQ.demo-signature';

    /** Номер сеанса токена и токен сессии back office */
    private const TOKEN_ID = '0123456789abcdef';
    private const USER_TOKEN = '2|0123456789abcdef0123456789abcdef';

    /** Хост примера: ответы содержат адреса сайта, а не контейнера */
    private const HOST = 'http://localhost:8090';

    /** Ключи, в которых лежит id объекта ядра */
    private const ID_KEYS = [
        'id', 'parent', 'dest', 'link', 'target', 'node', 'catalog', 'deleted', 'autor',
        'cat_id', 'catalog_id', 'mat_id', 'material_id', 'section_id', 'user_id', 'data_id', 'parent_id',
    ];

    /** Ключи со случайным номером сеанса: в примерах они фиксированные */
    private const SECRET_KEYS = ['token_id', 'jti', 'uniq', 'hash', 'sid'];

    /**
     * Большие ответы: по сколько элементов списка оставлять в примере.
     *
     * Полная схема сайта и строки таблицы не помещаются в описание, а их ключи
     * от этого полнее не становятся.
     */
    private const SHORTEN = [
        'get-structure'          => 3,
        'get-structure-types'    => 3,
        'get-structure-catalogs' => 3,
        'get-entity-sections'    => 1,
        'get-entity-materials'   => 1,
    ];

    private ?string $token = null;

    /** Настоящие id объектов -> номера, которые стоят в примерах */
    private array $ids = [];

    /** Для отладки: номер примера -> настоящий id и пример, где объект появился первым */
    private array $seen = [];

    /** Имя примера, который нормализуется сейчас */
    private string $current = '';

    /** Узлы структуры дерева -> номера в примерах */
    private array $nodes = [];

    /** Сырые ответы сценария: по ним строят следующие запросы */
    private array $raw = [];

    /** Собранные примеры: имя -> пара запрос/ответ */
    private array $examples = [];

    public function __construct(private Client $http, private string $dir)
    {
    }

    /**
     * Клиент для обращений к сайту. Ошибки HTTP не бросает: код ответа - часть примера.
     */
    public static function client(?string $base = null): Client
    {
        return new Client([
            'base_uri'        => $base ?: (getenv('CMS_TEST_URL') ?: self::SITE),
            'http_errors'     => false,
            'allow_redirects' => false,
            'timeout'         => 60,
        ]);
    }

    /**
     * Прогоняет сценарий и возвращает примеры. Файлы пишет, только если просят.
     *
     * @param bool $write записать примеры в dev/spec-examples
     * @return array<string,array>
     */
    public function run(bool $write = false): array
    {
        $this->examples = [];

        $this->cleanup();

        try {
            $this->auth();
            $this->structure();
            $this->catalog();
            $this->materials();
            $this->entities();
        } finally {
            $this->cleanup();
        }

        if ($write) {
            $this->write();
        }

        return $this->examples;
    }

    /**
     * Каталог файлов примеров.
     */
    public static function examplesDir(string $repo): string
    {
        return $repo . '/dev/spec-examples';
    }

    /**
     * Открытые адреса: корень API, выдача токена, вход back office, отказ без токена.
     */
    private function auth(): void
    {
        $this->capture('get-api', 'GET', '/api', ['auth' => false]);

        $this->capture('post-get-token', 'POST', '/api/getToken', [
            'auth' => false,
            'body' => ['login' => self::login(), 'password' => self::password()],
        ]);

        $this->capture('post-get-token-wrong-password', 'POST', '/api/getToken', [
            'auth' => false,
            'body' => ['login' => self::login(), 'password' => 'не-тот-пароль'],
        ]);

        $this->capture('post-user-auth', 'POST', '/api/user/auth', [
            'auth' => false,
            'body' => ['login' => self::login(), 'password' => self::password()],
        ]);

        $this->capture('get-catalog-without-token', 'GET', '/api/catalog', ['auth' => false]);

        $this->capture('get-catalog-broken-token', 'GET', '/api/catalog', [
            'auth' => false,
            'headers' => ['Authorization' => 'Bearer ' . self::JWT],
        ]);
    }

    /**
     * Схема сайта: она же подсказывает агенту, какие поля вообще бывают.
     */
    private function structure(): void
    {
        $this->capture('get-structure', 'GET', '/api/structure', ['auth' => false]);
        $this->capture('get-structure-types', 'GET', '/api/structure/types', ['auth' => false]);
        $this->capture('get-structure-catalogs', 'GET', '/api/structure/catalogs', ['auth' => false]);
    }

    /**
     * Разделы: чтение и все способы записи.
     */
    private function catalog(): void
    {
        $server = $this->server();

        $this->capture('get-catalog-servers', 'GET', '/api/catalog');
        $this->capture('get-catalog-list', 'GET', '/api/catalog/list', ['query' => ['parent' => $server]]);

        $this->capture('post-catalog-create', 'POST', '/api/catalog/create', [
            'body' => ['parent' => $server, 'name' => 'Новости', 'alias' => $this->alias('news'), 'typ' => 'materials'],
        ]);
        $news = $this->remember('news', $this->raw['post-catalog-create']['id'] ?? null);

        $this->capture('post-catalog-create-partners', 'POST', '/api/catalog/create', [
            'body' => ['parent' => $server, 'name' => 'Партнёры', 'alias' => $this->alias('partners'), 'typ' => 'materials'],
        ]);
        $partners = $this->remember('partners', $this->raw['post-catalog-create-partners']['id'] ?? null);

        $this->capture('post-catalog-create-dry-run', 'POST', '/api/catalog/create', [
            'body' => [
                'parent'  => $news,
                'name'    => 'Раздел без записи',
                'alias'   => $this->alias('draft'),
                'typ'     => 'materials',
                'dry_run' => 1,
            ],
        ]);

        $this->capture('post-catalog-create-occupied-alias', 'POST', '/api/catalog/create', [
            'body' => ['parent' => $server, 'name' => 'Двойник', 'alias' => $this->alias('news'), 'typ' => 'materials'],
        ]);

        $this->capture('post-catalog-create-admin-param', 'POST', '/api/catalog/create', [
            'body' => [
                'parent'      => $server,
                'name'        => 'Раздел с правами',
                'alias'       => $this->alias('rights'),
                'permissions' => ['2' => [1, 2, 4]],
            ],
        ]);

        $this->capture('post-catalog-create-child', 'POST', '/api/catalog/create', [
            'body' => ['parent' => $news, 'name' => '2026 год', 'alias' => $this->alias('year'), 'typ' => 'materials'],
        ]);
        $year = $this->remember('year', $this->raw['post-catalog-create-child']['id'] ?? null);

        $this->capture('get-catalog-get', 'GET', '/api/catalog/get', ['query' => ['id' => $news]]);
        $this->capture('get-catalog-get-by-path', 'GET', '/api/catalog', [
            'auth' => true,
            'query' => ['parent' => $this->alias('news')],
        ]);
        $this->capture('get-catalog-get-404', 'GET', '/api/catalog/get', ['query' => ['id' => 999999999]]);

        $this->capture('post-catalog-update', 'POST', '/api/catalog/update', [
            'body' => ['id' => $year, 'name' => 'Архив 2026', 'hidden' => 1],
        ]);

        $this->capture('post-catalog-update-dry-run', 'POST', '/api/catalog/update', [
            'body' => ['id' => $year, 'name' => 'Архив', 'dry_run' => 1],
        ]);

        $this->capture('post-catalog-move', 'POST', '/api/catalog/move', [
            'body' => ['id' => $year, 'parent' => $partners],
        ]);

        $this->capture('post-catalog-move-unknown-destination', 'POST', '/api/catalog/move', [
            'body' => ['id' => $year, 'parent' => 'net-takogo-razdela'],
        ]);

        $this->capture('post-catalog-order', 'POST', '/api/catalog/order', [
            'body' => ['id' => $partners, 'direction' => 'up'],
        ]);

        $this->capture('post-catalog-order-bad-direction', 'POST', '/api/catalog/order', [
            'body' => ['id' => $partners, 'direction' => 'left'],
        ]);

        $this->capture('post-catalog-copy', 'POST', '/api/catalog/copy', [
            'body' => ['id' => $news, 'dest' => $partners, 'subs' => 1, 'materials' => 1],
        ]);
        // копию и удаляем: news, partners и year остаются живыми до примеров с материалами
        $copy = $this->remember('copy', $this->raw['post-catalog-copy']['id'] ?? null);

        $this->capture('post-catalog-delete-dry-run', 'POST', '/api/catalog/delete', [
            'body' => ['id' => $copy, 'dry_run' => 1],
        ]);

        $this->capture('post-catalog-delete', 'POST', '/api/catalog/delete', ['body' => ['id' => $copy]]);
    }

    /**
     * Материалы: чтение, запись, публикация и ошибки проверки значений.
     */
    private function materials(): void
    {
        $news = $this->raw['post-catalog-create']['id'] ?? null;
        $year = $this->raw['post-catalog-create-child']['id'] ?? null;
        if (!$news) {
            return;
        }

        $this->capture('post-material-create', 'POST', '/api/material/create', [
            'body' => [
                'catalog' => $news,
                'name'    => 'Новый год',
                'alias'   => $this->alias('holiday'),
                'text'    => 'Материал, созданный через API.',
            ],
        ]);
        $mat = $this->remember('material', $this->raw['post-material-create']['id'] ?? null);

        $this->capture('post-material-create-draft', 'POST', '/api/material/create', [
            'body' => [
                'catalog' => $news,
                'name'    => 'Черновик',
                'alias'   => $this->alias('draft-mat'),
                'text'    => 'Материал не опубликован.',
                'publish' => 0,
            ],
        ]);
        $draft = $this->remember('draft', $this->raw['post-material-create-draft']['id'] ?? null);

        $this->capture('post-material-create-dry-run', 'POST', '/api/material/create', [
            'body' => [
                'catalog' => $news,
                'name'    => 'Материал без записи',
                'alias'   => $this->alias('dry-mat'),
                'dry_run' => 1,
            ],
        ]);

        $this->capture('post-material-create-bad-alias', 'POST', '/api/material/create', [
            'body' => ['catalog' => $news, 'name' => 'Плохой alias', 'alias' => 'плохой alias'],
        ]);

        $this->capture('get-material-list', 'GET', '/api/material', [
            'query' => ['catalog' => $news, 'items_per_page' => 5],
        ]);
        $this->capture('get-material-list-page', 'GET', '/api/material/list', [
            'query' => ['catalog' => $this->alias('news'), 'page' => 1, 'order' => 'name', 'sort' => 'asc'],
        ]);
        $this->capture('get-material-get', 'GET', '/api/material/get', ['query' => ['id' => $mat]]);
        $this->capture('get-material-get-404', 'GET', '/api/material/get', ['query' => ['id' => 999999999]]);

        $this->capture('post-material-update', 'POST', '/api/material/update', [
            'body' => ['id' => $mat, 'name' => 'Новый год 2026'],
        ]);

        $this->capture('post-material-update-dry-run', 'POST', '/api/material/update', [
            'body' => ['id' => $mat, 'text' => 'Текст без записи', 'dry_run' => 1],
        ]);

        if ($draft) {
            $this->capture('post-material-publish', 'POST', '/api/material/publish', [
                'body' => ['id' => $draft, 'publish' => 1],
            ]);
        }

        $this->capture('post-material-move', 'POST', '/api/material/move', [
            'body' => ['id' => $mat, 'catalog' => $year ?: $this->alias('partners')],
        ]);

        $this->capture('post-material-copy', 'POST', '/api/material/copy', [
            'body' => ['id' => $mat, 'catalog' => $news],
        ]);
        if (isset($this->raw['post-material-copy']['id'])) {
            $this->remember('material-copy', $this->raw['post-material-copy']['id']);
        }

        $this->capture('post-material-delete', 'POST', '/api/material/delete', ['body' => ['id' => $mat]]);
    }

    /**
     * Объекты через ORM: список строк таблицы, неизвестный объект, закрытые таблицы.
     */
    private function entities(): void
    {
        $this->capture('get-entity-sections', 'GET', '/api/entity/section', [
            'query' => ['page' => 1, 'items_per_page' => 2],
        ]);
        $this->capture('get-entity-materials', 'GET', '/api/entity/materials', [
            'query' => ['items_per_page' => 1],
        ]);
        $this->capture('get-entity-404', 'GET', '/api/entity/no_such_table');
        $this->capture('get-entity-admin-only', 'GET', '/api/entity/users');
    }

    /* ----------------------------------------------------------------helpers */

    /**
     * Логин пользователя с правом API. Совпадает с тестами smoke.
     */
    private static function login(): string
    {
        return (string)(getenv('DEV_API_LOGIN') ?: 'agent');
    }

    private static function password(): string
    {
        return (string)(getenv('DEV_API_PASSWORD') ?: 'agent');
    }

    /**
     * Alias раздела или материала с приставкой сценария. Имена фиксированы, чтобы
     * адреса в примерах не менялись от прогона к прогону.
     */
    private function alias(string $name): string
    {
        return self::PREFIX . '-' . $name;
    }

    /**
     * Токен пользователя с правом API.
     */
    private function token(): string
    {
        if ($this->token === null) {
            $response = $this->http->post('/api/getToken', [
                'json' => ['login' => self::login(), 'password' => self::password()],
            ]);
            $data = json_decode((string)$response->getBody(), true);

            if (empty($data['data']['token'])) {
                throw new \RuntimeException('Сценарий не получил токен: ' . json_encode($data, JSON_UNESCAPED_UNICODE));
            }

            $this->token = (string)$data['data']['token'];
        }

        return $this->token;
    }

    /**
     * Сервер сайта: разделы ставят под него.
     */
    private function server(): int
    {
        static $id = null;

        if ($id === null) {
            $response = $this->http->get('/api/catalog', [
                'headers' => ['Authorization' => 'Bearer ' . $this->token()],
            ]);
            $data = json_decode((string)$response->getBody(), true);

            if (empty($data['data'][0]['id'])) {
                throw new \RuntimeException('На сайте нет серверов: разделам негде стоять');
            }

            $id = (int)$data['data'][0]['id'];
        }

        return $id;
    }

    /**
     * Один запрос сценария: пишет пример и возвращает тело ответа без нормализации.
     *
     * @param array{auth?:bool,query?:array,body?:array,headers?:array} $options
     */
    private function capture(
        string $name,
        string $method,
        string $path,
        array $options = []
    ): void {
        $auth = $options['auth'] ?? true;

        $request = [];
        if ($auth) {
            $request['headers'] = ['Authorization' => 'Bearer ' . $this->token()];
        } elseif (isset($options['headers'])) {
            $request['headers'] = $options['headers'];
        }
        if (isset($options['query'])) {
            $request['query'] = $options['query'];
        }
        if (isset($options['body'])) {
            $request['json'] = $options['body'];
        }

        $response = $this->http->request($method, $path, $request);
        $text = (string)$response->getBody();
        $body = json_decode($text, true);
        $this->current = $name;

        if (is_array($body) && isset($body['data'])) {
            $this->raw[$name] = $body['data'];
        } else {
            $this->raw[$name] = is_array($body) ? $body : [];
        }

        $body = is_array($body) ? $this->prune($name, $body) : null;

        $this->examples[$name] = [
            'request' => array_filter([
                'method' => $method,
                'path'   => $this->normalizeString($path),
                // invalid: вместо токена прислали заведомо подписанный набор символов
                'auth'   => $auth ? true : (isset($options['headers']) ? 'invalid' : false),
                'query'  => isset($options['query']) ? $this->normalize($options['query']) : null,
                'body'   => isset($options['body']) ? $this->normalize($options['body']) : null,
            ], static fn($v) => $v !== null),
            'response' => [
                'status' => $response->getStatusCode(),
                'body'   => $body !== null
                    ? $this->normalize($body)
                    : ['raw' => $text],
            ],
        ];
    }

    /**
     * Запоминает id объекта сценария под коротким именем.
     */
    private function remember(string $key, mixed $id): mixed
    {
        if (is_numeric($id)) {
            $this->ids[(int)$id] = $this->ids[(int)$id] ?? count($this->ids) + 1;
        }

        return $id;
    }

    /**
     * Удаляет разделы сценария. Ошибку игнорирую: раздел мог не создаться.
     */
    private function cleanup(): void
    {
        $token = $this->token();

        $response = $this->http->get('/api/catalog', [
            'headers' => ['Authorization' => 'Bearer ' . $token],
        ]);
        $servers = json_decode((string)$response->getBody(), true)['data'] ?? [];

        foreach ($servers as $server) {
            $children = json_decode((string)$this->http->get('/api/catalog', [
                'headers' => ['Authorization' => 'Bearer ' . $token],
                'query'   => ['parent' => $server['id'], 'subs' => 1],
            ])->getBody(), true)['data'] ?? [];

            foreach ($children as $child) {
                if (!str_starts_with((string)$child['alias'], self::PREFIX . '-')) {
                    continue;
                }

                $this->http->post('/api/catalog/delete', [
                    'headers' => ['Authorization' => 'Bearer ' . $token],
                    'json'    => ['id' => $child['id']],
                ]);
            }
        }
    }

    /* ------------------------------------------------------------normalize */

    /**
     * Пробегаемся по значению и подменяем изменчивое.
     */
    private function normalize(mixed $value, ?string $key = null): mixed
    {
        if (is_array($value)) {
            return $this->normalizeArray($value, $key);
        }

        if (is_string($value)) {
            return $this->normalizeString($value, $key);
        }

        if (is_int($value) && $key !== null && $this->isIdKey($key) && $value > 0) {
            return $this->idValue($value);
        }

        return $value;
    }

    /**
     * Обходит массив, сохраняя ключ ядра для элементов списка.
     */
    private function normalizeArray(array $value, ?string $key): array
    {
        // в отчёте dry_run поле с id лежит в соседнем ключе: from и to сами безымянны
        $named = isset($value['field'])
            && (array_key_exists('from', $value) || array_key_exists('to', $value))
            && $this->isIdKey((string)$value['field'])
            ? (string)$value['field']
            : null;
        $out = [];

        foreach ($value as $k => $item) {
            if ($named !== null && ($k === 'from' || $k === 'to')) {
                $out[$k] = $this->normalize($item, $named);
                continue;
            }
            $out[$k] = $this->normalize($item, is_string($k) ? $k : $key);
        }

        return $out;
    }

    /**
     * Строки: адреса сайта, даты, токены, пути дерева.
     */
    private function normalizeString(string $value, ?string $key = null): string
    {
        if ($key === 'tree_path' && str_contains($value, 'item-')) {
            $value = preg_replace_callback(
                '~item-(\d+)-(\d+)~',
                function (array $m): string {
                    return 'item-' . $this->idValue((int)$m[1]) . '-' . $this->nodeValue((int)$m[2]);
                },
                $value
            );
        }

        if (str_starts_with($value, 'eyJ')) {
            return self::JWT;
        }

        if (in_array((string)$key, self::SECRET_KEYS, true) && preg_match('~^[0-9a-f]{8,40}$~', $value)) {
            return self::TOKEN_ID;
        }

        if ($key === 'user_token' || preg_match('~^\d+\|[0-9a-f]{8,}$~', $value)) {
            return self::USER_TOKEN;
        }

        if (preg_match(self::DATE_PATTERN, $value)) {
            if (isset(self::DATES[$key ?? ''])) {
                return self::DATES[$key];
            }

            return str_contains($value, 'T') ? self::DATE_ISO : self::DATE_PLAIN;
        }

        return preg_replace('~^https?://[^/]+~', self::HOST, $value);
    }

    /**
     * Ключ содержит id объекта ядра.
     */
    private function isIdKey(string $key): bool
    {
        return in_array($key, self::ID_KEYS, true) || str_ends_with($key, '_id');
    }

    /**
     * Сокращает большой ответ до читаемого примера.
     */
    private function prune(string $name, array $body): array
    {
        if (!isset(self::SHORTEN[$name])) {
            return $body;
        }

        $body = $this->shrink($body, self::SHORTEN[$name]);

        // схеме сайта достаточно одного типа материалов: поля остальных устроены так же
        if (($name === 'get-structure' || $name === 'get-structure-types') && isset($body['materialTypes'][0])) {
            $body['materialTypes'] = [$body['materialTypes'][0]];
        }

        return $body;
    }

    /**
     * Режет списки до первых $limit элементов, ключи объекта оставляет как есть.
     */
    private function shrink(array $value, int $limit): array
    {
        $out = [];

        foreach ($value as $k => $v) {
            if (is_array($v)) {
                if (array_is_list($v) && count($v) > $limit) {
                    $v = array_slice($v, 0, $limit);
                }
                $v = $this->shrink($v, $limit);
            }
            $out[$k] = $v;
        }

        return $out;
    }

    /**
     * Номер объекта для примера: один и тот же id получает одно и то же число.
     */
    private function idValue(int $id): int
    {
        if (!isset($this->ids[$id])) {
            $this->ids[$id] = count($this->ids) + 1;
            $this->seen[$this->ids[$id]] = [$id, $this->current];
        }

        return $this->ids[$id];
    }

    /**
     * Где появились номера объектов в примерах. Нужен при разборе расхождения прогонов.
     *
     * @return array<int,array{0:int,1:string}>
     */
    public function seen(): array
    {
        return $this->seen;
    }

    /**
     * Номер узла дерева в path.
     */
    private function nodeValue(int $node): int
    {
        return $this->nodes[$node] ??= count($this->nodes) + 1;
    }

    /* -----------------------------------------------------------------write */

    /**
     * Примеры на диск. Один файл - один запрос, так diff остаётся читаемым.
     */
    private function write(): void
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0o777, true);
        }

        foreach ($this->examples as $name => $example) {
            file_put_contents(
                $this->dir . '/' . $name . '.json',
                json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
            );
        }
    }
}

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === realpath(__FILE__)) {
    require_once (getenv('CMS_TEST_SITE') ?: '/var/www/site') . '/vendor/autoload.php';

    $repo = realpath(__DIR__ . '/..');
    $capture = new SpecCapture(SpecCapture::client(), SpecCapture::examplesDir($repo));

    $examples = $capture->run(!in_array('--dry-run', $argv, true));

    if (in_array('--debug-ids', $argv, true)) {
        foreach ($capture->seen() as $fake => [$real, $where]) {
            printf("  %3d <= %6d  %s\n", $fake, $real, $where);
        }
    }

    echo 'Примеров: ', count($examples), PHP_EOL;
    foreach ($examples as $name => $example) {
        printf(
            "  %-40s %s %s -> %d\n",
            $name,
            $example['request']['method'],
            $example['request']['path'] . (isset($example['request']['query'])
                ? '?' . http_build_query($example['request']['query']) : ''),
            $example['response']['status']
        );
    }
}
