<?php
namespace Cetera\Tests\Smoke;

use Cetera\Api\AbstractController;
use Cetera\Tests\Support\Cms;
use Cetera\Tools\Spec;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

/**
 * Описание API (CCTM-1632): openapi.yaml лежит в репозитории, и его же отдаёт сайт
 * по GET /api/spec. Тест ловит расхождение схемы с кодом контроллеров и с ответами
 * живого сайта. Пересобрать файл: sh dev/dev.sh spec
 *
 * YAML тест не разбирает: библиотек YAML в зависимостях нет, а сверяют файл побайтово
 * со свежей генерацией. Схемы для проверки ответов читают из массива, который собирает
 * сам генератор, - он и печатает по нему openapi.yaml.
 */
final class ApiSpecTest extends TestCase
{
    /** Ответы живого сайта, которые сверяют со схемами: адрес => операция */
    private const LIVE = [
        '/api' => 'apiRoot',
        '/api/structure' => 'structure',
        '/api/structure/types' => 'structureTypes',
        '/api/structure/catalogs' => 'structureCatalogs',
        '/api/catalog/list' => 'catalogListAlias',
        '/api/material/list' => 'materialListAlias',
    ];

    /** Классы контроллеров API: короткое имя => класс */
    private const CLASSES = [
        'Abstract' => AbstractController::class,
        'Index' => \Cetera\Api\IndexController::class,
        'Structure' => \Cetera\Api\StructureController::class,
        'Catalog' => \Cetera\Api\CatalogController::class,
        'Material' => \Cetera\Api\MaterialController::class,
        'User' => \Cetera\Api\UserController::class,
        'Entity' => \Cetera\Api\EntityController::class,
    ];

    private static ?Spec $spec = null;

    private static ?array $document = null;

    private static ?string $adminToken = null;

    public static function setUpBeforeClass(): void
    {
        require_once TEST_SRC . '/dev/gen-spec.php';
    }

    private static function generator(): Spec
    {
        return self::$spec ??= new Spec(TEST_SRC);
    }

    /** Документ OpenAPI, собранный из кода: те же данные, что печатает gen-spec.php */
    private static function document(): array
    {
        return self::$document ??= self::generator()->document();
    }

    private function yaml(): string
    {
        return (string)file_get_contents(TEST_SRC . '/' . Spec::FILE);
    }

    /**
     * Операции схемы плоским списком: "operationId" => операция.
     *
     * @return array<string,array<string,mixed>>
     */
    private function operations(): array
    {
        $out = [];

        foreach ((array)(self::document()['paths'] ?? []) as $path => $item) {
            foreach ($item as $verb => $operation) {
                if (!in_array($verb, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    continue;
                }
                $this->assertArrayHasKey('operationId', $operation, "{$verb} {$path} без operationId");
                $out[$operation['operationId']] = $operation + ['path' => $path, 'verb' => $verb];
            }
        }

        return $out;
    }

    /* ------------------------------------------------------------ сам файл */

    public function testSpecFileIsUpToDate(): void
    {
        $path = TEST_SRC . '/' . Spec::FILE;

        $this->assertFileExists($path, 'openapi.yaml нет в репозитории: соберите sh dev/dev.sh spec');
        $this->assertSame(
            $this->yaml(),
            self::generator()->build(),
            "openapi.yaml расходится с кодом контроллеров. Пересобрать: sh dev/dev.sh spec"
        );
    }

    /**
     * Сайт отдаёт ровно тот файл, что лежит в репозитории: иначе описание на сайте
     * разошлось бы с документом, который правят вместе с кодом.
     */
    public function testSiteServesTheSameSpecFile(): void
    {
        $response = self::client()->get('/api/spec');

        $this->assertSame(200, $response->getStatusCode(), 'GET /api/spec без токена должен отвечать');
        $this->assertStringStartsWith('text/yaml', (string)$response->getHeaderLine('Content-Type'));
        $this->assertSame($this->yaml(), (string)$response->getBody(), 'Сайт отдаёт не тот openapi.yaml');
    }

    /* ------------------------------------------------------------ против кода */

    /**
     * Каждое действие, названное в описании, есть в контроллере: описание не должно
     * ссылаться на метод, которого код уже лишился.
     */
    public function testDescribedActionsExistInCode(): void
    {
        $described = 0;

        foreach ($this->operations() as $id => $operation) {
            $action = $operation['x-action'] ?? null;

            if ($action === null) {
                continue;
            }

            [$short, $method] = explode('::', $action);
            $this->assertArrayHasKey($short, self::CLASSES, "операция {$id} ссылается на неизвестный контроллер {$short}");

            $class = self::CLASSES[$short];
            $this->assertTrue(method_exists($class, $method), "действия {$action} нет в классе {$class}");
            $this->assertTrue(
                (new \ReflectionMethod($class, $method))->isPublic(),
                "метод {$action} не открыт для маршрутов /api"
            );
            $described++;
        }

        $this->assertGreaterThan(20, $described, 'ни одно действие не привязано к описанию');
    }

    /**
     * Обратная связь: каждое действие контроллера с меткой @api попало в описание.
     * Метка стоит только там, где адрес доступен агенту, - классы и служебные методы
     * её не носят.
     */
    public function testApiActionsAreDescribed(): void
    {
        $described = array_column($this->operations(), 'x-action');

        foreach (self::CLASSES as $short => $class) {
            $reflection = new \ReflectionClass($class);

            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $reflection->getName()) {
                    continue;
                }

                if (!preg_match('~^\s*\*\s*@api\b~m', (string)$method->getDocComment())) {
                    continue;
                }

                $this->assertContains(
                    $short . '::' . $method->getName(),
                    $described,
                    "действие {$short}::{$method->getName()} помечено @api, но его нет в paths"
                );
            }
        }
    }

    /**
     * Параметры, которые контроллеры действительно принимают, названы в описании.
     * cat_id и catalog_id отдельными параметрами не идут - их подставляет id.
     */
    public function testAcceptedParamsAreNamedInSpec(): void
    {
        $yaml = $this->yaml();

        foreach (['CatalogController', 'MaterialController'] as $controller) {
            $params = (new \ReflectionClassConstant('Cetera\\Api\\' . $controller, 'CONTROL_PARAMS'))->getValue();

            foreach ($params as $param) {
                $this->assertStringContainsString(
                    $param,
                    $yaml,
                    "параметр '{$param}' контроллер читает, а описание о нём молчит"
                );
            }
        }

        $fields = (new \ReflectionClassConstant('Cetera\Api\CatalogController', 'CORE_FIELDS'))->getValue();
        foreach ($fields as $field) {
            $this->assertStringContainsString($field, $yaml, "поле раздела '{$field}' не попало в описание");
        }
    }

    /* ------------------------------------------------- против живых ответов */

    /**
     * Каждый записанный пример ответа проходит по объявленной для него схеме.
     *
     * Примеры сняты dev/spec-capture.php с живого сайта, поэтому проверка ловит и
     * устаревший снимок, и схему, которая разошлась с кодом.
     */
    public function testCapturedExamplesMatchTheirSchemas(): void
    {
        $errors = [];
        $checked = 0;

        foreach ($this->operations() as $id => $operation) {
            foreach ((array)$operation['responses'] as $status => $response) {
                $response = $this->resolve($response);

                foreach ((array)($response['content'] ?? []) as $media => $body) {
                    if ($media !== 'application/json') {
                        continue;
                    }

                    foreach ((array)($body['examples'] ?? []) as $name => $ref) {
                        $example = $this->resolve($ref);
                        $checked++;
                        $this->validateValue(
                            $example['value'] ?? null,
                            (array)($body['schema'] ?? []),
                            "{$id} {$status} ({$name})",
                            $errors
                        );
                    }
                }
            }

            $request = $this->resolve((array)($operation['requestBody'] ?? []));

            foreach ((array)($request['content'] ?? []) as $body) {
                if (!isset($body['example'])) {
                    continue;
                }
                $checked++;
                $this->validateValue(
                    $body['example'],
                    (array)($body['schema'] ?? []),
                    "{$id} тело запроса",
                    $errors
                );
            }
        }

        $this->assertGreaterThan(100, $checked, 'примеры не связались со схемами: проверка молчит');
        $this->assertSame([], $errors, implode("\n", $errors));
    }

    /** Ответы работающего сайта проходят по тем же схемам, что и записанные примеры. */
    public function testLiveResponsesMatchTheirSchemas(): void
    {
        $errors = [];
        $operations = $this->operations();

        foreach (self::LIVE as $url => $id) {
            $this->assertArrayHasKey($id, $operations, "в описании нет операции {$id}");

            $headers = [];
            if (!empty($operations[$id]['security'])) {
                $headers['Authorization'] = 'Bearer ' . $this->adminToken();
            }

            $response = self::client()->get($url, ['headers' => $headers]);
            $this->assertSame(200, $response->getStatusCode(), "GET {$url} ответил не 200");

            $body = self::decode((string)$response->getBody());
            $schema = $this->successSchema($operations[$id]);

            $this->validateValue($body, $schema, "ответ сайта {$url}", $errors);
        }

        $this->assertSame([], $errors, "живой сайт отвечает не по описанию:\n" . implode("\n", $errors));
    }

    /**
     * Схема удачного ответа операции - та же, по которой проверяют записанные примеры.
     *
     * @param array<string,mixed> $operation
     * @return array<string,mixed>
     */
    private function successSchema(array $operation): array
    {
        $response = $this->resolve((array)$operation['responses']['200']);

        foreach ((array)($response['content'] ?? []) as $media => $body) {
            if ($media === 'application/json' && isset($body['schema'])) {
                return (array)$body['schema'];
            }
        }

        $this->fail("операция {$operation['operationId']} без схемы удачного ответа");
    }

    /* ------------------------------------------------------------ проверки */

    /**
     * Разворачивает ссылку "#/components/..." в документ.
     *
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private function resolve(array $node): array
    {
        if (!isset($node['$ref'])) {
            return $node;
        }

        $ref = (string)$node['$ref'];
        $found = self::document();

        foreach (explode('/', $ref) as $part) {
            if ($part === '#' || $part === '') {
                continue;
            }

            $this->assertArrayHasKey($part, $found, "ссылка {$ref} ведёт в никуда");
            $found = (array)$found[$part];
        }

        return $this->resolve($found);
    }

    /**
     * Проверяет значение по подмножеству JSON Schema, которым пользуется генератор:
     * $ref, oneOf, type, properties, required, additionalProperties, items, enum.
     *
     * @param array<string,mixed> $schema
     * @param array<int,string>   $errors
     */
    private function validateValue(mixed $value, array $schema, string $at, array &$errors): void
    {
        $schema = $this->resolve($schema);

        if (isset($schema['oneOf'])) {
            $closest = null;

            foreach ($schema['oneOf'] as $variant) {
                $trial = [];
                $this->validateValue($value, (array)$variant, $at, $trial);

                if (!$trial) {
                    return;
                }

                // покажут те варианты, которые подошли ближе всего
                if ($closest === null || count($trial) < count($closest)) {
                    $closest = $trial;
                }
            }

            $errors[] = $at . ': не подошёл ни один вариант oneOf (' . implode('; ', (array)$closest) . ')';
            return;
        }

        if (isset($schema['enum']) && !in_array($value, (array)$schema['enum'], true)) {
            $errors[] = "{$at}: значение " . json_encode($value) . ' нет среди ' . implode('/', (array)$schema['enum']);
            return;
        }

        if (isset($schema['type'])) {
            $types = (array)$schema['type'];
            $actual = self::typeOf($value);

            if (!in_array($actual, $types, true) && !($actual === 'integer' && in_array('number', $types, true))) {
                $errors[] = "{$at}: ждали " . implode('/', $types) . ", получили {$actual}";
                return;
            }
        }

        if (self::isMap($value)) {
            $this->validateMap($value, $schema, $at, $errors);
            return;
        }

        if (is_array($value) && isset($schema['items'])) {
            foreach ($value as $i => $item) {
                $this->validateValue($item, (array)$schema['items'], "{$at}[{$i}]", $errors);
            }
        }
    }

    /**
     * Ключи объекта: обязательные на месте, лишние схема не отвергает, известные -
     * подходят своим схемам.
     *
     * @param array<string,mixed>|object $value
     * @param array<string,mixed>        $schema
     * @param array<int,string>          $errors
     */
    private function validateMap(mixed $value, array $schema, string $at, array &$errors): void
    {
        $properties = (array)($schema['properties'] ?? []);
        $map = $value instanceof \stdClass ? get_object_vars($value) : $value;

        if (!$properties) {
            return;
        }

        foreach ((array)($schema['required'] ?? []) as $key) {
            if (!array_key_exists($key, $map)) {
                $errors[] = "{$at}.{$key}: ключ обязателен, но его нет";
            }
        }

        $extra = $schema['additionalProperties'] ?? true;

        foreach ($map as $key => $item) {
            if (isset($properties[$key])) {
                $this->validateValue($item, (array)$properties[$key], "{$at}.{$key}", $errors);
                continue;
            }

            if ($extra === false) {
                $errors[] = "{$at}: ключа '{$key}' схема не ждёт";
            }
        }
    }

    /** Тип значения так, как его видит JSON: списки и карты различаются пустыми тоже. */
    private static function typeOf(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return 'boolean';
        }
        if (is_int($value)) {
            return 'integer';
        }
        if (is_float($value)) {
            return 'number';
        }
        if (is_string($value)) {
            return 'string';
        }
        if (self::isMap($value)) {
            return 'object';
        }

        return is_array($value) ? 'array' : get_debug_type($value);
    }

    /** карта, а не список: объект из json_decode либо массив с нечисловыми ключами */
    private static function isMap(mixed $value): bool
    {
        return $value instanceof \stdClass || (is_array($value) && $value !== [] && !array_is_list($value));
    }

    /** Тело ответа PHP-ассоциативным массивом не делают: карты остаются stdClass. */
    private static function decode(string $body): mixed
    {
        return json_decode($body, false, 512, JSON_THROW_ON_ERROR);
    }

    /* --------------------------------------------------------- доступ к сайту */

    private static function client(): Client
    {
        return new Client([
            'base_uri' => Cms::url(),
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 30,
        ]);
    }

    /** Токен администратора dev-сайта: ему открыты разделы и материалы любого уровня. */
    private function adminToken(): string
    {
        if (self::$adminToken === null) {
            $response = self::client()->post('/api/getToken', ['json' => [
                'login'    => getenv('DEV_ADMIN_LOGIN') ?: 'admin',
                'password' => getenv('DEV_ADMIN_PASSWORD') ?: 'admin',
            ]]);

            $data = json_decode((string)$response->getBody(), true);
            $this->assertSame(200, $response->getStatusCode(), 'Администратор не получил токен: ' . json_encode($data));

            self::$adminToken = $data['data']['token'];
        }

        return self::$adminToken;
    }
}
