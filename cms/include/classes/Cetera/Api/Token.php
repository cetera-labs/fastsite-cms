<?php
/**
 * Fastsite CMS 3
 *
 * Токен доступа к REST API сайта.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Api;

use Cetera\Application;
use Cetera\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * Выпускает и проверяет JWT, которым авторизуют запросы к API.
 *
 * API принимает токен в заголовке "Authorization: Bearer <токен>". Выдают токен по
 * логину и паролю - POST /api/getToken, либо заранее из своего скрипта: Token::issue().
 *
 * Ключ подписи и срок жизни задают настройками .prefs: api_jwt_key и api_jwt_lifetime.
 * Без api_jwt_key API не работает ни на одном запросе с токеном.
 *
 * @package FastsiteCMS
 * @api
 */
class Token
{
    /** алгоритм подписи */
    private const ALG = 'HS256';

    /** метка последнего проверенного токена: её пишут в журнал аудита */
    private static ?string $lastId = null;

    /**
     * Токен из заголовка Authorization текущего запроса
     *
     * @return string|null null — заголовка нет
     * @api
     */
    public static function fromRequest(): ?string
    {
        // php-fpm передаёт заголовок как есть, Apache его убирает - там помогает
        // REDIRECT_HTTP_AUTHORIZATION или SetEnvIfNoCase Authorization
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

        if (preg_match('/Bearer\s+(\S+)/i', (string)$header, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Ключ подписи токенов
     *
     * @return string
     * @throws \Exception если настройка не задана
     * @api
     */
    public static function key(): string
    {
        $key = Application::getInstance()->getVar('api_jwt_key');
        if (!$key) {
            throw new \Exception('Не задан api_jwt_key');
        }
        return (string)$key;
    }

    /**
     * Сколько живёт выданный токен, в секундах
     *
     * @return int
     * @api
     */
    public static function lifetime(): int
    {
        $lifetime = (int)Application::getInstance()->getVar('api_jwt_lifetime');
        if (!$lifetime) {
            $lifetime = 60*60*24;
        }
        return $lifetime;
    }

    /**
     * Выпускает токен для пользователя.
     *
     * @param User $user пользователь, чьи права проверяют по токену
     * @param int|null $lifetime секунд действия; по умолчанию api_jwt_lifetime
     * @return array{token:string, jti:string, expires_in:int} токен, его метка и срок
     * @api
     */
    public static function issue(User $user, ?int $lifetime = null): array
    {
        if (!$lifetime) {
            $lifetime = self::lifetime();
        }

        // метка токена: по ней в журнале аудита находят, каким токеном сделали изменение
        $jti = bin2hex(random_bytes(8));

        $domain = Application::getInstance()->getServer()?->domain ?? '';

        $payload = [
            'iss' => $domain,
            'aud' => $domain,
            'iat' => time(),
            'nbf' => time(),
            'exp' => time() + $lifetime,
            'jti' => $jti,
            'data' => [
                'id' => (int)$user->id,
            ],
        ];

        return [
            'token'      => JWT::encode($payload, self::key(), self::ALG),
            'jti'        => $jti,
            'expires_in' => $lifetime,
        ];
    }

    /**
     * Находит пользователя по токену.
     *
     * @param string|null $token токен из заголовка Authorization
     * @param string|null $error почему отказали, если пользователя нет
     * @return User|null null — пускать запрос в API нельзя
     * @api
     */
    public static function user(?string $token, ?string &$error = null): ?User
    {
        self::$lastId = null;

        if (!$token) {
            $error = 'не передан токен';
            return null;
        }

        try {
            $decoded = JWT::decode($token, new Key(self::key(), self::ALG));
        }
        catch (\Exception $e) {
            $error = $e->getMessage();
            return null;
        }

        $id   = $decoded->data->id ?? 0;
        $user = $id ? User::getById($id) : null;

        if (!$user || !$user->isEnabled()) {
            $error = 'пользователь токена недоступен';
            return null;
        }

        self::$lastId = $decoded->jti ?? substr(md5($token), 0, 8);
        $error = null;

        return $user;
    }

    /**
     * Метка токена, который проверили последним
     *
     * @return string|null
     * @api
     */
    public static function tokenId(): ?string
    {
        return self::$lastId;
    }
}
