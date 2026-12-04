<?php
namespace Cetera\Tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

/**
 * Доступ к CMS, установленной в Docker-окружении.
 */
final class Cms
{
    /** Сессия администратора, заведённая dev/bin/install.sh */
    private static ?CookieJar $admin = null;

    /** Поднимает Cetera\Application так же, как это делают скрипты из www/cms, и подключается к БД */
    public static function app(): \Cetera\Application
    {
        static $app = null;
        if ($app) {
            return $app;
        }

        $_SERVER['DOCUMENT_ROOT'] = TEST_SITE . '/www';
        $_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
        require_once TEST_SITE . '/www/cms/include/common.php';

        // common.php ставит свои обработчики ошибок и исключений, а ошибки в тестах должен ловить PHPUnit
        restore_error_handler();
        restore_exception_handler();

        $app = \Cetera\Application::getInstance();
        $app->connectDb();
        return $app;
    }

    /** Базовый адрес сайта внутри docker-сети */
    public static function url(): string
    {
        return rtrim(getenv('CMS_TEST_URL') ?: 'http://nginx', '/');
    }

    /** Клиент для запросов к работающему сайту: коды ошибок читает тест, а не Guzzle */
    public static function client(): Client
    {
        return new Client(['base_uri' => self::url(), 'http_errors' => false, 'allow_redirects' => false, 'timeout' => 30]);
    }

    /**
     * Сессия администратора для запросов к экранам админки. Вход делают один раз на процесс:
     * повторный вход на каждый запрос только замедляет тесты.
     */
    public static function adminSession(): CookieJar
    {
        if (self::$admin) {
            return self::$admin;
        }

        $jar = new CookieJar();
        $response = self::client()->post('/cms/include/action_login.php', [
            'cookies' => $jar,
            'form_params' => [
                'login'  => getenv('DEV_ADMIN_LOGIN') ?: 'admin',
                'pass'   => getenv('DEV_ADMIN_PASSWORD') ?: 'admin',
                'locale' => 'ru',
            ],
        ]);
        $data = json_decode((string)$response->getBody(), true);
        if (empty($data['success'])) {
            throw new \RuntimeException('Не удалось войти в админку: ' . $response->getBody());
        }

        return self::$admin = $jar;
    }

    /**
     * PHP-файлы репозитория
     *
     * @return string[] пути относительно корня репозитория
     */
    public static function phpFiles(string $dir): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(TEST_SRC . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = substr($file->getPathname(), strlen(TEST_SRC) + 1);
            }
        }
        sort($files);
        return $files;
    }
}
