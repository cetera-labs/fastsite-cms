<?php
/**
 * Fastsite CMS 3
 *
 * Чтение объектов сайта через ORM: /api/entity/<объект>[/list][/<id>].
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Api;

use Laminas\View\Model\JsonModel;
use Cetera\Application;
use Doctrine\Inflector\InflectorFactory;
use Laminas\Stdlib\RequestInterface as Request;
use Laminas\Stdlib\ResponseInterface as Response;
use Cetera\ORM\Paginator;

/**
 * Отдаёт строки таблицы как список сущностей Doctrine.
 *
 * Маршрут задан в cms/fo.php: "/api/entity[/:entity][/:action][/:id]". Все действия
 * требуют токен пользователя back office, а учётные данные, сеансы и журнал аудита —
 * токен администратора.
 *
 * @package FastsiteCMS
 */
class EntityController extends AbstractController
{
    /**
     * Таблицы с учётными данными, сеансами и журналом. Их читают только
     * администраторы: в этих строках лежат хэши паролей и токены входа в back office.
     *
     * @var string[]
     */
    protected $adminOnlyEntities = [
        'users',
        'users_auth',
        'users_external',
        'users_groups',
        'users_groups_allow_cat',
        'users_groups_deny_filesystem',
        'users_groups_membership',
        'session_data',
        'vars',
        'vars_servers',
        'event_log',
    ];

    /**
     * Поля, которых нет в ответе ни для кого: в них хэши паролей. Доступ к таблице
     * учётных записей и так требует GROUP_ADMIN, но выдавать секретные строки
     * незачем даже администратору.
     *
     * @var string[]
     */
    protected $secretFields = ['password'];

    /**
     * Строк в ответе, если клиент не попросил меньше
     */
    private const DEFAULT_ITEMS = 10;

    /**
     * Больше этого числа строк за раз не отдаём
     */
    private const MAX_ITEMS = 1000;

    private $inflector;

    /** Класс сущности, к которой обращён запрос */
    private $entity;

    /** Имя объекта из адреса, таким, каким его прислал клиент */
    private $alias;

    /**
     * @internal
     */
    public function dispatch(Request $request, ?Response $response = null)
    {
        $this->inflector = InflectorFactory::create()->build();
        $this->alias  = (string)$this->getEvent()->getRouteMatch()->getParam('entity');
        $this->entity = 'Cetera\Entity\\'.$this->inflector->classify( $this->alias );

        return parent::dispatch($request, $response);
    }

    /**
     * Полномочия закрытых действий: доступ в back office, для закрытых таблиц —
     * ещё и администрирование.
     *
     * @return int[]
     */
    protected function getRequiredRights(): array
    {
        $rights = parent::getRequiredRights();

        if (in_array($this->alias, $this->adminOnlyEntities, true)
            || str_starts_with($this->alias, 'users_')) {
            $rights[] = GROUP_ADMIN;
        }

        return $rights;
    }

    public function defaultAction()
    {
        return $this->listAction();
    }

    /**
     * Список строк объекта: page и items_per_page берут из запроса.
     *
     * @return JsonModel
     */
    public function listAction()
    {
        $entity = $this->entityClass();

        $page = (int)($this->params['page'] ?? 1);
        if ($page < 1) {
            $page = 1;
        }

        $items = (int)($this->params['items_per_page'] ?? self::DEFAULT_ITEMS);
        if ($items < 1) {
            $items = self::DEFAULT_ITEMS;
        }
        if ($items > self::MAX_ITEMS) {
            $items = self::MAX_ITEMS;
        }

        $query = Application::getInstance()->getEntityManager()->createQueryBuilder()
                               ->select('e')
                               ->from($entity, 'e')
                               ->setFirstResult( $items*($page-1) )
                               ->setMaxResults( $items );

        $paginator = new Paginator($query);

        $res = [
            'success' => true,
            'total' => count($paginator),
            'data' => $this->rows($paginator->asArray()),
        ];

        return new JsonModel( $res );
    }

    /**
     * Готовит строки списка к ответу: разворачивает сущности в массивы и убирает
     * секретные поля, служебные ключи Doctrine и объект даты.
     *
     * @param iterable $entities
     * @return array
     */
    private function rows(iterable $entities): array
    {
        $rows = json_decode(json_encode($entities, JSON_PARTIAL_OUTPUT_ON_ERROR), true);

        if (!is_array($rows)) {
            return [];
        }

        return array_values($this->clean($rows));
    }

    /**
     * Убирает из строки то, чего в таблице нет: пароли, ключи Proxy Doctrine и
     * карту полей DateTime, в которую её превращает json_encode.
     *
     * @param array $row
     * @return array|string
     */
    private function clean(array $row): array|string
    {
        if (self::isDateTime($row)) {
            // остальные адреса API отдаёт дату до секунд, и здесь та же форма
            return (string)preg_replace('~\.\d+$~', '', $row['date']);
        }

        foreach ($row as $key => $value) {
            // __initializer__ и __cloner__ служат ORM, полями таблицы они не бывают
            if (in_array($key, $this->secretFields, true) || str_starts_with((string)$key, '__')) {
                unset($row[$key]);
                continue;
            }
            if (is_array($value)) {
                $row[$key] = $this->clean($value);
            }
        }

        return $row;
    }

    /**
     * json_encode объекта DateTime: три поля date, timezone_type и timezone.
     *
     * @param array $value
     * @return bool
     */
    private static function isDateTime(array $value): bool
    {
        return count($value) === 3 && isset($value['date'], $value['timezone_type'], $value['timezone']);
    }

    /**
     * Класс сущности по имени объекта из адреса.
     *
     * Ядро генерирует классы только для таблиц-объектов, поэтому неизвестное имя
     * даёт 404: без проверки Doctrine бросает исключение, и в ответ уходит стек
     * вызовов с путями на сервере.
     *
     * @return string
     * @throws \Exception с кодом 404
     */
    private function entityClass(): string
    {
        if (!class_exists($this->entity)) {
            $this->getResponse()->setStatusCode(404);
            throw new \Exception('Объект "'.$this->alias.'" не найден');
        }

        return $this->entity;
    }
}
