<?php
/**
 * Fastsite CMS 3
 *
 * Вызов действий REST API из MCP-сервера: тот же код, что работает по адресу /api.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Mcp;

use Cetera\Api\AbstractController;
use Cetera\Application;
use Cetera\User;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\RouteMatch;
use Laminas\Stdlib\Parameters;
use Laminas\View\Model\ModelInterface;

/**
 * Дёргает контроллеры Cetera\Api внутри процесса сайта.
 *
 * MCP-серверу нужен тот же доступ к контенту, что даёт REST API: проверка значений по
 * схеме типа, полномочия на раздел, dry_run и запись в журнал аудита. Дублировать это
 * в инструментах нельзя - правка разошлась бы с API. Поэтому инструмент собирает
 * синтетический HTTP-запрос и передаёт его контроллеру, как это делает cms/fo.php.
 *
 * Пользователя подставляют своего: токен MCP-сервер уже проверил, и приложение знает,
 * кто автор изменения.
 *
 * @package FastsiteCMS
 */
class Api
{
    /**
     * @param User|null $user пользователь токена, от имени которого идут правки
     */
    public function __construct(private ?User $user = null)
    {
    }

    /**
     * Выполняет действие контроллера API и возвращает его ответ как массив.
     *
     * Тело ответа читает из модели, а не из ответа: cms/fo.php сериализует модель
     * сам, через JsonStrategy, и в процессе этого никто не делает.
     *
     * Пустое $action оставляют тем контроллерам, у которых нет действия по имени:
     * у StructureController есть только getList(), и Laminas иначе ответил бы 404.
     *
     * @param class-string<AbstractController> $controller класс контроллера
     * @param string $action действие из адреса, например "create" или "list"; пусто - по методу HTTP
     * @param array $params параметры запроса
     * @param string $method POST отдаёт параметры телом JSON, GET - строкой запроса
     * @return array{status:int, body:array} код ответа и его тело
     * @api
     */
    public function call(string $controller, string $action, array $params = [], string $method = 'POST'): array
    {
        if (!class_exists($controller)) {
            throw new \Exception('Контроллер ' . $controller . ' не найден');
        }

        // конструктора с параметрами у Laminas\Http\Request нет: поля заполняют сеттерами
        $request = new Request();
        $request->setMethod($method);
        $request->setUri($this->uri($action));

        $matches = ['controller' => $controller];
        if ($action !== '') {
            $matches['action'] = $action;
        }

        if ($method === 'GET') {
            // строку запроса контроллер читает так же, как тело JSON
            $request->setQuery(new Parameters($params));
        }
        else {
            $request->getHeaders()->addHeaderLine('Content-Type', 'application/json');
            $request->setContent((string)json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $response = new Response();

        $event = new MvcEvent();
        $event->setRouter(Application::getInstance()->getRouter());
        $event->setRouteMatch(new RouteMatch($matches));

        /** @var AbstractController $c */
        $c = new $controller();
        $c->setEvent($event);

        // токен MCP-сервер проверил сам: пользователем делимся, чтобы контроллер
        // не требовал заголовка Authorization и не спрашивал группу у внутреннего вызова
        if ($this->user) {
            $c->setInternalUser($this->user);
        }

        $model = $c->dispatch($request, $response);

        return ['status' => (int)$response->getStatusCode() ?: 200, 'body' => $this->body($model)];
    }

    /**
     * Адрес сайта, который подставляют в запрос контроллеру. По нему ядро строит
     * полные ссылки в ответе, поэтому важен домен, а не путь.
     *
     * @param string $action
     * @return string
     */
    private function uri(string $action): string
    {
        return self::host() . '/api/' . $action;
    }

    /**
     * Scheme и домен текущего запроса - на них проверяют относительные адреса
     * инструментов page_html и screenshot.
     *
     * @return string вида "http://localhost:8090"
     * @api
     */
    public static function host(): string
    {
        $scheme = (($_SERVER['HTTPS'] ?? '') === 'on' || (int)($_SERVER['SERVER_PORT'] ?? 80) === 443)
            ? 'https'
            : 'http';

        return $scheme . '://' . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    }

    /**
     * Превращает ответ контроллера в массив.
     *
     * @param mixed $model
     * @return array
     */
    private function body($model): array
    {
        if ($model instanceof ModelInterface) {
            $model = $model->getVariables();
        }

        if ($model instanceof Response) {
            $model = json_decode($model->getContent(), true);
        }

        return is_array($model) ? $model : ['data' => $model];
    }
}
