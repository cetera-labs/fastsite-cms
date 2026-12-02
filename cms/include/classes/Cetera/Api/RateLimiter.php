<?php
/**
 * Fastsite CMS 3
 *
 * @package FastsiteCMS
 * @version $Id$
 * @author Roman Romanov <nicodim@mail.ru>
 **/

namespace Cetera\Api;

use Cetera\Util;

/**
 * Ограничитель частоты запросов к API.
 *
 * Счётчик окна лежит в файлах под CACHE_DIR/api-limit: ограничение работает и на
 * сайте без memcached. Ограничение примерное — параллельные запросы могут разойтись,
 * а на нескольких веб-серверах счётчики не складываются. Точный лимит ставят на
 * веб-сервере, например limit_req в nginx.
 *
 * Частоту задают настройками .prefs: api_rate_limit для запросов к API,
 * api_login_limit для попыток получить токен.
 *
 * @package FastsiteCMS
 * @api
 */
class RateLimiter
{
    /** размер окна, в секундах */
    private const WINDOW = 60;

    /** окна счётчиков, которые не трогали дольше, убирают */
    private const KEEP = 600;

    /** как часто запускать уборку, в секундах */
    private const CLEANUP = 600;

    /**
     * Увеличивает счётчик и отвечает, можно ли продолжать запрос.
     *
     * @param string $key кого считаем: адрес клиента, пользователь или токен
     * @param int $limit запросов в окне; 0 — ограничение выключено
     * @return bool false — частота превышена
     * @api
     */
    public static function hit(string $key, int $limit): bool
    {
        if ($limit <= 0) {
            return true;
        }

        self::cleanup();

        $file   = self::file($key);
        $window = intdiv(time(), self::WINDOW);
        $state  = self::read($file);

        if ($state && ($state['window'] ?? -1) == $window) {
            if (($state['count'] ?? 0) >= $limit) {
                return false;
            }
            $state['count']++;
        }
        else {
            $state = ['window' => $window, 'count' => 1];
        }

        self::write($file, $state);

        return true;
    }

    /**
     * Сколько запросов ещё можно сделать в текущем окне
     *
     * @param string $key кого считаем
     * @param int $limit запросов в окне
     * @return int
     * @api
     */
    public static function remaining(string $key, int $limit): int
    {
        if ($limit <= 0) {
            return $limit;
        }

        $state  = self::read(self::file($key));
        $window = intdiv(time(), self::WINDOW);

        if (!$state || ($state['window'] ?? -1) != $window) {
            return $limit;
        }

        return max(0, $limit - (int)$state['count']);
    }

    /**
     * Каталог счётчиков
     *
     * @return string
     */
    private static function dir(): string
    {
        return CACHE_DIR . '/api-limit';
    }

    /**
     * Файл счётчика одного ключа
     *
     * @param string $key
     * @return string
     */
    private static function file(string $key): string
    {
        return self::dir() . '/' . md5($key) . '.json';
    }

    /**
     * Состояние счётчика или null, если файла нет.
     *
     * Файл сначала проверяют: обработчик ошибок CMS бросает исключение и на
     * подавленное предупреждение, поэтому @file_get_contents не спасает.
     *
     * @param string $file
     * @return array|null
     */
    private static function read(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }

        $state = json_decode((string)file_get_contents($file), true);
        return is_array($state) ? $state : null;
    }

    /**
     * Сохраняет состояние счётчика
     *
     * @param string $file
     * @param array $state
     * @return void
     */
    private static function write(string $file, array $state): void
    {
        $dir = dirname($file);

        try {
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents($file, json_encode($state), LOCK_EX);
        }
        catch (\Throwable $e) {
            // без записи счётчика запрос всё равно пройдёт
        }
    }

    /**
     * Убирает старые окна счётчиков. Гоняют не на каждый запрос, а раз в CLEANUP секунд.
     *
     * @return void
     */
    private static function cleanup(): void
    {
        $dir = self::dir();
        if (!is_dir($dir)) {
            return;
        }

        $flag = $dir . '/.cleanup';
        if (is_file($flag) && time() - filemtime($flag) < self::CLEANUP) {
            return;
        }

        Util::clearCache($dir, self::KEEP);

        try {
            touch($flag);
        }
        catch (\Throwable $e) {
            // не удалось отметить уборку - в следующий запрос попробуем снова
        }
    }
}
