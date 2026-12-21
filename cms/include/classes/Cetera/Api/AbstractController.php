<?php
/**
 * Fastsite CMS 3
 *
 * @package FastsiteCMS
 * @version $Id$
 * @author Roman Romanov <nicodim@mail.ru>
 **/

namespace Cetera\Api;

use Laminas\Mvc\Controller\AbstractRestfulController,
    Laminas\View\Model\JsonModel;
use Laminas\Stdlib\RequestInterface as Request;
use Laminas\Stdlib\ResponseInterface as Response;
use Cetera\Application;
use Cetera\Event;
use Cetera\User;

/**
 * Базовый класс контроллеров REST API.
 *
 * Действия закрыты, пока контроллер сам не объявил их открытыми в publicActions.
 * Запрос без токена или с неверным токеном получает 401, токен пользователя без
 * нужных полномочий — 403. Токен выдаёт POST /api/getToken по логину и паролю;
 * ключ подписи задают настройкой api_jwt_key в .prefs, срок действия — api_jwt_lifetime.
 *
 * Контроллер вызывают и изнутри сайта: так работают инструменты MCP-сервера и
 * ИИ-ассистент. Вызывающий код называет пользователя сам — см. setInternalUser().
 *
 * @package FastsiteCMS
 * @api
 */
class AbstractController extends AbstractRestfulController
{
    /**
     * Действия, доступные без токена. Список пуст по умолчанию: закрытый API
     * безопаснее открытого, а открытое действие называет сам контроллер.
     *
     * Указываются имя действия из адреса (для /api/structure/types это "types")
     * и методы REST, которые контроллер выбирает по HTTP-запросу без действия в
     * адресе: "getList", "get", "create", "update", "delete", "replaceList",
     * "patch", "patchList", "deleteList".
     *
     * @var string[]
     */
    protected $publicActions = [];

    /**
     * Группы, членство в которых проверяют у владельца токена. По умолчанию запрос
     * идёт от пользователя back office, которого отдельно включили в группу API.
     * Права на разделы добавляет контроллер - см. checkCatalogRight().
     *
     * @var int[]
     */
    protected $requiredRights = [GROUP_BACKOFFICE, GROUP_API];

    /**
     * Действия, открытые в любом контроллере: выдача токена и служебные методы HTTP
     * @var string[]
     */
    private const ALWAYS_PUBLIC = ['gettoken', 'options', 'head'];

    /** Попыток получить токен с одного адреса в минуту, если api_login_limit не задан */
    private const LOGIN_LIMIT = 10;

    /**
     * Ошибки ядра, которые означают отвергнутые значения, а не сбой сайта.
     * Их сохраняют в журнал как есть, поэтому в ответе остаётся только текст.
     *
     * @var int[]
     */
    private const REJECTED_CODES = [
        \Cetera\Exception\CMS::INVALID_PARAMS,
        \Cetera\Exception\CMS::MATERIALS_LIMIT,
    ];

    /**
     * Параметры запроса: строка запроса и тело
     * @var array
     */
    protected $params = [];

    /**
     * Пользователь, чей токен предъявлен в запросе
     * @var User|null
     */
    public $user = null;

    /**
     * Пользователя назвал вызывающий код сайта, а не токен в заголовке
     * @var bool
     */
    private $internalUser = false;

    /** Причина, по которой запрос не авторизован */
    private ?string $authError = null;

    /** Короткая метка токена: по ней в журнале аудита находят изменения агента */
    private ?string $tokenTag = null;

    /**
     * @internal
     */
    public function dispatch(Request $request, ?Response $response = null)
    {
        try {
            if (!$response) {
                $response = Application::getInstance()->getResponse();
            }
            // код ответа клиенту отдаёт ответ приложения, а не тот, что создаёт
            // getResponse() без переданного - иначе 401 и 403 уходят как 200
            $this->response = $response;

            $this->collectParams($request);
            $this->authorize();
            return parent::dispatch($request, $response);
        }
        catch (\Exception $e){
            return $this->serverErrorAction($e);
        }
    }

    /**
     * Собирает параметры запроса в $params.
     *
     * Параметры строки подходят и к GET, и к POST: раньше читалось только тело,
     * поэтому GET /api/entity/materials/list?page=1 не видел ни page, ни items_per_page.
     * Значения из тела важнее значений из строки запроса.
     *
     * @param Request $request
     * @return void
     */
    private function collectParams(Request $request): void
    {
        if (!$request instanceof \Laminas\Http\Request) {
            return;
        }

        $data = $request->getQuery()->toArray();

        if ($this->requestHasContentType($request, self::CONTENT_TYPE_JSON)) {
            $body = $this->jsonDecode($request->getContent());
        }
        elseif ($request->isPost() || $request->isPut() || $request->isPatch() || $request->isDelete()) {
            $body = $request->getPost()->toArray();
        }
        else {
            $body = [];
        }

        if (is_array($body)) {
            $data = array_merge($data, $body);
        }

        foreach ($data as $key => $value) {
            $this->params[ strtolower($key) ] = $value;
        }
    }

    /**
     * Проверяет частоту запросов, а у закрытого действия — токен и полномочия.
     *
     * @return void
     * @throws \Exception с установленным кодом ответа
     */
    protected function authorize(): void
    {
        $action = $this->getActionName();

        // лимит частоты бережёт сайт от внешнего клиента; внутренний вызов —
        // не запросы прохожего, а шаги ассистента одного вошедшего пользователя
        if (!$this->internalUser) {
            $this->checkRateLimit($action);
        }

        if ($this->isPublic($action)) {
            // токен на открытом действии не обязателен, но если он предъявлен —
            // запоминаем пользователя, чтобы в журнале осталось, кто обращался
            $this->tryAuth();
            return;
        }

        $this->checkAuth($this->getRequiredRights());
    }

    /**
     * Полномочия, которые требуют закрытые действия контроллера.
     *
     * Класс с лишними таблицами или полями дополняет список - например, EntityController
     * добавляет GROUP_ADMIN для учётных данных.
     *
     * @return int[]
     */
    protected function getRequiredRights(): array
    {
        return $this->requiredRights;
    }

    /**
     * Имя действия, которое выполнит родитель.
     *
     * Если действия нет в адресе, AbstractRestfulController выбирает метод по
     * HTTP-запросу: GET без id — getList(), POST — create() и так далее.
     *
     * @return string
     */
    protected function getActionName(): string
    {
        $event      = $this->getEvent();
        $routeMatch = $event ? $event->getRouteMatch() : null;
        $request    = $this->getRequest();

        if (!$routeMatch || !$request instanceof \Laminas\Http\Request) {
            return 'default';
        }

        $action = $routeMatch->getParam('action', false);
        if ($action) {
            return $action;
        }

        $method = strtolower($request->getMethod());
        $id     = $this->getIdentifier($routeMatch, $request);

        switch ($method) {
            case 'get':
                return $id !== false ? 'get' : 'getList';
            case 'post':
                return 'create';
            case 'put':
                return $id !== false ? 'update' : 'replaceList';
            case 'patch':
                return $id !== false ? 'patch' : 'patchList';
            case 'delete':
                return $id !== false ? 'delete' : 'deleteList';
            default:
                return $method;
        }
    }

    /**
     * Открыто ли действие для запроса без токена
     *
     * @param string $action имя действия
     * @return bool
     */
    protected function isPublic(string $action): bool
    {
        $action = strtolower($action);

        if (in_array($action, self::ALWAYS_PUBLIC, true)) {
            return true;
        }

        foreach ($this->publicActions as $public) {
            if ($public === '*' || strtolower($public) === $action) {
                return true;
            }
        }

        return false;
    }

    /**
     * Токен из заголовка Authorization: Bearer <токен>
     *
     * @return string|null
     */
    public function getBearerToken()
    {
        $header = $this->getRequest()->getHeaders('Authorization');

        if ($header) {
            if (preg_match('/Bearer\s(\S+)/i', $header->getFieldValue(), $matches)) {
                return $matches[1];
            }
        }

        // часть серверов убирает заголовок до того, как он дойдёт до PHP
        return Token::fromRequest();
    }

    /**
     * Проверка авторизации
     *
     * @param int|int[]|null $groups группы, полномочия которых нужны для запроса
     * @return User
     * @throws \Exception с кодом 401 без токена и 403 при нехватке полномочий
     */
    public function checkAuth($groups = null)
    {
        // внутреннего пользователя проверил вызывающий код: сеанс админки или токен
        // MCP-сервера. Спрашивать у него группу API нельзя - редактор сайта состоит
        // в группе back office, а доступ к API ему не выдают. Полномочия на разделы
        // остаются: их проверяет checkCatalogRight() в действиях контроллера.
        if ($this->internalUser) {
            if (!$this->user || !$this->user->isEnabled()) {
                $this->getResponse()->setStatusCode(403);
                throw new \Exception('Пользователь недоступен');
            }

            return $this->user;
        }

        if (!$this->tryAuth()) {
            $this->getResponse()->setStatusCode(401);
            throw new \Exception('Ошибка авторизации: '.$this->authError);
        }

        foreach ((array)$groups as $group) {
            if (!$this->user->hasRight($group)) {
                $this->getResponse()->setStatusCode(403);
                throw new \Exception('Недостаточно полномочий');
            }
        }

        return $this->user;
    }

    /**
     * Пускает ли пользователь токена работать с разделом.
     *
     * Разрешения разделов задают группе пользователя обычными средствами CMS
     * (таблица users_groups_allow_cat), поэтому круг разделов агента ограничен уже
     * на уровне hasRight()/allowCat() и не зависит от того, откуда пришёл запрос.
     *
     * @param int|int[] $permission PERM_CAT_* разрешение; для списка достаточно одного
     * @param int|\Cetera\Catalog $catalog раздел или его id
     * @return \Cetera\User
     * @throws \Exception с кодом 403, если разрешения нет
     */
    protected function checkCatalogRight($permission, $catalog)
    {
        foreach ((array)$permission as $one) {
            if ($this->user && $this->user->allowCat($one, $catalog)) {
                return $this->user;
            }
        }

        $this->getResponse()->setStatusCode(403);
        throw new \Exception('Нет прав на раздел');
    }

    /**
     * Просит ли клиент показать изменения, не записывая их.
     *
     * @return bool
     */
    protected function isDryRun(): bool
    {
        $value = $this->params['dry_run'] ?? false;

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }

    /**
     * Ответ о значениях, которые не прошли проверку по схеме поля.
     *
     * Код 422 и карта поле => сообщение: агент правит одно поле и повторяет запрос,
     * вместо того чтобы разбирать текст исключения.
     *
     * @param array<string,string> $errors
     * @return JsonModel
     */
    protected function invalidFields(array $errors)
    {
        $this->getResponse()->setStatusCode(422);

        return new JsonModel([
            'success' => false,
            'errors'  => $errors,
            'error'   => ['message' => 'Значения полей не прошли проверку'],
        ]);
    }

    /**
     * Называет пользователем запроса того, кто уже вошёл на сайт.
     *
     * Так контроллер получают инструменты MCP-сервера и ИИ-ассистент: они строят запрос
     * внутри процесса, и предъявлять токен им не от чего. Проверку групп такой запрос
     * проходит без требования GROUP_API, доступ к разделам и запись в журнал аудита
     * остаются на месте.
     *
     * Метод доступен коду сайта: снаружи, из HTTP-запроса, пользователем не делится.
     *
     * @param User $user пользователь сеанса админки или владельца токена
     * @return $this
     */
    public function setInternalUser(User $user)
    {
        $this->user         = $user;
        $this->internalUser = true;

        return $this;
    }

    /**
     * Подставляет под токен пользователя. Не бросает исключение: на открытых
     * действиях неверный токен не мешает ответить.
     *
     * @return bool авторизован ли запрос
     */
    public function tryAuth(): bool
    {
        if ($this->user) {
            return true;
        }

        $token = $this->getBearerToken();
        if (!$token) {
            $this->authError = 'не передан токен';
            return false;
        }

        $user = Token::user($token, $this->authError);
        if (!$user) {
            return false;
        }

        $this->user     = $user;
        $this->tokenTag = Token::tokenId();

        $application = Application::getInstance();
        $application->setUser($user);
        $application->setRequestSource('API '.$this->tokenTag);

        return true;
    }

    /**
     * Не пускает запрос, если по нему превышена частота.
     *
     * Счётчик ведётся по адресу клиента: api_rate_limit ограничивает все запросы
     * к API, api_login_limit — только попытки получить токен.
     *
     * @param string $action имя действия
     * @return void
     * @throws \Exception с кодом 429
     */
    protected function checkRateLimit(string $action): void
    {
        $application = Application::getInstance();
        $ip          = $this->getIp();

        $limit = (int)$application->getVar('api_rate_limit');
        if ($limit && !RateLimiter::hit('api:'.$ip, $limit)) {
            $this->tooOften('Не больше '.$limit.' запросов в минуту');
        }

        if (in_array(strtolower($action), ['gettoken', 'auth'], true)) {
            $limit = (int)$application->getVar('api_login_limit');
            if (!$limit) {
                $limit = self::LOGIN_LIMIT;
            }
            if (!RateLimiter::hit('login:'.$ip, $limit)) {
                $this->tooOften('Слишком много попыток входа в API');
            }
        }
    }

    /**
     * @param string $message что сообщить клиенту
     * @return void
     * @throws \Exception
     * @internal
     */
    private function tooOften(string $message): void
    {
        $this->getResponse()->setStatusCode(429);
        throw new \Exception($message);
    }

    /**
     * Адрес клиента
     *
     * @return string
     */
    protected function getIp(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
    }

    /**
     * Ключ подписи токенов
     *
     * @return string
     * @throws \Exception если настройка api_jwt_key не задана
     */
    protected function getJwtKey()
    {
        return Token::key();
    }

    /**
     * Сколько живёт выданный токен, в секундах
     *
     * @return int
     */
    protected function getJwtLifetime()
    {
        return Token::lifetime();
    }

    /**
     * Выдаёт токен по логину и паролю пользователя.
     *
     * POST /api/getToken {"login":"...","password":"..."}
     *
     * Токен подписывают ключом api_jwt_key, живёт он api_jwt_lifetime секунд.
     * Попытку входа с неправильным паролем записывают в журнал аудита, пароль
     * в журнал не попадает.
     *
     * @return JsonModel
     * @api
     */
    public function getTokenAction()
    {
        if (!$this->checkParams(['login']) || !$this->checkParams(['password'])) {
            return $this->invalidParams();
        }

        $user = null;
        if (isset($this->params['login'])) $user = User::getByLogin($this->params['login']);
        if (!$user && isset($this->params['email'])) $user = User::getByEmail($this->params['email']);

        if (!$user || !$user->isEnabled() || !$user->checkPassword($this->params['password'])) {
            Event::trigger(EVENT_CORE_BO_LOGIN_FAIL, [
                'message' => 'Login: '.$this->params['login'].', IP: '.$this->getIp().', через API'
            ]);
            $this->getResponse()->setStatusCode(401);
            throw new \Exception('Неправильный логин или пароль');
        }

        if (!$user->allowBackOffice() || !$user->hasRight(GROUP_API)) {
            $this->getResponse()->setStatusCode(403);
            throw new \Exception('У пользователя нет доступа к API');
        }

        $issued = Token::issue($user);

        Application::getInstance()->setUser($user);
        Application::getInstance()->setRequestSource('API '.$issued['jti']);
        Event::trigger(EVENT_CORE_BO_LOGIN_OK, [
            'message' => 'Логин: '.$user->getName().', IP: '.$this->getIp().', через API'
        ]);

        return new JsonModel([
            'success' => true,
            'data' => [
                'token'      => $issued['token'],
                'token_id'   => $issued['jti'],
                'expires_in' => $issued['expires_in'],
            ]
        ]);
    }

    /**
     * Ответ об ошибке в формате JSON. Код ответа остаётся тем, что установил
     * проверяющий код: 401, 403, 429; 500 ставят, если код ещё не установлен.
     *
     * Ошибку поля, которую ядро бросает при сохранении, отдаём как 422 с картой
     * ошибок: материал с занятым alias - обычная ситуация для агента, а не сбой сайта.
     * Как и отсутствующий объект: по NotFound получается 404.
     *
     * @param \Exception $exception
     * @return JsonModel
     */
    public function serverErrorAction($exception)
    {
        if ($exception instanceof \Cetera\Exception\Form && $exception->field) {
            $this->getResponse()->setStatusCode(422);

            return new JsonModel([
                'success' => false,
                'errors' => [$exception->field => $exception->getMessage()],
                'error' => ['message' => $exception->getMessage()],
            ]);
        }

        if ($exception instanceof NotFound) {
            $this->getResponse()->setStatusCode(404);

            return new JsonModel([
                'success' => false,
                'error' => ['message' => $exception->getMessage()],
            ]);
        }

        if ($exception instanceof \Cetera\Exception\CMS
            && in_array($exception->getCode(), self::REJECTED_CODES, true)) {
            $this->getResponse()->setStatusCode(422);

            return new JsonModel([
                'success' => false,
                'error' => ['message' => $exception->getMessage()],
            ]);
        }

        $code = $this->getResponse()->getStatusCode();
        if ($code < 300 || $code >= 500) {
            $this->getResponse()->setStatusCode(500);
        }
        return new JsonModel([
            'success' => false,
            'error' => [
                'message' => $exception->getMessage()
            ]
        ]);
    }

    /**
     * Проверка обязательных параметров
     *
     * @param string[] $params имена параметров
     * @return bool
     */
    public function checkParams($params)
    {
        foreach ($params as $param) {
            if (!isset($this->params[ $param ])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Ответ о неправильных параметрах
     *
     * @return JsonModel
     */
    public function invalidParams()
    {
        $t = Application::getInstance()->getTranslator();

        return new JsonModel([
            'success' => false,
            'error' => [
                'message' => $t->_('Неправильные параметры')
            ]
        ]);
    }
}
