<?php
/**
 * Генерация openapi.yaml для REST API сайта (CCTM-1632).
 *
 * Запуск:  sh dev/dev.sh spec
 * Вывод:   openapi.yaml в корне репозитория; сайт отдаёт его по GET /api/spec.
 *
 * Схема собирается из двух источников, которые живут в репозитории:
 *
 *   - dev/spec-examples/*.json - пары запрос/ответ, снятые dev/spec-capture.php с живого
 *     сайта (CCTM-1632); тексты операций берутся из docblock'ов контроллеров API,
 *   - описание параметров и схем ответов написано здесь и проверяется тестом: каждый
 *     записанный пример проходит валидацию по объявленной схеме, а каждое действие с
 *     меткой @api попало в paths.
 *
 * Дата, id и токены в примеры не попадают - их подменяет spec-capture.php, поэтому файл
 * одинаков на любой машине. Иначе tests/Smoke/ApiSpecTest.php не смог бы сравнивать
 * openapi.yaml со свежей генерацией.
 */

namespace Cetera\Tools;

class Spec
{
    /** Имя файла схемы в корне репозитория */
    public const FILE = 'openapi.yaml';

    /** Контроллеры API: короткое имя => префикс маршрута из cms/fo.php */
    public const CONTROLLERS = [
        'Index' => '/api',
        'Structure' => '/api/structure',
        'Catalog' => '/api/catalog',
        'Material' => '/api/material',
        'User' => '/api/user',
        'Entity' => '/api/entity',
    ];

    /** Каталог классов API: оттуда читают docblock'ы без запуска сайта */
    public const CLASSES = 'cms/include/classes/Cetera/Api';

    /** Разделы описания: тег => как его подписать в списке операций */
    private const TAGS = [
        'auth' => ['auth', 'Доступ', 'Проверка адреса и выдача токена. Токен ставят в заголовок Authorization: Bearer.'],
        'structure' => ['structure', 'Схема сайта', 'Типы материалов, их поля и дерево разделов. Открыты без токена.'],
        'catalog' => ['catalog', 'Разделы', 'Чтение и запись разделов дерева.'],
        'material' => ['material', 'Материалы', 'Чтение и запись материалов.'],
        'entity' => ['entity', 'Таблицы ядра', 'Прямое чтение строк таблиц через классы сущностей. Записи здесь нет.'],
    ];

    /**
     * Операции схемы.
     *
     * action - метод контроллера, из чьего docblock берут текст; ok - имя записанного
     * примера с удачным ответом; bad - примеры с ошибками, их код берут из файла примера.
     *
     * @var array<string,array<string,mixed>>
     */
    private const ENDPOINTS = [
        'apiRoot' => [
            'path' => '/api', 'method' => 'get', 'tag' => 'auth', 'public' => true,
            'action' => 'Index::indexAction', 'ok' => 'get-api',
            'bad' => [],
            'summary' => 'Проверка, что API на сайте отвечает',
            'description' => 'Ответ не содержит данных: по нему проверяют, что маршруты /api на сайте живы.',
            'errors' => [],
        ],
        'getToken' => [
            'path' => '/api/getToken', 'method' => 'post', 'tag' => 'auth', 'public' => true,
            'action' => 'Abstract::getTokenAction', 'ok' => 'post-get-token',
            'bad' => ['post-get-token-wrong-password'],
            'errors' => ['forbidden', 'tooOften'],
            'body' => ['login', 'password', 'email'],
            'required' => ['login', 'password'],
            'description' => 'Без login или password ответ приходит с кодом 200 и success:false: '
                . 'неправильные параметры ядро отличает от сбоя сайта. Неправильный пароль даёт 401.',
        ],
        'userAuth' => [
            'path' => '/api/user/auth', 'method' => 'post', 'tag' => 'auth', 'public' => true,
            'action' => 'User::authAction', 'ok' => 'post-user-auth',
            'errors' => ['tooOften'],
            'body' => ['login', 'password'],
            'required' => ['login', 'password'],
            'description' => 'Вход пользователя back office: в ответе его токен сеанса и права. '
                . 'Для запросов к API нужен токен из POST /api/getToken - этот адрес проверяет, '
                . 'что логин и пароль подошли.',
        ],
        'structure' => [
            'path' => '/api/structure', 'method' => 'get', 'tag' => 'structure', 'public' => true,
            'action' => 'Structure::getList', 'ok' => 'get-structure',
            'errors' => [],
        ],
        'structureTypes' => [
            'path' => '/api/structure/types', 'method' => 'get', 'tag' => 'structure', 'public' => true,
            'action' => 'Structure::typesAction', 'ok' => 'get-structure-types', 'errors' => [],
        ],
        'structureCatalogs' => [
            'path' => '/api/structure/catalogs', 'method' => 'get', 'tag' => 'structure', 'public' => true,
            'action' => 'Structure::catalogsAction', 'ok' => 'get-structure-catalogs', 'errors' => [],
        ],
        'structureDownload' => [
            'path' => '/api/structure/download', 'method' => 'get', 'tag' => 'structure', 'public' => true,
            'action' => 'Structure::downloadAction', 'ok' => 'get-structure', 'errors' => [],
            'description' => 'Та же схема, что и GET /api/structure, но с заголовком '
                . 'Content-Disposition: attachment - браузер сохраняет её файлом site-schema.json.',
        ],
        'spec' => [
            'path' => '/api/spec', 'method' => 'get', 'tag' => 'auth', 'public' => true,
            'action' => 'Index::specAction', 'ok' => null, 'errors' => [], 'media' => 'text/yaml',
        ],
        'catalogList' => [
            'path' => '/api/catalog', 'method' => 'get', 'tag' => 'catalog',
            'action' => 'Catalog::getList', 'ok' => 'get-catalog-servers',
            'query' => ['parent', 'hidden', 'detailed'],
            'bad' => ['get-catalog-without-token', 'get-catalog-broken-token'],
            'extra' => ['get-catalog-get-by-path'],
        ],
        'catalogListAlias' => [
            'path' => '/api/catalog/list', 'method' => 'get', 'tag' => 'catalog',
            'action' => 'Catalog::listAction', 'ok' => 'get-catalog-list',
            'query' => ['parent', 'hidden', 'detailed'],
            'errors' => ['unauthorized', 'forbidden', 'serverError'],
        ],
        'catalogGet' => [
            'path' => '/api/catalog/get', 'method' => 'get', 'tag' => 'catalog',
            'action' => 'Catalog::getAction', 'ok' => 'get-catalog-get',
            'query' => ['id'], 'required' => ['id'],
            'bad' => ['get-catalog-get-404'],
        ],
        'catalogCreate' => [
            'path' => '/api/catalog/create', 'method' => 'post', 'tag' => 'catalog',
            'action' => 'Catalog::createAction', 'ok' => 'post-catalog-create',
            'summary' => 'Новый раздел внутри parent',
            'body' => ['parent', 'name', 'alias', 'typ', 'template', 'hidden', 'autoalias', 'autoalias_type',
                'link', 'target', 'dry_run'],
            'required' => ['parent'],
            'bad' => ['post-catalog-create-occupied-alias', 'post-catalog-create-admin-param'],
            'extra' => ['post-catalog-create-child', 'post-catalog-create-partners', 'post-catalog-create-dry-run'],
        ],
        'catalogUpdate' => [
            'path' => '/api/catalog/update', 'method' => 'post', 'tag' => 'catalog',
            'action' => 'Catalog::updateAction', 'ok' => 'post-catalog-update',
            'body' => ['id', 'name', 'alias', 'typ', 'template', 'hidden', 'autoalias', 'autoalias_type',
                'parent', 'fields', 'dry_run'],
            'required' => ['id'],
            'extra' => ['post-catalog-update-dry-run'],
        ],
        'catalogMove' => [
            'path' => '/api/catalog/move', 'method' => 'post', 'tag' => 'catalog',
            'action' => 'Catalog::moveAction', 'ok' => 'post-catalog-move',
            'body' => ['id', 'parent', 'dest', 'dry_run'], 'required' => ['id'],
            'bad' => ['post-catalog-move-unknown-destination'],
        ],
        'catalogOrder' => [
            'path' => '/api/catalog/order', 'method' => 'post', 'tag' => 'catalog',
            'action' => 'Catalog::orderAction', 'ok' => 'post-catalog-order',
            'body' => ['id', 'direction', 'dry_run'], 'required' => ['id'],
            'bad' => ['post-catalog-order-bad-direction'],
        ],
        'catalogCopy' => [
            'path' => '/api/catalog/copy', 'method' => 'post', 'tag' => 'catalog',
            'action' => 'Catalog::copyAction', 'ok' => 'post-catalog-copy',
            'body' => ['id', 'dest', 'subs', 'materials', 'dry_run'], 'required' => ['id', 'dest'],
        ],
        'catalogDelete' => [
            'path' => '/api/catalog/delete', 'method' => 'post', 'tag' => 'catalog',
            'action' => 'Catalog::deleteAction', 'ok' => 'post-catalog-delete',
            'body' => ['id', 'dry_run'], 'required' => ['id'],
            'extra' => ['post-catalog-delete-dry-run'],
        ],
        'materialList' => [
            'path' => '/api/material', 'method' => 'get', 'tag' => 'material',
            'action' => 'Material::getList', 'ok' => 'get-material-list',
            'query' => ['catalog', 'type', 'q', 'page', 'items_per_page', 'order', 'sort', 'subfolders', 'preview'],
        ],
        'materialListAlias' => [
            'path' => '/api/material/list', 'method' => 'get', 'tag' => 'material',
            'action' => 'Material::listAction', 'ok' => 'get-material-list-page',
            'query' => ['catalog', 'type', 'q', 'page', 'items_per_page', 'order', 'sort', 'subfolders', 'preview'],
            'errors' => ['unauthorized', 'forbidden', 'serverError'],
        ],
        'materialGet' => [
            'path' => '/api/material/get', 'method' => 'get', 'tag' => 'material',
            'action' => 'Material::getAction', 'ok' => 'get-material-get',
            'query' => ['id', 'mat_id', 'type'], 'required' => ['id'],
            'bad' => ['get-material-get-404'],
        ],
        'materialCreate' => [
            'path' => '/api/material/create', 'method' => 'post', 'tag' => 'material',
            'action' => 'Material::createAction', 'ok' => 'post-material-create',
            'summary' => 'Новый материал в разделе',
            'body' => ['catalog', 'type', 'name', 'alias', 'text', 'short', 'pic', 'meta_title',
                'meta_keywords', 'meta_description', 'publish', 'dry_run', 'preview'],
            'required' => ['catalog'],
            'bad' => ['post-material-create-bad-alias'],
            'extra' => ['post-material-create-draft', 'post-material-create-dry-run'],
        ],
        'materialUpdate' => [
            'path' => '/api/material/update', 'method' => 'post', 'tag' => 'material',
            'action' => 'Material::updateAction', 'ok' => 'post-material-update',
            'body' => ['id', 'mat_id', 'catalog', 'type', 'name', 'alias', 'text', 'short', 'pic',
                'meta_title', 'meta_keywords', 'meta_description', 'publish', 'dry_run'],
            'required' => ['id'],
            'extra' => ['post-material-update-dry-run'],
        ],
        'materialMove' => [
            'path' => '/api/material/move', 'method' => 'post', 'tag' => 'material',
            'action' => 'Material::moveAction', 'ok' => 'post-material-move',
            'body' => ['id', 'catalog', 'type', 'dry_run'], 'required' => ['id', 'catalog'],
        ],
        'materialPublish' => [
            'path' => '/api/material/publish', 'method' => 'post', 'tag' => 'material',
            'action' => 'Material::publishAction', 'ok' => 'post-material-publish',
            'body' => ['id', 'publish', 'type', 'dry_run'], 'required' => ['id', 'publish'],
        ],
        'materialCopy' => [
            'path' => '/api/material/copy', 'method' => 'post', 'tag' => 'material',
            'action' => 'Material::copyAction', 'ok' => 'post-material-copy',
            'body' => ['id', 'catalog', 'type', 'dry_run'], 'required' => ['id', 'catalog'],
        ],
        'materialDelete' => [
            'path' => '/api/material/delete', 'method' => 'post', 'tag' => 'material',
            'action' => 'Material::deleteAction', 'ok' => 'post-material-delete',
            'body' => ['id', 'type', 'dry_run'], 'required' => ['id'],
        ],
        'entityList' => [
            'path' => '/api/entity/{entity}', 'method' => 'get', 'tag' => 'entity',
            'action' => 'Entity::listAction', 'ok' => 'get-entity-sections',
            'query' => ['entity', 'page', 'items_per_page'],
            'bad' => ['get-entity-404', 'get-entity-admin-only'],
            'extra' => ['get-entity-materials'],
        ],
        'entityListAlias' => [
            'path' => '/api/entity/{entity}/list', 'method' => 'get', 'tag' => 'entity',
            'action' => 'Entity::listAction', 'ok' => 'get-entity-materials',
            'query' => ['entity', 'page', 'items_per_page'],
            'errors' => ['unauthorized', 'forbidden', 'serverError'],
        ],
    ];

    /**
     * Параметры запросов: имя => [схема, описание, обязателен ли он обычно].
     *
     * @var array<string,array{type:string,description:string}>
     */
    private const PARAMS = [
        'login' => ['type' => 'string', 'description' => 'Логин пользователя back office.'],
        'email' => ['type' => 'string', 'description' => 'Почта пользователя: ей заменяют login, когда логин неизвестен.'],
        'password' => ['type' => 'string', 'description' => 'Пароль пользователя.'],
        'parent' => [
            'type' => ['string', 'integer'],
            'description' => 'Раздел, относительно которого работают: его id или путь от корня ("default/news", как в full_url). Без него берут сервер сайта.',
        ],
        'id' => [
            'type' => ['string', 'integer'],
            'description' => 'Номер объекта. Раздел задают и путём от корня: "news/2026". '
                . 'Раздел принимают также под именами cat_id и catalog_id.',
        ],
        'mat_id' => ['type' => ['string', 'integer'], 'description' => 'Второе имя параметра id для материалов.'],
        'catalog' => [
            'type' => ['string', 'integer'],
            'description' => 'Раздел, где лежит материал: его id или путь от корня. Без него материалы берут из всех разделов, и это разрешено только администратору корня.',
        ],
        'dest' => [
            'type' => ['string', 'integer'],
            'description' => 'Раздел, куда копируют: id или путь от корня. В POST /api/catalog/move принят как parent.',
        ],
        'target' => [
            'type' => ['string', 'integer'],
            'description' => 'Раздел, на который ссылается новая ссылка (link=1): id или путь от корня.',
        ],
        'direction' => [
            'type' => 'string', 'enum' => ['up', 'down'],
            'description' => 'Куда двигать раздел: вверх или вниз по списку соседей.',
        ],
        'link' => ['type' => 'integer', 'description' => '1 - создать ссылку на раздел target, а не новый раздел.'],
        'subs' => ['type' => 'integer', 'description' => '1 - копировать вместе с подразделами.'],
        'materials' => ['type' => 'integer', 'description' => '1 - копировать материалы раздела; сам раздел при этом не переносят.'],
        'hidden' => [
            'type' => 'integer', 'enum' => [0, 1],
            'description' => '1 - скрыть раздел, 0 - показать. В списке разделов: 1 оставляет только скрытые, 0 - только видимые.',
        ],
        'detailed' => [
            'type' => 'integer', 'enum' => [0, 1],
            'description' => '1 - добавить к разделам число материалов, черновиков и подразделов и их поля.',
        ],
        'name' => ['type' => 'string', 'description' => 'Заголовок: имя раздела или название материала.'],
        'alias' => ['type' => 'string', 'description' => 'Часть адреса: латиницей, без слэшей. На одном уровне дерева имя свободно.'],
        'typ' => [
            'type' => ['string', 'integer'],
            'description' => 'Тип материалов раздела: alias из GET /api/structure или его номер.',
        ],
        'type' => [
            'type' => ['string', 'integer'],
            'description' => 'Тип материалов: alias из GET /api/structure или его номер. По умолчанию materials.',
        ],
        'template' => ['type' => 'string', 'description' => 'Шаблон раздела из каталога темы, например "news.php". Пусто - наследовать у родителя.'],
        'autoalias' => ['type' => 'integer', 'description' => '1 - включать автоалиас материалов раздела, как в форме back office.'],
        'autoalias_type' => [
            'type' => 'integer', 'enum' => [1, 2, 3],
            'description' => 'Способ автоалиаса: 1 - из названия, 2 - транслитерацией, 3 - по номеру материала.',
        ],
        'fields' => [
            'type' => 'object',
            'description' => 'Видимость полей материалов в разделе. Правит администратор - запрос на запись получит 422.',
        ],
        'publish' => ['type' => 'integer', 'description' => '1 - опубликовать материал, 0 - снять с публикации. В create по умолчанию 1.'],
        'text' => ['type' => 'string', 'description' => 'Основной текст материала: HTML.'],
        'short' => ['type' => 'string', 'description' => 'Краткое описание материала: до 1000 символов, его ставят вместо текста в списках.'],
        'pic' => ['type' => 'string', 'description' => 'Картинка материала: путь к файлу на сайте. Пусто - картинки нет.'],
        'meta_title' => ['type' => 'string', 'description' => 'Тег title страницы материала.'],
        'meta_keywords' => ['type' => 'string', 'description' => 'Тег keywords страницы материала.'],
        'meta_description' => ['type' => 'string', 'description' => 'Тег description страницы материала.'],
        'page' => ['type' => 'integer', 'description' => 'Страница списка, начиная с 1.'],
        'items_per_page' => ['type' => 'integer', 'description' => 'Сколько строк отдать за раз: у материалов не больше 200, у таблиц ядра - 1000.'],
        'order' => ['type' => 'string', 'description' => 'Поле, по которому сортируют список. По умолчанию - порядок из раздела.'],
        'sort' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'description' => 'Порядок сортировки: по возрастанию или по убыванию.'],
        'subfolders' => ['type' => 'integer', 'description' => '1 - собрать материалы раздела и всех его подразделов.'],
        'preview' => ['type' => 'integer', 'description' => '1 - отдать черновики: их не видно на сайте, но видно по ссылке предпросмотра.'],
        'q' => [
            'type' => 'string',
            'description' => 'Подстрока в названии, alias, кратком описании или тексте материала. '
                . 'Регистр не важен, список остаётся постраничным: total считает найденное.',
        ],
        'dry_run' => [
            'type' => 'integer',
            'description' => '1 - показать, что изменится, и ничего не писать. Ответ тот же, что у записи, кроме самого изменения.',
        ],
        'entity' => [
            'type' => 'string',
            'description' => 'Имя объекта из адреса: таблица ядра в нижнем регистре, например "materials" или "dir_data". Класс для неё ядро генерирует из схемы БД.',
        ],
    ];

    /**
     * Коды ответов, общие для закрытых действий: код => пример из живого снятия.
     *
     * У 429 и 500 примера нет: их не вызывают нарочно, поэтому остаётся схема.
     *
     * @var array<string,string|null>
     */
    private const PROTECTED_ERRORS = [
        'unauthorized' => 'get-catalog-without-token',
        'forbidden' => 'get-entity-admin-only',
        'notFound' => 'get-catalog-get-404',
        'fieldErrors' => 'post-catalog-create-occupied-alias',
        'tooOften' => null,
        'serverError' => null,
    ];

    /**
     * Схема удачного ответа операции: [обычный ответ, ответ dry_run].
     *
     * @var array<string,array{0:string,1:?string}>
     */
    private const SHAPES = [
        'apiRoot' => ['Ping', null],
        'getToken' => ['TokenResponse', null],
        'userAuth' => ['UserAuthResponse', null],
        'spec' => ['SpecText', null],
        'structure' => ['Structure', null],
        'structureTypes' => ['StructureTypes', null],
        'structureCatalogs' => ['StructureCatalogs', null],
        'structureDownload' => ['Structure', null],
        'catalogList' => ['CatalogListResponse', null],
        'catalogListAlias' => ['CatalogListResponse', null],
        'catalogGet' => ['CatalogGetResponse', null],
        'catalogCreate' => ['SectionResponse', 'CatalogCreateDryRun'],
        'catalogUpdate' => ['SectionResponse', 'SectionChangesDryRun'],
        'catalogMove' => ['SectionResponse', 'SectionChangesDryRun'],
        'catalogOrder' => ['SectionOrderResponse', 'SectionOrderDryRun'],
        'catalogCopy' => ['SectionResponse', 'CatalogCopyDryRun'],
        'catalogDelete' => ['SectionDeleteResponse', 'SectionDeleteDryRun'],
        'materialList' => ['MaterialListResponse', null],
        'materialListAlias' => ['MaterialListResponse', null],
        'materialGet' => ['MaterialGetResponse', null],
        'materialCreate' => ['MaterialResponse', 'MaterialCreateDryRun'],
        'materialUpdate' => ['MaterialResponse', 'MaterialDryRun'],
        'materialMove' => ['MaterialResponse', 'MaterialDryRun'],
        'materialPublish' => ['MaterialResponse', 'MaterialDryRun'],
        'materialCopy' => ['MaterialResponse', 'MaterialCopyDryRun'],
        'materialDelete' => ['MaterialDeleteResponse', 'MaterialDeleteDryRun'],
        'entityList' => ['EntityResponse', null],
        'entityListAlias' => ['EntityResponse', null],
    ];

    /** Имя общего ответа в components.responses: ключ ошибки => имя */
    private const ERROR_REF = [
        'unauthorized' => 'UnauthorizedResponse',
        'forbidden' => 'ForbiddenResponse',
        'notFound' => 'NotFoundResponse',
        'fieldErrors' => 'InvalidValuesResponse',
        'tooOften' => 'TooManyRequestsResponse',
        'serverError' => 'ServerErrorResponse',
    ];

    /** Тексты общих ответов об ошибке */
    private const ERRORS = [
        'unauthorized' => [401, 'Токена нет, он просрочен или подписан другим ключом.'],
        'forbidden' => [403, 'У пользователя токена нет нужных прав: на вход в back office, на группу API или на раздел.'],
        'notFound' => [404, 'Объект не найден: нет такого раздела, материала или таблицы.'],
        'fieldErrors' => [422, 'Значения полей не прошли проверку ядром. В errors - сообщение по имени параметра.'],
        'tooOften' => [429, 'Слишком много запросов с этого адреса: срабатывает ограничение api_rate_limit или лимит входов.'],
        'serverError' => [500, 'Сбой сайта: исключение ядра, которое не относится к ошибкам значений.'],
    ];

    /** Примеры, снятые с живого сайта */
    private array $examples = [];

    /** Тексты из docblock'ов контроллеров: "Catalog::createAction" => текст */
    private array $actions = [];

    public function __construct(private string $repo)
    {
        $this->examples = self::loadExamples(self::examplesDir($repo));
        $this->actions = self::actions($repo);
    }

    /** Каталог с записанными примерами. */
    public static function examplesDir(string $repo): string
    {
        return $repo . '/dev/spec-examples';
    }

    /**
     * Версия ядра из cms/include/common.php: без подключения сайта файл одинаков
     * на любой машине.
     */
    public static function version(string $repo): string
    {
        $src = (string)file_get_contents($repo . '/cms/include/common.php');

        if (!preg_match("~define\(\s*'VERSION'\s*,\s*'([^']+)'\s*\)~", $src, $m)) {
            throw new \RuntimeException('Не нашёл VERSION в cms/include/common.php');
        }

        return $m[1];
    }

    /**
     * Читает пары запрос/ответ из dev/spec-examples.
     *
     * @return array<string,array>
     */
    public static function loadExamples(string $dir): array
    {
        if (!is_dir($dir)) {
            throw new \RuntimeException("Нет каталога примеров {$dir}: снимите их командой sh dev/dev.sh spec-capture");
        }

        $files = glob($dir . '/*.json') ?: [];
        sort($files);

        $examples = [];
        foreach ($files as $file) {
            $raw = (string)file_get_contents($file);
            $data = json_decode($raw, true);
            // тело запроса и ответа декодируют ещё раз объектами: только так пустой список
            // отличается от пустой карты, и YAML печатает их по-разному
            $objects = json_decode($raw);

            if (!is_array($data) || !isset($data['request']['method'], $data['response']['status'])) {
                throw new \RuntimeException('Пример ' . basename($file) . ' неполный');
            }

            if (isset($objects->request->body)) {
                $data['request']['body'] = $objects->request->body;
            }

            if (isset($objects->response->body)) {
                $data['response']['body'] = $objects->response->body;
            }

            $examples[basename($file, '.json')] = $data;
        }

        return $examples;
    }

    /**
     * Тексты операций из docblock'ов контроллеров API.
     *
     * Классы читают файлами: генератору не нужны ни автозагрузка сайта, ни подключение
     * Laminas, поэтому openapi.yaml получают и в контейнере, и вне его.
     *
     * @return array<string,array{summary:string,description:string}>
     */
    public static function actions(string $repo): array
    {
        $out = [];

        // AbstractController держит выдачу токена - действие наследуют все контроллеры
        foreach (array_merge(array_keys(self::CONTROLLERS), ['Abstract']) as $short) {
            $file = $repo . '/' . self::CLASSES . '/' . $short . 'Controller.php';
            $src = (string)file_get_contents($file);

            if (!preg_match_all(
                '~(/\*\*(?:(?!\*/).)*?\*/)\s*public\s+function\s+(\w+)\s*\(~s',
                $src,
                $blocks,
                PREG_SET_ORDER
            )) {
                continue;
            }

            foreach ($blocks as [$all, $doc, $method]) {
                $text = self::docblock($doc);

                if ($text === null) {
                    continue;
                }

                $out[$short . '::' . $method] = $text;
            }
        }

        return $out;
    }

    /**
     * Разбирает docblock метода: первая строка - summary, остальные - description.
     *
     * @return array{summary:string,description:string}|null
     */
    private static function docblock(string $doc): ?array
    {
        $lines = preg_split('/\R/u', $doc) ?: [];
        $text = [];

        foreach ($lines as $line) {
            $line = trim($line);
            $line = preg_replace('~^(/\*\*|\*/|\*)\s?~', '', $line);

            if ($line === '' || str_starts_with((string)$line, '@') || $line === '/' || $line === '*') {
                if (str_starts_with((string)$line, '@')) {
                    break;
                }
                $text[] = '';
                continue;
            }

            $text[] = trim((string)$line);
        }

        // первую строку docblock занимают "GET /api/catalog?..." - адрес в описание не нужен
        $summary = '';
        foreach ($text as $i => $line) {
            if ($line === '') {
                continue;
            }
            $summary = preg_replace('/^(GET|POST|PUT|PATCH|DELETE)\s.*?\s+-\s+/u', '', $line) ?? $line;
            $summary = mb_strtoupper(mb_substr($summary, 0, 1)) . mb_substr($summary, 1);
            unset($text[$i]);
            break;
        }

        $description = trim(implode("\n", array_filter($text, static fn($l) => $l !== '')), "\n");

        if ($summary === '') {
            return null;
        }

        return ['summary' => $summary, 'description' => $description ?: ''];
    }

    /* --------------------------------------------------------------- документ */

    /**
     * Готовый документ OpenAPI 3.1.
     *
     * @return array<string,mixed>
     */
    public function document(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => $this->info(),
            'servers' => [
                ['url' => '/', 'description' => 'Текущий сайт: адрес берут из строки браузера или из настройки сервера.'],
            ],
            'tags' => array_values(array_map(
                static fn(array $tag): array => ['name' => $tag[0], 'description' => $tag[2]],
                self::TAGS
            )),
            'paths' => $this->paths(),
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'bearerFormat' => 'JWT',
                        'description' => 'Токен выдают POST /api/getToken. Подпись проверяют ключом api_jwt_key, '
                            . 'срок действия задан api_jwt_lifetime.',
                    ],
                ],
                'schemas' => $this->schemas(),
                'responses' => $this->responses(),
                'examples' => $this->exampleObjects(),
            ],
        ];
    }

    /**
     * Шапка описания: версия ядра и как пользоваться API.
     */
    private function info(): array
    {
        return [
            'title' => 'Fastsite CMS 3 REST API',
            'version' => Spec::version($this->repo),
            'description' => "Все адреса начинаются с /api. Запрос принимает токен пользователя back office\n"
                . "в заголовке Authorization: Bearer <токен>; токен выдают POST /api/getToken.\n\n"
                . "Успешный ответ всегда содержит success:true, ошибочный - success:false и error.message.\n"
                . "Значения, которые ядро отвергло, приходят кодом 422 и картой errors по именам параметров.\n\n"
                . "Записывающие действия принимают dry_run:1 - ответ описывает изменение и ничего не пишет.\n"
                . "Раздел и материал отвечают своими адресами и preview_url, чтобы результат можно было открыть.\n\n"
                . "Примеры запросов и ответов сняты с живого сайта скриптом dev/spec-capture.php; расхождение\n"
                . "с кодом ловит tests/Smoke/ApiSpecTest.php.",
            'externalDocs' => [
                'url' => 'https://cetera-labs.github.io/fastsite-cms/docs/developer-guide/api/',
                'description' => 'Как эти адреса описаны в руководстве разработчика',
            ],
        ];
    }

    /**
     * Раздел paths: операции, сгруппированные по адресу.
     *
     * @return array<string,array<string,mixed>>
     */
    private function paths(): array
    {
        $paths = [];

        foreach (self::ENDPOINTS as $id => $spec) {
            $paths[$spec['path']][$spec['method']] = $this->operation($id, $spec);
        }

        // адреса по алфавиту: файл не меняется от порядка таблицы операций
        ksort($paths);

        return $paths;
    }

    /**
     * Одна операция: текст из кода, параметры, тело запроса и ответы.
     *
     * @param array<string,mixed> $spec
     * @return array<string,mixed>
     */
    private function operation(string $id, array $spec): array
    {
        $text = $spec['action'] ?? null ? ($this->actions[$spec['action']] ?? null) : null;

        if (($spec['action'] ?? null) && $text === null) {
            throw new \RuntimeException("Действие {$spec['action']} не описано в docblock - добавьте первую строку с текстом");
        }

        $ok = self::SHAPES[$id] ?? null;

        if ($ok === null) {
            throw new \RuntimeException("Операция {$id} без схемы удачного ответа: добавьте её в SHAPES");
        }

        $op = [
            'operationId' => $id,
            'tags' => [$spec['tag']],
            'summary' => $spec['summary'] ?? $text['summary'],
        ];

        if (!empty($spec['x-action'])) {
            $op['x-action'] = $spec['x-action'];
        } else {
            $op['x-action'] = $spec['action'];
        }

        $description = $spec['description'] ?? $text['description'] ?? '';
        if ($description !== '') {
            $op['description'] = $description;
        }

        if (empty($spec['public'])) {
            $op['security'] = [['bearerAuth' => (object)[]]];
        }

        $parameters = $this->parameters($id, $spec);
        if ($parameters) {
            $op['parameters'] = $parameters;
        }

        $body = $this->requestBody($id, $spec);
        if ($body) {
            $op['requestBody'] = $body;
        }

        $op['responses'] = $this->operationResponses($id, $spec, $ok);

        return $op;
    }

    /**
     * Параметры операции: части адреса и строка запроса.
     *
     * @param array<string,mixed> $spec
     * @return array<int,array<string,mixed>>
     */
    private function parameters(string $id, array $spec): array
    {
        $out = [];

        foreach ($spec['query'] ?? [] as $name) {
            $schema = self::param($name);
            $where = str_contains($spec['path'], '{' . $name . '}') ? 'path' : 'query';

            $entry = ['name' => $name, 'in' => $where];

            if (isset($schema['description'])) {
                $entry['description'] = $schema['description'];
                unset($schema['description']);
            }

            if ($where === 'path' || in_array($name, $spec['required'] ?? [], true)) {
                $entry['required'] = true;
            }

            $entry['schema'] = $schema;

            $example = $this->requestValue($id, $name);
            if ($example !== null) {
                $entry['example'] = $example;
            }

            $out[] = $entry;
        }

        return $out;
    }

    /**
     * Тело запроса для записывающих действий.
     *
     * @param array<string,mixed> $spec
     * @return array<string,mixed>
     */
    private function requestBody(string $id, array $spec): array
    {
        $names = $spec['body'] ?? [];

        if (!$names) {
            return [];
        }

        $props = [];
        foreach ($names as $name) {
            $props[$name] = self::param($name);
        }

        // у create и update остальные ключи - поля материала или раздела из GET /api/structure
        $closed = !in_array($id, ['materialCreate', 'materialUpdate', 'catalogCreate', 'catalogUpdate'], true);

        $schema = [
            'type' => 'object',
            'properties' => $props,
            'required' => $spec['required'] ?? [],
            'additionalProperties' => !$closed,
        ];

        if (!$closed) {
            $schema['additionalProperties'] = [
                'description' => 'Остальные ключи - поля материала или раздела: их имена и типы описаны '
                    . 'в GET /api/structure.',
            ];
        }

        $example = $this->examples[$spec['ok']]['request']['body'] ?? null;

        return [
            'required' => true,
            'content' => [
                'application/json' => array_filter([
                    'schema' => $schema,
                    'example' => $example,
                ], static fn($v) => $v !== null),
            ],
        ];
    }

    /**
     * Значение параметра из записанного запроса - для example у параметра.
     */
    private function requestValue(string $id, string $name): mixed
    {
        $example = $this->examples[self::ENDPOINTS[$id]['ok'] ?? ''] ?? null;

        if (!$example) {
            return null;
        }

        $body = (array)($example['request']['body'] ?? []);

        return $example['request']['query'][$name] ?? $body[$name] ?? null;
    }

    /**
     * Ответы операции: удачный, dry_run и ошибки.
     *
     * @param array{0:string,1:?string} $ok
     * @param array<string,mixed> $spec
     * @return array<string,mixed>
     */
    private function operationResponses(string $id, array $spec, array $ok): array
    {
        $codes = ['200' => $this->successResponse($id, $spec, $ok)];

        // примеры ошибок: код берут из записанного ответа
        $specific = [];
        foreach ($spec['bad'] ?? [] as $example) {
            $status = (string)$this->examples[$example]['response']['status'];
            $specific[$status][] = $example;
        }

        $generic = $spec['errors'] ?? array_keys(self::PROTECTED_ERRORS);

        foreach ($generic as $key) {
            $status = (string)self::ERRORS[$key][0];

            if (isset($specific[$status])) {
                $codes[$status] = $this->errorResponse($key, array_merge(
                    [self::PROTECTED_ERRORS[$key]],
                    $specific[$status]
                ));
                unset($specific[$status]);
                continue;
            }

            $codes[$status] = ['$ref' => '#/components/responses/' . self::ERROR_REF[$key]];
        }

        foreach ($specific as $status => $examples) {
            // код, которого нет среди общих: например 422 у delete без параметра id
            $codes[$status] = $this->errorResponse($this->errorKey((int)$status), $examples);
        }

        ksort($codes, SORT_NUMERIC);

        return $codes;
    }

    /**
     * Ответ с примером ошибки, снятым с живого сайта.
     *
     * @param array<int,string|null> $examples
     * @return array<string,mixed>
     */
    private function errorResponse(string $key, array $examples): array
    {
        $schema = $key === 'fieldErrors' ? 'FieldError' : 'Error';

        $content = ['schema' => ['$ref' => '#/components/schemas/' . $schema]];

        foreach (array_unique($examples) as $example) {
            if ($example === null || !isset($this->examples[$example])) {
                continue;
            }
            $content['examples'][$this->exampleKey($example)]['$ref'] = '#/components/examples/' . $example;
        }

        return [
            'description' => self::ERRORS[$key][1],
            'content' => ['application/json' => $content],
        ];
    }

    /**
     * Общая ошибка по коду ответа: её используют действия без своего примера.
     */
    private function errorKey(int $status): string
    {
        foreach (self::ERRORS as $key => [$code, $text]) {
            if ($code === $status) {
                return $key;
            }
        }

        throw new \RuntimeException("Не знаю ошибку {$status}: добавьте её в ERRORS");
    }

    /**
     * Удачный ответ: одна схема для записей с dry_run, две - не нужны.
     *
     * @param array{0:string,1:?string} $ok
     * @param array<string,mixed> $spec
     * @return array<string,mixed>
     */
    private function successResponse(string $id, array $spec, array $ok): array
    {
        [$schema, $dry] = $ok;

        $ref = ['$ref' => '#/components/schemas/' . $schema];

        $content = ['schema' => $dry === null ? $ref : [
            'oneOf' => [
                $ref,
                ['$ref' => '#/components/schemas/' . $dry],
            ],
        ]];

        $used = array_merge([$spec['ok'] ?? ''], array_values($spec['extra'] ?? []));

        foreach ($used as $example) {
            if ($example !== '' && isset($this->examples[$example])) {
                $content['examples'][$this->exampleKey($example)]['$ref'] = '#/components/examples/' . $example;
            }
        }

        $response = ['description' => $dry === null ? 'Запрос выполнен' : 'Запрос выполнен или показан результат dry_run'];

        if (($spec['media'] ?? '') === 'text/yaml') {
            // это описание: его отдают текстом, а не JSON
            return [
                'description' => 'Файл openapi.yaml целиком',
                'content' => [
                    'text/yaml' => ['schema' => ['type' => 'string', 'description' => 'Документ OpenAPI 3.1.']],
                ],
            ];
        }

        if (in_array($id, ['structureDownload'], true)) {
            $content = ['schema' => $ref];
            $response['headers'] = [
                'Content-Disposition' => [
                    'description' => 'attachment; filename="site-schema.json"',
                    'schema' => ['type' => 'string'],
                ],
            ];
        }

        $response['content']['application/json'] = $content;

        return $response;
    }

    /**
     * Имя примера в схеме: по файлу, но в стиле camelCase - так их читают генераторы клиентов.
     */
    private function exampleKey(string $name): string
    {
        $parts = explode('-', $name);
        $first = (string)array_shift($parts);

        return $first . implode('', array_map(
            static fn(string $part): string => ucfirst($part),
            $parts
        ));
    }

    /**
     * Схема параметра из таблицы PARAMS.
     */
    private static function param(string $name): array
    {
        if (!isset(self::PARAMS[$name])) {
            throw new \RuntimeException("Параметр '{$name}' не описан в PARAMS");
        }

        return self::PARAMS[$name];
    }

    /**
     * Готовое содержимое openapi.yaml.
     */
    public function yaml(): string
    {
        return self::dump($this->document());
    }

    /* ---------------------------------------------------------------- построители */

    /** строка */
    private static function str(string $desc, mixed $type = 'string'): array
    {
        return ['type' => $type, 'description' => $desc];
    }

    /** число */
    private static function int(string $desc, mixed $type = 'integer'): array
    {
        return ['type' => $type, 'description' => $desc];
    }

    /** да или нет */
    private static function bool(string $desc): array
    {
        return ['type' => 'boolean', 'description' => $desc];
    }

    /** ссылка на схему из components.schemas */
    private static function ref(string $name, string $desc = ''): array
    {
        return array_filter([
            '$ref' => '#/components/schemas/' . $name,
            'description' => $desc,
        ], static fn($v) => $v !== '');
    }

    /** ссылка, которой может не быть */
    private static function maybeRef(string $name, string $desc = ''): array
    {
        return self::oneOf([self::ref($name), ['type' => 'null']], $desc);
    }

    /** список одинаковых значений */
    private static function listOf(string $name, string $desc): array
    {
        return ['type' => 'array', 'description' => $desc, 'items' => self::ref($name)];
    }

    /** объект с известным набором ключей: лишних ключей у него нет */
    private static function obj(array $props, ?array $required = null): array
    {
        return [
            'type' => 'object',
            'properties' => $props,
            'required' => $required ?? array_keys($props),
            'additionalProperties' => false,
        ];
    }

    /** объект, набор ключей которого задаёт не код, а данные сайта */
    private static function open(array $props = [], array $required = [], string $desc = ''): array
    {
        return array_filter([
            'type' => 'object',
            'description' => $desc,
            'properties' => $props ?: null,
            'required' => $required ?: null,
            'additionalProperties' => true,
        ], static fn($v) => $v !== null && $v !== '');
    }

    /** значение подходит под одну из схем */
    private static function oneOf(array $variants, string $desc = ''): array
    {
        return array_filter([
            'oneOf' => $variants,
            'description' => $desc,
        ], static fn($v) => $v !== '' && $v !== null);
    }

    /* ------------------------------------------------------------------- схемы */

    /**
     * Схемы частей ответа: разделы, материалы, ошибки и схема сайта.
     *
     * @return array<string,array<string,mixed>>
     */
    public function schemas(): array
    {
        return [
            'Catalog' => self::obj([
                'id' => self::int('Номер раздела в дереве сайта.'),
                'alias' => self::str('Часть адреса раздела.'),
                'name' => self::str('Название раздела.'),
                'url' => self::str('Адрес раздела от корня сайта: "/news/".'),
                'full_url' => self::str('Полный адрес раздела вместе с доменом сервера.'),
                'tree_path' => self::str('Путь узла дерева: "/root/item-1-2" - по нему видно место раздела.'),
                'material_type' => self::str('Тип материалов раздела: alias из GET /api/structure.', ['string', 'null']),
                'preview_url' => self::str('Ссылка предпросмотра раздела: на ней видны и скрытые материалы.', ['string', 'null']),
                'parent' => self::maybeRef('Catalog', 'Родительский раздел; под корнем сайта - null.'),
            ]),

            'Section' => self::obj(self::sectionProps(), self::needles(self::sectionProps(), ['link_of'])),

            'SectionFull' => self::obj(self::sectionFullProps(), self::needles(self::sectionFullProps(), ['link_of', 'subsections', 'materials', 'drafts'])),

            'SectionDetailed' => self::obj($detailed = array_merge(self::sectionFullProps(), [
                'children' => [
                    'type' => 'array',
                    'description' => 'Подразделы раздела в его порядке, без тех, на которые нет права.',
                    'items' => self::ref('Section'),
                ],
            ]), self::needles($detailed, ['link_of', 'subsections', 'materials', 'drafts'])),

            'SectionOrdered' => self::obj($ordered = array_merge(self::sectionProps(), [
                'neighbours' => [
                    'type' => 'array',
                    'description' => 'Соседи передвинутого раздела: их порядковые номера поменялись местами.',
                    'items' => self::ref('Neighbour'),
                ],
            ]), self::needles($ordered, ['link_of'])),

            'SectionSummary' => self::obj([
                'id' => self::int('Номер раздела.'),
                'name' => self::str('Название раздела.'),
                'alias' => self::str('Часть адреса раздела.'),
                'url' => self::str('Адрес раздела от корня сайта.'),
                'is_link' => self::bool('Раздел ссылается на другой раздел.'),
                'materials' => self::int('Сколько в разделе материалов.'),
                'drafts' => self::int('Сколько в разделе черновиков.'),
                'subsections' => self::int('Сколько у раздела подразделов.'),
            ]),

            'Neighbour' => self::obj([
                'id' => self::int('Номер раздела.'),
                'name' => self::str('Название раздела.'),
                'tag' => self::int('Порядковый номер раздела.'),
                'hidden' => self::int('Скрыт ли раздел: 0 или 1.', 'integer'),
            ]),

            'Material' => self::obj(self::materialProps()),

            'MaterialFull' => self::obj(array_merge(
                self::materialProps(),
                ['fields' => self::ref('FieldValues', 'Значения полей материала: все поля типа из GET /api/structure.')]
            )),

            'FieldValues' => self::open([], [], 'Значения полей. Набор полей задаёт тип материалов: GET /api/structure.'),

            'Change' => self::obj([
                'field' => self::str('Имя поля или параметра, который меняют.'),
                'title' => self::str('Название поля, как его видит пользователь back office.'),
                'from' => self::str('Что было.', ['string', 'integer', 'null']),
                'to' => self::str('Что станет.', ['string', 'integer', 'null']),
            ]),

            'WillCreate' => self::obj([
                'name' => self::str('Название нового раздела.'),
                'alias' => self::str('Адрес новой части.'),
                'typ' => self::int('Номер типа материалов раздела.', ['integer', 'null']),
                'link' => self::int('1 - раздел будет ссылкой.'),
                'autoalias' => self::int('1 - автоалиас включён.'),
                'server' => self::int('1 - раздел стал бы сервером сайта; запрос это отвергает.'),
                'link_of' => self::maybeRef('Catalog', 'Раздел, на который будет ссылаться ссылка.'),
            ], ['name', 'alias']),

            'WillCopy' => self::obj([
                'id' => self::int('Номер раздела, который копируют.'),
                'name' => self::str('Название раздела.'),
                'alias' => self::str('Часть адреса раздела: копия получит свободное имя.'),
                'url' => self::str('Адрес раздела от корня сайта.'),
                'is_link' => self::bool('Раздел ссылается на другой раздел.'),
                'materials' => self::int('Сколько в разделе материалов.'),
                'drafts' => self::int('Сколько в разделе черновиков.'),
                'subsections' => self::int('Сколько у раздела подразделов.'),
                'into' => self::ref('Catalog', 'Раздел, куда ставят копию.'),
                'with_subsections' => self::bool('Копировать ли подразделы.'),
                'with_materials' => self::bool('Копировать ли материалы.'),
            ]),

            'TokenData' => self::obj([
                'token' => self::str('JWT: его ставят в заголовок Authorization: Bearer <токен>.'),
                'token_id' => self::str('Короткая метка токена: по ней в журнале находят правки агента.'),
                'expires_in' => self::int('Сколько секунд токен действителен: задаёт настройка api_jwt_lifetime.'),
            ]),

            'BoUser' => self::obj([
                'id' => self::int('Номер пользователя.'),
                'name' => self::str('Имя пользователя.'),
                'permissions' => self::obj([
                    'admin' => self::bool('Пользователь - администратор сайта.'),
                    'adminRootCat' => self::bool('Разрешено править структуру разделов.'),
                    'backOffice' => self::bool('Есть доступ в back office.'),
                ]),
            ]),

            'Error' => self::obj([
                'success' => self::bool('false - запрос не выполнен.'),
                'error' => self::obj(['message' => self::str('Причина отказа человеческим языком.')]),
            ]),

            'FieldError' => self::obj([
                'success' => self::bool('false - значения не прошли проверку.'),
                'errors' => self::open([], [], 'Сообщение по имени параметра: правьте то поле, которое назвали.'),
                'error' => self::obj(['message' => self::str('Общая причина отказа.')]),
            ], ['success', 'error']),

            'Server' => self::obj([
                'id' => self::int('Номер сервера сайта.'),
                'alias' => self::str('Alias сервера - первый уровень адреса.'),
                'name' => self::str('Название сервера.'),
                'default' => self::bool('Сервер отдаёт сайт по умолчанию: ключа нет, если сервер другой.'),
                'domains' => ['type' => 'array', 'description' => 'Дополнительные домены сервера.', 'items' => ['type' => 'string']],
                'theme' => self::str('Тема сайта, привязанная к серверу.'),
                'templateDir' => self::str('Каталог шаблонов: "themes/default".'),
            ], ['id', 'alias', 'name']),

            'MaterialType' => self::obj([
                'id' => self::int('Номер типа материалов.'),
                'alias' => self::str('Alias типа: его пишут параметром type.'),
                'table' => self::str('Таблица, где лежат материалы типа.'),
                'title' => self::str('Название типа.'),
                'system' => self::bool('Тип создан ядром, удалить его нельзя.'),
                'adminOnly' => self::bool('Тип доступен только администратору: разделы и учётные записи.'),
                'class' => self::str('Класс материала, например "\Cetera\Material".'),
                'usedInCatalogs' => ['type' => 'array', 'description' => 'Номера разделов, где используют этот тип.', 'items' => ['type' => 'integer']],
                'fields' => self::listOf('Field', 'Поля типа в том же порядке, что и в форме редактирования.'),
            ], ['id', 'alias', 'table', 'class', 'fields']),

            'Field' => self::obj([
                'name' => self::str('Имя поля: его присылают в запросе на запись.'),
                'title' => self::str('Название поля в форме. У поля без описания ключа нет.'),
                'kind' => self::str('Вид поля: text, integer, enum, link и другие.'),
                'typeId' => self::int('Номер вида поля в справочнике ядра.'),
                'sort' => self::int('Порядок поля в форме.'),
                'storage' => self::str('Где лежит значение: "column" или "link_table".'),
                'input' => self::str('Как передавать значение: string, int, array и так далее.'),
                'visible' => self::bool('Поле видно в форме раздела.'),
                'writable' => self::bool('Поле можно писать через API.'),
                'service' => self::bool('Поле ведёт ядро: дата, тип публикации, раздел, автор.'),
                'adminOnly' => self::bool('Поле доступно только администратору.'),
                'system' => self::bool('Поле создано ядром, переименовать нельзя.'),
                'required' => self::bool('Поле обязательно для записи.'),
                'editor' => self::str('Редактор поля из cms/include/field_editors.php.'),
                'page' => self::str('Страница формы редактирования, где лежит поле: например "SEO".'),
                'default' => self::str('Значение по умолчанию.', ['string', 'integer']),
                'maxLength' => self::int('Сколько символов помещается в поле текстового вида.', 'integer'),
                'options' => ['type' => 'array', 'description' => 'Варианты поля "Выбор": писать можно только значение из них.', 'items' => ['type' => 'string']],
                'link' => self::ref('FieldLink', 'Для поля-ссылки: куда оно ведёт и где лежат связи.'),
            ], ['name', 'kind', 'typeId', 'sort', 'storage', 'input', 'visible', 'writable']),

            'FieldLink' => self::obj([
                'multiple' => self::bool('В поле несколько материалов, связи лежат в отдельной таблице.'),
                'column' => self::str('Колонка таблицы типа, если связи лежат в ней.'),
                'linkTable' => self::str('Таблица связей поля, если storage = link_table.'),
                'targetType' => self::str('Alias типа материалов, на который ссылается поле.'),
                'targetTypeId' => self::int('Номер типа материалов, на который ссылается поле.'),
                'targetCatalog' => self::obj([
                    'id' => self::int('Номер раздела-цели.'),
                    'alias' => self::str('Часть адреса раздела-цели.'),
                    'name' => self::str('Название раздела-цели.'),
                ]),
            ], ['multiple']),

            'CatalogNode' => self::obj([
                'id' => self::int('Номер раздела.'),
                'alias' => self::str('Часть адреса раздела.'),
                'name' => self::str('Название раздела.'),
                'url' => self::str('Адрес раздела от корня сайта.'),
                'level' => self::int('Глубина раздела в дереве: у сервера сайта - 0.'),
                'materialType' => self::str('Тип материалов раздела: alias из GET /api/structure.'),
                'template' => self::str('Шаблон, который раздел просит сам.'),
                'effectiveTemplate' => self::str('Шаблон, которым раздел отдаёт страницу, - свой или унаследованный.'),
                'hidden' => self::bool('Раздел скрыт на сайте: ключа нет, если раздел виден.'),
                'server' => self::bool('Раздел является сервером сайта.'),
                'linkOf' => self::int('Номер раздела, на который ссылается ссылка.', 'integer'),
                'inheritsFields' => self::bool('Раздел наследует видимость полей у родителя.'),
                'fieldOverrides' => self::listOf('FieldOverride', 'Поля, видимость которых раздел задал сам.'),
                'recursive' => self::bool('Раздел повторяется в дереве: ниже его подразделов нет.'),
                'children' => self::listOf('CatalogNode', 'Подразделы раздела.'),
            ], ['id', 'alias', 'name', 'url', 'level', 'children']),

            'FieldOverride' => self::obj([
                'field' => self::str('Имя поля.'),
                'effect' => ['enum' => ['hidden', 'shown'], 'description' => 'Поле скрыли или показали в этом разделе.'],
            ]),

            'SiteInfo' => self::obj([
                'cmsVersion' => self::str('Версия ядра сайта.', ['string', 'null']),
                'generated' => self::str('Дата и время сборки схемы, ISO 8601.'),
                'servers' => self::listOf('Server', 'Серверы сайта: под корнем дерева стоят они.'),
            ]),

            'EntityRow' => self::open(
                [],
                [],
                'Строка таблицы такой, какой её отдаёт Doctrine: колонки в camelCase, связи - объектами с id. '
                    . 'Набор ключей зависит от таблицы, её поля описывает GET /api/structure.'
            ),

            'SpecText' => self::str('Документ OpenAPI 3.1 текстом YAML.'),

            /* ------------------------------------------------------------ конверты ответов */

            'Ping' => self::obj([
                'response' => self::bool('Всегда true: данных у адреса нет, по нему проверяют, что маршруты /api живы.'),
            ]),

            'TokenResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'data' => self::ref('TokenData', 'Токен и срок его жизни.'),
            ], ['success', 'data']),

            'UserAuthResponse' => self::obj([
                'success' => self::bool('Логин и пароль подошли.'),
                'user_token' => self::str('Токен сеанса back office. Для запросов к API берут токен из POST /api/getToken.'),
                'user' => self::ref('BoUser', 'Пользователь и его права.'),
            ], ['success', 'user_token', 'user']),

            'Structure' => self::obj([
                'about' => self::str('Что описывает схема.'),
                'generatedBy' => self::str('Класс, который её собрал.'),
                'sources' => self::open([], [], 'Раздел схемы => класс ядра или файл, откуда его берут.'),
                'howToRead' => self::obj([
                    'materialTypes' => self::str('Как читать типы материалов.'),
                    'catalogs' => self::str('Как читать дерево разделов.'),
                    'writable' => self::str('Какие поля принимают запись.'),
                    'service' => self::str('Какие поля ведёт ядро.'),
                    'adminOnly' => self::str('Какие поля доступны только администратору.'),
                    'system' => self::str('Какие поля созданы ядром.'),
                    'storage' => self::str('Где лежат значения полей.'),
                    'link' => self::str('Как устроены поля-ссылки.'),
                    'input' => self::str('В каком виде присылать значение.'),
                    'options' => self::str('Какие значения принимает поле "Выбор".'),
                    'editor' => self::str('Какой редактор открывает поле в back office.'),
                    'fieldOverrides' => self::str('Как раздел меняет видимость полей.'),
                ]),
                'site' => self::ref('SiteInfo', 'Версия ядра, время сборки схемы и серверы сайта.'),
                'materialTypes' => self::listOf('MaterialType', 'Все типы материалов сайта с их полями.'),
                'catalogs' => self::listOf('CatalogNode', 'Дерево разделов от корня сайта.'),
            ]),

            'StructureTypes' => self::obj([
                'about' => self::str('Что описывает ответ и где полная схема.'),
                'materialTypes' => self::listOf('MaterialType', 'Типы материалов сайта с их полями.'),
            ]),

            'StructureCatalogs' => self::obj([
                'about' => self::str('Что описывает ответ и где полная схема.'),
                'catalogs' => self::listOf('CatalogNode', 'Дерево разделов от корня сайта.'),
            ]),

            'CatalogListResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'catalog' => self::ref('Catalog', 'Раздел, чьи подразделы перечисляют: без parent это корень сайта.'),
                'total' => self::int('Сколько разделов в ответе.'),
                'skipped' => self::int('Сколько разделов скрыли: на них нет права.'),
                'data' => self::listOf('Section', 'Подразделы в их порядке.'),
            ]),

            'CatalogGetResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'data' => self::ref('SectionDetailed', 'Раздел со значениями полей и списком подразделов.'),
            ], ['success', 'data']),

            'SectionResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'data' => self::ref('SectionFull', 'Раздел после изменения.'),
                'message' => self::str('Что сделали, человеческим языком.'),
            ], ['success', 'data']),

            'SectionOrderResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'data' => self::ref('SectionOrdered', 'Передвинутый раздел и его соседи.'),
                'message' => self::str('Что сделали, человеческим языком.'),
            ], ['success', 'data']),

            'SectionDeleteResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'deleted' => self::int('Номер удалённого раздела.'),
                'removed' => self::listOf('SectionSummary', 'Все разделы, которые ушли вместе с ним.'),
                'message' => self::str('Что сделали, человеческим языком.'),
            ]),

            'CatalogCreateDryRun' => self::obj([
                'success' => self::bool('Запрос выполнен, но ничего не записано.'),
                'dry_run' => self::bool('Всегда true: изменения только описаны.'),
                'parent' => self::ref('Catalog', 'Раздел, где создали бы подраздел.'),
                'will_create' => self::ref('WillCreate', 'Каким был бы новый раздел.'),
                'message' => self::str('Почему ничего не записано.'),
            ], ['success', 'dry_run', 'parent', 'will_create', 'message']),

            'SectionChangesDryRun' => self::obj([
                'success' => self::bool('Запрос выполнен, но ничего не записано.'),
                'dry_run' => self::bool('Всегда true: изменения только описаны.'),
                'data' => self::ref('SectionFull', 'Раздел до изменения.'),
                'changes' => self::listOf('Change', 'Что изменится: поле, его название, было и станет.'),
                'message' => self::str('Почему ничего не записано.'),
            ], ['success', 'dry_run', 'data', 'changes', 'message']),

            'SectionOrderDryRun' => self::obj([
                'success' => self::bool('Запрос выполнен, но ничего не записано.'),
                'dry_run' => self::bool('Всегда true: изменения только описаны.'),
                'data' => self::ref('Section', 'Раздел до изменения: соседям он ещё не изменился.'),
                'changes' => self::listOf('Change', 'Какие порядковые номера поменялись бы местами.'),
                'message' => self::str('Почему ничего не записано.'),
            ], ['success', 'dry_run', 'data', 'changes', 'message']),

            'CatalogCopyDryRun' => self::obj([
                'success' => self::bool('Запрос выполнен, но ничего не записано.'),
                'dry_run' => self::bool('Всегда true: изменения только описаны.'),
                'will_create' => self::ref('WillCopy', 'Какой была бы копия раздела.'),
                'message' => self::str('Почему ничего не записано.'),
            ], ['success', 'dry_run', 'will_create', 'message']),

            'SectionDeleteDryRun' => self::obj([
                'success' => self::bool('Запрос выполнен, но ничего не записано.'),
                'dry_run' => self::bool('Всегда true: изменения только описаны.'),
                'will_delete' => self::listOf('SectionSummary', 'Что ушло бы вместе с разделом.'),
                'message' => self::str('Почему ничего не записано.'),
            ], ['success', 'dry_run', 'will_delete', 'message']),

            'MaterialListResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'total' => self::int('Сколько материалов всего подходит под запрос.'),
                'page' => self::int('Какая страница списка отдана.'),
                'items_per_page' => self::int('Сколько строк на странице.'),
                'data' => self::listOf('Material', 'Материалы страницы.'),
            ]),

            'MaterialGetResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'data' => self::ref('MaterialFull', 'Материал со значениями полей.'),
            ], ['success', 'data']),

            'MaterialResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'data' => self::ref('MaterialFull', 'Материал после изменения.'),
                'message' => self::str('Что сделали, человеческим языком.'),
            ], ['success', 'data']),

            'MaterialDeleteResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'deleted' => self::int('Номер удалённого материала.'),
                'message' => self::str('Что сделали, человеческим языком.'),
            ]),

            'MaterialCreateDryRun' => self::obj([
                'success' => self::bool('Запрос выполнен, но ничего не записано.'),
                'dry_run' => self::bool('Всегда true: изменения только описаны.'),
                'catalog' => self::ref('Catalog', 'Раздел, где создали бы материал.'),
                'changes' => self::listOf('Change', 'Какие значения получились бы в полях.'),
                'message' => self::str('Почему ничего не записано.'),
            ], ['success', 'dry_run', 'catalog', 'changes', 'message']),

            'MaterialDryRun' => self::obj([
                'success' => self::bool('Запрос выполнен, но ничего не записано.'),
                'dry_run' => self::bool('Всегда true: изменения только описаны.'),
                'data' => self::ref('Material', 'Материал до изменения.'),
                'changes' => self::listOf('Change', 'Что изменится в полях.'),
                'message' => self::str('Почему ничего не записано.'),
            ], ['success', 'dry_run', 'data', 'changes', 'message']),

            'MaterialCopyDryRun' => self::obj([
                'success' => self::bool('Запрос выполнен, но ничего не записано.'),
                'dry_run' => self::bool('Всегда true: изменения только описаны.'),
                'data' => self::ref('Material', 'Материал, который копируют.'),
                'catalog' => self::ref('Catalog', 'Раздел, где появилась бы копия.'),
                'changes' => self::listOf('Change', 'Где окажется копия, под каким адресом и выйдет ли она на сайт.'),
                'message' => self::str('Почему ничего не записано.'),
            ], ['success', 'dry_run', 'data', 'catalog', 'changes', 'message']),

            'MaterialDeleteDryRun' => self::obj([
                'success' => self::bool('Запрос выполнен, но ничего не записано.'),
                'dry_run' => self::bool('Всегда true: изменения только описаны.'),
                'will_delete' => self::listOf('Material', 'Материал, который удалили бы.'),
                'message' => self::str('Почему ничего не записано.'),
            ], ['success', 'dry_run', 'will_delete', 'message']),

            'EntityResponse' => self::obj([
                'success' => self::bool('Запрос выполнен.'),
                'total' => self::int('Сколько строк в таблице.'),
                'data' => self::listOf('EntityRow', 'Строки таблицы на текущей странице.'),
            ]),
        ];
    }

    /**
     * Ключи раздела: их повторяют Section и SectionFull.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function sectionProps(): array
    {
        return [
            'id' => self::int('Номер раздела в дереве сайта.'),
            'alias' => self::str('Часть адреса раздела.'),
            'name' => self::str('Название раздела.'),
            'url' => self::str('Адрес раздела от корня сайта.'),
            'full_url' => self::str('Полный адрес раздела вместе с доменом сервера.'),
            'tree_path' => self::str('Путь узла дерева.'),
            'material_type' => self::str('Тип материалов раздела.', ['string', 'null']),
            'preview_url' => self::str('Ссылка предпросмотра раздела.', ['string', 'null']),
            'parent' => self::maybeRef('Catalog', 'Родительский раздел.'),
            'link_of' => self::maybeRef('Catalog', 'Раздел, на который ссылается ссылка.'),
            'template' => self::str('Шаблон раздела, если он задан.', ['string', 'null']),
            'hidden' => self::bool('Скрыт ли раздел на сайте.'),
            'is_server' => self::bool('Раздел является сервером сайта.'),
            'is_link' => self::bool('Раздел ссылается на другой раздел.'),
            'tag' => self::int('Порядковый номер раздела внутри родителя.'),
            'dat' => self::str('Дата создания раздела: "2026-01-15 10:20:30".', ['string', 'null']),
            'autoalias' => self::bool('Включён ли автоалиас материалов раздела.'),
            'autoalias_type' => self::int('Способ автоалиаса: 1 - из названия, 2 - транслитерацией, 3 - по номеру.', ['integer', 'null']),
            'inherits_permissions' => self::bool('Раздел наследует права родителя.'),
        ];
    }

    /**
     * Раздел со значениями полей и числом записей.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function sectionFullProps(): array
    {
        return array_merge(self::sectionProps(), [
            'subsections' => self::int('Сколько у раздела подразделов.'),
            'materials' => self::int('Сколько в разделе опубликованных материалов.'),
            'drafts' => self::int('Сколько в разделе черновиков.'),
            'fields' => self::ref('FieldValues', 'Значения полей раздела: мета-теги, картинка и поля из схемы типа.'),
        ]);
    }

    /**
     * Ключи материала: их повторяют Material и MaterialFull.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function materialProps(): array
    {
        return [
            'id' => self::int('Номер материала.'),
            'alias' => self::str('Часть адреса материала.'),
            'name' => self::str('Заголовок материала.'),
            'type' => self::str('Тип материалов: alias из GET /api/structure.', ['string', 'null']),
            'published' => self::bool('Опубликован ли материал на сайте.'),
            'url' => self::str('Адрес материала от корня сайта.', ['string', 'null']),
            'full_url' => self::str('Полный адрес материала вместе с доменом сервера.', ['string', 'null']),
            'preview_url' => self::str('Ссылка предпросмотра материала.', ['string', 'null']),
            'dat' => self::str('Дата материала.', ['string', 'null']),
            'dat_update' => self::str('Дата последней правки материала.', ['string', 'null']),
            'catalog' => self::maybeRef('Catalog', 'Раздел, в котором лежит материал: null, если материал вне дерева.'),
        ];
    }

    /**
     * Имена обязательных ключей объекта: ядро добавляет часть из них только в некоторых
     * случаях, поэтому их в required не ставят.
     *
     * @param array<string,mixed> $props
     * @param string[] $optional
     * @return string[]
     */
    private static function needles(array $props, array $optional): array
    {
        return array_values(array_diff(array_keys($props), $optional));
    }

    /* ------------------------------------------------------------- общие ответы */

    /**
     * Ответы, которые повторяют многие действия: токен, права, отсутствующий объект.
     *
     * @return array<string,array<string,mixed>>
     */
    public function responses(): array
    {
        $out = [];

        foreach (self::ERRORS as $key => [$status, $text]) {
            $schema = $key === 'fieldErrors' ? 'FieldError' : 'Error';
            $example = self::PROTECTED_ERRORS[$key] ?? null;

            $content = ['schema' => self::ref($schema)];

            if ($example !== null && isset($this->examples[$example])) {
                $content['examples'] = [
                    $this->exampleKey($example) => ['$ref' => '#/components/examples/' . $example],
                ];
            }

            $out[self::ERROR_REF[$key]] = [
                'description' => $text,
                'content' => ['application/json' => $content],
            ];
        }

        return $out;
    }

    /**
     * Примеры, которые схема вызывает по $ref: тело живого ответа целиком.
     *
     * @return array<string,array<string,mixed>>
     */
    public function exampleObjects(): array
    {
        $out = [];

        foreach ($this->referencedExamples() as $name) {
            $example = $this->examples[$name] ?? null;

            if ($example === null) {
                throw new \RuntimeException("Пример '{$name}' вызван в схеме, но не записан в dev/spec-examples");
            }

            $out[$name] = [
                'description' => $this->describeRequest($example),
                'value' => $example['response']['body'],
            ];
        }

        return $out;
    }

    /**
     * Как запросили пример: метод, адрес и был ли токен.
     *
     * @param array<string,mixed> $example
     */
    private function describeRequest(array $example): string
    {
        $request = $example['request'];
        $auth = $request['auth'] ?? false;

        return strtoupper((string)$request['method']) . ' ' . $request['path'] . ' '
            . ($auth === true ? '- с токеном' : ($auth === 'invalid' ? '- с неправильным токеном' : '- без токена'))
            . ', ответ ' . $example['response']['status'];
    }

    /**
     * Все имена примеров, которые попали в описание. Заодно проверяет, что каждый снятый
     * файл где-то применён: dev/spec-capture.php снимает их не для архива.
     *
     * @return string[]
     */
    public function referencedExamples(): array
    {
        $names = [];

        foreach (self::ENDPOINTS as $spec) {
            foreach (['ok', 'bad', 'extra'] as $field) {
                foreach ((array)($spec[$field] ?? []) as $name) {
                    if ($name !== null && $name !== '') {
                        $names[] = $name;
                    }
                }
            }
        }

        foreach (self::PROTECTED_ERRORS as $name) {
            if ($name !== null) {
                $names[] = $name;
            }
        }

        $names = array_values(array_unique($names));
        sort($names);

        $unused = array_diff(array_keys($this->examples), $names);
        if ($unused) {
            throw new \RuntimeException('Примеры не попали в описание: ' . implode(', ', $unused));
        }

        return $names;
    }

    /* --------------------------------------------------------------------- YAML */

    /**
     * Содержимое openapi.yaml.
     */
    public function build(): string
    {
        return $this->yaml();
    }

    /**
     * Печатает документ блоковым YAMLом: списки коротких scalars идут потоком, текст с
     * переводом строки - литеральным блоком.
     *
     * Ключи и значения не сортируют: порядок задаёт код выше, и он же держит файл
     * одинаковым между прогонами.
     *
     * Тела живых ответов приходят объектами stdClass, и только по этому эмиттер различает
     * пустую карту {} и пустой список [].
     *
     * @param array<string,mixed>|array<int,mixed>|\stdClass $data
     */
    private static function dump(mixed $data, int $indent = 0): string
    {
        $pad = str_repeat(' ', $indent);
        $out = '';

        if ($data instanceof \stdClass) {
            $data = get_object_vars($data);
        }

        $isList = array_is_list($data);

        foreach ($data as $key => $value) {
            $isStructure = is_array($value) || $value instanceof \stdClass;

            if ($isList) {
                if (self::flowable($value)) {
                    $out .= $pad . '- ' . self::dumpFlow($value, $indent + 2) . "\n";
                    continue;
                }

                if ($isStructure) {
                    if (self::blank($value)) {
                        $out .= $pad . '- ' . (self::isMap($value) ? "{}\n" : "[]\n");
                        continue;
                    }
                    $child = self::dump($value, $indent + 2);
                    $out .= $pad . '- ' . substr($child, $indent + 2);
                    continue;
                }

                $out .= $pad . '- ' . self::scalar($value, $indent + 2) . "\n";
                continue;
            }

            $name = self::key((string)$key);

            if ($isStructure) {
                if (self::blank($value)) {
                    $out .= $pad . $name . ': ' . (self::isMap($value) ? "{}\n" : "[]\n");
                    continue;
                }
                $out .= $pad . $name . ":\n" . self::dump($value, $indent + 2);
                continue;
            }

            $out .= $pad . $name . ': ' . self::scalar($value, $indent) . "\n";
        }

        return $out;
    }

    /** значение без ключей и элементов */
    private static function blank(mixed $value): bool
    {
        return $value === []
            || ($value instanceof \stdClass && get_object_vars($value) === []);
    }

    /** значение напечатать картой: объект из примера либо массив с нечисловыми ключами */
    private static function isMap(mixed $value): bool
    {
        return $value instanceof \stdClass || (is_array($value) && !array_is_list($value));
    }

    /** список scalars, который короче строки: его печатают потоком, [a, b] */
    private static function flowable(mixed $value): bool
    {
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            // в поток не идут вложенные структуры и текст с переводом строки
            if (is_array($item) || $item instanceof \stdClass || (is_string($item) && str_contains($item, "\n"))) {
                return false;
            }
        }

        return strlen(self::dumpFlow($value)) <= 78;
    }

    /** @param array<int,mixed> $value */
    private static function dumpFlow(array $value, int $indent = 0): string
    {
        return '[' . implode(', ', array_map(
            static fn(mixed $item): string => self::scalar($item, $indent),
            $value
        )) . ']';
    }

    /** имя ключа: его берут в кавычки, если plain YAML прочитал бы его иначе */
    private static function key(string $key): string
    {
        return self::needsQuoting($key) ? self::quoted($key) : $key;
    }

    /** scalar-значение: $indent - колонка ключа, от неё печатают многострочный блок */
    private static function scalar(mixed $value, int $indent = 0): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }

        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            return $value === [] ? '[]' : self::dumpFlow(array_is_list($value) ? $value : array_values($value), $indent);
        }

        $text = (string)$value;

        if (str_contains($text, "\n")) {
            // многострочный текст: literal block сохраняет переводы строк как в PHP
            $block = str_repeat(' ', $indent + 2);

            return "|-\n" . implode("\n", array_map(
                // пустую строку блока не отступают: пробелов в ней не нужно
                static fn(string $line): string => $line === '' ? '' : $block . rtrim($line),
                preg_split('/\R/u', rtrim($text, "\n")) ?: []
            ));
        }

        return self::needsQuoting($text) ? self::quoted($text) : $text;
    }

    /** plain scalar YAML читает как строку: кавычки нужны числам, словам-ключам и тексту с : */
    private static function needsQuoting(string $text): bool
    {
        if ($text === '') {
            return true;
        }

        if (preg_match('/^[-?:,\[\]{}#&*!|>%@`\'"]|[:#]\s|\s#|\s$|^~|[\x00-\x08\x0b-\x1f]/', $text)) {
            return true;
        }

        // дату и время YAML версии 1.1 читает своим типом, а не строкой
        if (preg_match('/^\d{4}-\d{2}-\d{2}([-+T ]\d|Z|$)/', $text) || preg_match('/^[-+]?\d+(:\d+)+$/', $text)) {
            return true;
        }

        // plain scalar, который YAML прочитал бы числом или булевым
        return preg_match('/^(true|false|null|yes|no|on|off|~|[-+]?[0-9.]+([eE][-+]?[0-9]+)?)$/i', $text) === 1;
    }

    /** строка в двойных кавычках: YAML понимает их так же, как JSON */
    private static function quoted(string $text): string
    {
        return '"' . str_replace(
            ['\\', '"', "\t"],
            ['\\\\', '\\"', '\\t'],
            $text
        ) . '"';
    }
}

/* ------------------------------------------------------------------ Запуск */

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === realpath(__FILE__)) {
    $repo = realpath(__DIR__ . '/..');

    try {
        $yaml = (new Spec($repo))->build();
    } catch (\RuntimeException $e) {
        fwrite(STDERR, 'Не собрал схему: ' . $e->getMessage() . "\n");
        exit(1);
    }

    file_put_contents($repo . '/' . Spec::FILE, $yaml);
    printf("%-14s %6d байт\n", Spec::FILE, strlen($yaml));

    echo "\nПроверка актуальности: sh dev/dev.sh test --filter ApiSpec\n";
}
