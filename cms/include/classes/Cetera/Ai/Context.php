<?php
/**
 * Fastsite CMS 3
 *
 * ИИ-ассистент админки: контекст фразы редактора (CCTM-1639).
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Ai;

use Cetera\Application;
use Cetera\Cache\Slot;
use Cetera\Cache\Tag;
use Cetera\Llms\Generator;
use Cetera\Mcp\Tools;
use Cetera\SiteSchema;

/**
 * Отбирает из описания сайта то, что относится к одной фразе редактора.
 *
 * Список команд модель получает и без этого, но по нему не понять, в какой раздел писать
 * материал и какие у него поля. Полную выгрузку Cetera\SiteSchema класть в запрос нельзя:
 * с установленными модулями она не помещается, а каждый вызов модели дорожает. Поэтому по
 * тексту задания берут основы слов и называют несколько подходящих разделов, типов материалов
 * и сущностей модулей - поля выгружают только для названных типов.
 *
 * Выгрузку сайта держат в кеше Cetera\Cache\Slot\Cms: по фразе отбирают строки, а не перечитывают
 * сайт заново. Ключ собирают по набору включённых модулей, типов материалов и объявленных сущностей:
 * правка структуры меняет ключ, и контекст строят заново, не дожидаясь конца срока. Дерево разделов
 * сбрасывает кеш общей меткой CatalogID(0), как и карта /llms.txt, а переименование поля ждёт своего
 * TTL. Держать выгрузку в статическом поле нельзя: за одним запросом может стоять созданное только
 * что изменение сайта, и оно осталось бы невидимым.
 *
 * О команде класс не решает ничего - он отвечает лишь за то, что модель знает о сайте, пока
 * команду выбирает. Контекст собирает Cetera\Ai\Assistant на каждую фразу, Cetera\Ai\Provider
 * кладёт его в system-сообщение.
 *
 * @package FastsiteCMS
 */
class Context
{
    /** Сколько типов материалов называет контекст */
    public const TYPE_LIMIT = 3;

    /** Сколько разделов называет контекст */
    public const CATALOG_LIMIT = 8;

    /** Сколько сущностей модулей называет контекст */
    public const ENTITY_LIMIT = 3;

    /** Сколько полей отдают на тип: остальные модель читает командой get_site_schema */
    public const FIELD_LIMIT = 15;

    /** Сколько полей держат в выгрузке: из них и берут FIELD_LIMIT подходящих */
    public const KEPT_FIELDS = 60;

    /** Сколько строк дерева разделов держат в выгрузке: нижние - уже детали */
    public const KEPT_CATALOGS = 400;

    /** Сколько знаков занимает контекст: дальше запрос дорожает, а не умнеет */
    public const CHAR_LIMIT = 8000;

    /** Сколько секунд живёт выгруженная схема, если структура сайта не менялась */
    public const TTL = 600;

    /** Сколько знаков подписи и варианта поля берут без сокращения */
    private const TITLE_LIMIT = 60;

    /** Сколько вариантов поля "Выбор" называют в контексте */
    private const OPTION_LIMIT = 10;

    /** Сколько знаков слова берут для сравнения: падеж и число меняют окончание, основу нет */
    private const STEM = 5;

    /** Типы, которые в контексте только мешают: разделы правят create_section и delete_section, а не команды материалов */
    private const SKIP_TYPES = ['dir_data'];

    /**
     * Контекст одной фразы: разделы, типы материалов и сущности модулей, что к ней подходят.
     *
     * Пустых списков в ответе нет: если к фразе не подошло ничего, называют верхние разделы
     * сайта и типы, которыми в них правят, - настоящие id модель всё равно берёт отсюда.
     *
     * @param string $phrase задание, написанное текстом
     * @return array<string,array<int,array<string,mixed>>> keys catalogs, materialTypes, entities
     * @api
     */
    public static function forPhrase(string $phrase): array
    {
        $stems  = self::stems($phrase);
        $schema = self::schema();

        $catalogs = self::rows($schema['catalogs'], $stems, self::CATALOG_LIMIT);
        $entities = self::rows($schema['entities'], $stems, self::ENTITY_LIMIT);
        $types    = self::rows($schema['types'], $stems, self::TYPE_LIMIT);

        if ($types === []) {
            // текст не назвал ни типа, ни поля: дают те, которыми правят подошедшие разделы
            $types = self::usedBy($schema['types'], $catalogs, self::TYPE_LIMIT);
        }

        if ($catalogs === [] && $types === [] && $entities === []) {
            // задание не про конкретное место сайта: начинают с верхних разделов
            $catalogs = self::rows($schema['catalogs'], [], self::CATALOG_LIMIT);
            $types    = self::usedBy($schema['types'], $catalogs, self::TYPE_LIMIT);
        }

        return self::fit(array_filter([
            'catalogs'      => $catalogs,
            'materialTypes' => self::brief($types),
            'entities'      => $entities,
        ], static fn(array $rows) => $rows !== []));
    }

    // ----------------------------------------------------------------- internals

    /**
     * Что знает сайт: типы материалов с полями, плоский список разделов и сущности модулей.
     *
     * @return array{types:array,catalogs:array,entities:array}
     */
    private static function schema(): array
    {
        $slot = new Slot\Cms('ai_context_' . self::signature());
        // правка дерева разделов снимает и контекст: метка та же, что у карты /llms.txt
        $slot->addTag(new Tag\CatalogID(0));

        $cached = $slot->load();

        if (is_array($cached) && isset($cached['data']) && (int) $cached['at'] + self::TTL > time()) {
            return (array) $cached['data'];
        }

        $schema = self::build();

        $slot->save(['at' => time(), 'data' => $schema]);

        return $schema;
    }

    /**
     * Подпись выгруженного сайта: включённые модули, типы материалов, их поля и сущности.
     *
     * Число полей считают отдельным запросом, чтобы добавление поля замечали сразу, а не
     * через TTL.
     */
    private static function signature(): string
    {
        $app = Application::getInstance();

        $plugins = array_map(static fn($plugin) => (string) $plugin->name, $app->getPlugins());
        sort($plugins);

        $entities = array_keys(Tools::entities());
        sort($entities);

        try {
            // типы берут запросом к таблице: ObjectDefinition::enum() ради полного описания
            // пересоздаёт классы, а здесь нужны лишь id и alias
            $types  = (array) $app->getConn()->fetchFirstColumn('SELECT CONCAT(id, \':\', alias) FROM types ORDER BY id');
            $fields = (int) $app->getConn()->fetchOne('SELECT COUNT(*) FROM types_fields');
        }
        catch (\Throwable) {
            // соединение с БД не читает здесь никто, кроме самой выгрузки
            $types  = [];
            $fields = 0;
        }

        return substr(md5((string) json_encode([$types, $plugins, $entities, $fields])), 0, 16);
    }

    /**
     * Выгружает сайт для контекста тем же классом, которым его показывает команда get_site_schema.
     *
     * @return array{types:array,catalogs:array,entities:array}
     */
    private static function build(): array
    {
        $site = new SiteSchema();

        return [
            'types'    => self::typeRows($site->types()),
            'catalogs' => self::catalogRows($site->catalogs()),
            'entities' => self::entityRows(Tools::entities()),
        ];
    }

    /**
     * Типы материалов: подпись, alias и записываемые поля.
     *
     * @param array $types описания типов из Cetera\SiteSchema
     * @return array<int,array{row:array,stems:array<string,bool>}>
     */
    private static function typeRows(array $types): array
    {
        $rows = [];

        foreach ($types as $type) {
            $alias = (string) ($type['alias'] ?? '');

            // учётные записи правит администратор, разделы - своя команда: редактору они мешают
            if (!empty($type['adminOnly']) || in_array($alias, self::SKIP_TYPES, true)) {
                continue;
            }

            $title = (string) ($type['title'] ?? '');
            $stems = self::stems($alias . ' ' . $title);
            $fields = [];

            foreach ((array) ($type['fields'] ?? []) as $field) {
                if (empty($field['writable'])) {
                    continue;
                }

                $stems += self::stems((string) ($field['name'] ?? '') . ' ' . (string) ($field['title'] ?? '')
                    . ' ' . implode(' ', (array) ($field['options'] ?? [])));

                if (count($fields) >= self::KEPT_FIELDS) {
                    continue;
                }

                $fields[] = self::field((array) $field);
            }

            $rows[] = [
                'row'   => array_filter([
                    'alias'  => $alias,
                    'title'  => $title,
                    'fields' => $fields,
                ], static fn($v) => $v !== '' && $v !== []),
                'stems' => $stems,
            ];
        }

        return $rows;
    }

    /**
     * Поле так, как его видит модель в get_site_schema, только коротко.
     *
     * @param array $field описание поля из Cetera\SiteSchema
     * @return array<string,mixed>
     */
    private static function field(array $field): array
    {
        $item = Tools::schemaField($field);
        $title = (string) ($item['title'] ?? '');

        if (mb_strlen($title, 'UTF-8') > self::TITLE_LIMIT) {
            $item['title'] = rtrim(mb_substr($title, 0, self::TITLE_LIMIT, 'UTF-8'), ' ,;:-') . '…';
        }

        if (isset($item['options']) && is_array($item['options']) && count($item['options']) > self::OPTION_LIMIT) {
            $item['moreOptions'] = count($item['options']) - self::OPTION_LIMIT;
            $item['options'] = array_slice($item['options'], 0, self::OPTION_LIMIT);
        }

        return $item;
    }

    /**
     * Дерево разделов одним списком: id, имя, адрес и тип материалов.
     *
     * Порядок берут от верхних разделов вниз - редактор называет их словами, а id нужны те,
     * что лежат глубже.
     *
     * @param array $nodes узлы дерева из Cetera\SiteSchema
     * @return array<int,array{row:array,stems:array<string,bool>}>
     */
    private static function catalogRows(array $nodes): array
    {
        $flat = [];
        self::flatten($nodes, $flat, 0);

        usort($flat, static fn(array $a, array $b) => $a['level'] <=> $b['level']);

        $rows = [];

        foreach (array_slice($flat, 0, self::KEPT_CATALOGS) as $item) {
            $rows[] = ['row' => $item['row'], 'stems' => $item['stems']];
        }

        return $rows;
    }

    /**
     * @param array $nodes узлы дерева
     * @param array $out куда класть строки
     * @param int $level глубина раздела
     * @return void
     */
    private static function flatten(array $nodes, array &$out, int $level): void
    {
        foreach ($nodes as $node) {
            $name  = Generator::plainText((string) ($node['name'] ?? ''));
            $alias = (string) ($node['alias'] ?? '');
            $url   = (string) ($node['url'] ?? '');

            $row = array_filter([
                'id'           => (int) ($node['id'] ?? 0),
                'name'         => $name,
                'alias'        => $alias,
                'url'          => $url,
                'materialType' => $node['materialType'] ?? null,
                'hidden'       => !empty($node['hidden']) ? true : null,
            ], static fn($v) => $v !== null && $v !== '' && $v !== 0 && $v !== []);

            $out[] = [
                'level' => $level,
                'row'   => $row,
                'stems' => self::stems($name . ' ' . $alias . ' ' . $url),
            ];

            self::flatten((array) ($node['children'] ?? []), $out, $level + 1);
        }
    }

    /**
     * Сущности модулей из реестра: как их называют, как ищут и чем они бывают.
     *
     * Через ObjectDefinition их не описать, поэтому реестр плагинов - единственный источник.
     *
     * @param array<string,array<string,mixed>> $entities описание из Cetera\Mcp\Tools::entities()
     * @return array<int,array{row:array,stems:array<string,bool>}>
     */
    private static function entityRows(array $entities): array
    {
        $rows = [];

        foreach ($entities as $entity) {
            $search = array_values(array_map('strval', (array) ($entity['search']['fields'] ?? [])));
            $states = (array) ($entity['states'] ?? []);

            $rows[] = [
                'row'   => array_filter([
                    'name'   => (string) ($entity['name'] ?? ''),
                    'title'  => (string) ($entity['title'] ?? ''),
                    'search' => $search,
                    // состояния отдают целиком: по ним модель переведёт число из строки в название
                    'states' => $states,
                    'link'   => (string) ($entity['link'] ?? ''),
                ], static fn($v) => $v !== '' && $v !== []),
                'stems' => self::stems(implode(' ', [
                    (string) ($entity['name'] ?? ''),
                    (string) ($entity['title'] ?? ''),
                    (string) ($entity['description'] ?? ''),
                    implode(' ', $search),
                    implode(' ', array_map('strval', $states)),
                ])),
            ];
        }

        return $rows;
    }

    /**
     * Строки, подходящие фразе: по числу совпавших основ слов, при равном счёте - по порядку сайта.
     *
     * Пустые основы ничего не отбирают: тогда берут первые строки списка.
     *
     * @param array $list строки выгрузки вида ['row' => ..., 'stems' => ...]
     * @param array<string,bool> $stems основы слов задания
     * @param int $limit сколько строк назвать
     * @return array
     */
    private static function rows(array $list, array $stems, int $limit): array
    {
        $hits = [];

        foreach ($list as $n => $item) {
            $score = $stems === [] ? 1 : count(array_intersect_key((array) $item['stems'], $stems));

            if ($score > 0) {
                $hits[$n] = [$score, -$n];
            }
        }

        uasort($hits, static fn(array $a, array $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

        $rows = [];

        foreach (array_slice(array_keys($hits), 0, $limit) as $n) {
            $rows[] = (array) $list[$n]['row'];
        }

        return $rows;
    }

    /**
     * Типы материалов, которыми правят названные разделы.
     *
     * @param array $types строки выгрузки типов
     * @param array $catalogs уже отобранные разделы
     * @param int $limit сколько типов назвать
     * @return array
     */
    private static function usedBy(array $types, array $catalogs, int $limit): array
    {
        $wanted = array_fill_keys(array_filter(array_column($catalogs, 'materialType')), true);

        if ($wanted === []) {
            return [];
        }

        $chosen = array_values(array_filter($types,
            static fn(array $item) => isset($wanted[(string) ($item['row']['alias'] ?? '')])));

        return self::rows($chosen, [], $limit);
    }

    /**
     * Поля типа в границах контекста: первые FIELD_LIMIT и счётчик того, что осталось.
     *
     * @param array $types отобранные типы материалов
     * @return array
     */
    private static function brief(array $types): array
    {
        $rows = [];

        foreach ($types as $type) {
            $fields = (array) ($type['fields'] ?? []);
            $rest   = count($fields) - self::FIELD_LIMIT;

            if ($rest > 0) {
                $type['fields']     = array_slice($fields, 0, self::FIELD_LIMIT);
                $type['moreFields'] = $rest;
            }

            $rows[] = $type;
        }

        return $rows;
    }

    /**
     * Удерживает контекст в CHAR_LIMIT: убирают с конца списков, начиная с наименее подошедшего.
     *
     * @param array<string,array> $context
     * @return array<string,array>
     */
    private static function fit(array $context): array
    {
        foreach (['entities', 'materialTypes', 'catalogs'] as $list) {
            while (count($context[$list] ?? []) > 1 && mb_strlen(self::json($context), 'UTF-8') > self::CHAR_LIMIT) {
                array_pop($context[$list]);
            }
        }

        return $context;
    }

    /**
     * @param array $context
     * @return string
     */
    private static function json(array $context): string
    {
        return (string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Основы слов текста: их сравнивают с основами названий разделов, типов и полей.
     *
     * Берут первые STEM знаков слова, потому что окончание меняет падеж, а основу нет. Слова
     * короче не участвуют: «код» и «id» подошли бы почти ко всему на сайте.
     *
     * @param string $text
     * @return array<string,bool> основа => true
     */
    private static function stems(string $text): array
    {
        $text = str_replace('ё', 'е', mb_strtolower($text, 'UTF-8'));
        $stems = [];

        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word, 'UTF-8') >= self::STEM) {
                $stems[mb_substr($word, 0, self::STEM, 'UTF-8')] = true;
            }
        }

        return $stems;
    }
}
