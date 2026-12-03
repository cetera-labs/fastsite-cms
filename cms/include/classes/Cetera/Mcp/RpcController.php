<?php
/**
 * Fastsite CMS 3
 *
 * Точка входа MCP-сервера: адрес /mcp, транспорт Streamable HTTP.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Mcp;

use Cetera\Api\AbstractController;
use Laminas\Http\Header\ContentType;
use Laminas\Http\Request;

/**
 * Принимает JSON-RPC сообщения MCP-клиента.
 *
 * Вход тот же, что у REST API: токен из Authorization: Bearer, полномочия
 * GROUP_BACKOFFICE|GROUP_API, лимит api_rate_limit и метка токена в журнале аудита -
 * всё это делает Cetera\Api\AbstractController до вызова действия. Инструменты правят
 * контент теми же контроллерами API, поэтому отдельного выключателя серверу не нужно:
 * у пользователя без GROUP_API запрос не проходит авторизацию.
 *
 * Транспорт Streamable HTTP без сессий: на POST отвечаем одним JSON, уведомления -
 * кодом 202 и пустым телом. Событийный поток (GET с text/event-stream) не открываем,
 * поэтому на GET сервер отвечает 405.
 *
 * Действие отдаёт строку, а не JsonModel: тело и заголовки сервер собирает сам, и
 * пустой ответ 202 JsonStrategy не создал бы.
 *
 * @package FastsiteCMS
 */
class RpcController extends AbstractController
{
    /**
     * POST /mcp - одно сообщение, пакет сообщений или уведомление.
     *
     * @return string тело ответа; пустая строка, если отвечать не на что
     * @api
     */
    public function rpcAction()
    {
        $request = $this->getRequest();

        if (!$request instanceof Request) {
            return $this->send(400, Protocol::parseError('Ожидаю HTTP-запрос'));
        }

        if (strtoupper($request->getMethod()) !== 'POST') {
            // состояния сервер не ведёт, и событийный поток ему не нужен
            return $this->send(405, null);
        }

        $origin = $this->header($request, 'Origin');
        if ($origin !== '' && !$this->trusted($origin)) {
            return $this->send(403, null);
        }

        $version = $this->header($request, 'MCP-Protocol-Version');
        if ($version !== '' && !Protocol::supports($version)) {
            return $this->send(
                400,
                Protocol::error(null, Protocol::INVALID_REQUEST, 'Версию протокола "'.$version.'" сервер не поддерживает')
            );
        }

        $raw = (string)$request->getContent();
        $message = json_decode($raw, true);

        if ($raw === '' || $message === null || json_last_error() !== JSON_ERROR_NONE) {
            return $this->send(400, Protocol::parseError('Тело запроса не разобралось как JSON'));
        }

        $protocol = new Protocol(new Tools($this->user));

        $answer = $protocol->handle($message);

        return $this->send((int)$answer['status'], $answer['body']);
    }

    /**
     * Собирает ответ: код, тип содержимого и тело.
     *
     * @param int $status
     * @param array|null $body null - отвечают без тела
     * @return string
     */
    private function send(int $status, ?array $body): string
    {
        $response = $this->getResponse();
        $response->setStatusCode($status);

        if ($body === null) {
            $response->setContent('');
            return '';
        }

        // ответ приходит с Content-Type text/plain: addHeader() ставит объект на его место,
        // addHeaderLine() только дописал бы второй заголовок
        $response->getHeaders()->addHeader(ContentType::fromString('Content-Type: application/json; charset=utf-8'));

        return Tools::json($body);
    }

    /**
     * Значение заголовка запроса пустой строкой, когда заголовка нет.
     *
     * @param Request $request
     * @param string $name
     * @return string
     */
    private function header(Request $request, string $name): string
    {
        $header = $request->getHeader($name);

        return $header ? (string)$header->getFieldValue() : '';
    }

    /**
     * Совпадает ли источник запроса с адресом сайта.
     *
     * Страница другого сайта не должна получать доступ к контенту через браузер
     * пользователя, поэтому сервер принимает только свой собственный Origin.
     *
     * @param string $origin
     * @return bool
     */
    private function trusted(string $origin): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);

        if (!$host) {
            return false;
        }

        $current = (string)($_SERVER['HTTP_HOST'] ?? '');
        $current = (string)preg_replace('/:\d+$/', '', $current);

        return strtolower($host) === strtolower($current);
    }
}
