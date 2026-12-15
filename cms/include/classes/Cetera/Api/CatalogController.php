<?php
/**
 * Fastsite CMS 3
 *
 * Запись разделов через REST API: создание, правка, перемещение, порядок, копирование, удаление.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Api;

use Cetera\Application;
use Cetera\Catalog;
use Cetera\Event;
use Cetera\Exception\Form;
use Cetera\ObjectDefinition;
use Cetera\Section;
use Cetera\User;
use Laminas\View\Model\JsonModel;

/**
 * Меняет структуру сайта штатными классами CMS: Section::createChild(), update(),
 * move(), shift(), copy() и delete().
 *
 * Маршрут задан в cms/fo.php: "/api[/:controller][/:action][/:id]". Все действия закрыты:
 * нужен токен пользователя back office, а права на раздел проверяет PERM_CAT_ADMIN -
 * ровно то же разрешение, которое требуют формы back office в cms/include/action_catalog.php.
 *
 * Запросами в БД разделы не пишем. Section сам ставит порядковый номер и узел дерева,
 * проверяет свободный alias, пересчитывает биты наследования и автоалиаса, чистит кэш
 * раздела. Контроллер добавляет события EVENT_CORE_DIR_CREATE, EVENT_CORE_DIR_EDIT,
 * EVENT_CORE_DIR_DELETE: на них держатся связанные настройки и журнал аудита.
 *
 * Значения полей раздела проверяет Cetera\Api\Content по схеме типа dir_data - той же,
 * что отдаёт GET /api/structure. Неподходящее значение даёт 422 с картой поле => сообщение.
 * Параметр dry_run=1 показывает, что изменится, и не пишет ничего.
 *
 * Ответ каждого действия описывает раздел: id, alias, name, адреса и ссылку предпросмотра,
 * чтобы агент называл место, а не номер строки.
 *
 * @package FastsiteCMS
 */
class CatalogController extends AbstractController
{
    /**
     * Колонки раздела, которые ведёт Section::save().
     *
     * Схема типа dir_data их не описывает: это поля самой таблицы, а не настройки
     * видимости материалов, поэтому проверяю их отдельно.
     *
     * @var string[]
     */
    private const CORE_FIELDS = ['name', 'alias', 'template', 'typ', 'hidden', 'autoalias', 'autoalias_type'];

    /**
     * Параметры, которые выбирают, куда и как писать, а не что писать в поля раздела.
     *
     * @var string[]
     */
    private const CONTROL_PARAMS = [
        'id', 'cat_id', 'catalog_id', 'parent', 'dest', 'direction',
        'link', 'target', 'subs', 'materials', 'dry_run', 'detailed',
    ];

    /**
     * Что разделу правит только администратор back office.
     *
     * Права групп и видимость полей меняют формы, доступные по allowAdmin(), а сервер
     * сайта - это домены и каталог шаблонов. Молча проглотить такой параметр значит
     * оставить агента думать, что изменение прошло.
     *
     * @var array<string,string>
     */
    private const ADMIN_PARAMS = [
        'permissions'    => 'Права групп на раздел выдаёт администратор в back office',
        'fields'         => 'Видимость полей материалов в разделе настраивает администратор',
        'inheritfields'  => 'Наследование полей раздела настраивает администратор',
        'cat_inherit'    => 'Наследование прав раздела настраивает администратор',
        'server'         => 'Сервер сайта создаёт и правит администратор',
        'templatedir'    => 'Каталог шаблонов у сервера правит администратор',
        'server_aliases' => 'Домены сервера правит администратор',
        'create_index'   => 'Материал для новой страницы создаёт /api/material/create',
    ];

    /**
     * GET /api/catalog?parent=<раздел> - подразделы раздела в его порядке.
     *
     * Раздел задают номером или путём: "default/news" как в full_url, "news" как в url.
     * Без parent отдают серверы сайта. Скрытые разделы стоят в списке вместе с остальными
     * и помечены hidden; hidden=1 оставляет только скрытые, hidden=0 - только видимые.
     * Разделов, на которые нет права VIEW, в списке нет - их число возвращают в skipped.
     *
     * detailed=1 добавляет к разделу число материалов, черновиков и подразделов и его
     * собственные поля. Списки считают запросом на раздел, поэтому по умолчанию их нет.
     *
     * @return JsonModel
     * @api
     */
    public function getList()
    {
        $parent = $this->scope();
        $detailed = filter_var($this->params['detailed'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;

        $data = [];
        $skipped = 0;

        foreach ($this->children($parent) as $c) {
            if (!$this->can(PERM_CAT_VIEW, $c)) {
                $skipped++;
                continue;
            }
            $data[] = Content::section($c, $detailed);
        }

        return new JsonModel([
            'success' => true,
            'catalog' => Content::catalog($parent),
            'total'   => count($data),
            'skipped' => $skipped,
            'data'    => $data,
        ]);
    }

    /**
     * GET /api/catalog/list - тот же список, что и GET /api/catalog.
     *
     * @return JsonModel
     * @api
     */
    public function listAction()
    {
        return $this->getList();
    }

    /**
     * GET /api/catalog/get?id=12 - раздел со значениями полей и его подразделами.
     *
     * @return JsonModel
     * @api
     */
    public function getAction()
    {
        $c = $this->requested(PERM_CAT_VIEW);

        $data = Content::section($c, true);

        $children = [];
        foreach ($this->children($c) as $child) {
            if ($this->can(PERM_CAT_VIEW, $child)) {
                $children[] = Content::section($child);
            }
        }
        $data['children'] = $children;

        return new JsonModel([
            'success' => true,
            'data'    => $data,
        ]);
    }

    /**
     * @param mixed $id номер раздела или путь от корня
     * @return JsonModel
     * @internal
     */
    public function get($id)
    {
        $this->params['id'] = $id;

        return $this->getAction();
    }

    /**
     * POST /api/catalog/create {"parent":1,"name":"Новости","alias":"news","typ":"materials"}
     *
     * Раздел создаёт Section::createChild(): он ставит порядковый номер, узел дерева,
     * биты наследования и сам отказывает, если alias занят. Занятое имя даёт 422.
     * Ссылку на существующий раздел делают параметрами link=1 и target=<раздел>.
     *
     * Автоалиас материалов включают, как форма back office: транслитерацией, если
     * способ не назван. Сервером раздел не делают - это право администратора.
     *
     * @return JsonModel
     * @api
     */
    public function createAction()
    {
        $refused = $this->refused();
        if ($refused) {
            return $this->invalidFields($refused);
        }

        if (!isset($this->params['parent']) || (string)$this->params['parent'] === '') {
            return $this->invalidFields(['parent' => 'Укажите раздел, где создать подраздел: его id или путь от корня']);
        }

        $parent = Content::findCatalog($this->params['parent']);

        $this->checkCatalogRight(PERM_CAT_ADMIN, $parent);

        if ($parent->isRoot()) {
            return $this->invalidFields([
                'parent' => 'Под корнем сайта стоят серверы: раздел создают внутри сервера или другого раздела',
            ]);
        }

        if ($parent->isLink()) {
            return $this->invalidFields([
                'parent' => 'У раздела-ссылки своих подразделов нет: выбирайте раздел, на который он ссылается',
            ]);
        }

        [$child, $errors, $target] = $this->newSection($parent);

        if ($errors) {
            return $this->invalidFields($errors);
        }

        if ($this->isDryRun()) {
            $will = $child;

            if ($target) {
                // у ссылки в колонке typ лежит номер раздела: в отчёте его показывают ссылкой
                unset($will['typ']);
                $will['link_of'] = Content::catalog($target);
            }

            return new JsonModel([
                'success'     => true,
                'dry_run'     => true,
                'parent'      => Content::catalog($parent),
                'will_create' => $will,
                'message'     => 'Это предпросмотр (dry_run): раздел ещё не создан',
            ]);
        }

        $id = (int)$parent->createChild($child);

        $c = $this->reload($id);

        Event::trigger(EVENT_CORE_DIR_CREATE, ['message' => $c->getBoUrl()]);

        return $this->answered($c, 'Раздел создан');
    }

    /**
     * @param array|null $data
     * @return JsonModel
     * @internal
     */
    public function create($data = null)
    {
        return $this->createAction();
    }

    /**
     * POST /api/catalog/update {"id":12,"name":"Новости","hidden":1} - правка раздела.
     *
     * Пишет Section::update(): проверяет свободный alias, пересчитывает биты автоалиаса,
     * сохраняет поля раздела и чистит его кэш. Присылают только то, что меняют -
     * остальные колонки остаются как были.
     *
     * Параметр parent переносит раздел в другой раздел: перенос идёт после правки,
     * чтобы не оставить раздел на новом месте с непринятыми значениями.
     *
     * @return JsonModel
     * @api
     */
    public function updateAction()
    {
        return $this->edit($this->edited());
    }

    /**
     * @param mixed $id
     * @param array|null $data
     * @return JsonModel
     * @internal
     */
    public function update($id, $data = null)
    {
        $this->params['id'] = $id;

        return $this->updateAction();
    }

    /**
     * @param mixed $id
     * @param array|null $data
     * @return JsonModel
     * @internal
     */
    public function patch($id, $data = null)
    {
        $this->params['id'] = $id;

        return $this->updateAction();
    }

    /**
     * POST /api/catalog/move {"id":12,"parent":"news"} - перенос раздела в другой раздел.
     *
     * Переносит Section::move(): он меняет узел дерева, а адреса раздела и его
     * подразделов пересчитываются сами. Ссылки на раздел (разделы-ссылки) остаются
     * работать: они указывают на id, а не на путь.
     *
     * @return JsonModel
     * @api
     */
    public function moveAction()
    {
        $refused = $this->refused();
        if ($refused) {
            return $this->invalidFields($refused);
        }

        $c = $this->edited();

        if (!isset($this->params['parent']) && !isset($this->params['dest'])) {
            return $this->invalidFields(['parent' => 'Укажите раздел, куда переместить: его id или путь от корня']);
        }

        // раздел перекладывают параметром parent, а dest принят как в copy: ошибочное
        // сообщение кладу под то имя, которое прислали, иначе агент правит не то поле
        $key = isset($this->params['parent']) && (string)$this->params['parent'] !== '' ? 'parent' : 'dest';
        $this->params['parent'] = $this->params[$key];

        $errors = [];
        $dest = $this->destination($c, $key, $errors);

        if ($errors) {
            return $this->invalidFields($errors);
        }

        if (!$dest || (int)$dest->id === (int)$c->parent->id) {
            return $this->answered($c, 'Раздел уже стоит в этом разделе');
        }

        if ($this->isDryRun()) {
            return new JsonModel([
                'success' => true,
                'dry_run' => true,
                'data'    => Content::section($c, true),
                'changes' => [$this->moving($c, $dest)],
                'message' => 'Это предпросмотр (dry_run): раздел ещё не перемещён',
            ]);
        }

        $c->move((int)$dest->id);

        $after = $this->reload((int)$c->id);

        Event::trigger(EVENT_CORE_DIR_EDIT, ['message' => $after->getBoUrl()]);

        return $this->answered($after, 'Раздел перемещён');
    }

    /**
     * POST /api/catalog/order {"id":12,"direction":"up"} - раздел на шаг выше или ниже.
     *
     * Порядок меняет Section::shift(): меняет местами порядковые номера с соседним
     * разделом. Как кнопки back office, двигается только к соседу: чтобы переставить
     * раздел через несколько позиций, запрос повторяют.
     *
     * @return JsonModel
     * @api
     */
    public function orderAction()
    {
        $refused = $this->refused();
        if ($refused) {
            return $this->invalidFields($refused);
        }

        $c = $this->edited();

        $direction = strtolower((string)($this->params['direction'] ?? 'up'));

        if (!in_array($direction, ['up', 'down'], true)) {
            return $this->invalidFields(['direction' => 'Раздел двигают вверх (up) или вниз (down)']);
        }

        // соседа беру по списку видимых разделов: shift() сначала заново нумерует только их,
        // поэтому с скрытым соседом порядок не изменится, а номер раздела получит скрытый
        $siblings = $this->siblings($c->parent, !$c->isHidden());
        $ids = array_map(static fn(Section $s): int => (int)$s->id, $siblings);
        $position = array_search((int)$c->id, $ids, true);

        $other = $position === false ? null : ($siblings[$position + ($direction === 'up' ? -1 : 1)] ?? null);

        if (!$other) {
            return new JsonModel([
                'success' => true,
                'data'    => Content::section($c),
                'message' => $direction === 'up' ? 'Раздел уже первый в списке' : 'Раздел уже последний в списке',
            ]);
        }

        if ($this->isDryRun()) {
            return new JsonModel([
                'success' => true,
                'dry_run' => true,
                'data'    => Content::section($c),
                'changes' => [
                    ['field' => 'tag', 'title' => 'Порядок раздела', 'from' => (int)$c->tag, 'to' => (int)$other->tag],
                    [
                        'field' => 'tag',
                        'title' => 'Порядок раздела "' . $other->getName() . '"',
                        'from'  => (int)$other->tag,
                        'to'    => (int)$c->tag,
                    ],
                ],
                'message' => 'Это предпросмотр (dry_run): порядок разделов ещё не изменён',
            ]);
        }

        $c->shift($direction === 'up');

        $data = Content::section($this->reload((int)$c->id));
        $data['neighbours'] = array_map(
            static fn(Section $s): array => [
                'id'   => (int)$s->id,
                'name' => (string)$s->getName(),
                'tag'  => (int)$s->tag,
                'hidden' => $s->isHidden(),
            ],
            $this->siblings($c->parent, false)
        );

        return new JsonModel([
            'success' => true,
            'data'    => $data,
            'message' => $direction === 'up' ? 'Раздел передвинут вверх' : 'Раздел передвинут вниз',
        ]);
    }

    /**
     * POST /api/catalog/copy {"id":12,"dest":1} - копия раздела.
     *
     * Копию делает Section::copy(): она берёт колонки раздела и сама подбирает свободный
     * alias, добавляя _copy, _copy1 и дальше. Подразделы и материалы копируют параметры
     * subs=1 и materials=1 - по умолчанию копия выходит пустой.
     *
     * @return JsonModel
     * @api
     */
    public function copyAction()
    {
        $refused = $this->refused();
        if ($refused) {
            return $this->invalidFields($refused);
        }

        $c = $this->edited();

        if (!isset($this->params['dest'])) {
            return $this->invalidFields(['dest' => 'Укажите раздел, куда скопировать: его id или путь от корня']);
        }

        $errors = [];
        $dest = $this->destination($c, 'dest', $errors);

        if ($errors) {
            return $this->invalidFields($errors);
        }

        $subs = $this->flag('subs');
        $materials = $this->flag('materials');

        $will = $this->summary($c);
        $will['into'] = Content::catalog($dest);
        $will['with_subsections'] = $subs;
        $will['with_materials'] = $materials;

        if ($this->isDryRun()) {
            return new JsonModel([
                'success'     => true,
                'dry_run'     => true,
                'will_create' => $will,
                'message'     => 'Это предпросмотр (dry_run): копию раздела ещё не создали',
            ]);
        }

        // дерево разделов копируют долго: форма back office снимает ограничение времени так же
        set_time_limit(1000);

        $new = (int)$c->copy((int)$dest->id, $subs, $materials);

        $copy = $this->reload($new);

        Event::trigger(EVENT_CORE_DIR_CREATE, ['message' => $copy->getBoUrl()]);

        return $this->answered($copy, 'Копия раздела создана');
    }

    /**
     * POST /api/catalog/delete {"id":12} - удаляет раздел.
     *
     * Удаляет Section::delete(): вместе с разделом уходят его подразделы, материалы в
     * них, права доступа и ссылки на раздел. Удаление необратимо, поэтому dry_run
     * показывает весь список того, что уйдёт.
     *
     * @return JsonModel
     * @api
     */
    public function deleteAction()
    {
        $c = $this->edited();

        $will = $this->subtree($c);

        if ($this->isDryRun()) {
            return new JsonModel([
                'success'     => true,
                'dry_run'     => true,
                'will_delete' => $will,
                'message'     => 'Это предпросмотр (dry_run): раздел ещё не удалён',
            ]);
        }

        $id = (int)$c->id;

        Event::trigger(EVENT_CORE_DIR_DELETE, ['message' => $c->getBoUrl()]);

        $c->delete();

        return new JsonModel([
            'success' => true,
            'deleted' => $id,
            'removed' => $will,
            'message' => 'Раздел удалён вместе с подразделами и материалами',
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
     * Правка раздела: присланные свойства поверх текущих.
     *
     * @param Section $c
     * @return JsonModel
     */
    private function edit(Section $c): JsonModel
    {
        $refused = $this->refused();
        if ($refused) {
            return $this->invalidFields($refused);
        }

        [$props, $errors] = $this->editProps($c);

        $dest = $this->destination($c, 'parent', $errors);

        if ($dest && !$this->aliasIsFree($c, $dest, $errors)) {
            $dest = null;
        }

        if ($errors) {
            return $this->invalidFields($errors);
        }

        if (!$props && !$dest) {
            return $this->nothingChanged();
        }

        $changes = Content::sectionChanges($c, $props);

        // присланные значения уже стоят в разделе: Section не изменит ничего,
        // и писать "раздел изменён" было бы неправдой
        $same = [];
        foreach ($changes as $change) {
            if ($change['from'] == $change['to']) {
                $same[] = $change['field'];
            }
        }

        if ($same) {
            $props = array_diff_key($props, array_flip($same));
            $changes = array_values(array_filter(
                $changes,
                static fn(array $change): bool => !in_array($change['field'], $same, true)
            ));
        }

        if ($dest) {
            $changes[] = $this->moving($c, $dest);
        }

        if (!$props && !$dest) {
            return $this->answered($c, $this->isDryRun()
                ? 'Раздел не изменится: присланные значения уже стоят в разделе'
                : 'Раздел не изменился: присланные значения уже стоят в разделе');
        }

        if ($this->isDryRun()) {
            return new JsonModel([
                'success' => true,
                'dry_run' => true,
                'data'    => Content::section($c, true),
                'changes' => $changes,
                'message' => 'Это предпросмотр (dry_run): раздел ещё не изменён',
            ]);
        }

        if ($props) {
            $c->update($props);
        }

        if ($dest) {
            $c->move((int)$dest->id);
        }

        $after = $this->reload((int)$c->id);

        Event::trigger(EVENT_CORE_DIR_EDIT, ['message' => $after->getBoUrl()]);

        return $this->answered($after, $dest ? 'Раздел изменён и перемещён' : 'Раздел изменён');
    }

    /**
     * Свойства нового раздела для Section::createChild() и ошибки проверки.
     *
     * createChild() лишние ключи пишет в dir_data прямым запросом, поэтому здесь только
     * настоящие колонки таблицы. Типом материалов ссылки ядро держит в той же колонке typ,
     * поэтому для link=1 в неё идёт номер раздела, на который ссылаются; сам раздел
     * возвращают третьим значением - его показывают в отчёте без записи.
     *
     * @param Section $parent раздел, где создают подраздел
     * @return array{0: array, 1: array<string,string>, 2: Section|null}
     */
    private function newSection(Section $parent): array
    {
        $errors = [];
        $link = $this->flag('link');
        $target = null;

        $child = $this->coreFields($parent, $link, $errors);

        if ($link) {
            $target = $this->referent($errors, true);

            if ($target) {
                $child['typ'] = (int)$target->id;
                $child['name'] = $child['name'] ?? (string)$target->getName();
                $child['alias'] = $child['alias'] ?? (string)$target->alias;
            }

            $child['link'] = 1;
        } else {
            $child['link'] = 0;

            if (!isset($child['typ'])) {
                if ($parent->materialsType) {
                    $child['typ'] = (int)$parent->materialsType;
                } else {
                    $errors['typ'] = 'Укажите тип материалов: у родительского раздела он не задан';
                }
            }
        }

        if (!isset($child['name'])) {
            $errors['name'] = 'Разделу нужно название';
        }

        if (!isset($child['alias'])) {
            $errors['alias'] = 'Разделу нужен alias - часть адреса на сайте';
        }

        // автоалиас материалов: как форма back office, транслитерацией
        if (empty($child['autoalias'])) {
            $child['autoalias'] = 0;
        } else {
            $child['autoalias'] = Section::AUTOALIAS | $this->autoaliasBits($child['autoalias_type'] ?? 2);
        }
        unset($child['autoalias_type']);

        $child['server'] = 0;

        [$clean, $fieldErrors] = $this->dynFields();
        $errors += $fieldErrors;

        if ($link && $clean) {
            foreach (array_keys($clean) as $name) {
                $errors[$name] = 'У раздела-ссылки поля берёт раздел, на который он ссылается';
            }
            $clean = [];
        }

        return [array_merge($child, $clean), $errors, $target];
    }

    /**
     * Свойства раздела для Section::update() и ошибки проверки.
     *
     * @param Section $c
     * @return array{0: array, 1: array<string,string>}
     */
    private function editProps(Section $c): array
    {
        $errors = [];
        $link = $c->isLink();

        $props = $this->coreFields($c, $link, $errors);

        if ($link) {
            $target = $this->referent($errors, false);

            if ($target) {
                $props['typ'] = (int)$target->id;
            }
        } elseif (isset($props['typ']) && (int)$props['typ'] !== (int)$c->materialsType) {
            // смену типа ядро оплачивает переименованием таблиц связей материалов,
            // поэтому в непустом разделе тип не меняю
            $counts = $this->counts($c);

            if ($counts['materials'] || $counts['drafts']) {
                unset($props['typ']);
                $errors['typ'] = sprintf(
                    'В разделе "%s" %d опубликованных материалов и %d черновиков: тип меняют в пустом разделе',
                    $c->getName(),
                    $counts['materials'],
                    $counts['drafts']
                );
            }
        }

        [$clean, $fieldErrors] = $this->dynFields();
        $errors += $fieldErrors;

        if ($link && $clean) {
            foreach (array_keys($clean) as $name) {
                $errors[$name] = 'У раздела-ссылки поля берёт раздел, на который он ссылается';
            }
            $clean = [];
        }

        return [$props + $clean, $errors];
    }

    /**
     * Колонки раздела из запроса: name, alias, template, typ, hidden, автоалиас.
     *
     * Каждую проверяю здесь, чтобы ответить сообщением по полю, а не падением: схема
     * типа dir_data эти колонки не описывает.
     *
     * @param Section $at раздел, к которому обращаются
     * @param bool $asLink правят ли раздел-ссылку
     * @param array<string,string> $errors
     * @return array
     */
    private function coreFields(Section $at, bool $asLink, array &$errors): array
    {
        $props = [];

        if (isset($this->params['name'])) {
            $name = trim((string)$this->params['name']);

            if ($name === '') {
                $errors['name'] = 'Разделу нужно название';
            } elseif (mb_strlen($name) > 255) {
                $errors['name'] = 'Название раздела длиннее 255 символов';
            } else {
                $props['name'] = $name;
            }
        }

        if (isset($this->params['alias'])) {
            $alias = trim((string)$this->params['alias']);
            $problem = $alias === '' ? 'Разделу нужен alias - часть адреса на сайте' : Content::aliasProblem($alias);

            if ($problem !== null) {
                $errors['alias'] = $problem;
            } else {
                $props['alias'] = $alias;
            }
        }

        if (array_key_exists('template', $this->params)) {
            $template = trim((string)$this->params['template']);
            $problem = $this->templateProblem($at, $template);

            if ($problem !== null) {
                $errors['template'] = $problem;
            } else {
                $props['template'] = $template;
            }
        }

        if (isset($this->params['typ']) && (string)$this->params['typ'] !== '') {
            if ($asLink) {
                $errors['typ'] = 'У раздела-ссылки тип материалов берёт раздел, на который он ссылается';
            } elseif (($od = $this->materialType($this->params['typ'], $errors))) {
                $props['typ'] = (int)$od->id;
            }
        }

        if (isset($this->params['hidden'])) {
            $hidden = filter_var($this->params['hidden'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($hidden === null) {
                $errors['hidden'] = 'Скрыт раздел или нет - принимается 1 или 0';
            } else {
                $props['hidden'] = $hidden ? 1 : 0;
            }
        }

        if (isset($this->params['autoalias'])) {
            $autoalias = filter_var($this->params['autoalias'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($autoalias === null) {
                $errors['autoalias'] = 'Автоалиас материалов включают 1 и выключают 0';
            } else {
                $props['autoalias'] = $autoalias ? 1 : 0;
            }
        }

        if (isset($this->params['autoalias_type'])) {
            $type = (int)$this->params['autoalias_type'];

            if (!in_array($type, [1, 2, 3], true)) {
                $errors['autoalias_type'] = 'Способ автоалиаса: 1 - как название, 2 - транслитерацией, 3 - по номеру материала';
            } else {
                $props['autoalias_type'] = $type;
            }
        }

        return $props;
    }

    /**
     * Поля раздела из запроса, проверенные по схеме типа dir_data.
     *
     * @return array{0: array, 1: array<string,string>}
     */
    private function dynFields(): array
    {
        $values = array_diff_key($this->params, array_flip($this->excluded()));

        if (!$values) {
            return [[], []];
        }

        return Content::validate($values, Content::findType(Section::TYPE));
    }

    /**
     * Имена параметров, которые полями раздела не являются.
     *
     * @return string[]
     */
    private function excluded(): array
    {
        return array_merge(self::CONTROL_PARAMS, self::CORE_FIELDS, array_keys(self::ADMIN_PARAMS));
    }

    /**
     * Раздел из запроса и проверка права на него.
     *
     * @param int $permission PERM_CAT_*
     * @return Section
     * @throws Form когда раздел не указан
     * @throws NotFound когда раздела нет
     */
    private function requested(int $permission): Section
    {
        $ref = $this->params['id'] ?? $this->params['cat_id'] ?? $this->params['catalog_id'] ?? null;

        if ($ref === null || $ref === '') {
            throw new Form('Не указан раздел: id принимает его номер или путь от корня', 'id');
        }

        $c = Content::findCatalog($ref);

        $this->checkCatalogRight($permission, $this->rightsOf($c));

        return $c;
    }

    /**
     * Раздел, который правят.
     *
     * @return Section
     * @throws Form когда это корень сайта или сервер
     */
    private function edited(): Section
    {
        $c = $this->requested(PERM_CAT_ADMIN);

        if ($c->isRoot()) {
            throw new Form('Корневой раздел сайта через API не меняют: это настройки сайта', 'id');
        }

        if ($c->isServer()) {
            throw new Form('Сервер сайта правит администратор в back office', 'id');
        }

        if (array_key_exists('link', $this->params) && !$c->isLink()) {
            throw new Form('Раздел-ссылку создаёт /api/catalog/create, правкой ссылку не делают', 'link');
        }

        return $c;
    }

    /**
     * Раздел, от которого смотрят список: parent или корень сайта.
     *
     * @return Section
     */
    private function scope(): Section
    {
        $c = isset($this->params['parent']) && (string)$this->params['parent'] !== ''
            ? Content::findCatalog($this->params['parent'])
            : Section::getRoot();

        $this->checkCatalogRight(PERM_CAT_VIEW, $this->rightsOf($c));

        return $c;
    }

    /**
     * Подразделы раздела в его порядке.
     *
     * Скрытые подразделы Section нумерует отдельно от видимых, поэтому порядок смотрят
     * либо по всем подразделам, либо только по видимым.
     *
     * @param Section $c
     * @param bool $visibleOnly скрывать ли скрытые разделы
     * @return Section[]
     */
    private function siblings(Section $c, bool $visibleOnly = false): array
    {
        $items = [];

        try {
            $children = $c->getChildren();
            if (!$visibleOnly) {
                $children = $children->hidden(true);
            }

            foreach ($children as $child) {
                $items[] = $child;
            }
        } catch (\Throwable $e) {
            // у раздела может не быть узла в дереве
        }

        return $items;
    }

    /**
     * Подразделы раздела для списка: скрытые зависят от параметра hidden.
     *
     * Итератор сам отсекает скрытые разделы, поэтому прошу hidden(true), а фильтр
     * по параметру hidden накладываю на готовом списке: разделов в разделе немного.
     *
     * @param Section $c
     * @return Section[]
     */
    private function children(Section $c): array
    {
        $items = $this->siblings($c);

        if (!isset($this->params['hidden']) || (string)$this->params['hidden'] === '') {
            return $items;
        }

        $want = filter_var($this->params['hidden'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($want === null) {
            return $items;
        }

        return array_values(array_filter(
            $items,
            // isHidden() отдаёт значение колонки как его читает ядро: 0 или 1, а не bool
            static fn(Section $s): bool => (bool)$s->isHidden() === $want
        ));
    }

    /**
     * Есть ли у пользователя права на раздел.
     *
     * @param int $permission PERM_CAT_*
     * @param Section $c
     * @return bool
     */
    private function can(int $permission, Section $c): bool
    {
        return $this->user ? (bool)$this->user->allowCat($permission, $this->rightsOf($c)) : false;
    }

    /**
     * Раздел, по которому проверяют права.
     *
     * Section::allowAccess() спрашивает права самого раздела, а ядро создаёт раздел-ссылку
     * без бита наследования: своих прав у ссылки нет, и после создания её не увидел бы
     * никто, кроме администратора. Смотрят на раздел, на который ссылается ссылка:
     * тогда созданный раздел-ссылку правит и удаляет тот же агент.
     *
     * @param Section $c
     * @return Section
     */
    private function rightsOf(Section $c): Section
    {
        if (!$c->isLink()) {
            return $c;
        }

        try {
            $target = $c->prototype;
        } catch (\Throwable $e) {
            // ссылка могла остаться на удалённый раздел
            return $c;
        }

        return $target instanceof Section ? $target : $c;
    }

    /**
     * Раздел, куда переставляют или копируют раздел, и проверки этого места.
     *
     * @param Section $c раздел, который двигают
     * @param string $key имя параметра: parent или dest
     * @param array<string,string> $errors
     * @return Section|null null, если параметр не прислан или проверки не прошли
     */
    private function destination(Section $c, string $key, array &$errors): ?Section
    {
        if (!isset($this->params[$key]) || (string)$this->params[$key] === '') {
            return null;
        }

        try {
            $dest = Content::findCatalog($this->params[$key]);
        } catch (NotFound $e) {
            $errors[$key] = $e->getMessage();
            return null;
        }

        if ($dest->isRoot()) {
            $errors[$key] = 'В корень сайта раздел не переносят: он останется без сервера и на сайте не откроется';
            return null;
        }

        if ($dest->isLink()) {
            $errors[$key] = 'В раздел-ссылку раздел не переносят: выбирайте раздел, на который она ссылается';
            return null;
        }

        if ((int)$dest->id === (int)$c->id) {
            $errors[$key] = 'Раздел не может стоять внутри самого себя';
            return null;
        }

        if (in_array((int)$dest->id, array_map('intval', $c->getSubs()), true)) {
            $errors[$key] = 'Раздел не переносят внутрь его же подраздела';
            return null;
        }

        if (!$this->can(PERM_CAT_ADMIN, $dest)) {
            $this->checkCatalogRight(PERM_CAT_ADMIN, $dest);
            return null;
        }

        return $dest;
    }

    /**
     * Свободен ли alias раздела на новом месте.
     *
     * Section::save() проверяет alias только у теперешнего родителя, а move() его вообще
     * не проверяет. Переношу раздел с занятым именем - и на новом месте появляется
     * раздел, который не открыть, поэтому смотрю сам.
     *
     * @param Section $c
     * @param Section $dest
     * @param array<string,string> $errors
     * @return bool
     */
    private function aliasIsFree(Section $c, Section $dest, array &$errors): bool
    {
        $alias = trim((string)($this->params['alias'] ?? $c->alias));

        try {
            $taken = $dest->getChildByAlias($alias);
        } catch (\Throwable $e) {
            $taken = false;
        }

        if ($taken && (int)$taken->id !== (int)$c->id) {
            $errors['parent'] = sprintf(
                'В разделе "%s" уже есть подраздел с alias "%s"',
                $dest->getName(),
                $alias
            );
            return false;
        }

        return true;
    }

    /**
     * Раздел, на который ссылаются: параметр target.
     *
     * @param array<string,string> $errors
     * @param bool $required нужен ли раздел, когда параметр не прислан
     * @return Section|null
     */
    private function referent(array &$errors, bool $required): ?Section
    {
        if (!isset($this->params['target']) || (string)$this->params['target'] === '') {
            if ($required) {
                $errors['target'] = 'Для раздела-ссылки укажите target: id или путь раздела, на который он ссылается';
            }
            return null;
        }

        try {
            $target = Content::findCatalog($this->params['target']);
        } catch (NotFound $e) {
            $errors['target'] = $e->getMessage();
            return null;
        }

        if ($target->isRoot()) {
            $errors['target'] = 'Корень сайта разделом-ссылкой не делают';
            return null;
        }

        if ($target->isLink()) {
            $errors['target'] = 'Ссылка на раздел-ссылку не работает: ссылайтесь на настоящий раздел';
            return null;
        }

        if ((int)$target->id === (int)($this->params['id'] ?? 0)) {
            $errors['target'] = 'Раздел не может ссылаться сам на себя';
            return null;
        }

        $this->checkCatalogRight(PERM_CAT_VIEW, $target);

        return $target;
    }

    /**
     * Тип материалов по alias или номеру.
     *
     * @param mixed $ref
     * @param array<string,string> $errors
     * @return ObjectDefinition|null
     */
    private function materialType($ref, array &$errors): ?ObjectDefinition
    {
        try {
            $od = Content::findType($ref);
        } catch (NotFound $e) {
            $errors['typ'] = $e->getMessage();
            return null;
        }

        if ((int)$od->id === Section::TYPE || (int)$od->id === User::TYPE) {
            $errors['typ'] = 'Разделы и учётные записи типом материалов раздела быть не могут';
            return null;
        }

        return $od;
    }

    /**
     * Подходящий ли шаблон для раздела на сервере этого раздела.
     *
     * @param Section $at
     * @param string $template
     * @return string|null сообщение или null, если шаблон подходит
     */
    private function templateProblem(Section $at, string $template): ?string
    {
        if ($template === '') {
            // пустой шаблон - раздел берёт шаблон сервера, как делает форма
            return null;
        }

        if (!preg_match('#^[A-Za-z0-9_.\-/]+\.php$#', $template) || str_contains($template, '..')) {
            return 'Шаблон раздела задают файлом .php внутри каталога шаблонов сервера';
        }

        $dir = $this->templateDir($at);
        $root = $dir ? realpath($dir) : false;
        $path = $root ? realpath($root . '/' . $template) : false;

        if (!$path || !is_file($path) || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
            return sprintf('Файл шаблона "%s" не найден в каталоге шаблонов сервера', $template);
        }

        return null;
    }

    /**
     * Каталог шаблонов сервера, которому принадлежит раздел.
     *
     * @param Section $c
     * @return string|null
     */
    private function templateDir(Section $c): ?string
    {
        try {
            $server = $c->isServer() ? $c : $c->getParentServer();
        } catch (\Throwable $e) {
            $server = false;
        }

        if ($server && $server->templateDir) {
            return DOCROOT . $server->templateDir;
        }

        return defined('TEMPLATES_DIR') ? TEMPLATES_DIR : null;
    }

    /**
     * Бит способа автоалиаса по цифре из запроса.
     *
     * @param int $type 1 - как название, 2 - транслитерацией, 3 - по номеру
     * @return int
     */
    private function autoaliasBits(int $type): int
    {
        if ($type === 3) {
            return Section::AUTOALIAS_ID;
        }

        if ($type === 2) {
            return Section::AUTOALIAS_TRANSLIT;
        }

        return 0;
    }

    /**
     * Сколько в разделе материалов и подразделов.
     *
     * @param Section $c
     * @return array{materials:int,drafts:int,subsections:int}
     */
    private function counts(Section $c): array
    {
        $out = ['materials' => 0, 'drafts' => 0, 'subsections' => 0];

        try {
            $out['subsections'] = (int)$c->getChildren()->hidden(true)->getCountAll();
        } catch (\Throwable $e) {
            // у раздела может не быть узла в дереве
        }

        try {
            $out['materials'] = (int)$c->getMaterials()->getCountAll();
            $out['drafts'] = (int)$c->getMaterials()->unpublished()->getCountAll();
        } catch (\Throwable $e) {
            // в разделе может не быть типа материалов
        }

        return $out;
    }

    /**
     * Раздел одним абзацем: где он и сколько в нём записей.
     *
     * @param Section $c
     * @return array
     */
    private function summary(Section $c): array
    {
        $counts = $this->counts($c);

        return [
            'id'            => (int)$c->id,
            'name'          => (string)$c->getName(),
            'alias'         => (string)$c->alias,
            'url'           => (string)$c->getUrl(),
            'is_link'       => $c->isLink(),
            'materials'     => $counts['materials'],
            'drafts'        => $counts['drafts'],
            'subsections'   => $counts['subsections'],
        ];
    }

    /**
     * Что уйдёт вместе с разделом: он сам и его подразделы.
     *
     * @param Section $c
     * @return array
     */
    private function subtree(Section $c): array
    {
        $items = [$this->summary($c)];

        if ($c->isLink()) {
            // у ссылки ни материалов, ни подразделов своих нет
            return $items;
        }

        foreach ($c->getSubs() as $id) {
            if ((int)$id === (int)$c->id) {
                continue;
            }

            try {
                $items[] = $this->summary(Catalog::getById((int)$id));
            } catch (\Throwable $e) {
                // раздел мог остаться в дереве без строки в dir_data
            }
        }

        return $items;
    }

    /**
     * Переезд раздела в отчёте без записи.
     *
     * @param Section $c
     * @param Section $dest
     * @return array
     */
    private function moving(Section $c, Section $dest): array
    {
        return [
            'field' => 'parent',
            'title' => 'Родительский раздел',
            'from'  => $c->parent->getName() . ' (' . $c->parent->getUrl() . ')',
            'to'    => $dest->getName() . ' (' . $dest->getUrl() . ')',
        ];
    }

    /**
     * Раздел заново таким, каким он стал после записи.
     *
     * Section::update() заменяет объекту поля, но не свойства: alias, name, hidden и биты
     * type до конца запроса остаются прежними, а кэш getById() закрыт от сброса. Поэтому
     * читают строку dir_data, и раздел собирает штатный Catalog::fetch().
     *
     * @param int $id
     * @return Section
     * @throws NotFound когда раздел исчез
     */
    private function reload(int $id): Section
    {
        $fields = Application::getInstance()->getConn()->fetchAssoc(
            'SELECT A.*, B.level, B.id as node_id FROM dir_data A LEFT JOIN dir_structure B ON (A.id=B.data_id) WHERE A.id = ?',
            [$id]
        );

        if (!$fields) {
            throw new NotFound(sprintf('Раздел с id=%d не найден', $id));
        }

        return Catalog::fetch($fields);
    }

    /**
     * Значение параметра как да или нет.
     *
     * @param string $name
     * @return bool
     * @throws Form когда прислано не 0 и не 1
     */
    private function flag(string $name): bool
    {
        if (!isset($this->params[$name]) || (string)$this->params[$name] === '') {
            return false;
        }

        $value = filter_var($this->params[$name], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($value === null) {
            throw new Form(sprintf('Параметр "%s" принимает 1 или 0', $name), $name);
        }

        return $value;
    }

    /**
     * Параметры запроса, которые разделу не пишут.
     *
     * @return array<string,string>
     */
    private function refused(): array
    {
        $errors = [];

        foreach (self::ADMIN_PARAMS as $param => $message) {
            if (array_key_exists($param, $this->params) && !empty($this->params[$param])) {
                $errors[$param] = $message;
            }
        }

        return $errors;
    }

    /**
     * Ответ, когда правка не просит никаких изменений.
     *
     * @return JsonModel
     */
    private function nothingChanged(): JsonModel
    {
        $this->getResponse()->setStatusCode(422);

        return new JsonModel([
            'success' => false,
            'error'   => [
                'message' => 'Нечего менять: пришлите название, alias, шаблон, тип материалов, hidden или поля раздела',
            ],
        ]);
    }

    /**
     * Ответ с описанием раздела и значениями его полей.
     *
     * @param Section $c
     * @param string $message что сообщить клиенту
     * @return JsonModel
     */
    private function answered(Section $c, string $message = ''): JsonModel
    {
        $res = ['success' => true, 'data' => Content::section($c, true)];

        if ($message !== '') {
            $res['message'] = $message;
        }

        return new JsonModel($res);
    }
}
