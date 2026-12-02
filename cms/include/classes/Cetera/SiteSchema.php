<?php
/**
 * Fastsite CMS 3
 *
 * Схема контента конкретного сайта (CCTM-1629).
 *
 * Типы материалов, их поля и дерево разделов читаются через те же классы, которыми пользуется
 * админка: ObjectDefinition, ObjectField, Section. Поэтому выгрузка совпадает с тем, что видит
 * редактор, и обновляется вместе с сайтом, а не хранится в репозитории.
 *
 * Отдаётся слоем программного доступа: Cetera\Api\StructureController
 *   GET /api/structure           - схема целиком
 *   GET /api/structure/types     - только типы материалов
 *   GET /api/structure/catalogs  - только дерево разделов
 *   GET /api/structure/download  - то же JSON файлом site-schema.json
 *
 * @package FastsiteCMS
 * @api
 **/

namespace Cetera;

/**
 * Описание структуры контента сайта: типы материалов, поля, дерево разделов.
 *
 * @package FastsiteCMS
 */
class SiteSchema
{
    /** короткие имена типов полей; значения констант стабильны с первых версий CMS */
    private const FIELD_KINDS = [
        FIELD_TEXT     => 'text',
        FIELD_LONGTEXT => 'longtext',
        FIELD_HUGETEXT => 'hugetext',
        FIELD_INTEGER  => 'integer',
        FIELD_DOUBLE   => 'double',
        FIELD_BOOLEAN  => 'boolean',
        FIELD_DATETIME => 'datetime',
        FIELD_ENUM     => 'enum',
        FIELD_FILE     => 'file',
        FIELD_LINK     => 'link',
        FIELD_LINKSET  => 'linkset',
        FIELD_LINKSET2 => 'linkset2',
        FIELD_MATSET   => 'matset',
        FIELD_MATERIAL => 'material',
        FIELD_FORM     => 'form',
    ];

    /** pseudo_type не меняет колонку в БД, но меняет форму редактирования */
    private const PSEUDO_KINDS = [
        PSEUDO_FIELD_FILESET        => 'fileset',
        PSEUDO_FIELD_LINK_USER      => 'link_user',
        PSEUDO_FIELD_LINKSET_USER   => 'linkset_user',
        PSEUDO_FIELD_TAGS           => 'tags',
        PSEUDO_FIELD_LINKSET_CATALOG => 'linkset_catalog',
        PSEUDO_FIELD_LINK_CATALOG   => 'link_catalog',
        PSEUDO_FIELD_WIDGETS        => 'widgets',
    ];

    /** в эти поля агент пишет только вместе с типом значения: см. DynamicFieldsObject::saveDynamicFields() */
    private const LINK_TABLE_TYPES = [FIELD_LINKSET, FIELD_MATSET, FIELD_LINKSET2];

    /** как значение передавать в save-запросе */
    private const INPUTS = [
        'text' => 'string',
        'longtext' => 'string',
        'hugetext' => 'string',
        'form' => 'string',
        'integer' => 'int',
        'double' => 'float',
        'boolean' => '0 или 1',
        'datetime' => 'string "Y-m-d H:i:s"',
        'enum' => 'string из options',
        'file' => 'string: путь относительно /uploads/',
        'link' => 'int: id материала',
        'material' => 'int: id материала',
        'link_user' => 'int: id пользователя',
        'link_catalog' => 'int: id раздела',
        'linkset' => 'int[]: id материалов',
        'linkset_user' => 'int[]: id пользователей',
        'linkset_catalog' => 'int[]: id разделов',
        'matset' => 'int[]: id материалов',
        'fileset' => 'int[]: id материалов с файлами',
        'tags' => 'string[] или int[]: метки',
        'linkset2' => 'string[]: "<id типа>_<id материала>"',
        'widgets' => 'json: коллекция виджетов',
    ];

    /** поля, которые ведёт ядро: агенту их не писать */
    private const SERVICE_FIELDS = ['dat', 'dat_update', 'type', 'idcat', 'autor'];

    /** типы материалов, которые правит только администратор (cms/include/action_users.php) */
    private const ADMIN_TYPES = ['users'];

    /** @var Application */
    private $app;

    /** @var array|null карты редакторов из cms/include/field_editors.php */
    private $maps;

    /** @var array<int,array<int,array{name:string,effect:string}>> overrides видимости полей по разделам */
    private $overrides = [];

    public function __construct(?Application $app = null)
    {
        $this->app = $app ?: Application::getInstance();
    }

    /**
     * Возвращает схему сайта массивом.
     *
     * @return array
     */
    public static function get(): array
    {
        return (new self())->toArray();
    }

    /**
     * Возвращает схему сайта готовым JSON.
     *
     * @param bool $pretty отступы для чтения человеком
     * @return string
     */
    public static function toJson(bool $pretty = true): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode(self::get(), $flags) . "\n";
    }

    /**
     * Собирает схему сайта.
     *
     * @return array
     */
    public function toArray(): array
    {
        $schema = [
            'about' => 'Схема контента сайта: типы материалов, их поля и дерево разделов. '
                . 'Описывает структуру, а не сами материалы.',
            'generatedBy' => 'Cetera\SiteSchema::get() или GET /api/structure',
            'sources' => [
                'типы материалов' => 'Cetera\ObjectDefinition::enum()',
                'поля' => 'Cetera\ObjectDefinition::getFields() и Cetera\ObjectField',
                'редакторы полей' => 'cms/include/field_editors.php',
                'дерево разделов' => 'Cetera\Section::getRoot() и Cetera\Iterator\Catalog\Children',
                'серверы' => 'Cetera\Server::enum()',
            ],
            'howToRead' => [
                'materialTypes' => 'все типы материалов сайта. Поля в них идут в том же порядке, что и в форме редактирования.',
                'catalogs' => 'дерево разделов от корня. В разделе тип материалов указан как materialType.',
                'writable' => 'пишите только поля с writable=true. Остальные ядро заполняет само или не показывает в форме.',
                'service' => 'поле ведёт ядро: дата создания, дата изменения, тип публикации, раздел, автор.',
                'adminOnly' => 'поле доступно только администратору: cms/include/action_users.php требует allowAdmin().',
                'system' => 'поле создано ядром (fixed=1), переименовывать и удалять его нельзя.',
                'storage' => 'column - значение лежит в колонке таблицы типа; link_table - связи в отдельной таблице linkTable.',
                'link' => 'у поля-ссылки: targetType - на какой тип материалов оно ссылается, targetCatalog - раздел-цель, linkTable - таблица связей.',
                'input' => 'в каком виде передавать значение в запросе на сохранение.',
                'options' => 'варианты поля "Выбор": писать можно только значение из них.',
                'editor' => 'редактор поля из cms/include/field_editors.php - тем же виджетом поле правят в админке.',
                'fieldOverrides' => 'видимость поля, заданная для конкретного раздела, если раздел не наследует её от родителя.',
            ],
            'site' => $this->site(),
            'materialTypes' => $this->types(),
            'catalogs' => $this->catalogs(),
        ];

        return $schema;
    }

    /**
     * Только типы материалов и их поля.
     *
     * @return array
     */
    public function types(): array
    {
        $items = [];
        foreach (ObjectDefinition::enum() as $od) {
            $items[] = $this->type($od);
        }
        return $items;
    }

    /**
     * Только дерево разделов.
     *
     * @return array
     */
    public function catalogs(): array
    {
        $this->loadOverrides();

        return $this->childrenOf(Section::getRoot(), [], 0);
    }

    /**
     * Поля типа материалов так, как их видит форма редактирования в разделе.
     *
     * Ими же проверяет запись Cetera\Api\Content: что схема объявила writable,
     * то запрос на сохранение и принимает, остальные значения отвергает с сообщением.
     *
     * @param ObjectDefinition $od тип материалов
     * @param int|Section|null $catalog раздел, чья видимость полей учитывается
     * @return array
     */
    public function fieldsFor(ObjectDefinition $od, $catalog = null): array
    {
        $dir = null;
        if ($catalog instanceof Section) {
            $dir = $catalog;
        } elseif ((int)$catalog > 0) {
            $dir = Section::getById((int)$catalog);
        }

        $adminOnly = in_array((string)$od->alias, self::ADMIN_TYPES, true);

        return $this->fields($od, $adminOnly, $dir);
    }

    // ----------------------------------------------------------------- сайт

    private function site(): array
    {
        $default = Server::getDefault();
        $default_id = $default ? (int)$default->id : 0;

        $servers = [];
        foreach (Server::enum() as $server) {
            $theme = null;
            try {
                $theme = $server->getTheme();
            } catch (\Throwable $e) {
                // тема может быть не установлена
            }

            $domains = [];
            try {
                foreach ($server->getAliases() as $alias) {
                    $domains[] = $alias['name'];
                }
            } catch (\Throwable $e) {
                // у сервера может не быть дополнительных доменов
            }

            $servers[] = array_filter([
                'id' => (int)$server->id,
                'alias' => (string)$server->alias,
                'name' => (string)$server->name,
                'default' => $default_id === (int)$server->id ? true : null,
                'domains' => $domains ?: null,
                'theme' => $theme ? (string)$theme->name : null,
                'templateDir' => $server->templateDir ?: null,
            ], static fn($v) => $v !== null && $v !== []);
        }

        return [
            'cmsVersion' => defined('VERSION') ? VERSION : null,
            'generated' => date('c'),
            'servers' => $servers,
        ];
    }

    // --------------------------------------------------------- типы материалов

    private function type(ObjectDefinition $od): array
    {
        $alias = (string)$od->alias;
        $adminOnly = in_array($alias, self::ADMIN_TYPES, true);

        $catalogs = [];
        try {
            $catalogs = $od->getCatalogs()->idArray();
        } catch (\Throwable $e) {
            // у служебных типов разделов может не быть
        }

        $class = ObjectDefinition::$userClasses[$od->id] ?? null;

        return array_filter([
            'id' => (int)$od->id,
            'alias' => $alias,
            'table' => (string)$od->getTable(),
            'title' => $od->getDescriptionDisplay() ?: null,
            'system' => (int)$od->fixed ? true : null,
            'adminOnly' => $adminOnly ? true : null,
            'class' => $this->materialClass($alias, $class),
            'usedInCatalogs' => $catalogs ?: null,
            'fields' => $this->fields($od, $adminOnly),
        ], static fn($v) => $v !== null && $v !== []);
    }

    /** класс PHP, которым читают материалы этого типа */
    private function materialClass(string $alias, ?string $userClass): string
    {
        if ($alias === User::TABLE) {
            return '\\' . User::class;
        }
        if ($alias === Section::TABLE) {
            return '\\' . Section::class;
        }
        if ($userClass) {
            return '\\' . ltrim($userClass, '\\');
        }

        return '\\' . Material::class;
    }

    private function fields(ObjectDefinition $od, bool $adminOnly, $catalog = null): array
    {
        $items = [];
        foreach ($od->getFields($catalog) as $field) {
            $items[] = $this->field($field, $adminOnly);
        }
        return $items;
    }

    private function field(ObjectField $f, bool $adminOnly): array
    {
        $name = (string)$f['name'];
        $type = (int)$f['type'];
        $pseudo = (int)$f['pseudo_type'];

        $kind = self::PSEUDO_KINDS[$pseudo] ?? self::FIELD_KINDS[$type] ?? ('type_' . $type);

        // ObjectRenderer::getFieldsForEdit() показывает поле, если shw=1; alias исключение
        $visible = (int)$f['shw'] > 0 || $name === 'alias';
        $service = in_array($name, self::SERVICE_FIELDS, true);
        $storage = in_array($type, self::LINK_TABLE_TYPES, true) ? 'link_table' : 'column';

        $item = [
            'name' => $name,
            'title' => (string)$f['describ'],
            'kind' => $kind,
            'typeId' => $type,
            'sort' => (int)$f['tag'],
            'storage' => $storage,
            'input' => self::INPUTS[$kind] ?? 'mixed',
            'visible' => $visible,
            'writable' => $visible && !$service,
            'service' => $service ? true : null,
            'adminOnly' => $adminOnly ? true : null,
            'system' => (int)$f['fixed'] ? true : null,
            'required' => (int)$f['required'] ? true : null,
            'editor' => $this->editor($f),
            'page' => $f['page'] ?: null,
            'default' => $this->defaultValue($f),
        ];

        if ($type === FIELD_TEXT) {
            $len = (int)$f['len'];
            $item['maxLength'] = $len ?: null;
        }

        if ($type === FIELD_ENUM) {
            $item['options'] = $this->enumOptions($f) ?: null;
        }

        $item['link'] = $this->link($f, $storage);
        $item = array_filter($item, static fn($v) => $v !== null && $v !== [] && $v !== '');
        $item['name'] = $name;

        return $item;
    }

    private function defaultValue(ObjectField $f)
    {
        $value = $f['default_value'];
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return $value + 0;
        }
        return (string)$value;
    }

    /** варианты поля "Выбор": ObjectField отдаёт их в len как "'a','b'" */
    private function enumOptions(ObjectField $f): array
    {
        $raw = $f['len'];
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $options = [];
        foreach (explode(',', $raw) as $option) {
            $option = trim($option);
            $option = trim($option, "'\"");
            if ($option !== '') {
                $options[] = $option;
            }
        }

        return $options;
    }

    /**
     * Для полей-ссылок: куда они ведут и где хранятся связи.
     */
    private function link(ObjectField $f, string $storage): ?array
    {
        $is_set = in_array((int)$f['type'], self::LINK_TABLE_TYPES, true);
        if (!$is_set && !$this->isLinkField($f)) {
            return null;
        }

        $link = [
            'multiple' => $is_set,
        ];

        if ($storage === 'link_table') {
            try {
                $link['linkTable'] = (string)$f->getLinkTable();
            } catch (\Throwable $e) {
                // имя таблицы связей получить не удалось
            }
        } else {
            $link['column'] = (string)$f['name'];
        }

        try {
            if (method_exists($f, 'getObjectDefinition')) {
                $target = $f->getObjectDefinition();
                $link['targetType'] = (string)$target->alias;
                $link['targetTypeId'] = (int)$target->id;
            }
        } catch (\Throwable $e) {
            // ссылка на несуществующий раздел или тип
        }

        try {
            // len=0 у самоссылающихся полей и len<0 у виртуальных разделов: раздела-цели нет
            if (method_exists($f, 'getCatalog') && (int)$f['len'] > 0) {
                $catalog = $f->getCatalog();
                if ($catalog) {
                    $link['targetCatalog'] = [
                        'id' => (int)$catalog->id,
                        'alias' => (string)$catalog->alias,
                        'name' => (string)$catalog->name,
                    ];
                }
            }
        } catch (\Throwable $e) {
            // раздел мог быть удалён, а поле остаться
        }

        return $link;
    }

    private function isLinkField(ObjectField $f): bool
    {
        return $f instanceof ObjectFieldLinkAbstract;
    }

    /**
     * Редактор поля так же, как его выбирает ObjectRenderer::getFieldsForEdit().
     * Возвращает имя вида editor_ckeditor - по нему находят файл редактора
     * cms/include/editors/<имя>.php и виджет back-office.
     */
    private function editor(ObjectField $f): ?string
    {
        [$editors, $field_editors] = $this->maps();

        $type = (int)$f['pseudo_type'] ?: (int)$f['type'];
        $id = (int)$f['editor'];

        $fallback = $editors[EDITOR_HIDDEN] ?? null;

        if (!isset($field_editors[$type]) || !is_array($field_editors[$type])) {
            return $fallback;
        }

        if (!in_array($id, $field_editors[$type])) {
            $id = $field_editors[$type][0];
        }

        if ($id == EDITOR_USER) {
            $user_editor = (string)$f['editor_user'];
            if ($user_editor !== '' && defined('PLUGIN_MATH_DIR') && file_exists(PLUGIN_MATH_DIR . '/' . $user_editor . '.php')) {
                return $user_editor;
            }
            $id = $field_editors[$type][0];
        }

        return $editors[$id] ?? $fallback;
    }

    /**
     * Карты редакторов. Подключаем источник один раз и в глобальной области видимости,
     * чтобы дополнения плагинов (BackOffice::addEditor) не потерялись.
     *
     * @return array{0: array, 1: array}
     */
    private function maps(): array
    {
        if ($this->maps !== null) {
            return $this->maps;
        }

        global $editors, $field_editors;

        if (!is_array($editors) || !is_array($field_editors)) {
            $translator = $this->app->getTranslator();
            include_once dirname(__DIR__, 2) . '/field_editors.php';
        }

        return $this->maps = [
            is_array($editors) ? $editors : [],
            is_array($field_editors) ? $field_editors : [],
        ];
    }

    // ------------------------------------------------------------- разделы

    /**
     * Дочерние разделы $parent. Разделы-ссылки ведут на прототип, поэтому id guarding
     * нужен, чтобы не уйти в бесконечную рекурсию.
     *
     * @param Section $parent
     * @param array<int,bool> $visited
     * @param int $level
     * @return array
     */
    private function childrenOf(Section $parent, array $visited, int $level): array
    {
        $items = [];

        try {
            $children = $parent->getChildren()->hidden(true);
        } catch (\Throwable $e) {
            return $items;
        }

        foreach ($children as $child) {
            $items[] = $this->catalog($child, $visited, $level);
        }

        return $items;
    }

    private function catalog(Section $section, array $visited, int $level): array
    {
        $id = (int)$section->id;
        $typ = (int)$section->materialsType;

        $template = null;
        try {
            $template = $section->getDefaultTemplate() ?: null;
        } catch (\Throwable $e) {
            // у корневых разделов родителя нет
        }

        $is_link = $section->isLink();
        $prototype = null;
        if ($is_link) {
            try {
                $prototype = (int)$section->prototype->id;
            } catch (\Throwable $e) {
                $prototype = null;
            }
        }

        $node = [
            'id' => $id,
            'alias' => (string)$section->alias,
            'name' => (string)$section->name,
            'url' => (string)$section->getUrl(),
            'level' => $level,
            'materialType' => $typ ? ($this->typeAlias($typ)) : null,
            'template' => $section->template ?: null,
            'effectiveTemplate' => $template,
            'hidden' => $section->isHidden() ? true : null,
            'server' => $section->isServer() ? true : null,
            'linkOf' => $prototype && $prototype != $id ? $prototype : null,
            'inheritsFields' => $section->inheritFields ? true : null,
            'fieldOverrides' => $this->overrides[$id] ?? null,
        ];

        if (isset($visited[$id])) {
            $node['children'] = [];
            $node['recursive'] = true;
            return $node;
        }
        $visited[$id] = true;

        $node = array_filter($node, static fn($v) => $v !== null && $v !== []);
        $node['children'] = $this->childrenOf($section, $visited, $level + 1);
        $node['id'] = $id;

        return $node;
    }

    private function typeAlias(int $id): ?string
    {
        static $aliases = null;

        if ($aliases === null) {
            $aliases = [];
            foreach (ObjectDefinition::enum() as $od) {
                $aliases[(int)$od->id] = (string)$od->alias;
            }
        }

        return $aliases[$id] ?? null;
    }

    /**
     * Переопределения видимости полей по разделам: types_fields_catalogs.
     * Раздел с inheritFields=0 задаёт свою видимость, и в форме редактирования
     * она отличается от общей для типа.
     */
    private function loadOverrides(): void
    {
        $this->overrides = [];

        try {
            $rows = $this->app->getConn()->fetchAll(
                'SELECT A.catalog_id, B.name, A.force_show, A.force_hide '
                . 'FROM types_fields_catalogs A, types_fields B WHERE A.field_id = B.field_id'
            );
        } catch (\Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $effect = null;
            if ((int)$row['force_hide']) {
                $effect = 'hidden';
            } elseif ((int)$row['force_show']) {
                $effect = 'shown';
            }
            if ($effect === null) {
                continue;
            }

            $this->overrides[(int)$row['catalog_id']][] = [
                'field' => (string)$row['name'],
                'effect' => $effect,
            ];
        }
    }
}
