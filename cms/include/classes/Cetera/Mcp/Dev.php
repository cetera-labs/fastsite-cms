<?php
/**
 * Fastsite CMS 3
 *
 * Инструменты разработки MCP-сервера: демо-контент, разметка страницы, снимок сайта.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Mcp;

use Cetera\Api\CatalogController;
use Cetera\Api\MaterialController;
use Cetera\Api\StructureController;
use Cetera\Application;

/**
 * Три инструмента, которые нужны при разработке сайта, а не при работе с контентом.
 *
 * Их добавляют в tools/list только когда настройка mcp_dev_tools включена: на рабочем
 * сайте разметку и снимки страниц агенту видеть не нужно. Демо-наполнение создаёт разделы
 * и материалы теми же контроллерами API, что и остальные инструменты, - проверка значений,
 * полномочия на раздел и запись в журнал идут обычным путём.
 *
 * Снимок делает служба Playwright (в dev-окружении - контейнер shots): браузер внутри
 * PHP был бы лишней зависимостью ядра. Адрес службы задают настройкой mcp_shots_url.
 *
 * @package FastsiteCMS
 */
class Dev
{
    /** Текст создаваемых демо-материалов: оформление видно по нему, а не по пустой строке */
    private const LOREM = 'Демо-текст для проверки оформления: абзац наполнения, созданного инструментом seed_demo_content.';

    /** Адрес службы снимков по умолчанию - имя сервиса в сети dev-окружения */
    private const SHOTS_DEFAULT = 'http://shots:3000';

    /** Сколько материалов каждого типа создаёт демо-наполнение, если клиент не попросил другое число */
    private const DEMO_ITEMS = 3;

    /** Больше столько материалов одного типа демо-наполнение не создаст */
    private const DEMO_MAX = 10;

    /** Сколько секунд ждут ответа службы снимков */
    private const SHOTS_TIMEOUT = 45;

    /** @var Api контроллеры API внутри процесса */
    private $api;

    /**
     * @param Api $api мост к контроллерам API: демо-контент пишут те же действия, что и остальные инструменты
     */
    public function __construct(Api $api)
    {
        $this->api = $api;
    }

    /**
     * Показывать ли инструменты разработки.
     *
     * @return bool
     * @api
     */
    public static function allowed(): bool
    {
        return filter_var(
            Application::getInstance()->getVar('mcp_dev_tools'),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        ) === true;
    }

    /**
     * @return string[]
     * @api
     */
    public static function names(): array
    {
        return ['seed_demo_content', 'page_html', 'screenshot'];
    }

    /**
     * Выполняет ли этот класс такой инструмент.
     *
     * @param string $name
     * @return bool
     * @api
     */
    public function handles(string $name): bool
    {
        return self::allowed() && in_array($name, self::names(), true);
    }

    /**
     * Описания инструментов для tools/list.
     *
     * @return array<int,array<string,mixed>>
     * @api
     */
    public function definitions(): array
    {
        return [$this->seedTool(), $this->pageTool(), $this->shotTool()];
    }

    /**
     * Выполняет инструмент разработки.
     *
     * @param string $name
     * @param array $args
     * @return array
     * @api
     */
    public function call(string $name, array $args): array
    {
        if (!$this->handles($name)) {
            return Tools::failure(
                'Инструмент "'.$name.'" относится к разработке и выключен: включите настройку mcp_dev_tools'
            );
        }

        return match ($name) {
            'seed_demo_content' => $this->seed($args),
            'page_html'         => $this->pageHtml($args),
            'screenshot'        => $this->shot($args),
            default             => Tools::failure('Инструмент "'.$name.'" не выполняется на сервере'),
        };
    }

    // ------------------------------------------------------- демо-наполнение

    /**
     * @return array<string,mixed>
     */
    private function seedTool(): array
    {
        return [
            'name'        => 'seed_demo_content',
            'title'       => 'Демо-контент',
            'description' => 'Создаёт раздел для каждого типа материалов и по несколько материалов в нём - '
                . 'чтобы на сайте появилось что просматривать и править. Разделы называются demo-<тип>. '
                . 'С dry_run=1 перечисляет, что будет создано. '
                . 'Инструмент разработки: появляется, когда включена настройка mcp_dev_tools.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'parent' => [
                        'type'        => 'string',
                        'description' => 'Раздел или сервер, под которым создать демо-разделы. По умолчанию "default"',
                    ],
                    'types' => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'description' => 'Alias типов из get_site_schema. По умолчанию все записываемые типы',
                    ],
                    'items' => [
                        'type'        => 'integer',
                        'description' => 'Сколько материалов каждого типа создать: от 1 до '.self::DEMO_MAX,
                    ],
                    'dry_run' => ['type' => 'boolean', 'description' => '1 - только показать, что будет создано'],
                ],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false],
        ];
    }

    /**
     * Создаёт демо-разделы и материалы в них.
     *
     * @param array $args
     * @return array
     */
    private function seed(array $args): array
    {
        $parent = trim((string)($args['parent'] ?? '')) ?: 'default';
        $items = (int)($args['items'] ?? self::DEMO_ITEMS);
        $items = max(1, min($items, self::DEMO_MAX));
        $dryRun = !empty($args['dry_run']);

        $schema = $this->api->call(StructureController::class, '', [], 'GET');

        if (!Tools::succeeded($schema)) {
            return Tools::answered($schema);
        }

        $types = $this->seedTypes($schema['body']['materialTypes'] ?? [], $args['types'] ?? []);

        if (!$types) {
            return Tools::failure(
                'Записываемых типов материалов не найдено: посмотрите их в get_site_schema',
                isset($args['types']) ? ['types' => 'Таких alias в схеме нет'] : []
            );
        }

        $plan = [];
        foreach ($types as $alias => $title) {
            $plan[] = ['alias' => 'demo-'.$alias, 'name' => $title.' (демо)', 'type' => $alias];
        }

        if ($dryRun) {
            return Tools::result([
                'dry_run'  => true,
                'parent'   => $parent,
                'sections' => $plan,
                'materials'=> $items * count($plan),
                'message'  => 'Ничего не создано: в вызове dry_run',
            ]);
        }

        $sections = [];
        $failed = [];

        foreach ($plan as $one) {
            $answer = $this->api->call(CatalogController::class, 'create', [
                'parent' => $parent,
                'name'   => $one['name'],
                'alias'  => $one['alias'],
                'typ'    => $one['type'],
            ]);

            if (!Tools::succeeded($answer)) {
                $failed[$one['alias']] = (string)($answer['body']['error']['message'] ?? 'Раздел не создан');
                continue;
            }

            $sections[$one['type']] = [
                'id'   => (int)($answer['body']['data']['id'] ?? 0),
                'url'  => (string)($answer['body']['data']['url'] ?? '/'.$one['alias'].'/'),
                'name' => (string)($answer['body']['data']['name'] ?? $one['name']),
            ];
        }

        $created = [];

        foreach ($sections as $type => $section) {
            for ($i = 1; $i <= $items; $i++) {
                $answer = $this->api->call(MaterialController::class, 'create', [
                    'catalog' => $section['id'],
                    'type'    => $type,
                    'name'    => $section['name'].' '.$i,
                    'alias'   => 'demo-'.$i,
                    'short'   => self::LOREM,
                    'text'    => self::LOREM.' '.self::LOREM,
                ]);

                if (!Tools::succeeded($answer)) {
                    $failed[$type.'#'.$i] = (string)($answer['body']['error']['message'] ?? 'Материал не создан');
                    break;
                }

                $created[] = Tools::material($answer['body']['data'] ?? []);
            }
        }

        return Tools::result(array_filter([
            'parent'    => $parent,
            'sections'  => array_values($sections),
            'created'   => count($created),
            'materials' => $created,
            'failed'    => $failed ?: null,
            'message'   => $created
                ? 'Создано разделов: '.count($sections).', материалов: '.count($created)
                : 'Ни одного материала не создано',
        ], static fn($v) => $v !== null && $v !== []));
    }

    /**
     * Типы демо-наполнения: записываемые, без разделов и учётных записей.
     *
     * @param array $types описания типов из схемы сайта
     * @param mixed $only список alias из вызова либо пустой массив
     * @return array<string,string> alias => название
     */
    private function seedTypes(array $types, $only): array
    {
        $wanted = array_values(array_filter(array_map('strval', (array)$only)));
        $items = [];

        foreach ($types as $type) {
            $alias = (string)($type['alias'] ?? '');

            if ($alias === '' || !empty($type['adminOnly'])) {
                continue;
            }

            if ($wanted && !in_array($alias, $wanted, true)) {
                continue;
            }

            $items[$alias] = (string)($type['title'] ?? $alias);
        }

        return $items;
    }

    // ----------------------------------------------------------- разметка

    /**
     * @return array<string,mixed>
     */
    private function pageTool(): array
    {
        return [
            'name'        => 'page_html',
            'title'       => 'Разметка страницы',
            'description' => 'Запрашивает страницу сайта по её относительному адресу и возвращает HTML. '
                . 'Им проверяют, как правка отразилась на странице. Данные сайта не меняет. '
                . 'Инструмент разработки: появляется, когда включена настройка mcp_dev_tools.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'path' => [
                        'type'        => 'string',
                        'description' => 'Адрес страницы на этом же сайте: "/demo-materials/demo-1" или полный URL сайта',
                    ],
                    'max_length' => [
                        'type'        => 'integer',
                        'description' => 'Сколько знаков разметки отдать: по умолчанию '.Tools::HTML_LIMIT . ', меньше 200 не бывает',
                    ],
                ],
                'required' => ['path'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function pageHtml(array $args): array
    {
        $url = $this->siteUrl((string)($args['path'] ?? ''));

        if ($url === null) {
            return Tools::failure(
                'Нужен адрес страницы этого сайта',
                ['path' => 'Принимают относительный путь ("/news/") или адрес с доменом сайта']
            );
        }

        $limit = max(200, min((int)($args['max_length'] ?? Tools::HTML_LIMIT), Tools::HTML_LIMIT * 5));

        // просят на знак больше нужного: так видно, что разметка не влезла целиком
        $answer = $this->get($url, $limit + 1);

        if (isset($answer['error'])) {
            return Tools::failure('Страница '.$url.' не получена: '.$answer['error']);
        }

        $html = (string)$answer['body'];
        $truncated = strlen($html) > $limit;

        if ($truncated) {
            $html = substr($html, 0, $limit)."\n<!-- разметка обрезана: max_length не больше -->";
        }

        return Tools::result([
            'url'       => $url,
            'status'    => (int)$answer['status'],
            'length'    => strlen($html),
            'truncated' => $truncated,
            'html'      => $html,
        ]);
    }

    // ------------------------------------------------------------- снимок

    /**
     * @return array<string,mixed>
     */
    private function shotTool(): array
    {
        return [
            'name'        => 'screenshot',
            'title'       => 'Снимок страницы',
            'description' => 'Просит службу Playwright открыть страницу сайта и возвращает снимок картинкой. '
                . 'Служба стоит по настройке mcp_shots_url. Данные сайта не меняет. '
                . 'Инструмент разработки: появляется, когда включена настройка mcp_dev_tools.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'path' => [
                        'type'        => 'string',
                        'description' => 'Адрес страницы на этом же сайте: "/demo-materials/demo-1" или полный URL сайта',
                    ],
                    'width'  => ['type' => 'integer', 'description' => 'Ширина окна браузера, по умолчанию 1280'],
                    'height' => ['type' => 'integer', 'description' => 'Высота окна браузера, по умолчанию 800'],
                    'full'   => ['type' => 'boolean', 'description' => '1 - снять всю страницу, а не только видимую часть'],
                ],
                'required' => ['path'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true],
        ];
    }

    /**
     * @param array $args
     * @return array
     */
    private function shot(array $args): array
    {
        $url = $this->siteUrl((string)($args['path'] ?? ''));

        if ($url === null) {
            return Tools::failure(
                'Нужен адрес страницы этого сайта',
                ['path' => 'Принимают относительный путь ("/news/") или адрес с доменом сайта']
            );
        }

        $width = max(320, (int)($args['width'] ?? 1280));
        $height = max(320, (int)($args['height'] ?? 800));

        $shots = self::shotsUrl();
        $target = $shots.'/?'.http_build_query([
            'url'    => $url,
            'width'  => $width,
            'height' => $height,
            'full'   => !empty($args['full']) ? 1 : 0,
        ]);

        $answer = $this->get($target, 0);

        if (isset($answer['error'])) {
            return Tools::failure(
                'Служба снимков '.$shots.' не ответила: '.$answer['error'],
                isset($answer['service'])
                    ? ['path' => 'Проверьте настройку mcp_shots_url и что служба запущена: sh dev/dev.sh shots']
                    : []
            );
        }

        $png = (string)$answer['body'];

        if (!str_starts_with($png, "\x89PNG")) {
            return Tools::failure('Служба снимков вернула не PNG: снимок не получился');
        }

        return [
            'content' => [[
                'type'     => 'image',
                'mimeType' => 'image/png',
                'data'     => base64_encode($png),
            ]],
            'structuredContent' => [
                'url'   => $url,
                'width' => $width,
                'height'=> $height,
                'bytes' => strlen($png),
            ],
            'isError' => false,
        ];
    }

    // ------------------------------------------------------------ общее

    /**
     * Приводит адрес страницы к URL этого же сайта.
     *
     * Чужой домен отвергают: инструмент читает разметку сайта, а не произвольные адреса,
     * и запрос на сторонний хост открыл бы сайт к использованию как прокси.
     *
     * @param string $path
     * @return string|null null, если адрес не подходит
     */
    private function siteUrl(string $path): ?string
    {
        $path = trim($path);

        if ($path === '' || str_starts_with($path, '//')) {
            // "//host/path" клиент может принять за адрес чужого сайта
            return null;
        }

        if (!preg_match('#^https?://#i', $path)) {
            return Api::host().'/'.ltrim($path, '/');
        }

        $host = (string)parse_url($path, PHP_URL_HOST);
        $own = (string)parse_url(Api::host(), PHP_URL_HOST);

        return $host && strcasecmp($host, $own) === 0 ? $path : null;
    }

    /**
     * Адрес службы снимков из настройки mcp_shots_url.
     *
     * @return string
     */
    private static function shotsUrl(): string
    {
        $url = (string)Application::getInstance()->getVar('mcp_shots_url');

        return rtrim($url ?: self::SHOTS_DEFAULT, '/');
    }

    /**
     * GET запрос с ответом как строкой.
     *
     * @param string $url
     * @param int $limit сколько знаков тела оставить; 0 - тело не обрезают
     * @return array{status:int, body:string, limit:int, error?:string, service?:bool}
     */
    private function get(string $url, int $limit): array
    {
        try {
            $client = new \GuzzleHttp\Client();
            $res = $client->get($url, [
                'timeout'          => self::SHOTS_TIMEOUT,
                'connect_timeout'  => 10,
                'allow_redirects'  => true,
                'http_errors'      => false,
            ]);
        }
        catch (\Throwable $e) {
            // сообщение guzzle называет причину: служба не отвечает, адрес не найден
            return ['status' => 0, 'body' => '', 'limit' => $limit, 'error' => $e->getMessage(), 'service' => true];
        }

        $body = (string)$res->getBody();

        return [
            'status' => (int)$res->getStatusCode(),
            'body'   => $limit ? substr($body, 0, $limit) : $body,
            'limit'  => $limit,
        ];
    }
}
