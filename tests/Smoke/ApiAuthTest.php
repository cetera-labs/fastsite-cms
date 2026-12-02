<?php
namespace Cetera\Tests\Smoke;

use Cetera\Tests\Support\Cms;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

/**
 * Авторизация REST API (CCTM-1630): закрытые действия пускают только запрос с токеном,
 * открытые остаются открытыми, полномочия и частоту запросов проверяют отдельно.
 * Отдельно проверяют старый cms/api.php - он работает и с токеном, и в режиме api_legacy.
 */
final class ApiAuthTest extends TestCase
{
    /** Токен администратора, созданного dev/bin/install.sh */
    private static ?string $adminToken = null;

    /** Токен пользователя agent из группы API */
    private static ?string $agentToken = null;

    private static function client(): Client
    {
        return new Client([
            'base_uri' => Cms::url(),
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 30,
        ]);
    }

    private static function login(string $login, string $password): array
    {
        $response = self::client()->post('/api/getToken', [
            'json' => ['login' => $login, 'password' => $password],
        ]);

        $data = json_decode((string)$response->getBody(), true);

        return [$response->getStatusCode(), is_array($data) ? $data : []];
    }

    private static function adminToken(): string
    {
        if (self::$adminToken === null) {
            [$code, $data] = self::login(getenv('DEV_ADMIN_LOGIN') ?: 'admin', getenv('DEV_ADMIN_PASSWORD') ?: 'admin');
            self::assertSame(200, $code, 'Администратор не получил токен: ' . json_encode($data));
            self::$adminToken = $data['data']['token'];
        }
        return self::$adminToken;
    }

    private static function agentToken(): string
    {
        if (self::$agentToken === null) {
            [$code, $data] = self::login(getenv('DEV_API_LOGIN') ?: 'agent', getenv('DEV_API_PASSWORD') ?: 'agent');
            self::assertSame(200, $code, 'Пользователь agent не получил токен: ' . json_encode($data));
            self::$agentToken = $data['data']['token'];
        }
        return self::$agentToken;
    }

    private static function get(string $url, ?string $token = null): array
    {
        $options = [];
        if ($token !== null) {
            $options['headers'] = ['Authorization' => 'Bearer ' . $token];
        }

        $response = self::client()->get($url, $options);
        $body = (string)$response->getBody();
        $data = json_decode($body, true);

        return [$response->getStatusCode(), is_array($data) ? $data : null, $body];
    }

    /**
     * Счётчики частоты живут в каталоге кэша. Обнуляют их перед проверками лимита,
     * чтобы тест не зависел от предыдущих запусков.
     */
    private static function resetCounters(): void
    {
        foreach ((array)glob(CACHE_DIR . '/api-limit/*.json') as $file) {
            unlink($file);
        }
    }

    public function testGetTokenIssuesUsableToken(): void
    {
        [$code, $data] = self::login(getenv('DEV_API_LOGIN') ?: 'agent', getenv('DEV_API_PASSWORD') ?: 'agent');

        $this->assertSame(200, $code, json_encode($data));
        $this->assertNotEmpty($data['data']['token']);
        $this->assertNotEmpty($data['data']['token_id'], 'В ответе нет метки токена для журнала аудита');
        $this->assertIsInt($data['data']['expires_in']);
        $this->assertGreaterThan(0, $data['data']['expires_in']);
    }

    /**
     * Запрос через API помечают в журнале аудита меткой токена: по ней находят, какой
     * запрос принёс изменение. Пароль в журнал не пишут.
     */
    public function testJournalMarksApiRequestWithTokenId(): void
    {
        $conn = Cms::app()->getConn();
        $login = getenv('DEV_API_LOGIN') ?: 'agent';
        $before = (int)$conn->fetchOne('SELECT MAX(id) FROM event_log');

        [$code, $data] = self::login($login, getenv('DEV_API_PASSWORD') ?: 'agent');
        $this->assertSame(200, $code, json_encode($data));

        $text = $conn->fetchOne(
            'SELECT text FROM event_log WHERE code = ? AND id > ? ORDER BY id DESC LIMIT 1',
            [EVENT_CORE_BO_LOGIN_OK, $before]
        );

        $this->assertNotEmpty($text, 'Вход через API не попал в журнал аудита');
        $this->assertStringStartsWith('[API ' . $data['data']['token_id'] . ']', (string)$text);
        $this->assertStringContainsString('через API', (string)$text);
    }

    public function testWrongPasswordIsRejected(): void
    {
        [$code, $data] = self::login(getenv('DEV_API_LOGIN') ?: 'agent', 'wrong-' . uniqid());

        $this->assertSame(401, $code, json_encode($data));
        $this->assertEmpty($data['success']);
        $this->assertStringContainsString('парол', $data['error']['message']);
    }

    public function testClosedActionRequiresToken(): void
    {
        [$code, $data] = self::get('/api/entity/materials/list');

        $this->assertSame(401, $code, json_encode($data));
        $this->assertStringContainsString('авторизаци', mb_strtolower($data['error']['message']));
    }

    public function testBogusTokenIsRejected(): void
    {
        [$code] = self::get('/api/entity/materials/list', 'abc.def.ghi');

        $this->assertSame(401, $code);
    }

    public function testAgentTokenReadsMaterials(): void
    {
        [$code, $data] = self::get('/api/entity/materials/list', self::agentToken());

        $this->assertSame(200, $code, json_encode($data));
        $this->assertTrue($data['success']);
        $this->assertIsArray($data['data']);
    }

    public function testAgentCannotReadUserAccounts(): void
    {
        [$code, $data] = self::get('/api/entity/users/list', self::agentToken());

        $this->assertSame(403, $code, json_encode($data));
    }

    public function testAdminReadsAccountsWithoutPasswords(): void
    {
        [$code, $data] = self::get('/api/entity/users/list', self::adminToken());

        $this->assertSame(200, $code, json_encode($data));
        $this->assertNotEmpty($data['data'], 'На dev-сайте должен быть хотя бы один пользователь');
        $this->assertArrayHasKey('login', $data['data'][0]);
        $this->assertArrayNotHasKey('password', $data['data'][0], 'Хэш пароля ушёл в ответ');
        $this->assertStringNotContainsString('21232f297a57a5a743894a0e4a801fc3', json_encode($data));
    }

    public function testUnknownEntityIsNotFound(): void
    {
        [$code, $data] = self::get('/api/entity/nosuchtable/list', self::agentToken());

        $this->assertSame(404, $code, json_encode($data));
    }

    public function testStructureStaysPublic(): void
    {
        [$code, $data] = self::get('/api/structure');

        $this->assertSame(200, $code, mb_substr((string)json_encode($data), 0, 200));
        $this->assertArrayHasKey('about', $data);
    }

    public function testLegacyApiPhpRequiresToken(): void
    {
        $application = Cms::app();
        $application->setVar('api_legacy', null);

        $response = self::client()->get('/cms/api.php', ['query' => ['mode' => 'catalog', 'id' => 1]]);
        $body = (string)$response->getBody();

        $this->assertSame(401, $response->getStatusCode(), $body);
        $this->assertStringContainsString('api_legacy', $body, 'Ответ не подсказывает, как включить старый режим');
    }

    public function testLegacyApiPhpWorksWithToken(): void
    {
        $response = self::client()->get('/cms/api.php', [
            'query'   => ['mode' => 'materials', 'id' => 1, 'count' => 2, 'page' => 1, 'sort' => 'dat DESC'],
            'headers' => ['Authorization' => 'Bearer ' . self::adminToken()],
        ]);
        $body = (string)$response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);
        $this->assertTrue(json_decode($body, true)['success'], $body);
    }

    public function testLegacyModeOpensApiPhp(): void
    {
        $application = Cms::app();
        $application->setVar('api_legacy', 1);

        try {
            $response = self::client()->get('/cms/api.php', ['query' => ['mode' => 'catalog', 'id' => 1]]);
            $body = (string)$response->getBody();

            $this->assertSame(200, $response->getStatusCode(), $body);
            $this->assertTrue(json_decode($body, true)['success'], $body);
        }
        finally {
            $application->setVar('api_legacy', null);
        }
    }

    public function testLoginLimitAnswers429(): void
    {
        $application = Cms::app();
        $application->setVar('api_login_limit', 3);

        try {
            self::resetCounters();

            $codes = [];
            for ($i = 0; $i < 5; $i++) {
                [$code] = self::login(getenv('DEV_API_LOGIN') ?: 'agent', 'wrong-' . $i);
                $codes[] = $code;
            }

            $this->assertContains(429, $codes, 'После лимита в 3 попытки ответили: ' . implode(',', $codes));
            $this->assertSame(401, $codes[0]);
        }
        finally {
            $application->setVar('api_login_limit', null);
            self::resetCounters();
        }
    }

    public function testRateLimitAnswers429(): void
    {
        $application = Cms::app();
        $application->setVar('api_rate_limit', 2);

        try {
            self::resetCounters();

            $codes = [];
            for ($i = 0; $i < 4; $i++) {
                [$code] = self::get('/api/structure');
                $codes[] = $code;
            }

            $this->assertContains(429, $codes, 'После лимита в 2 запроса ответили: ' . implode(',', $codes));
        }
        finally {
            $application->setVar('api_rate_limit', null);
            self::resetCounters();
        }
    }
}
