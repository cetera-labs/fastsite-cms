<?php
namespace Cetera\Tests\Smoke;

use Cetera\ObjectDefinition;
use Cetera\SiteSchema;
use Cetera\Tests\Support\Cms;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

/**
 * Схема контента сайта (CCTM-1629) — единственное, по чему ИИ-агент понимает, какие поля
 * можно писать. Проверка держит выгрузку согласованной с БД и с формой редактирования:
 * отметки доступности, типы полей, дерево разделов и эндпоинты Cetera\Api\StructureController.
 */
final class SiteSchemaTest extends TestCase
{
    private static ?array $schema = null;

    /** @var array<string,array<string,int>> alias типа => имя поля => shw из БД */
    private static array $dbFields = [];

    private function schema(): array
    {
        if (self::$schema === null) {
            Cms::app();
            self::$schema = SiteSchema::get();

            $rows = Cms::app()->getConn()->fetchAll(
                'SELECT B.alias AS type, A.name AS field, A.shw AS shw FROM types_fields A, types B WHERE A.id = B.id'
            );
            foreach ($rows as $row) {
                self::$dbFields[$row['type']][$row['field']] = (int)$row['shw'];
            }
        }

        return self::$schema;
    }

    /** @return array<string,array> alias типа => тип */
    private function types(): array
    {
        $byAlias = [];
        foreach ($this->schema()['materialTypes'] as $type) {
            $byAlias[$type['alias']] = $type;
        }
        return $byAlias;
    }

    private function client(): Client
    {
        return new Client(['base_uri' => Cms::url(), 'http_errors' => false, 'allow_redirects' => false, 'timeout' => 30]);
    }

    public function testSchemaSections(): void
    {
        $schema = $this->schema();

        foreach (['about', 'generatedBy', 'sources', 'howToRead', 'site', 'materialTypes', 'catalogs'] as $key) {
            $this->assertArrayHasKey($key, $schema);
        }

        // агент читает правила из самой выгрузки, а не из документации
        foreach (['writable', 'service', 'adminOnly', 'storage'] as $flag) {
            $this->assertArrayHasKey($flag, $schema['howToRead'], "в howToRead нет описания флага {$flag}");
        }

        $this->assertSame(VERSION, $schema['site']['cmsVersion']);
        $this->assertNotEmpty($schema['site']['servers']);

        $defaults = array_filter($schema['site']['servers'], static fn($s) => !empty($s['default']));
        $this->assertCount(1, $defaults, 'сервер по умолчанию должен быть один');
    }

    /**
     * Каждый тип материалов из ObjectDefinition::enum() попал в выгрузку вместе со всеми полями.
     */
    public function testEveryTypeAndFieldIsExported(): void
    {
        $schema = $this->schema();
        $exported = $this->types();

        $expected = [];
        foreach (ObjectDefinition::enum() as $od) {
            $expected[] = $od->alias;
        }
        $this->assertNotEmpty($expected);
        foreach ($expected as $alias) {
            $this->assertArrayHasKey($alias, $exported, "в схему не попал тип материалов {$alias}");
        }

        foreach ($exported as $alias => $type) {
            $names = array_column($type['fields'], 'name');
            $this->assertEqualsCanonicalizing(
                array_keys(self::$dbFields[$alias] ?? []),
                $names,
                "поля типа {$alias} не совпадают с types_fields"
            );
            $this->assertArrayHasKey('class', $type, "у типа {$alias} не указан PHP-класс");
            $this->assertTrue(class_exists(ltrim($type['class'], '\\')), 'класс ' . $type['class'] . ' не загружается');

            // порядок полей — как в форме редактирования, т.е. по tag
            $sorts = array_column($type['fields'], 'sort');
            $sorted = $sorts;
            sort($sorted);
            $this->assertSame($sorted, $sorts, "поля типа {$alias} идут не по порядку сортировки");
        }
    }

    /**
     * Поля описаны так, чтобы по ним можно было писать: известен вид значения, способ передачи
     * и редактор, которым их показывает админка.
     */
    public function testFieldsDescribeHowToWriteThem(): void
    {
        global $editors;

        foreach ($this->types() as $alias => $type) {
            foreach ($type['fields'] as $field) {
                $where = "{$alias}.{$field['name']}";

                foreach (['name', 'kind', 'typeId', 'sort', 'storage', 'input', 'visible', 'writable'] as $key) {
                    $this->assertArrayHasKey($key, $field, "в описании поля {$where} нет {$key}");
                }
                // у некоторых полей ядра названия нет: materials.type описан пустым
                if (isset($field['title'])) {
                    $this->assertNotSame('', $field['title'], "у поля {$where} пустое название");
                }

                $this->assertContains($field['storage'], ['column', 'link_table'], $where);
                $this->assertNotSame('', $field['input'], "у поля {$where} не указан формат значения");

                $this->assertArrayHasKey('editor', $field, "у поля {$where} нет редактора");
                $this->assertTrue(
                    in_array($field['editor'], $editors, true) || file_exists(PLUGIN_MATH_DIR . '/' . $field['editor'] . '.php'),
                    "редактор {$field['editor']} поля {$where} не зарегистрирован в cms/include/field_editors.php"
                );

                if ($field['storage'] === 'link_table') {
                    $this->assertArrayHasKey('linkTable', $field['link'], "у поля {$where} нет таблицы связей");
                    $this->assertStringStartsWith($type['table'] . '_', $field['link']['linkTable']);
                }

                if ($field['kind'] === 'enum') {
                    $this->assertNotEmpty($field['options'], "у поля {$where} нет вариантов выбора");
                }

                if ($field['kind'] === 'text') {
                    $this->assertGreaterThan(0, $field['maxLength'] ?? 0, "у поля {$where} нет длины");
                }

                if (!empty($field['link']['targetType'])) {
                    $this->assertArrayHasKey($field['link']['targetType'], $this->types(), "тип {$where} ссылается на неизвестный");
                }
            }
        }
    }

    /**
     * writable — то же, что видит редактор в форме: поле со shw=1 и не служебное.
     */
    public function testWritableFieldsMatchTheEditForm(): void
    {
        $service = ['dat', 'dat_update', 'type', 'idcat', 'autor'];

        foreach ($this->types() as $alias => $type) {
            foreach ($type['fields'] as $field) {
                $where = "{$alias}.{$field['name']}";
                $visible = !empty($field['visible']);

                $this->assertSame(
                    $visible || $field['name'] === 'alias',
                    (bool)self::$dbFields[$alias][$field['name']],
                    "отметка visible у поля {$where} не совпадает с shw в БД"
                );

                $this->assertSame(
                    $visible && !in_array($field['name'], $service, true),
                    !empty($field['writable']),
                    "у поля {$where} отметка writable не согласована с visible и service"
                );

                if (in_array($field['name'], $service, true)) {
                    $this->assertTrue(!empty($field['service']), "поле {$where} ведёт ядро, но не помечено service");
                }
            }
        }

        // служебные поля ядро заполняет само, агенту их не писать
        $materials = $this->types()['materials']['fields'];
        $byName = array_column($materials, null, 'name');
        foreach ($service as $name) {
            $this->assertArrayHasKey($name, $byName, "в типе materials нет поля {$name}");
            $this->assertEmpty($byName[$name]['writable'], "служебное поле {$name} помечено как записываемое");
        }
    }

    /** Доступ к пользователям — только через админку: cms/include/action_users.php требует allowAdmin() */
    public function testAdminOnlyTypesAreMarked(): void
    {
        $users = $this->types()['users'] ?? null;
        $this->assertNotNull($users, 'в схеме нет типа users');
        $this->assertTrue(!empty($users['adminOnly']));

        foreach ($users['fields'] as $field) {
            $this->assertTrue(!empty($field['adminOnly']), "поле users.{$field['name']} не помечено adminOnly");
        }

        $this->assertEmpty($this->types()['materials']['adminOnly'] ?? null, 'материалы не должны быть adminOnly');
    }

    /** Дерево разделов: id уникальны, уровень растёт, ссылки ведут на существующий раздел */
    public function testCatalogTree(): void
    {
        $catalogs = $this->schema()['catalogs'];
        $this->assertNotEmpty($catalogs);

        $seen = [];
        $walk = function (array $nodes, int $level) use (&$walk, &$seen) {
            foreach ($nodes as $node) {
                $this->assertSame($level, $node['level'], "у раздела {$node['alias']} неверный уровень");
                $this->assertArrayNotHasKey($node['id'], $seen, "раздел {$node['alias']} повторяется в дереве");
                $seen[$node['id']] = $node;

                $this->assertStringStartsWith('/', $node['url']);
                if (!empty($node['materialType'])) {
                    $this->assertArrayHasKey($node['materialType'], $this->types());
                }

                if (!empty($node['recursive'])) {
                    $this->assertSame([], $node['children'], 'раздел со ссылкой на себя должен обрываться');
                    continue;
                }
                $walk($node['children'] ?? [], $level + 1);
            }
        };
        $walk($catalogs, 0);

        $roots = array_values(array_filter($catalogs, static fn($c) => !empty($c['server'])));
        $this->assertCount(1, $roots, 'корневой раздел с сервером должен быть один');
        $this->assertSame(0, $roots[0]['level']);

        // раздел-ссылка указывает на существующий прототип
        $links = array_filter($seen, static fn($c) => !empty($c['linkOf']));
        foreach ($links as $link) {
            $this->assertArrayHasKey($link['linkOf'], $seen, "раздел {$link['alias']} ссылается на несуществующий");
        }
    }

    public function testToJsonIsValid(): void
    {
        Cms::app();
        $json = SiteSchema::toJson();

        $this->assertStringEndsWith("\n", $json);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($this->schema()), array_keys($decoded));
    }

    public function testApiEndpoints(): void
    {
        $response = $this->client()->get('/api/structure');
        $body = (string)$response->getBody();
        $this->assertSame(200, $response->getStatusCode(), mb_substr(strip_tags($body), 0, 300));
        $this->assertDoesNotMatchRegularExpression('/(Fatal error|Warning|Notice|Deprecated):/i', $body);

        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('materialTypes', $data);
        $this->assertArrayHasKey('catalogs', $data);

        $types = json_decode((string)$this->client()->get('/api/structure/types')->getBody(), true);
        $this->assertArrayHasKey('materialTypes', $types);
        $this->assertArrayNotHasKey('catalogs', $types);

        $catalogs = json_decode((string)$this->client()->get('/api/structure/catalogs')->getBody(), true);
        $this->assertArrayHasKey('catalogs', $catalogs);
        $this->assertArrayNotHasKey('materialTypes', $catalogs);

        $download = $this->client()->get('/api/structure/download');
        $this->assertSame(200, $download->getStatusCode());
        $this->assertStringContainsString('site-schema.json', (string)$download->getHeaderLine('Content-Disposition'));
        $this->assertJson((string)$download->getBody());
    }
}
