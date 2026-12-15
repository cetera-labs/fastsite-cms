<?php
/**
 * Fastsite CMS 3
 *
 * Запись материалов через REST API: создание, правка, перемещение, публикация, удаление.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Api;

use Cetera\Application;
use Cetera\Event;
use Cetera\Exception\CMS;
use Cetera\Exception\Form;
use Cetera\Material;
use Cetera\ObjectDefinition;
use Cetera\Section;
use Cetera\User;
use Laminas\View\Model\JsonModel;

/**
 * Создаёт, правит, перемещает, публикует и удаляет материалы штатными классами CMS.
 *
 * Маршрут задан в cms/fo.php: "/api[/:controller][/:action][/:id]". Все действия закрыты:
 * нужен токен пользователя back office, а права на раздел проверяет checkCatalogRight() -
 * точно так же, как формы back office через allowCat().
 *
 * Записей запросами в БД не делаю. Material::save() сам расставляет значения по типам
 * колонок, проверяет свободный alias, чистит кэш раздела и вызывает события
 * EVENT_CORE_MATERIAL_BEFORE_SAVE, EVENT_CORE_MATH_CREATE, EVENT_CORE_MATH_EDIT,
 * EVENT_CORE_MATH_PUB: на них держатся связанные материалы, подписки и журнал аудита.
 *
 * Значения полей проверяет Cetera\Api\Content по той же схеме, что отдаёт
 * GET /api/structure. Неподходящее значение - ответ 422 с картой поле => сообщение,
 * а не падение. Параметр dry_run=1 показывает, что изменится, и не пишет ничего.
 *
 * Ответ каждого действия - описание материала: id, alias, name, тип, адреса раздела и
 * ссылка предпросмотра, чтобы агент называл место, а не номер строки.
 *
 * @package FastsiteCMS
 */
class MaterialController extends AbstractController
{
    /** Тип материалов, если запрос его не назвал */
    private const DEFAULT_TYPE = 'materials';

    /** Строк в списке, если клиент не попросил другое число */
    private const DEFAULT_ITEMS = 20;

    /** Больше этого числа материалов за раз не отдаём */
    private const MAX_ITEMS = 200;

    /**
     * Параметры запроса, которые не являются полями материала.
     *
     * Их не отдаю проверке по схеме типа: catalog и type выбирают, куда писать, publish
     * меняет бит публикации, page и order касаются списка, q ищет по тексту.
     *
     * @var string[]
     */
    private const CONTROL_PARAMS = [
        'type', 'catalog', 'id', 'mat_id', 'dry_run', 'preview', 'publish',
        'page', 'items_per_page', 'order', 'sort', 'subfolders', 'q',
    ];

    /**
     * Колонки, в которых ищет параметр q.
     *
     * Тип без такой колонки в списке не фильтруют: запрос к отсутствующему полю упал бы
     * вместо того чтобы отдать материалы целиком.
     *
     * @var string[]
     */
    private const SEARCH_FIELDS = ['name', 'alias', 'short', 'text'];

    /**
     * GET /api/material?catalog=<раздел>[&type=<тип>][&page=1][&q=<строка>] - список материалов.
     *
     * Раздел задают id или путём от корня: "news/2026". Без раздела отдают материалы
     * всего типа, и это разрешает только администрирование корня.
     *
     * q ищет подстроку в названии, alias, коротком и полном тексте. Список остаётся
     * постраничным: total считает отфильтрованные записи.
     *
     * @return JsonModel
     * @api
     */
    public function getList()
    {
        $od = $this->type();

        $page  = max(1, (int)($this->params['page'] ?? 1));
        $items = (int)($this->params['items_per_page'] ?? self::DEFAULT_ITEMS);
        $items = max(1, min($items, self::MAX_ITEMS));

        $list = $this->materials($od);
        $this->order($list, $od);

        $list->setItemCountPerPage($items);
        $list->setCurrentPageNumber($page);

        $total = $list->getCountAll();

        $data = [];
        foreach ($list as $m) {
            $data[] = Content::material($m);
        }

        return new JsonModel([
            'success'        => true,
            'total'          => $total,
            'page'           => $page,
            'items_per_page' => $items,
            'data'           => $data,
        ]);
    }

    /**
     * GET /api/material/list - тот же список, что и GET /api/material.
     *
     * @return JsonModel
     * @api
     */
    public function listAction()
    {
        return $this->getList();
    }

    /**
     * GET /api/material/get?id=5 - один материал со значениями полей.
     *
     * @return JsonModel
     * @api
     */
    public function getAction()
    {
        return $this->show($this->requestedId());
    }

    /**
     * @param mixed $id
     * @return JsonModel
     * @internal
     */
    public function get($id)
    {
        return $this->show((int)$id);
    }

    /**
     * POST /api/material/create {"catalog":"news","name":"..","alias":"..","text":".."}
     *
     * Материал публикуют сразу, как делает форма back office. "publish":0 создаёт черновик:
     * он не виден на сайте, но в ответе уже есть preview_url.
     *
     * @return JsonModel
     * @api
     */
    public function createAction()
    {
        $od = $this->type();
        $catalog = $this->target($od);

        $this->checkCatalogRight($this->writeRights(), $catalog);
        $this->checkPublishRight($catalog, null);

        $prepared = $this->payload($od, $catalog, null);
        if ($prepared['errors']) {
            return $this->invalidFields($prepared['errors']);
        }

        if ($this->isDryRun()) {
            return new JsonModel([
                'success'  => true,
                'dry_run'  => true,
                'catalog'  => Content::catalog($catalog),
                'changes'  => Content::changes(null, $prepared['fields'], $od, $catalog),
                'message'  => 'Это предпросмотр (dry_run): материал ещё не создан',
            ]);
        }

        $m = Material::fetch($prepared['fields'], $od);
        $m = $this->store($m, $prepared['fields'], $prepared['bits'], $prepared['publish_changed']);

        return $this->answered($m, 'Материал создан');
    }

    /**
     * @param array $data
     * @return JsonModel
     * @internal
     */
    public function create($data = null)
    {
        return $this->createAction();
    }

    /**
     * POST /api/material/update {"id":5,"name":".."} - правка материала.
     *
     * Менять можно только поля, которые схема типа объявила записываемыми. Остальные
     * колонки save() не трогает. Параметр catalog переносит материал в другой раздел.
     *
     * @return JsonModel
     * @api
     */
    public function updateAction()
    {
        return $this->edit($this->requestedId());
    }

    /**
     * @param mixed $id
     * @param array|null $data
     * @return JsonModel
     * @internal
     */
    public function update($id, $data = null)
    {
        return $this->edit((int)$id);
    }

    /**
     * @param mixed $id
     * @param array|null $data
     * @return JsonModel
     * @internal
     */
    public function patch($id, $data = null)
    {
        return $this->edit((int)$id);
    }

    /**
     * POST /api/material/move {"id":5,"catalog":"archive"} - перенос в другой раздел.
     *
     * В новом разделе материал получает последний порядковый номер, а alias ядро
     * проверяет заново: занятое имя даёт 422, а не молчаливое переименование.
     *
     * @return JsonModel
     * @api
     */
    public function moveAction()
    {
        if (!isset($this->params['catalog'])) {
            return $this->invalidFields(['catalog' => 'Укажите раздел, куда переместить материал']);
        }

        return $this->edit($this->requestedId());
    }

    /**
     * POST /api/material/publish {"id":5,"publish":1} - публикация и снятие с публикации.
     *
     * Пускает материал на сайт и снимает его оттуда. Снятие с публикации - то же
     * событие EVENT_CORE_MATH_UNPUB, что пишет в журнал кнопка back office.
     *
     * @return JsonModel
     * @api
     */
    public function publishAction()
    {
        $od = $this->type();
        $m  = Content::findMaterial($this->requestedId(), $od);

        if (!array_key_exists('publish', $this->params)) {
            return $this->invalidFields(['publish' => 'Укажите, публиковать материал (1) или снять его с публикации (0)']);
        }

        $catalog = $this->catalogOf($m);
        $this->checkCatalogRight(PERM_CAT_MAT_PUB, $catalog ?: Section::getRoot());
        $this->checkAuthor($m, $catalog);

        $bits    = $this->bits($m, $this->publishState($m));
        $payload = [
            'id'         => (int)$m->id,
            'name'       => $m->name,
            'alias'      => $m->alias,
            'catalog_id' => (int)($m->raw_fields['idcat'] ?? 0),
            'type'       => $bits,
        ];

        if ($this->isDryRun()) {
            return new JsonModel([
                'success' => true,
                'dry_run' => true,
                'data'    => Content::material($m),
                'changes' => Content::changes($m, ['type' => $bits], $od, $catalog),
                'message' => 'Это предпросмотр (dry_run): публикацию ещё не меняли',
            ]);
        }

        $was = (bool)((int)($m->raw_fields['type'] ?? 0) & MATH_PUBLISHED);

        if ($was !== (bool)($bits & MATH_PUBLISHED)) {
            $m = $this->store($m, $payload, $bits, true);
        }

        return $this->answered($m, $bits & MATH_PUBLISHED ? 'Материал опубликован' : 'Материал снят с публикации');
    }

    /**
     * POST /api/material/copy {"id":5,"catalog":"archive"} - копия материала.
     *
     * Копию делает Material::copy(): она сохраняет значения полей и связи, а alias
     * получает свободное имя, если совпал с существующим. С dry_run=1 отвечаю парой
     * «было -> станет»: раздел, адрес копии и её публикация.
     *
     * @return JsonModel
     * @api
     */
    public function copyAction()
    {
        $od = $this->type();
        $m  = Content::findMaterial($this->requestedId(), $od);

        $from = $this->catalogOf($m);
        $this->checkAuthor($m, $from);

        $catalog = $this->target($od);
        $this->checkCatalogRight($this->writeRights(), $catalog);

        if ($this->isDryRun()) {
            return new JsonModel([
                'success'   => true,
                'dry_run'   => true,
                'data'      => Content::material($m),
                'catalog'   => Content::catalog($catalog),
                'changes'   => Content::copyChanges($m, $from, $catalog, $m->copyAlias((int)$catalog->id)),
                'message'   => 'Это предпросмотр (dry_run): копия появится в разделе "'.$catalog->name.'"',
            ]);
        }

        $new = $m->copy($catalog->id);
        $copy = Content::findMaterial((int)$new, $od);

        Event::trigger(EVENT_CORE_MATH_CREATE, [
            'message'  => $copy->getBoUrl(),
            'material' => $copy,
        ]);

        return $this->answered($copy, 'Копия материала создана');
    }

    /**
     * POST /api/material/delete {"id":5} - удаляет материал.
     *
     * Удаление идёт через Material::delete(): он убирает связи поля-ссылок, чистит кэш
     * и пишет событие EVENT_CORE_MATH_DELETE. С dry_run удаление только описываю.
     *
     * @return JsonModel
     * @api
     */
    public function deleteAction()
    {
        $od = $this->type();
        $m  = Content::findMaterial($this->requestedId(), $od);

        $catalog = $this->catalogOf($m);
        $this->checkAuthor($m, $catalog);

        if ($this->isDryRun()) {
            return new JsonModel([
                'success'   => true,
                'dry_run'   => true,
                'will_delete' => [Content::material($m)],
                'message'   => 'Это предпросмотр (dry_run): материал ещё не удалён',
            ]);
        }

        $id = (int)$m->id;
        $m->delete();

        return new JsonModel([
            'success' => true,
            'deleted' => $id,
            'message' => 'Материал удалён',
        ]);
    }

    /**
     * @param mixed $id
     * @return JsonModel
     * @internal
     */
    public function delete($id)
    {
        $this->params['id'] = $id;

        return $this->deleteAction();
    }

    /**
     * Правка материала: поля из запроса поверх текущих значений.
     *
     * @param int $id
     * @return JsonModel
     */
    private function edit(int $id)
    {
        $od = $this->type();
        $m  = Content::findMaterial($id, $od);

        $from = $this->catalogOf($m);
        $this->checkAuthor($m, $from);

        if (isset($this->params['catalog'])) {
            $to = $this->target($od);
        } else {
            $to = $from;
        }

        if (!$to) {
            throw new Form('Материал лежит вне дерева разделов: укажите catalog, где его править', 'catalog');
        }

        $this->checkCatalogRight($this->writeRights(), $to);
        $this->checkPublishRight($to, $m);

        $prepared = $this->payload($od, $to, $m);
        if ($prepared['errors']) {
            return $this->invalidFields($prepared['errors']);
        }

        $moved = $from && (int)$from->id !== (int)$to->id;

        if ($moved && !isset($prepared['fields']['tag'])) {
            // в чужом разделе материал становится последним: старые номера чужие
            $prepared['fields']['tag'] = $this->nextTag($od, $to);
        }

        if ($this->isDryRun()) {
            return new JsonModel([
                'success' => true,
                'dry_run' => true,
                'data'    => Content::material($m),
                'changes' => Content::changes($m, $prepared['fields'], $od, $to),
                'message' => 'Это предпросмотр (dry_run): материал ещё не изменён',
            ]);
        }

        $m = $this->store($m, $prepared['fields'], $prepared['bits'], $prepared['publish_changed']);

        return $this->answered($m, $moved ? 'Материал перемещён' : 'Материал изменён');
    }

    /**
     * Материал в ответе: описание и значения полей, как их видит форма.
     *
     * @param int $id
     * @return JsonModel
     */
    private function show(int $id)
    {
        $od = $this->type();
        $m  = Content::findMaterial($id, $od);

        $catalog = $this->catalogOf($m);
        if ($catalog) {
            $this->checkCatalogRight(PERM_CAT_VIEW, $catalog);
        } else {
            $this->checkCatalogRight(PERM_CAT_ADMIN, Section::getRoot());
        }

        $data = Content::material($m);
        $data['fields'] = Content::values($m);

        return new JsonModel([
            'success' => true,
            'data'    => $data,
        ]);
    }

    /**
     * Тип материалов из параметра type: alias или id.
     *
     * Разделы и учётные записи - тоже "типы материалов" для ядра, но у них свои
     * контроллеры: у раздела другие поля и свой порядок в дереве.
     *
     * @return ObjectDefinition
     * @throws Form когда тип неизвестен или относится к другому эндпоинту
     */
    private function type(): ObjectDefinition
    {
        $od = Content::findType($this->params['type'] ?? self::DEFAULT_TYPE);

        if ((int)$od->id === Section::TYPE) {
            throw new Form('Разделы создаёт /api/catalog: у них свои поля и место в дереве', 'type');
        }

        if ((int)$od->id === User::TYPE) {
            throw new Form('Учётные записи через /api/entity/users правит администратор', 'type');
        }

        return $od;
    }

    /**
     * Раздел, куда пишет запрос: id или путь из параметра catalog.
     *
     * @param ObjectDefinition $od
     * @return Section
     * @throws Form когда раздел не указан, это ссылка или в нём другой тип материалов
     */
    private function target(ObjectDefinition $od): Section
    {
        if (!isset($this->params['catalog'])) {
            throw new Form('Укажите раздел: catalog принимает его id или путь от корня', 'catalog');
        }

        $catalog = Content::findCatalog($this->params['catalog']);

        if ($catalog->isLink()) {
            throw new Form(sprintf('Раздел "%s" - ссылка: материалы пишут в раздел, на который он ссылается', $catalog->alias), 'catalog');
        }

        $type = (int)$catalog->materialsType;
        if ($type && !$catalog->isRoot() && $type !== (int)$od->id) {
            throw new Form(sprintf(
                'В разделе "%s" материалы типа "%s": укажите этот type или другой раздел',
                $catalog->alias,
                Content::typeAlias($type) ?: $type
            ), 'type');
        }

        return $catalog;
    }

    /**
     * Список материалов раздела или всего типа.
     *
     * @param ObjectDefinition $od
     * @return \Cetera\Iterator\Material
     */
    private function materials(ObjectDefinition $od)
    {
        if (!isset($this->params['catalog'])) {
            $this->checkCatalogRight(PERM_CAT_ADMIN, Section::getRoot());
            $this->previewDrafts(null);

            return $this->search($od->getMaterials(), $od);
        }

        $catalog = Content::findCatalog($this->params['catalog']);
        $this->checkCatalogRight(PERM_CAT_VIEW, $catalog);
        $this->previewDrafts($catalog);

        $list = $catalog->getMaterials();
        if (!empty($this->params['subfolders'])) {
            $list->subFolders();
        }

        return $this->search($list, $od);
    }

    /**
     * Оставляет в списке материалы, где q встречается в названии, alias или тексте.
     *
     * Значение уходит связанном параметром и не попадает в текст запроса; маскирую
     * знаки LIKE, чтобы поиск по "100%" не превратился в запрос без условия.
     *
     * @param \Cetera\Iterator\Material $list
     * @param ObjectDefinition $od
     * @return \Cetera\Iterator\Material
     */
    private function search($list, ObjectDefinition $od)
    {
        $q = trim((string)($this->params['q'] ?? ''));

        if ($q === '') {
            return $list;
        }

        $fields = Content::fields($od);
        $columns = array_values(array_filter(
            self::SEARCH_FIELDS,
            static fn(string $name): bool => isset($fields[$name])
        ));

        if (!$columns) {
            return $list;
        }

        $conditions = array_map(
            static fn(string $name): string => 'main.' . $name . ' LIKE :q',
            $columns
        );

        $list->where('(' . implode(' OR ', $conditions) . ')');
        $list->setParameter('q', '%' . addcslashes($q, '\\%_') . '%');

        return $list;
    }

    /**
     * Включает ли запрос показ черновиков и пускает ли сайт их показывать.
     *
     * Черновика на сайте ещё нет, поэтому просто читающему разделу его не видно:
     * параметр preview=1 работает там, где пользователь пишет материалы.
     *
     * @param Section|null $catalog
     * @return void
     */
    private function previewDrafts(?Section $catalog): void
    {
        if (empty($this->params['preview'])) {
            return;
        }

        $this->checkCatalogRight($this->writeRights(), $catalog ?: Section::getRoot());

        Application::getInstance()->setPreviewMode(true);
    }

    /**
     * Порядок списка: поле из схемы типа и направление.
     *
     * Имя колонки в запрос не подставляю, пока его нет среди полей типа, - иначе
     * произвольная строка ушла бы в DQL.
     *
     * @param \Cetera\Iterator\Material $list
     * @param ObjectDefinition $od
     * @return void
     */
    private function order($list, ObjectDefinition $od): void
    {
        $order = (string)($this->params['order'] ?? '');

        if ($order === '' || !isset(Content::fields($od)[$order])) {
            return;
        }

        $sort = strtolower((string)($this->params['sort'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
        $list->orderBy('main.'.$order, $sort);
    }

    /**
     * Раздел, в котором лежит материал.
     *
     * Материал может стоять вне дерева (idcat < 0) или указывать на удалённый раздел.
     *
     * @param Material $m
     * @return Section|null
     */
    private function catalogOf(Material $m): ?Section
    {
        $catalog = $m->getCatalog();

        return $catalog instanceof Section ? $catalog : null;
    }

    /**
     * Разрешения на запись материалов в раздел: свои или любые.
     *
     * @return int[]
     */
    private function writeRights(): array
    {
        return [PERM_CAT_OWN_MAT, PERM_CAT_ALL_MAT];
    }

    /**
     * Пускает ли пользователь править материал.
     *
     * Как в back office: работа с чужими материалами требует разрешения ALL_MAT,
     * иначе доступны только собственные.
     *
     * @param Material $m
     * @param Section|null $catalog
     * @return void
     * @throws CMS с кодом 403
     */
    private function checkAuthor(Material $m, ?Section $catalog): void
    {
        if (!$catalog) {
            $this->checkCatalogRight(PERM_CAT_ADMIN, Section::getRoot());
            return;
        }

        if ($this->user && $this->user->allowCat(PERM_CAT_ALL_MAT, $catalog)) {
            return;
        }

        $autor = (int)($m->raw_fields['autor'] ?? 0);

        if ($this->user && $autor === (int)$this->user->id
            && $this->user->allowCat(PERM_CAT_OWN_MAT, $catalog)) {
            return;
        }

        $this->getResponse()->setStatusCode(403);
        throw new CMS('В этом разделе доступны только собственные материалы');
    }

    /**
     * Требует ли запрос разрешения на публикацию.
     *
     * Его просит только явная смена состояния: правка текста опубликованного материала
     * публикацией не считается.
     *
     * @param Section|null $catalog
     * @param Material|null $m
     * @return void
     */
    private function checkPublishRight(?Section $catalog, ?Material $m): void
    {
        if (!array_key_exists('publish', $this->params)) {
            return;
        }

        $this->checkCatalogRight(PERM_CAT_MAT_PUB, $catalog ?: Section::getRoot());
    }

    /**
     * Номер материала из запроса: в параметрах строки, в теле или в адресе.
     *
     * @return int
     * @throws Form когда id не прислан
     */
    private function requestedId(): int
    {
        $id = (int)($this->params['id'] ?? $this->params['mat_id'] ?? 0);

        if (!$id) {
            throw new Form('Не указан id материала', 'id');
        }

        return $id;
    }

    /**
     * Состояние публикации из параметра publish.
     *
     * @param Material|null $m правый материал, null при создании
     * @return bool
     * @throws Form когда прислано не 0 и не 1
     */
    private function publishState(?Material $m): bool
    {
        if (!array_key_exists('publish', $this->params)) {
            // создаём опубликованным, как форма back office; правка публикацию не меняет
            return $m ? (bool)((int)($m->raw_fields['type'] ?? 0) & MATH_PUBLISHED) : true;
        }

        $publish = filter_var($this->params['publish'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($publish === null) {
            throw new Form('Параметр publish принимает 1 или 0', 'publish');
        }

        return $publish;
    }

    /**
     * Биты поля type: публикация и показ будущих материалов.
     *
     * @param Material|null $m
     * @param bool $publish
     * @return int
     */
    private function bits(?Material $m, bool $publish): int
    {
        $bits = (int)($m ? ($m->raw_fields['type'] ?? 0) : 0);

        return $publish ? ($bits | MATH_PUBLISHED) : ($bits & ~MATH_PUBLISHED);
    }

    /**
     * Значения для Material::setFields(), ошибки проверки и биты публикации.
     *
     * setFields() заменяет набор полей целиком, поэтому в значения всегда кладу id,
     * name, alias и catalog_id: без них save() записал бы материал без названия и
     * вне раздела, а остальные колонки он оставляет как были.
     *
     * @param ObjectDefinition $od
     * @param Section $catalog
     * @param Material|null $m правый материал, null при создании
     * @return array{fields: array, errors: array<string,string>, bits: int, publish_changed: bool}
     */
    private function payload(ObjectDefinition $od, Section $catalog, ?Material $m): array
    {
        $values = array_diff_key($this->params, array_flip(self::CONTROL_PARAMS));

        [$clean, $errors] = Content::validate($values, $od, $catalog);

        foreach (Content::required($od, $catalog, $clean, $m) as $field => $message) {
            // поле прислано, но не прошло проверку: сообщение об этом уже есть, и писать
            // поверх «не заполнено» значит скрыть от клиента настоящую причину
            if (!isset($errors[$field])) {
                $errors[$field] = $message;
            }
        }

        // раздел с AUTOALIAS придумает alias сам - требовать его от клиента нельзя
        if ((int)$catalog->catalogType & Section::AUTOALIAS) {
            unset($errors['alias']);
        }

        $was = (bool)($m ? ((int)($m->raw_fields['type'] ?? 0) & MATH_PUBLISHED) : false);

        if (array_key_exists('publish', $this->params)) {
            $publish = filter_var($this->params['publish'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($publish === null) {
                $errors['publish'] = 'Параметр publish принимает 1 или 0';
                $publish = $was;
            }
        } else {
            $publish = $m ? $was : true;
        }

        $bits = $this->bits($m, (bool)$publish);

        $fields = $clean;
        $fields['id'] = $m ? (int)$m->id : 0;
        $fields['name'] = $clean['name'] ?? ($m ? $m->name : '');
        $fields['alias'] = $clean['alias'] ?? ($m ? $m->alias : '');
        $fields['catalog_id'] = (int)$catalog->id;
        $fields['type'] = $bits;

        if (!$m) {
            // автора ведёт ядро: поле service, клиент его не пишет
            $fields['autor'] = (int)$this->user->id;
        }

        return [
            'fields'          => $fields,
            'errors'          => $errors,
            'bits'            => $bits,
            'publish_changed' => $publish !== $was,
        ];
    }

    /**
     * Пишет материал штатным save() и отмечает публикацию в журнале.
     *
     * setFields() здесь обязательна: она кладёт в объект id, name, alias и catalog_id.
     * Без них save() записал бы материал без названия в корневой раздел, потому что
     * номер раздела ядро держит в свойстве, а не в полях.
     *
     * Биты публикации правлю в raw_fields: Material::setFields() убирает type из
     * присланных полей, а save() читает их именно оттуда. Так же и с show_future:
     * save() ставит бит, когда поле есть даже со значением false, и всегда снимает его,
     * когда поля нет.
     *
     * @param Material $m
     * @param array $payload значения для Material::setFields()
     * @param int $bits биты поля type
     * @param bool $publish_changed меняется ли публикация
     * @return Material
     */
    private function store(Material $m, array $payload, int $bits, bool $publish_changed): Material
    {
        $published = (bool)($bits & MATH_PUBLISHED);

        $m->setFields($payload);
        $m->raw_fields['type'] = $bits;

        if ($bits & MATH_SHOW_FUTURE) {
            $m->fields['show_future'] = true;
        } else {
            unset($m->fields['show_future']);
        }

        // save() пишет событие о публикации, только когда поле publish истинно.
        // Правка без смены состояния событие не воспроизводит
        if ($published && $publish_changed) {
            $m->fields['publish'] = true;
        } else {
            unset($m->fields['publish']);
        }

        $m->save(false);

        if (!$published && $publish_changed) {
            // снять публикацию save() не умеет: событие отмечает вызывающий код
            Event::trigger(EVENT_CORE_MATH_UNPUB, [
                'message'  => $m->getBoUrl(),
                'material' => $m,
            ]);
        }

        $m->lock($this->user->id);

        // dat и dat_update ядро ставит запросом NOW() и в объект их не пишет: отвечаю
        // прочитанной строкой, иначе создание вернуло бы материал без даты
        return Content::findMaterial((int)$m->id, $m->objectDefinition);
    }

    /**
     * Последний порядковый номер раздела: на него ставят перенесённый материал.
     *
     * @param ObjectDefinition $od
     * @param Section $catalog
     * @return int
     */
    private function nextTag(ObjectDefinition $od, Section $catalog): int
    {
        $max = Application::getInstance()->getConn()->fetchColumn(
            'SELECT MAX(tag) FROM '.$od->getTable().' WHERE idcat='.(int)$catalog->id
        );

        return (int)$max + 1;
    }

    /**
     * Ответ с описанием материала и значениями его полей.
     *
     * @param Material $m
     * @param string $message что сообщить клиенту
     * @return JsonModel
     */
    private function answered(Material $m, string $message = ''): JsonModel
    {
        $data = Content::material($m);
        $data['fields'] = Content::values($m);

        $res = ['success' => true, 'data' => $data];

        if ($message !== '') {
            $res['message'] = $message;
        }

        return new JsonModel($res);
    }
}
