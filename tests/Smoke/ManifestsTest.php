<?php
namespace Cetera\Tests\Smoke;

use Cetera\Tests\Support\Cms;
use Cetera\Tools\Manifests;
use PHPUnit\Framework\TestCase;

/**
 * Манифесты для ИИ-агентов (CCTM-1628) лежат в репозитории и должны совпадать
 * с кодом. Собрать заново: sh dev/dev.sh manifests
 */
final class ManifestsTest extends TestCase
{
    private const FILES = ['widgets.json', 'events.json', 'prefs.json', 'rights.json'];

    private static ?array $generated = null;

    public static function setUpBeforeClass(): void
    {
        require_once TEST_SRC . '/dev/gen-manifests.php';
    }

    /** @return array<string,string> имя файла => содержимое JSON */
    private function generated(): array
    {
        if (self::$generated === null) {
            $app = Cms::app();
            $app->initBo();       // ядро регистрирует здесь события журнала аудита
            $app->initPlugins();  // плагины регистрируют виджеты
            self::$generated = (new Manifests(TEST_SRC, $app))->all();
        }

        return self::$generated;
    }

    public function testManifestsAreUpToDate(): void
    {
        foreach (self::FILES as $file) {
            $path = TEST_SRC . '/manifests/' . $file;
            $this->assertFileExists($path, "Манифест {$file} отсутствует: соберите sh dev/dev.sh manifests");
            $this->assertSame(
                $this->generated()[$file],
                (string)file_get_contents($path),
                "Манифест {$file} устарел относительно кода. Пересобрать: sh dev/dev.sh manifests"
            );
        }
    }

    public function testWidgetsAreDescribed(): void
    {
        $data = json_decode($this->generated()['widgets.json'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($data['widgets'], 'не нашёл ни одного зарегистрированного виджета');

        $names = array_column($data['widgets'], 'name');
        foreach (['Container', 'List', 'Menu', 'Html'] as $expected) {
            $this->assertContains($expected, $names, 'в манифесте нет виджета ' . $expected);
        }

        foreach ($data['widgets'] as $widget) {
            $this->assertArrayHasKey('class', $widget);
            $this->assertFileExists(TEST_SRC . '/' . $widget['file'], 'файл класса виджета ' . $widget['name']);
            $this->assertArrayHasKey('call', $widget, 'у виджета ' . $widget['name'] . ' нет примера вызова');
        }
    }

    /**
     * Список параметров должен совпадать с initParams() класса: на нём построена
     * надежда агента на значения по умолчанию.
     */
    public function testListWidgetParametersMatchDefaults(): void
    {
        $data = json_decode($this->generated()['widgets.json'], true, 512, JSON_THROW_ON_ERROR);
        $list = null;
        foreach ($data['widgets'] as $widget) {
            if ($widget['name'] === 'List') {
                $list = $widget;
            }
        }

        $this->assertNotNull($list, 'в манифесте нет виджета List');
        $this->assertSame(10, $list['params']['limit']);
        $this->assertSame('dat', $list['params']['order']);
        $this->assertSame('default.twig', $list['params']['template']);
        $this->assertContains('subfolders', $list['paramsNotDeclared'] ?? []);
    }

    public function testEventsCoverJournalRegistry(): void
    {
        $data = json_decode($this->generated()['events.json'], true, 512, JSON_THROW_ON_ERROR);
        $consts = array_column($data['events'], 'const');

        foreach (['EVENT_CORE_MATERIAL_AFTER_SAVE', 'EVENT_CORE_USER_REGISTER', 'EVENT_CORE_DIR_EDIT'] as $expected) {
            $this->assertContains($expected, $consts, 'в манифесте нет события ' . $expected);
        }

        $triggered = array_filter($data['events'], static fn($e) => !empty($e['triggeredCount']));
        $this->assertNotEmpty($triggered, 'ни одно событие не вызывается в коде ядра — генератор сломался');

        foreach ($data['events'] as $event) {
            if (!empty($event['inJournal'])) {
                $this->assertArrayHasKey('title', $event, 'событие ' . $event['const'] . ' в журнале без названия');
            }
        }
    }

    public function testPrefsKeepsFaqDescriptions(): void
    {
        $data = json_decode($this->generated()['prefs.json'], true, 512, JSON_THROW_ON_ERROR);
        $keys = array_column($data['prefs'], 'key');

        foreach (['dbhost', 'debug_level', 'cache_file'] as $expected) {
            $this->assertContains($expected, $keys, 'в манифесте нет настройки ' . $expected);
        }

        $byKey = array_combine($keys, $data['prefs']);
        $this->assertNotSame('', (string)$byKey['dbhost']['description'], 'описание настройки взято из FAQ.txt');
        $this->assertNotEmpty(
            array_filter($data['prefs'], static fn($p) => !$p['documented']),
            'не нашёл настроек, которые код читает, но о которых молчит FAQ.txt'
        );
    }

    public function testRightsDescribeGroupsAndRules(): void
    {
        $data = json_decode($this->generated()['rights.json'], true, 512, JSON_THROW_ON_ERROR);

        $groups = array_column($data['groups'], 'const');
        foreach (['GROUP_ADMIN', 'GROUP_BACKOFFICE', 'GROUP_CONTENT'] as $expected) {
            $this->assertContains($expected, $groups);
        }

        $perms = array_column($data['sectionPermissions'], 'const');
        $this->assertContains('PERM_CAT_MAT_PUB', $perms);

        $rules = array_column($data['rules'], 'method');
        $this->assertContains('Cetera\User::hasRight($group_id)', $rules);
        $this->assertNotEmpty($data['adminOnlyScripts']['requireAdmin']);
    }
}
