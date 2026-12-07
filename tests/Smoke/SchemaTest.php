<?php
namespace Cetera\Tests\Smoke;

use Cetera\ObjectDefinition;
use Cetera\Plugin;
use Cetera\Schema;
use Cetera\Tests\Support\Cms;
use Cetera\Util;
use PHPUnit\Framework\TestCase;

/**
 * После установки CMS БД должна совпадать с XML-схемами (cms/.dbschema/core.xml и др.) —
 * и таблицы, и описания типов материалов. То же, что проверка на панели «Repair» в админке.
 *
 * Здесь же установка схемы плагина: её вызывают Plugin::install(), установщик сайта и кнопка
 * ремонта БД. Проверки идут с обработчиком ошибок CMS — так установку видит сайт.
 */
final class SchemaTest extends TestCase
{
    public function testDatabaseMatchesSchema(): void
    {
        Cms::app();
        $diff = (new Schema())->compare_schemas();
        $this->assertSame([], $diff, 'Расхождения БД со схемой: ' . json_encode($diff, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    /**
     * Индекс, которого нет в схеме, попадает в расхождения, а не роняет проверку.
     */
    public function testExtraIndexIsReported(): void
    {
        $conn = Cms::app()->getConn();
        $conn->executeStatement('CREATE INDEX test_extra_key ON server_aliases (name(10))');
        try {
            $diff = (new Schema())->compare_schemas();
        } finally {
            $conn->executeStatement('DROP INDEX test_extra_key ON server_aliases');
        }

        $extra = array_values(array_filter($diff, fn($e) => $e['error'] == Schema::EXTRA_KEY));
        $this->assertCount(1, $extra, json_encode($diff, JSON_UNESCAPED_UNICODE));
        $this->assertSame('server_aliases', $extra[0]['table']);
        $this->assertSame('INDEX `test_extra_key` (`name`(10))', $extra[0]['field']);
    }

    /**
     * Схема плагина ставится целиком: и таблицу модуля, и тип материалов.
     *
     * Автор модуля описывает поле двумя-тремя атрибутами, а секцию <key> может не писать вовсе,
     * но ObjectDefinition и Schema читают все колонки types_fields и все ключи таблицы. До PHP 8
     * отсутствующий ключ был NOTICE и уходил в SQL как NULL; в PHP 8 это WARNING, а обработчик
     * CMS превращает WARNING в исключение. На плагине, добавленном через composer, установка
     * обрывалась: таблицы модуля были, типов материалов нет (CCTM-1623). Там же тип, описанный
     * без единого поля: <object name="..." />.
     */
    public function testPluginSchemaInstallsMaterialTypes(): void
    {
        $conn = Cms::app()->getConn();
        $file = tempnam(sys_get_temp_dir(), 'cetera-schema-') . '.xml';
        file_put_contents($file, <<<'XML'
<?xml version="1.0"?>
<schema>
<object name="smoke_gallery" description="Галерея">
    <field name="caption" type="1" describ="Подпись" len="255" />
    <field name="shown" type="9" describ="Показывать" />
</object>
<object name="smoke_bare" description="Без полей" />
<table name="smoke_items">
    <field name="id" type="int(10) unsigned" null="0" />
    <field name="name" type="varchar(190)" null="1" />
</table>
</schema>
XML);

        $schema = new Schema();
        $schema->schemas['plugin_smoke'] = ['name' => 'Plugin smoke', 'schema' => $file];

        try {
            // повторная установка там же, где сайт ставит модуль, и шаг установщика (readSchema)
            $errors = self::collectErrors(
                fn() => $schema->fixSchema('plugin_smoke'),
                fn() => $schema->fixSchema('plugin_smoke'),
                fn() => $schema->readSchema('plugin_smoke')
            );
            $this->assertSame([], $errors, 'Схема плагина встала не целиком');

            $od = ObjectDefinition::findByTable('smoke_gallery');
            $this->assertGreaterThan(0, (int) $od->getId(), 'Типа материалов из схемы плагина нет');
            $this->assertTrue($od->hasField('caption'), 'Полей из схемы плагина нет');
            $this->assertTrue($od->hasField('shown'), 'Поле без длины не дошло до типа');

            $this->assertSame(1, self::tableExists($conn, 'smoke_items'), 'Таблицу плагина без ключей не создали');

            // тип без единого <field>: у него остаются только служебные поля
            $bare = ObjectDefinition::findByTable('smoke_bare');
            $this->assertGreaterThan(0, (int) $bare->getId(), 'Тип без полей не создали');
            $this->assertSame('Без полей', $bare->getDescription(), 'Описание типа из схемы потеряли');

            $row = $conn->fetchAssoc('SELECT * FROM types_fields WHERE id = ? AND name = ?', [(int) $od->getId(), 'shown']);
            $this->assertIsArray($row, 'Описания поля из схемы плагина нет');
            $this->assertSame('1', (string) $row['shw'], 'Поле схемы встало невидимым');
            $this->assertSame(0, (int) $row['fixed'], 'Поле схемы встало служебным');
            $this->assertEmpty($row['page'], 'Страницу поля подставили не ту');
        } finally {
            // уборка идёт мимо кэшей ObjectDefinition: тип мог и не создаться
            foreach (['smoke_gallery', 'smoke_bare'] as $alias) {
                $id = (int) $conn->fetchColumn('SELECT id FROM types WHERE alias = ?', [$alias]);
                if ($id) {
                    ObjectDefinition::findById($id)->delete();
                }
                $conn->executeQuery('DROP TABLE IF EXISTS ' . $alias);
            }
            $conn->executeQuery('DROP TABLE IF EXISTS smoke_items');
            unlink($file);
        }
    }

    /**
     * schema.xml у модуля факультативен: плагин без таблиц и типов ставится и снимается тихо.
     * Schema читал ключи разобранной схемы, даже когда parseSchema() вернул false, и на PHP 8
     * отсутствующий ключ ронял окно «Установка плагина».
     */
    public function testModuleWithoutSchemaFileIsSkipped(): void
    {
        Cms::app();

        $schema = new Schema();
        $schema->schemas['plugin_smoke_empty'] = ['name' => 'Plugin without schema'];
        $this->assertFalse($schema->parseSchema('plugin_smoke_empty'), 'Схему у модуля без файла нашли');

        $errors = self::collectErrors(
            fn() => $schema->fixSchema('plugin_smoke_empty'),
            fn() => $schema->readSchema('plugin_smoke_empty'),
            fn() => $schema->dropSchema('plugin_smoke_empty')
        );
        $this->assertSame([], $errors, 'Модуль без schema.xml упал при установке');
    }

    /**
     * Дамп БД у модуля факультативен: модулю из Marketplace данные бывают не нужны, а composer
     * регистрирует и вовсе только schema.xml. Schema::readDump() читал ключ «sql» без проверки,
     * и на PHP 8 отсутствующий ключ превращается обработчиком CMS в исключение — установка
     * падала после того, как таблицы модуля уже встали. Дамп, который у модуля есть, читают.
     */
    public function testPluginWithoutDumpIsInstalled(): void
    {
        $conn = Cms::app()->getConn();
        $schemaFile = tempnam(sys_get_temp_dir(), 'cetera-schema-') . '.xml';
        $dumpFile = tempnam(sys_get_temp_dir(), 'cetera-dump-') . '.sql';
        file_put_contents($schemaFile, <<<'XML'
<?xml version="1.0"?>
<schema>
<table name="smoke_nodump">
    <field name="id" type="int(10) unsigned" null="0" />
    <field name="name" type="varchar(190)" null="1" />
    <key name="PRIMARY" unique="1"><column name="id"/></key>
</table>
</schema>
XML);

        $schema = new Schema();
        $schema->schemas['plugin_nodump'] = ['name' => 'Plugin without dump', 'schema' => $schemaFile];

        try {
            // путь Plugin::install(): схема модуля, затем его данные
            $errors = self::collectErrors(
                fn() => $schema->fixSchema('plugin_nodump'),
                fn() => $schema->readDump('plugin_nodump'),
                // модуля нет в списке схем — читать тоже нечего
                fn() => $schema->readDump('plugin_absent')
            );
            $this->assertSame([], $errors, 'Установка модуля без дампа упала');
            $this->assertFalse($schema->readDump('plugin_nodump'), 'Дамп там, где его нет');
            $this->assertSame(1, self::tableExists($conn, 'smoke_nodump'), 'Таблицу модуля без дампа не создали');

            file_put_contents($dumpFile, "INSERT INTO smoke_nodump (id, name) VALUES (1, 'из дампа');\n");
            $schema->schemas['plugin_nodump']['sql'] = $dumpFile;

            $errors = self::collectErrors(fn() => $schema->readDump('plugin_nodump'));
            $this->assertSame([], $errors, 'Чтение дампа модуля упало');
            $this->assertSame('из дампа', $conn->fetchColumn('SELECT name FROM smoke_nodump WHERE id = 1'), 'Строк из дампа модуля нет');
        } finally {
            $conn->executeQuery('DROP TABLE IF EXISTS smoke_nodump');
            @unlink($schemaFile);
            @unlink($dumpFile);
        }
    }

    /**
     * Снятие модуля с данными убирает из БД и его таблицы, и его типы материалов. Ключ схемы
     * модуля в Schema — «plugin_<имя>», а Plugin::delete() передавал голое имя: на PHP 8 это ещё
     * и исключение, а до того — молчаливый промах, и таблицы модуля оставались в базе.
     */
    public function testPluginDataIsRemovedWithPlugin(): void
    {
        $conn = Cms::app()->getConn();
        $dir  = DOCROOT . PLUGIN_DIR . '/smoke_plugin';

        mkdir($dir, 0777, true);
        file_put_contents($dir . '/info.json', json_encode(['version' => '1.0', 'title' => 'Smoke plugin'], JSON_UNESCAPED_UNICODE));
        file_put_contents($dir . '/schema.xml', <<<'XML'
<?xml version="1.0"?>
<schema>
<object name="smoke_notes">
    <field name="note" type="1" describ="Заметка" len="255" />
</object>
<table name="smoke_plugin_data">
    <field name="id" type="int(10) unsigned" null="0" />
</table>
</schema>
XML);

        // Plugin::enum() держит список модулей в статике процесса: каталог появился уже после него
        $plugins = (new \ReflectionProperty(Plugin::class, 'plugins'));
        $plugins->setAccessible(true);
        $cached = $plugins->getValue();
        $plugins->setValue(null, null);

        try {
            $this->assertNotNull(Plugin::find('smoke_plugin'), 'Модуль с каталога не подхватили');

            $errors = self::collectErrors(
                static fn() => (new Schema())->fixSchema('plugin_smoke_plugin'),
                static fn() => Plugin::find('smoke_plugin')->delete(true)
            );
            $this->assertSame([], $errors, 'Снятие модуля с данными упало');

            $this->assertSame(0, self::tableExists($conn, 'smoke_plugin_data'), 'Таблицу модуля оставили');
            $this->assertSame(0, self::tableExists($conn, 'smoke_notes'), 'Таблицу типа материалов оставили');
            $this->assertSame(0, (int) $conn->fetchColumn('SELECT COUNT(*) FROM types WHERE alias = ?', ['smoke_notes']), 'Тип материалов оставили');
            $this->assertFalse(is_dir($dir), 'Каталог модуля остался');
        } finally {
            $plugins->setValue(null, $cached);
            Util::delTree($dir);
            foreach (['smoke_plugin_data', 'smoke_notes'] as $table) {
                $conn->executeQuery('DROP TABLE IF EXISTS ' . $table);
            }
            $conn->executeQuery("DELETE FROM types WHERE alias = 'smoke_notes'");
            $conn->executeQuery('DELETE FROM types_fields WHERE id NOT IN (SELECT id FROM types)');
            ObjectDefinition::regenerateClasses();
        }
    }

    /**
     * Снятие типа материалов чистит и таблицы-связи чужих полей на этот тип. Имя таблицы собирали
     * из незаданной переменной: на PHP 8 это WARNING и исключение, удаление модуля обрывалось
     * на середине — типы оставались висеть в БД.
     */
    public function testRemovingTypeDropsLinkTables(): void
    {
        $conn = Cms::app()->getConn();
        $linked = 0;

        $errors = self::collectErrors(
            static function () {
                ObjectDefinition::create(['alias' => 'smoke_dst']);
                $src = ObjectDefinition::create(['alias' => 'smoke_src']);
                $src->addField(['name' => 'items', 'type' => FIELD_MATSET, 'len' => 'smoke_dst']);
            },
            static function () use ($conn, &$linked) {
                $linked = self::tableExists($conn, 'smoke_src_smoke_dst_items');
                ObjectDefinition::findByTable('smoke_dst')->delete();
            }
        );

        try {
            $this->assertSame([], $errors, 'Снятие типа с полем-ссылкой упало');
            $this->assertSame(1, $linked, 'Таблицу-связь не создали');
            $this->assertSame(0, self::tableExists($conn, 'smoke_src_smoke_dst_items'), 'Таблицу-связь оставили');
            $this->assertSame(
                0,
                (int) $conn->fetchColumn('SELECT COUNT(*) FROM types_fields WHERE name = ? AND id IN (SELECT id FROM types WHERE alias = ?)', ['items', 'smoke_src']),
                'Чужое поле на удалённый тип осталось в описании'
            );
        } finally {
            foreach (['smoke_src', 'smoke_dst'] as $alias) {
                $id = (int) $conn->fetchColumn('SELECT id FROM types WHERE alias = ?', [$alias]);
                if ($id) {
                    ObjectDefinition::findById($id)->delete();
                }
                $conn->executeQuery('DROP TABLE IF EXISTS ' . $alias);
            }
        }
    }

    /**
     * Прогон шагов с обработчиком ошибок CMS: так установку видит сайт. Возвращает список ошибок;
     * на первой же остановиться — установку прерывает то же исключение.
     *
     * @return string[]
     */
    private static function collectErrors(callable ...$steps): array
    {
        $errors = [];
        set_error_handler('\Cetera\Application::error_handler');
        try {
            foreach ($steps as $step) {
                try {
                    $step();
                } catch (\Throwable $e) {
                    $errors[] = get_class($e) . ': ' . $e->getMessage() . ' в ' . $e->getFile() . ':' . $e->getLine();
                    break;
                }
            }
        } finally {
            restore_error_handler();
        }
        return $errors;
    }

    /** Есть ли таблица в БД сайта */
    private static function tableExists(\Doctrine\DBAL\Connection $conn, string $table): int
    {
        return (int) $conn->fetchColumn(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
    }
}
