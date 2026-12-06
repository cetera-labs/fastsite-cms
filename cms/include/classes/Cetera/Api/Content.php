<?php
/**
 * Fastsite CMS 3
 *
 * Запись материалов и разделов через REST API: проверка значений и описание объектов.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Api;

use Cetera\Application;
use Cetera\Catalog;
use Cetera\Exception\CMS;
use Cetera\Material;
use Cetera\ObjectDefinition;
use Cetera\Section;
use Cetera\Server;
use Cetera\SiteSchema;
use Cetera\User;

/**
 * Проверяет присланные значения по схеме типов материалов и описывает готовые объекты
 * так, чтобы в ответе было название и адрес, а не только номер строки.
 *
 * Схема одна и для чтения, и для записи: её собирает Cetera\SiteSchema и отдаёт в
 * GET /api/structure. Запись принимает ровно те поля, которые схема объявила writable,
 * а на остальное отвечает валидацией с русским сообщением, не допуская падения.
 *
 * @package FastsiteCMS
 */
class Content
{
    /** Подписи значений запроса, которых нет среди полей типа */
    private const EXTRA_TITLES = [
        'catalog_id' => 'Раздел',
        'type'       => 'Публикация',
    ];

    /** Подписи колонок раздела: их ведёт Section::save(), а не схема типа dir_data */
    private const SECTION_TITLES = [
        'name'          => 'Название',
        'alias'         => 'Alias',
        'template'      => 'Шаблон',
        'typ'           => 'Тип материалов',
        'hidden'        => 'Скрыт',
        'parent'        => 'Родительский раздел',
        'autoalias'     => 'Автоалиас материалов',
        'autoalias_type' => 'Способ автоалиаса',
        'tag'           => 'Порядок',
    ];

    /** Описания полей по типу материалов и разделу: "тип:раздел" => поле => описание */
    private static array $descriptors = [];

    /**
     * Описание полей типа с видимостью, заданной для раздела.
     *
     * @param ObjectDefinition $od тип материалов
     * @param int|Section|null $catalog раздел
     * @return array<string,array> имя поля => его описание из Cetera\SiteSchema
     */
    public static function fields(ObjectDefinition $od, $catalog = null): array
    {
        $key = (int)$od->id.':'.($catalog instanceof Section ? (int)$catalog->id : (int)$catalog);

        if (!isset(self::$descriptors[$key])) {
            $map = [];
            foreach ((new SiteSchema())->fieldsFor($od, $catalog) as $field) {
                $map[$field['name']] = $field;
            }
            self::$descriptors[$key] = $map;
        }

        return self::$descriptors[$key];
    }

    /**
     * Проверяет значения по схеме поля и готовит их к записи.
     *
     * Значения приводят к типу колонки, а даты - к виду "Y-m-d H:i:s": ядро вставляет
     * дату в запрос как есть, поэтому принимать произвольную строку нельзя.
     *
     * @param array $values присланные значения
     * @param ObjectDefinition $od тип материалов
     * @param int|Section|null $catalog раздел, который задаёт видимость полей
     * @return array{0: array, 1: array<string,string>} подготовленные значения и ошибки по полям
     */
    public static function validate(array $values, ObjectDefinition $od, $catalog = null): array
    {
        $fields = self::fields($od, $catalog);

        $clean = [];
        $errors = [];

        foreach ($values as $name => $value) {
            $name = (string)$name;

            if (!isset($fields[$name])) {
                $errors[$name] = sprintf(self::message('Поле "%s" нет в типе материалов'), $name);
                continue;
            }

            $field = $fields[$name];

            if (!empty($field['service'])) {
                $errors[$name] = sprintf(self::message('Поле "%s" ведёт ядро сайта, его не пишут'), $name);
                continue;
            }

            if (empty($field['writable'])) {
                $errors[$name] = sprintf(self::message('Поле "%s" скрыто в форме редактирования раздела'), $name);
                continue;
            }

            $error = self::check($field, $value, $casted);

            if ($error !== null) {
                $errors[$name] = $error;
            } else {
                $clean[$name] = $casted;
            }
        }

        return [$clean, $errors];
    }

    /**
     * Обязательные поля, которых нет среди присланных значений и в самом объекте.
     *
     * @param ObjectDefinition $od тип материалов
     * @param int|Section|null $catalog раздел
     * @param array $values уже проверенные значения
     * @param Material|null $m правый материал, null при создании
     * @return array<string,string> поле => сообщение
     */
    public static function required(ObjectDefinition $od, $catalog, array $values, ?Material $m = null): array
    {
        $errors = [];

        foreach (self::fields($od, $catalog) as $name => $field) {
            if (empty($field['required']) || !empty($field['service']) || empty($field['writable'])) {
                continue;
            }
            if (array_key_exists($name, $values)) {
                continue;
            }

            $current = $m ? $m->$name : null;
            if (self::isEmpty($current)) {
                $errors[$name] = sprintf(self::message('Поле "%s" обязательно для заполнения'), $field['title'] ?: $name);
            }
        }

        return $errors;
    }

    /**
     * Меняет значения материала, не записывая их: список того, что станет иначе.
     *
     * Названия полей беру из схемы типа: в отчёте то же название, что видит
     * редактор формы, а не служебное имя колонки.
     *
     * @param Material|null $m правый материал или null для нового
     * @param array $values значения, которые уйдут в Material::setFields()
     * @param ObjectDefinition $od тип материалов
     * @param int|Section|null $catalog раздел
     * @return array<int,array{field:string,title:string,from:mixed,to:mixed}>
     */
    public static function changes(?Material $m, array $values, ObjectDefinition $od, $catalog = null): array
    {
        $fields = self::fields($od, $catalog);
        $changes = [];

        foreach ($values as $name => $value) {
            // номер строки меняется сам, отдельной правкой его не показывают
            if ($name === 'id') {
                continue;
            }

            if ($name === 'type') {
                $changes[] = [
                    'field' => 'publish',
                    'title' => self::message(self::EXTRA_TITLES['type']),
                    'from'  => $m ? self::state((int)($m->raw_fields['type'] ?? 0)) : self::message('черновик'),
                    'to'    => self::state((int)$value),
                ];
                continue;
            }

            $title = $fields[$name]['title'] ?? self::message(self::EXTRA_TITLES[$name] ?? $name);
            $current = $name === 'catalog_id' ? ($m ? (int)$m->idcat : null) : ($m ? $m->$name : null);

            $changes[] = [
                'field' => $name,
                'title' => $title,
                'from'  => self::plain($current),
                'to'    => self::plain($value),
            ];
        }

        return $changes;
    }

    /**
     * Что даст копирование материала: «было -> станет» по новому объекту.
     *
     * Копия появляется одним шагом, поэтому в отчёте не правка полей, а три факта: в каком
     * разделе окажется копия, под каким адресом и выйдет ли она на сайт. Материал копирует
     * и бит публикации, поэтому опубликованный оригинал даёт опубликованную копию.
     *
     * @param Material $m материал, который копируют
     * @param Section|null $from раздел-источник, null если материал вне дерева
     * @param Section $to раздел, куда пойдёт копия
     * @param string $alias адрес, который получит копия
     * @return array<int,array{field:string,title:string,from:mixed,to:mixed}>
     */
    public static function copyChanges(Material $m, ?Section $from, Section $to, string $alias): array
    {
        $bits = (int)($m->raw_fields['type'] ?? 0);

        return [
            [
                'field' => 'catalog_id',
                'title' => self::message(self::EXTRA_TITLES['catalog_id']),
                'from'  => $from ? self::address($from) : self::message('материал вне разделов'),
                'to'    => self::address($to),
            ],
            [
                'field' => 'alias',
                'title' => self::message('Адрес копии'),
                'from'  => (string)$m->alias,
                'to'    => $alias,
            ],
            [
                'field' => 'publish',
                'title' => self::message('Публикация копии'),
                'from'  => self::state($bits),
                'to'    => $bits & MATH_PUBLISHED
                    ? self::message('выйдет на сайт сразу')
                    : self::message('останется черновиком'),
            ],
        ];
    }

    /**
     * Значения полей материала, как их отдаёт форма редактирования.
     *
     * @param Material $m
     * @return array
     */
    public static function values(Material $m): array
    {
        $values = [];

        if (!$m->objectDefinition instanceof ObjectDefinition) {
            return $values;
        }

        foreach (self::fields($m->objectDefinition, $m->idcat ?: null) as $name => $field) {
            // служебные поля в ответе не нужны: $m->type называет тип материалов, а не
            // биты публикации, и состояние материала уже стоит в published
            if (!empty($field['adminOnly']) || !empty($field['service'])) {
                continue;
            }
            $values[$name] = self::plain($m->$name);
        }

        return $values;
    }

    /**
     * Раздел в ответе: где он лежит, какой у него тип материалов, сколько в нём записей.
     *
     * @param Section $c
     * @param bool $detailed посчитать материалы и подразделы и выписать поля раздела
     * @return array
     */
    public static function section(Section $c, bool $detailed = false): array
    {
        $data = self::catalog($c);
        $bits = (int)$c->catalogType;

        $data['template'] = $c->template ?: null;
        $data['hidden'] = (bool)$c->isHidden();
        $data['is_server'] = (bool)$c->isServer();
        $data['is_link'] = (bool)$c->isLink();
        $data['tag'] = (int)$c->tag;
        $data['dat'] = $c->dat ?: null;
        $data['autoalias'] = ($bits & Section::AUTOALIAS) ? true : false;
        $data['autoalias_type'] = self::autoaliasType($bits);
        $data['inherits_permissions'] = (bool)$c->isInheritsPermissions();

        if ($c->isLink()) {
            try {
                $data['link_of'] = self::catalog($c->prototype);
            } catch (\Throwable $e) {
                // раздел ссылается на удалённый раздел
            }
        }

        if (!$detailed) {
            return $data;
        }

        try {
            $data['subsections'] = $c->getChildren()->hidden(true)->getCountAll();
        } catch (\Throwable $e) {
            // у раздела может не быть узла в структуре
        }

        try {
            $data['materials'] = $c->getMaterials()->getCountAll();
            $data['drafts'] = $c->getMaterials()->unpublished()->getCountAll();
        } catch (\Throwable $e) {
            // в разделе может не быть типа материалов
        }

        $data['fields'] = self::sectionValues($c);

        return $data;
    }

    /**
     * Поля самого раздела: схема типа dir_data.
     *
     * @return array<string,array>
     */
    public static function sectionFields(): array
    {
        try {
            return self::fields(ObjectDefinition::findById(Section::TYPE));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Значения полей раздела, которые показывает его форма редактирования.
     *
     * @param Section $c
     * @return array
     */
    public static function sectionValues(Section $c): array
    {
        $values = [];

        foreach (self::sectionFields() as $name => $field) {
            if (empty($field['visible']) || !empty($field['adminOnly'])) {
                continue;
            }
            try {
                $values[$name] = self::plain($c->$name);
            } catch (\Throwable $e) {
                // колонка могла отсутствовать в разделе, созданном до появления поля
            }
        }

        return $values;
    }

    /**
     * Что изменится в разделе: «было -> станет» по присланным свойствам.
     *
     * Колонки раздела беру из SECTION_TITLES, остальные названия - из схемы типа
     * dir_data, чтобы в отчёте были те же слова, что в форме.
     *
     * @param Section $c
     * @param array $props свойства, которые уйдут в Section::update()
     * @return array<int,array{field:string,title:string,from:mixed,to:mixed}>
     */
    public static function sectionChanges(Section $c, array $props): array
    {
        $fields = self::sectionFields();
        $changes = [];

        foreach ($props as $name => $value) {
            $changes[] = [
                'field' => $name,
                'title' => self::SECTION_TITLES[$name] ?? ($fields[$name]['title'] ?? $name),
                'from'  => self::plain(self::sectionValue($c, (string)$name)),
                'to'    => self::plain($value),
            ];
        }

        return $changes;
    }

    /**
     * Подходит ли alias для адреса сайта и для запроса ядра.
     *
     * @param mixed $value
     * @return string|null сообщение или null, если alias подходит
     */
    public static function aliasProblem($value): ?string
    {
        $alias = (string)$value;

        if ($alias === '') {
            return null;
        }

        if (!preg_match('/^[A-Za-z0-9_.\-]+$/', $alias)) {
            return self::message('Alias может содержать латинские буквы, цифры, дефис, подчёркивание и точку');
        }

        return null;
    }

    /**
     * Текущее значение свойства раздела - для отчёта без записи.
     *
     * @param Section $c
     * @param string $name
     * @return mixed
     */
    private static function sectionValue(Section $c, string $name)
    {
        $bits = (int)$c->catalogType;

        switch ($name) {
            case 'typ':
                return $c->isLink() ? null : $c->materialsType;

            case 'hidden':
                return (int)$c->isHidden();

            case 'autoalias':
                return ($bits & Section::AUTOALIAS) ? 1 : 0;

            case 'autoalias_type':
                return self::autoaliasType($bits);

            case 'parent':
                return $c->isRoot() ? null : (int)$c->parent->id;
        }

        try {
            return $c->$name;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Способ автоалиаса из битов раздела: 1 - как название, 2 - транслитерация, 3 - по id.
     *
     * @param int $bits
     * @return int|null
     */
    private static function autoaliasType(int $bits): ?int
    {
        if (!($bits & Section::AUTOALIAS)) {
            return null;
        }

        if ($bits & Section::AUTOALIAS_ID) {
            return 3;
        }

        if ($bits & Section::AUTOALIAS_TRANSLIT) {
            return 2;
        }

        return 1;
    }

    /**
     * Раздел назван вместе с адресом: «Раздел: 12» редактору ничего не говорит.
     *
     * @param Section $c
     * @return string
     */
    private static function address(Section $c): string
    {
        return $c->name.' ('.rtrim((string)$c->getFullUrl(false), '/').')';
    }

    /**
     * Состояние публикации одним словом - его показывает отчёт без записи.
     *
     * @param int $bits биты поля type
     * @return string
     */
    private static function state(int $bits): string
    {
        return $bits & MATH_PUBLISHED ? self::message('опубликован') : self::message('черновик');
    }

    /**
     * Материал в ответе: id, alias, name, тип, адрес и ссылка предпросмотра.
     *
     * @param Material $m
     * @return array
     */
    public static function material(Material $m): array
    {
        $catalog = false;
        try {
            $catalog = $m->getCatalog();
        } catch (\Throwable $e) {
            // материал мог лежать вне дерева разделов
        }

        $published = (bool)$m->published;

        return [
            'id'          => (int)$m->id,
            'alias'       => (string)$m->alias,
            'name'        => (string)$m->name,
            'type'        => $m->objectDefinition ? (string)$m->objectDefinition->alias : null,
            'published'   => $published,
            'url'         => $m->getUrl() ?: null,
            'full_url'    => $m->getFullUrl() ?: null,
            'preview_url' => $catalog ? self::previewUrl($catalog, (string)$m->alias) : null,
            'dat'         => $m->dat ?: null,
            'dat_update'  => $m->dat_update ?: null,
            'catalog'     => $catalog ? self::catalog($catalog) : null,
        ];
    }

    /**
     * Раздел в ответе: id, alias, name и полный адрес, чтобы назвать место, а не строку.
     *
     * @param Section $c
     * @return array
     */
    public static function catalog(Section $c): array
    {
        $server = false;
        try {
            $server = $c->getParentServer();
        } catch (\Throwable $e) {
            // у раздела может не быть сервера
        }

        return [
            'id'            => (int)$c->id,
            'alias'         => (string)$c->alias,
            'name'          => (string)$c->name,
            'url'           => $c->getUrl(),
            'full_url'      => $c->getFullUrl(),
            'tree_path'     => $c->getTreePath(),
            'material_type' => $c->materialsType ? self::typeAlias((int)$c->materialsType) : null,
            'preview_url'   => $server ? $c->getPreviewUrl() : null,
            'parent'        => $c->isRoot() ? null : self::catalog($c->getParent()),
        ];
    }

    /**
     * Раздел по id или по пути.
     *
     * Путь считают и от корня сайта ("default/news", как в full_url), и от сервера по
     * умолчанию ("news", как в url): агент копирует адрес из ответа, и оба вида верны.
     *
     * @param mixed $ref числовой id либо путь вида "alias1/alias2"
     * @return Section
     * @throws NotFound когда раздела нет
     */
    public static function findCatalog($ref): Section
    {
        $ref = is_string($ref) ? trim($ref) : $ref;

        if (is_numeric($ref)) {
            try {
                return Section::getById((int)$ref);
            } catch (\Throwable $e) {
                throw new NotFound(sprintf(self::message('Раздел с id=%s не найден'), (int)$ref));
            }
        }

        $path = trim((string)$ref, '/');
        if ($path === '') {
            return Section::getRoot();
        }

        $starts = [Section::getRoot()];

        try {
            $default = Server::getDefault();
            if ($default && (int)$default->id !== 0) {
                $starts[] = $default;
            }
        } catch (\Throwable $e) {
            // сервер по умолчанию может быть не настроен
        }

        foreach ($starts as $start) {
            $found = $start->getChildByPath($path);

            if ($found === $start || $found->isRoot()) {
                continue;
            }

            // getChildByPath возвращает исходный раздел, если пути нет, и ссылку, если alias
            // встречается в дереве дважды, поэтому сверяю сам адрес
            $address = trim((string)($start->isRoot() ? $found->getFullUrl(false) : $found->getUrl()), '/');

            if ($address === $path) {
                return $found;
            }
        }

        throw new NotFound(sprintf(self::message('Раздел по пути "%s" не найден'), $path));
    }

    /**
     * Тип материалов по alias или id.
     *
     * @param mixed $ref
     * @return ObjectDefinition
     * @throws NotFound когда типа нет
     */
    public static function findType($ref): ObjectDefinition
    {
        try {
            if (is_numeric($ref) && (int)$ref > 0) {
                return ObjectDefinition::findById((int)$ref);
            }
            return ObjectDefinition::findByAlias((string)$ref);
        } catch (\Throwable $e) {
            throw new NotFound(sprintf(self::message('Тип материалов "%s" не найден'), $ref));
        }
    }

    /**
     * Материал по id в типе.
     *
     * @param int $id
     * @param ObjectDefinition $od
     * @return Material
     * @throws NotFound когда материала нет
     */
    public static function findMaterial(int $id, ObjectDefinition $od): Material
    {
        try {
            return Material::getById($id, $od);
        } catch (\Throwable $e) {
            throw new NotFound(sprintf(self::message('Материал с id=%d не найден'), $id));
        }
    }

    /**
     * Ссылка на материал в предпросмотре: тот же адрес, что даёт кнопка в back office.
     *
     * @param Section $catalog
     * @param string $alias
     * @return string|null
     */
    public static function previewUrl(Section $catalog, string $alias): ?string
    {
        $url = $catalog->getPreviewUrl();
        if (!$url) {
            return null;
        }

        return rtrim($url, '/').'/'.$alias;
    }

    /**
     * Алиас типа материалов по его id.
     *
     * @param int $id
     * @return string|null
     */
    public static function typeAlias(int $id): ?string
    {
        try {
            return (string)ObjectDefinition::findById($id)->alias;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Проверяет одно значение поля.
     *
     * @param array $field описание поля из Cetera\SiteSchema
     * @param mixed $value присланное значение
     * @param mixed $casted значение, готовое к записи
     * @return string|null сообщение об ошибке или null, если значение подходит
     */
    private static function check(array $field, $value, &$casted): ?string
    {
        $name = $field['title'] ?: $field['name'];
        $kind = (string)($field['kind'] ?? 'text');

        if ($value === null || $value === '' || $value === []) {
            $casted = null;
            return null;
        }

        // alias ядро вставляет в запрос без кавычек, поэтому принимаю только безопасные символы
        if ($field['name'] === 'alias') {
            $error = self::aliasProblem($value);
            if ($error !== null) {
                return $error;
            }
        }

        switch ($kind) {
            case 'integer':
                if (!is_numeric($value) || (int)$value != $value) {
                    return sprintf(self::message('Поле "%s" должно быть целым числом'), $name);
                }
                $casted = (int)$value;
                return null;

            case 'double':
                if (!is_numeric($value)) {
                    return sprintf(self::message('Поле "%s" должно быть числом'), $name);
                }
                $casted = (double)$value;
                return null;

            case 'boolean':
                if (!in_array($value, [0, 1, '0', '1', true, false], true)) {
                    return self::message('Значением поля "Да/Нет" может быть только 0 или 1');
                }
                $casted = $value ? 1 : 0;
                return null;

            case 'datetime':
                $time = is_numeric($value) ? (int)$value : strtotime((string)$value);
                if (!$time) {
                    return sprintf(self::message('Поле "%s" должно содержать дату'), $name);
                }
                $casted = date('Y-m-d H:i:s', $time);
                return null;

            case 'enum':
                $options = (array)($field['options'] ?? []);
                if ($options && !in_array((string)$value, $options, true)) {
                    return sprintf(
                        self::message('Поле "%s" принимает только значения: %s'),
                        $name,
                        implode(', ', $options)
                    );
                }
                $casted = (string)$value;
                return null;

            case 'link':
            case 'material':
            case 'link_user':
            case 'link_catalog':
                return self::checkReference($field, $kind, $value, $casted);

            case 'linkset':
            case 'matset':
            case 'linkset_user':
            case 'linkset_catalog':
            case 'fileset':
            case 'tags':
            case 'linkset2':
            case 'widgets':
                return self::checkSet($field, $kind, $value, $casted);

            default:
                if (is_array($value) || is_object($value)) {
                    return sprintf(self::message('Поле "%s" принимает одно значение'), $name);
                }
                $text = (string)$value;
                $max = (int)($field['maxLength'] ?? 0);
                if ($max && mb_strlen($text) > $max) {
                    return sprintf(
                        self::message('Поле "%s" короче %d знаков, сейчас %d'),
                        $name,
                        $max,
                        mb_strlen($text)
                    );
                }
                $casted = $text;
                return null;
        }
    }

    /**
     * Ссылка на один объект: id существующего материала, пользователя или раздела.
     */
    private static function checkReference(array $field, string $kind, $value, &$casted): ?string
    {
        $name = $field['title'] ?: $field['name'];

        if (is_object($value)) {
            $value = method_exists($value, 'getId') ? $value->getId() : ($value->id ?? null);
        }

        if (!is_numeric($value) || (int)$value <= 0) {
            return sprintf(self::message('Поле "%s" должно содержать id объекта'), $name);
        }

        $id = (int)$value;

        if ($kind === 'link_user') {
            try {
                User::getById($id);
            } catch (\Throwable $e) {
                return sprintf(self::message('Пользователя с id=%d нет'), $id);
            }
            $casted = $id;
            return null;
        }

        if ($kind === 'link_catalog') {
            try {
                Catalog::getById($id);
            } catch (\Throwable $e) {
                return sprintf(self::message('Раздела с id=%d нет'), $id);
            }
            $casted = $id;
            return null;
        }

        $error = self::checkExisting([$id], self::targetType($field));
        if ($error !== null) {
            return $error;
        }

        $casted = $id;
        return null;
    }

    /**
     * Множественные поля-связи и метки.
     */
    private static function checkSet(array $field, string $kind, $value, &$casted): ?string
    {
        $name = $field['title'] ?: $field['name'];

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [$value];
        }

        if (!is_array($value)) {
            return sprintf(self::message('Поле "%s" должно содержать список значений'), $name);
        }

        $value = array_values($value);

        if ($kind === 'linkset2') {
            foreach ($value as $item) {
                if (!preg_match('/^\d+_\d+$/', (string)$item)) {
                    return sprintf(
                        self::message('Поле "%s" принимает значения вида "id типа_id материала"'),
                        $name
                    );
                }
            }
            $casted = array_map('strval', $value);
            return null;
        }

        if ($kind === 'tags') {
            $casted = array_map('strval', $value);
            return null;
        }

        if ($kind === 'widgets') {
            $casted = $value;
            return null;
        }

        $ids = [];
        foreach ($value as $item) {
            if (is_object($item)) {
                $item = $item->id ?? null;
            }
            if (!is_numeric($item) || (int)$item <= 0) {
                return sprintf(self::message('Поле "%s" должно содержать список id'), $name);
            }
            $ids[] = (int)$item;
        }

        $error = self::checkExisting($ids, self::targetType($field));
        if ($error !== null) {
            return $error;
        }

        $casted = $ids;
        return null;
    }

    /**
     * Тип материалов, на который ссылается поле.
     *
     * @return int|null null, когда цель не определена
     */
    private static function targetType(array $field): ?int
    {
        $id = (int)($field['link']['targetTypeId'] ?? 0);
        return $id ?: null;
    }

    /**
     * Проверка, что все id лежат в таблице типа.
     *
     * Связь с несуществующим материалом не мешает сохранить запись, но потом рвёт
     * страницу сайта, поэтому агент узнаёт о ней сразу.
     *
     * @param int[] $ids
     * @param int|null $typeId
     * @return string|null сообщение со списком недостающих id
     */
    private static function checkExisting(array $ids, ?int $typeId): ?string
    {
        if (!$ids || !$typeId) {
            return null;
        }

        try {
            $table = ObjectDefinition::findById($typeId)->getTable();
        } catch (\Throwable $e) {
            return null;
        }

        $found = Application::getInstance()->getConn()->fetchAll(
            'SELECT id FROM '.$table.' WHERE id IN ('.implode(',', array_map('intval', $ids)).')'
        );

        $missing = array_diff($ids, array_map('intval', array_column($found, 'id')));
        if (!$missing) {
            return null;
        }

        return sprintf(self::message('Объектов с id %s нет среди материалов'), implode(', ', $missing));
    }

    /**
     * Пусто ли значение поля: для проверки обязательных полей.
     *
     * @param mixed $value
     * @return bool
     */
    private static function isEmpty($value): bool
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0' || $value === false) {
            return true;
        }

        if (is_array($value)) {
            return $value === [];
        }

        if ($value instanceof \Traversable || is_object($value)) {
            if (method_exists($value, 'count')) {
                return $value->count() === 0;
            }
            return false;
        }

        return false;
    }

    /**
     * Значение, которое можно показать в ответе: объекты и связи - списком id.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function plain($value)
    {
        if ($value === null || is_scalar($value)) {
            if (is_string($value) && mb_strlen($value) > 200) {
                return mb_substr($value, 0, 200).'...';
            }
            return $value;
        }

        if (is_array($value)) {
            return array_map([self::class, 'plain'], array_values($value));
        }

        if ($value instanceof \Traversable) {
            $ids = [];
            foreach ($value as $item) {
                $ids[] = is_object($item) ? (int)($item->id ?? 0) : self::plain($item);
            }
            return $ids;
        }

        if (is_object($value) && isset($value->id)) {
            return (int)$value->id;
        }

        return null;
    }

    /**
     * Русский текст сообщения. Переводчик сайта подставляет его для текущей локали.
     *
     * @param string $text
     * @return string
     */
    private static function message(string $text): string
    {
        try {
            return Application::getInstance()->getTranslator()->_($text);
        } catch (\Throwable $e) {
            return $text;
        }
    }
}
