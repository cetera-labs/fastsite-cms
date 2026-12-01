<?php
/**
 * Генерация манифестов CMS для ИИ-агентов (CCTM-1628).
 *
 * Запуск:  sh dev/dev.sh manifests
 * Вывод:   manifests/{widgets,events,prefs,rights}.json — файлы коммитятся в репозиторий.
 *
 * Дата и путь к конкретному сайту в вывод не попадают: манифесты должны быть одинаковыми
 * на любой машине, иначе tests/Smoke/ManifestsTest.php не сможет сравнивать файл со свежей
 * генерацией. Флаг --all печатает в stdout список виджетов вместе с виджетами плагинов
 * dev-сайта; такой вывод зависит от окружения и в репозиторий не пишется.
 */

namespace Cetera\Tools;

use Cetera\Application;
use Cetera\Event;

class Manifests
{
    /** сколько мест использования выписывать под списком, остальные — только числом */
    private const MAX_SITES = 8;

    private const CONSTANTS_FILE = 'cms/include/constants.php';

    /** @var array<string,string> относительный путь => содержимое php-файла репозитория */
    private array $sources = [];

    public function __construct(private string $repo, private Application $app)
    {
        $this->loadSources();
    }

    /**
     * Поднимает приложение так же, как скрипты админки: BackOffice нужен, чтобы ядро
     * и плагины зарегистрировали события, а initPlugins — чтобы зарегистрировали виджеты.
     */
    public static function boot(string $site): Application
    {
        $_SERVER['DOCUMENT_ROOT'] = $site . '/www';
        $_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
        require_once $site . '/www/cms/include/common.php';

        // common.php ставит свои обработчики: в CLI они глушат настоящие ошибки генератора
        restore_error_handler();
        restore_exception_handler();

        $app = Application::getInstance();
        $app->connectDb();

        try {
            $app->initSession();
        } catch (\Throwable $e) {
            // в CLI сессия может не подняться; на содержимое манифестов это не влияет
        }

        $app->initBo();
        $app->initPlugins();

        return $app;
    }

    /**
     * @return array<string,string> имя файла => готовое содержимое JSON
     */
    public function all(bool $includePlugins = false): array
    {
        $manifests = [
            'widgets.json' => $this->widgets($includePlugins),
            'events.json' => $this->events(),
            'prefs.json' => $this->prefs(),
            'rights.json' => $this->rights(),
        ];

        $out = [];
        foreach ($manifests as $file => $data) {
            $out[$file] = self::json($data);
        }
        return $out;
    }

    // ---------------------------------------------------------------- виджеты

    private function widgets(bool $includePlugins): array
    {
        $items = [];

        foreach ($this->app->getRegisteredWidgets() as $name => $config) {
            $class = ltrim((string)($config['class'] ?? ''), '\\');
            if (!class_exists($class)) {
                continue;
            }

            $ref = new \ReflectionClass($class);
            $file = $this->relative((string)$ref->getFileName());

            // класс вне репозитория принадлежит плагину или теме
            if ($file === null && !$includePlugins) {
                continue;
            }

            [$params, $paramsRaw] = $this->widgetParams($class, $file);
            $readInCode = $this->paramsReadInCode($ref);
            $undeclared = array_values(array_diff($readInCode, array_keys($params)));

            $items[] = array_filter([
                'name' => $name,
                'title' => $config['describ'] ?? null,
                'class' => '\\' . $class,
                'file' => $file,
                'extends' => $ref->getParentClass() ? '\\' . $ref->getParentClass()->getName() : null,
                'traits' => array_map(static fn($t) => '\\' . ltrim($t, '\\'), array_keys($ref->getTraits())),
                'placeable' => empty($config['not_placeable']),
                'icon' => $config['icon'] ?? null,
                'plugin' => $file === null ? ($config['path'] ?? 'неизвестен') : null,
                'editor' => $this->widgetEditors($name, (string)($config['ui'] ?? '')),
                'templates' => $this->widgetTemplates($name),
                'call' => $this->widgetCalls($name),
                'params' => $params ?: null,
                'paramsRaw' => $paramsRaw ?: null,
                'paramsNotDeclared' => $undeclared ?: null,
            ], static fn($v) => $v !== null && $v !== []);
        }

        usort($items, static fn($a, $b) => strcmp($a['name'], $b['name']));

        return [
            'about' => 'Зарегистрированные виджеты ядра: имя, класс, параметры по умолчанию, шаблоны, редакторы в back-office.',
            'generatedBy' => 'php dev/gen-manifests.php (запускается как sh dev/dev.sh manifests)',
            'sources' => [
                'реестр виджетов' => 'Cetera\Application::initWidgets() и registerWidget()',
                'параметры' => 'метод initParams() класса виджета',
                'вызов из PHP' => 'Cetera\Application::getWidget($name, $params)',
                'вызов из Twig' => 'Cetera\Twig\TokenParser\Widget',
            ],
            'howToRead' => [
                'params' => 'значения, которые виджет подставляет, если параметр не задан',
                'paramsNotDeclared' => "параметры, которые код читает через getParam(), но не объявляет в initParams(): у них нет значения по умолчанию",
                'placeable' => 'false — виджет не добавляют руками из админки, его вставляют в шаблон кодом или тегом widget',
                'editor' => 'правило выбора редактора: config[ui], иначе Cetera.widget.<name> (cms/app/widget/Panel.js:21)',
            ],
            'templateLookup' => [
                'по умолчанию' => 'cms/twig_templates/widgets/<имя виджета в нижнем регистре>/<template>',
                'переопределение в теме' => 'themes/<тема>/widgets/<имя виджета>/<template>',
                'переопределение в плагине' => '<плагин>/widgets/<имя виджета>/<template>, путь берётся из registerWidget()',
                'namespace Twig' => '@widget — тема и плагины, @widget_distrib — шаблоны ядра (Cetera\Application::getTwig())',
            ],
            'widgets' => $items,
        ];
    }

    /**
     * Параметры виджета. Значения берём из живого экземпляра: initParams() заполняет
     * $_params, и только он задаёт их по-настоящему. Если класс не удаётся создать без
     * раздела и сервера, читаем объявления из исходника и помечаем это.
     *
     * @return array{0: array, 1: bool}
     */
    private function widgetParams(string $class, ?string $file): array
    {
        $params = [];
        $raw = false;

        try {
            $widget = new $class();
            foreach ($widget->getParams() as $key => $value) {
                $params[$key] = $this->scalar($value);
            }
        } catch (\Throwable $e) {
            $params = [];
        }

        if (!$params && $file !== null) {
            $params = $this->paramsFromSource($file);
            $raw = (bool)$params;
        }

        return [$params, $raw];
    }

    /** @return array<string,mixed> */
    private function paramsFromSource(string $file): array
    {
        $src = $this->source($file);
        $pos = strpos($src, 'function initParams');
        if ($pos === false) {
            return [];
        }

        $rest = substr($src, $pos);
        $end = strpos($rest, "\n    }");
        if ($end === false) {
            $end = strpos($rest, "\n\t}");
        }
        $body = $end === false ? $rest : substr($rest, 0, $end);

        $params = [];
        if (preg_match_all("/('([a-zA-Z0-9_.]+)')\s*=>\s*([^\n,]*)/", $body, $m, PREG_SET_ORDER)) {
            foreach ($m as $one) {
                $params[$one[2]] = trim($one[3]) === '' ? null : trim($one[3]);
            }
        }

        return $params;
    }

    /** имена, которые код читает как параметры, но которые не объявлены в initParams() */
    private function paramsReadInCode(\ReflectionClass $ref): array
    {
        $found = [];

        foreach ($this->classAndAncestors($ref) as $rel) {
            $src = $this->source($rel);
            preg_match_all("/getParam\(\s*'([a-zA-Z0-9_.]+)'/", $src, $m);
            foreach ($m[1] as $name) {
                $found[$name] = true;
            }
            preg_match_all("/_params\[\s*'([a-zA-Z0-9_.]+)'\s*\]/", $src, $m);
            foreach ($m[1] as $name) {
                $found[$name] = true;
            }
        }

        $names = array_keys($found);
        sort($names);
        return $names;
    }

    /** @return string[] файлы класса, предков и использованных трейтов */
    private function classAndAncestors(\ReflectionClass $ref): array
    {
        $files = [];

        for ($c = $ref; $c !== false; $c = $c->getParentClass()) {
            $rel = $this->relative((string)$c->getFileName());
            if ($rel !== null) {
                $files[] = $rel;
            }
            foreach ($c->getTraitNames() as $trait) {
                if (!class_exists($trait) && !trait_exists($trait)) {
                    continue;
                }
                $rel = $this->relative((string)(new \ReflectionClass($trait))->getFileName());
                if ($rel !== null) {
                    $files[] = $rel;
                }
            }
        }

        return array_values(array_unique($files));
    }

    private function widgetEditors(string $name, string $ui): array
    {
        $legacy = 'cms/app/widget/' . $name . '.js';
        $modern = 'back-office/app/desktop/src/widget/' . $name . '.js';

        return array_filter([
            'class' => $ui !== '' ? $ui : 'Cetera.widget.' . $name,
            'legacyUi' => file_exists($this->repo . '/' . $legacy) ? $legacy : null,
            'modernUi' => file_exists($this->repo . '/' . $modern) ? $modern : null,
        ], static fn($v) => $v !== null);
    }

    /** @return string[] готовые шаблоны виджета в репозитории */
    private function widgetTemplates(string $name): array
    {
        $dir = $this->repo . '/cms/twig_templates/widgets/' . strtolower($name);
        if (!is_dir($dir)) {
            return [];
        }

        $templates = [];
        foreach (scandir($dir) ?: [] as $fn) {
            if (str_ends_with($fn, '.twig') && is_file($dir . '/' . $fn)) {
                $templates[] = 'cms/twig_templates/widgets/' . strtolower($name) . '/' . $fn;
            }
        }
        sort($templates);
        return $templates;
    }

    private function widgetCalls(string $name): array
    {
        return [
            'php' => '$application->getWidget(\'' . $name . "', ['template' => 'default.twig'])",
            'twig' => "{% widget '" . $name . "' with {'template': 'default.twig'} %}",
        ];
    }

    // ---------------------------------------------------------------- события

    private function events(): array
    {
        $registry = [];
        $bo = $this->app->getBo();
        if ($bo) {
            foreach ($bo->getRegisteredEvents() as $event) {
                $registry[(string)$event['id']] = [
                    'title' => $event['name'],
                    'parameters' => $event['parameters'],
                ];
            }
        }

        $defines = $this->defines(self::CONSTANTS_FILE, 'EVENT_');
        $classConsts = [];
        foreach ((new \ReflectionClass(Event::class))->getConstants() as $const => $value) {
            if (str_starts_with($const, 'EVENT_')) {
                $classConsts[$const] = $value;
            }
        }

        $triggers = $this->eventCalls('trigger');
        $listeners = $this->eventCalls('attach');

        $items = [];
        foreach ($defines as $const => $info) {
            $id = (string)$info['value'];
            $short = substr($const, strlen('EVENT_'));
            $triggered = $triggers[$const] ?? $triggers[$short] ?? [];
            $attached = $listeners[$const] ?? $listeners[$short] ?? [];
            $registered = $registry[$id] ?? null;
            $count = count($triggered['at'] ?? []);

            $items[] = array_filter([
                'name' => $short,
                'const' => $const,
                'value' => $info['value'],
                'classConst' => ($classConsts[$const] ?? null) !== null ? Event::class . '::' . $const : null,
                'title' => $registered['title'] ?? null,
                'inJournal' => $registered !== null,
                'journalParams' => $registered['parameters'] ?? null,
                'triggeredAt' => $this->limit($triggered['at'] ?? []),
                'triggeredCount' => $count ?: null,
                'triggerKeys' => $triggered['keys'] ?? null,
                'listeners' => $this->limit($attached['at'] ?? []) ?: null,
            ], static fn($v) => $v !== null && $v !== []);
        }

        usort($items, static fn($a, $b) => strcmp($a['name'], $b['name']));

        $unregistered = array_values(array_filter(
            $items,
            static fn($i) => empty($i['inJournal']) && !empty($i['triggeredCount'])
        ));

        return [
            'about' => 'События ядра: чем сообщить о действии и что при этом приходит в обработчик.',
            'generatedBy' => 'php dev/gen-manifests.php (запускается как sh dev/dev.sh manifests)',
            'sources' => [
                'константы' => self::CONSTANTS_FILE . ' и Cetera\\Event',
                'описание для журнала аудита' => 'Cetera\BackOffice::registerEvent()',
                'вызов' => 'Cetera\Event::trigger()',
                'подписка' => 'Cetera\Event::attach()',
            ],
            'howToSubscribe' => [
                'php' => "\\Cetera\\Event::attach(EVENT_CORE_MATERIAL_AFTER_SAVE, function (string \$event, array \$params) { /* ... */ });",
                'when' => 'вешать в config.php плагина: ядро вызывает обработчики синхронно в момент наступления события',
                'wildcard' => "Event::attach('*', ...) приходит на любое событие",
            ],
            'journalNote' => 'Событие с inJournal=true зарегистрировано в BackOffice и попадает в журнал аудита; остальным обработчики пишут сами.',
            'withoutJournalTitle' => array_map(static fn($i) => $i['name'], $unregistered) ?: null,
            'events' => $items,
        ];
    }

    /**
     * Ищет вызовы Event::trigger() и Event::attach(): имя события, места вызова
     * и ключи параметров, которые в него кладут.
     *
     * @return array<string,array{at:array<int,string>,keys:array<int,string>}>
     */
    private function eventCalls(string $method): array
    {
        $needle = 'Event::' . $method;
        $found = [];

        foreach ($this->sources as $rel => $src) {
            if (!str_contains($src, $needle)) {
                continue;
            }

            $offset = 0;
            while (($pos = stripos($src, $needle, $offset)) !== false) {
                $args = $this->callAt($src, $pos);
                $name = $args === null ? null : $this->firstArg($args);
                if ($name !== null) {
                    if (!isset($found[$name])) {
                        $found[$name] = ['at' => [], 'keys' => []];
                    }
                    $found[$name]['at'][] = $rel . ':' . (substr_count(substr($src, 0, $pos), "\n") + 1);
                    foreach ($this->arrayKeys($args) as $key) {
                        $found[$name]['keys'][$key] = true;
                    }
                }
                $offset = $pos + strlen($needle);
            }
        }

        foreach ($found as $name => $data) {
            $keys = array_keys($data['keys']);
            sort($keys);
            $found[$name] = ['at' => $data['at'], 'keys' => $keys];
        }

        return $found;
    }

    /** имя константы или строковый id события из первого аргумента вызова */
    private function firstArg(string $args): ?string
    {
        $depth = 0;
        $quote = null;
        $end = strlen($args);

        for ($i = 0; $i < $end; $i++) {
            $ch = $args[$i];

            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
            } elseif ($ch === '(' || $ch === '[') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']') {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $end = $i;
                break;
            }
        }

        $name = trim(substr($args, 0, $end));
        $name = trim($name, "'\"");
        if (str_contains($name, '::')) {
            $name = substr($name, strrpos($name, ':') + 1);
        }
        $name = ltrim($name, '\\');

        return ($name === '' || str_contains($name, '$')) ? null : $name;
    }

    /** ключи массивов, которые встречаются в тексте вызова */
    private function arrayKeys(string $args): array
    {
        preg_match_all("/['\"]([a-zA-Z_][a-zA-Z0-9_.]*)['\"]\s*=>/", $args, $m);
        return $m[1];
    }

    // ------------------------------------------------------------------ параметры сайта

    private function prefs(): array
    {
        $documented = $this->prefsFromFaq();
        $read = $this->plainSites('/->getVar\(\s*[\'"]([a-z0-9_.]+)[\'"]/');
        $written = $this->plainSites('/->setVar\(\s*[\'"]([a-z0-9_.]+)[\'"]/');

        $keys = array_unique(array_merge(array_keys($documented), array_keys($read), array_keys($written)));
        sort($keys);

        // часть настроек переопределяет константу с тем же именем:
        // auth_inactivity_seconds -> AUTH_INACTIVITY_SECONDS
        $constants = [];
        foreach (array_keys($this->defines(self::CONSTANTS_FILE, '')) as $const) {
            $constants[strtoupper($const)] = $const;
        }

        $items = [];
        foreach ($keys as $key) {
            $doc = $documented[$key] ?? null;
            $sites = $read[$key] ?? [];

            $items[] = array_filter([
                'key' => $key,
                'documented' => $doc !== null,
                'description' => $doc['description'] ?? null,
                'example' => $doc !== null ? ($doc['example'] !== '' ? $doc['example'] : null) : null,
                'disabledInFaq' => !empty($doc['commented']) ? true : null,
                'type' => $doc !== null ? $this->prefType((string)$doc['example']) : null,
                'readIn' => $this->limit($sites) ?: null,
                'readCount' => count($sites) ?: null,
                'writtenIn' => isset($written[$key]) ? $this->limit($written[$key]) : null,
                'fallbackConstant' => $constants[strtoupper($key)] ?? null,
            ], static fn($v) => $v !== null && $v !== []);
        }

        return [
            'about' => 'Настройки сайта из ini-файла DOCROOT/.prefs: ключ, значение по умолчанию, где читается.',
            'generatedBy' => 'php dev/gen-manifests.php (запускается как sh dev/dev.sh manifests)',
            'sources' => [
                'описания' => 'FAQ.txt',
                'чтение' => 'Cetera\Application::getVar()',
                'файлы' => 'PREFS_FILE и PREFS_FILE_LOCAL из cms/include/constants.php, .prefs.local применяют в режиме разработки',
            ],
            'howToRead' => [
                'documented=false' => 'код читает ключ, но в FAQ.txt про него не написано',
                'disabledInFaq=true' => 'в FAQ.txt ключ закомментирован: это необязательная настройка со значением по умолчанию',
                'readCount' => 'сколько мест в репозитории обращаются к ключу',
            ],
            'prefs' => $items,
        ];
    }

    /** @return array<string,array{description:?string,example:string,commented:bool}> */
    private function prefsFromFaq(): array
    {
        $file = $this->repo . '/FAQ.txt';
        if (!is_file($file)) {
            return [];
        }

        $out = [];
        $comment = [];

        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $text = trim($line);

            if ($text === '' || preg_match('/^=+$/', $text)) {
                $comment = [];
                continue;
            }

            if (str_starts_with($text, ';')) {
                $body = trim(ltrim($text, ';'));

                // закомментированная настройка: ;fo_close=0
                if (preg_match('/^([a-zA-Z0-9_.]+)\s*=\s*(.*)$/', $body, $m)) {
                    $out[strtolower($m[1])] = [
                        'description' => $comment ? implode(' ', $comment) : null,
                        'example' => trim($m[2]),
                        'commented' => true,
                    ];
                    $comment = [];
                } elseif ($body !== '') {
                    $comment[] = $body;
                }
                continue;
            }

            if (preg_match('/^([a-zA-Z0-9_.]+)\s*=\s*(.*)$/', $text, $m)) {
                $out[strtolower($m[1])] = [
                    'description' => $comment ? implode(' ', $comment) : null,
                    'example' => trim($m[2]),
                    'commented' => false,
                ];
                $comment = [];
            }
        }

        return $out;
    }

    private function prefType(string $example): string
    {
        if (preg_match('/^(0|1)$/', $example)) {
            return 'bool';
        }
        if ($example !== '' && preg_match('/^-?\d+$/', $example)) {
            return 'int';
        }
        return 'string';
    }

    // ------------------------------------------------------------------ права

    private function rights(): array
    {
        $groups = $this->defines(self::CONSTANTS_FILE, 'GROUP_');
        $perms = $this->defines(self::CONSTANTS_FILE, 'PERM_CAT_');
        $virtual = $this->defines(self::CONSTANTS_FILE, 'CATALOG_VIRTUAL_');
        $menu = $this->defines(self::CONSTANTS_FILE, 'MENU_');

        // типы внешних пользователей: с отрицательным id. Под префикс USER_ попадают
        // и флаг удалённого пользователя, и пути каталога загрузок, они тут не нужны
        $external = array_filter(
            $this->defines(self::CONSTANTS_FILE, 'USER_'),
            static fn($d) => is_int($d['value']) && $d['value'] < 0
        );

        $rightChecks = $this->plainSites('/(hasRight|isInGroup)\(\s*([A-Z][A-Z0-9_]+)\s*[,)]/', 2);
        $permChecks = $this->plainSites('/(allowCat|allowAccess)\(\s*(PERM_[A-Z0-9_]+)/');

        return [
            'about' => 'Права доступа: предопределённые группы, разрешения на разделы и правила их проверки.',
            'generatedBy' => 'php dev/gen-manifests.php (запускается как sh dev/dev.sh manifests)',
            'sources' => [
                'константы' => self::CONSTANTS_FILE,
                'проверки пользователя' => 'Cetera\User::hasRight(), allowBackOffice(), allowAdmin(), allowCat()',
                'проверки раздела' => 'Cetera\Section::allowAccess()',
                'группы плагинов' => 'Cetera\BackOffice::addUserGroup(), id группы меньше нуля',
            ],
            'howToRead' => [
                'groups' => 'id предопределённых групп отрицательные; свои группы добавляют плагины',
                'checkedIn' => 'места, где константу сверяют с правами пользователя или разделом',
                'rules' => 'как проверяют право: читать вместе с указанными методами',
                'adminOnlyScripts' => 'скрипты, которые пускают только администратора; остальные скрипты админки проверяют доступ в back-office',
            ],
            'rules' => [
                [
                    'method' => 'Cetera\User::hasRight($group_id)',
                    'at' => 'cms/include/classes/Cetera/User.php:360',
                    'behavior' => 'заблокированный пользователь — нет; администратор — да для любой группы; иначе проверка членства в группе',
                ],
                [
                    'method' => 'Cetera\User::allowBackOffice()',
                    'at' => 'cms/include/classes/Cetera/User.php:250',
                    'behavior' => 'нужна группа GROUP_BACKOFFICE или GROUP_ADMIN и отсутствие блокировки',
                ],
                [
                    'method' => 'Cetera\User::allowAdmin()',
                    'at' => 'cms/include/classes/Cetera/User.php:261',
                    'behavior' => 'только GROUP_ADMIN; isAdmin() — это она же',
                ],
                [
                    'method' => 'Cetera\User::isSuperUser()',
                    'at' => 'cms/include/classes/Cetera/User.php:284',
                    'behavior' => 'пользователь с id ADMIN_ID; он один может создавать защищённые разделы, материалы, типы материалов и группы',
                ],
                [
                    'method' => 'Cetera\User::allowCat($permission, $catalog)',
                    'at' => 'cms/include/classes/Cetera/User.php:296',
                    'behavior' => 'администратору можно всё; без доступа в back-office нельзя; иначе Section::allowAccess по группам пользователя',
                ],
                [
                    'method' => 'Cetera\Section::allowAccess($permission, $groups)',
                    'at' => 'cms/include/classes/Cetera/Section.php:allowAccess',
                    'behavior' => 'при включённом наследовании спрашивает родителя, иначе ищет строку в таблице users_groups_allow_cat',
                ],
                [
                    'method' => 'Cetera\User::allowFilesystem($path)',
                    'at' => 'cms/include/classes/Cetera/User.php:321',
                    'behavior' => 'нужен доступ в back-office, дальше запрет по таблице users_groups_deny_filesystem',
                ],
            ],
            'groups' => $this->rightsItems($groups, $rightChecks),
            'sectionPermissions' => $this->rightsItems($perms, $permChecks),
            'virtualCatalogs' => $this->rightsItems($virtual, []),
            'externalUserTypes' => $this->rightsItems($external, []),
            'boMenuSections' => $this->rightsItems($menu, []),
            'adminOnlyScripts' => $this->boGuards(),
        ];
    }

    /**
     * @param array<string,array{value:mixed,description:?string,at:string}> $defines
     * @param array<string,array<int,string>> $usage
     */
    private function rightsItems(array $defines, array $usage): array
    {
        $items = [];
        foreach ($defines as $const => $info) {
            $items[] = array_filter([
                'const' => $const,
                'value' => $info['value'],
                'description' => $info['description'],
                'at' => $info['at'],
                'checkedIn' => isset($usage[$const]) ? $this->limit($usage[$const]) : null,
                'checkedCount' => isset($usage[$const]) ? count($usage[$const]) : null,
            ], static fn($v) => $v !== null && $v !== []);
        }
        usort($items, static fn($a, $b) => strcmp($a['const'], $b['const']));
        return $items;
    }

    /** скрипты админки, которые пускают только администратора или только в back-office */
    private function boGuards(): array
    {
        $admin = [];
        $bo = [];

        foreach ($this->sources as $rel => $src) {
            // только скрипты админки, классы к дежурным проверкам не относятся
            if (!preg_match('#^cms/include/[^/]+\.php$#', $rel)) {
                continue;
            }
            if (str_contains($src, 'allowAdmin()')) {
                $admin[] = $rel;
            } elseif (str_contains($src, 'allowBackOffice()')) {
                $bo[] = $rel;
            }
        }

        sort($admin);
        sort($bo);

        return [
            'note' => 'проверка в начале скрипта; остальным скриптам админки достаточно доступа в back-office',
            'requireAdmin' => $admin,
            'requireBackOffice' => $bo,
        ];
    }

    // ---------------------------------------------------------------- разбор файлов

    private function loadSources(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->repo . '/cms', \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $rel = $this->relative($file->getPathname());
            if ($rel !== null) {
                // на Windows рабочий каталог может быть с CRLF: перевод строки не должен влиять на вывод
                $src = str_replace("\r\n", "\n", (string)file_get_contents($file->getPathname()));
                $this->sources[$rel] = $src;
            }
        }

        ksort($this->sources);
    }

    private function source(string $rel): string
    {
        return $this->sources[$rel] ?? (string)@file_get_contents($this->repo . '/' . $rel);
    }

    private function relative(string $absolute): ?string
    {
        $absolute = str_replace('\\', '/', $absolute);
        $repo = rtrim(str_replace('\\', '/', $this->repo), '/') . '/';
        if (!str_starts_with($absolute, $repo)) {
            return null;
        }
        return substr($absolute, strlen($repo));
    }

    /**
     * Константы из файла с описанием: берёт комментарии /** .. *\/ над объявлением
     * и строчные комментарии после него.
     *
     * @return array<string,array{value:mixed,description:?string,at:string}>
     */
    private function defines(string $file, string $prefix): array
    {
        $out = [];
        $doc = null;

        foreach (file($this->repo . '/' . $file, FILE_IGNORE_NEW_LINES) ?: [] as $no => $line) {
            $text = trim($line);

            if ($text === '') {
                continue;
            }

            if (preg_match('#^/\*\*(.*?)\*/$#', $text, $m)) {
                $doc = trim($m[1]);
                continue;
            }

            if (str_starts_with($text, '*')) {
                continue;
            }

            if (!preg_match('#^define\(\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*,\s*(.*?)\s*\)\s*;(.*)$#', $text, $m)) {
                $doc = null;
                continue;
            }

            [$const, $expression, $tail] = [$m[1], $m[2], $m[3]];
            $inline = preg_match('#//\s*(.+)$#', $tail, $mt) ? trim($mt[1]) : '';
            $description = $inline !== '' ? $inline : $doc;

            if ($prefix !== '' && !str_starts_with($const, $prefix)) {
                $doc = null;
                continue;
            }

            $out[$const] = [
                'value' => defined($const) ? constant($const) : $expression,
                'description' => $description !== '' ? $description : null,
                'at' => $file . ':' . ($no + 1),
            ];
            $doc = null;
        }

        return $out;
    }

    /**
     * Простые вызовы вида $obj->method('ключ').
     *
     * @return array<string,array<int,string>> ключ аргумента => список "файл:строка"
     */
    private function plainSites(string $pattern, int $group = 1): array
    {
        $found = [];

        foreach ($this->sources as $rel => $src) {
            foreach (explode("\n", $src) as $no => $line) {
                if (preg_match($pattern, $line, $m) && isset($m[$group]) && $m[$group] !== '') {
                    $found[$m[$group]][] = $rel . ':' . ($no + 1);
                }
            }
        }

        return $found;
    }

    /** текст вызова от открывающей скобки до парной закрывающей */
    private function callAt(string $src, int|false $pos): ?string
    {
        if ($pos === false) {
            return null;
        }

        $open = strpos($src, '(', $pos);
        if ($open === false) {
            return null;
        }

        $depth = 0;
        $quote = null;
        for ($i = $open, $len = strlen($src); $i < $len; $i++) {
            $ch = $src[$i];

            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return substr($src, $open + 1, $i - $open - 1);
                }
            }
        }

        return null;
    }

    /** @param string[] $sites */
    private function limit(array $sites): array
    {
        $sites = array_values(array_unique($sites));
        // естественный порядок: иначе строка «файл:186» окажется раньше «файл:43»
        natsort($sites);
        return array_slice($sites, 0, self::MAX_SITES);
    }

    /** значение параметра, пригодное для JSON */
    private function scalar(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        if (is_string($value)) {
            return mb_strlen($value) > 120 ? mb_substr($value, 0, 117) . '...' : $value;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->scalar($v);
            }
            return $out;
        }
        if (is_object($value)) {
            return '<' . get_class($value) . '>';
        }
        return '<' . gettype($value) . '>';
    }

    public static function json(mixed $data): string
    {
        return json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        ) . "\n";
    }
}

// ------------------------------------------------------------------------------ CLI

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === realpath(__FILE__)) {
    $repo = realpath(__DIR__ . '/..');
    $site = getenv('CMS_TEST_SITE') ?: '/var/www/site';
    $includePlugins = in_array('--all', $argv, true);

    require_once $site . '/vendor/autoload.php';

    $app = Manifests::boot($site);
    $manifests = (new Manifests($repo, $app))->all($includePlugins);

    if ($includePlugins) {
        // вывод зависит от того, какие плагины стоят на сайте: только печатаем, не сохраняем
        echo $manifests['widgets.json'];
        exit(0);
    }

    $outDir = $repo . '/manifests';
    if (!is_dir($outDir) && !mkdir($outDir, 0775, true)) {
        fwrite(STDERR, "Не удалось создать каталог {$outDir}\n");
        exit(1);
    }

    foreach ($manifests as $file => $content) {
        file_put_contents($outDir . '/' . $file, $content);
        printf("%-14s %6d байт\n", $file, strlen($content));
    }

    echo "\nПроверка актуальности: sh dev/dev.sh test --filter Manifests\n";
}
