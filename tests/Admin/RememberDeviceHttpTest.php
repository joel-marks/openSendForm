<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Admin;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Auth\Totp;
use OpenSendForm\Config;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\FastPasswordHasher;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * "Keep me signed in on this device" over HTTP, with a small cookie jar.
 */
final class RememberDeviceHttpTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple';
    private const FIREFOX = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:133.0) Gecko/20100101 Firefox/133.0';
    private const DAY = 86400;

    private Database $db;
    private AdminRepository $admins;
    private FixedClock $clock;
    private FakeSession $session;
    private App $app;
    private Totp $totp;
    private int $id;
    private string $secret = '';
    private ?string $cookie = null;
    private bool $https = false;

    protected function setUp(): void
    {
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $hasher = new FastPasswordHasher();
        $this->admins = new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher));
        $this->clock = new FixedClock();
        $this->totp = new Totp();
        $this->id = (int) $this->admins->createAdmin('boss@example.com', 'The Boss', self::PASSWORD)['id'];
        $this->newSession();
    }

    // --- The box ------------------------------------------------------------

    public function testTheBoxIsThereUntickedOnBothSteps(): void
    {
        $this->useTwoFactor();
        $this->assertBox((string) $this->get('/admin/login')->getBody(), false);

        $this->password([]);
        $this->assertBox((string) $this->get('/admin/totp')->getBody(), false);
    }

    public function testATickSurvivesAWrongPasswordAndAWrongCode(): void
    {
        $this->useTwoFactor();
        $this->assertBox((string) $this->password(['remember' => '1', 'password' => 'wrong'])->getBody(), true);
        $this->password(['remember' => '1']);
        $this->assertBox((string) $this->get('/admin/totp')->getBody(), true);
        $this->assertBox((string) $this->code('000000', true)->getBody(), true);
        $this->assertBox((string) $this->code('000000', false)->getBody(), false);
    }

    // --- When a device is remembered ----------------------------------------

    public function testWithoutTheTickNothingIsRemembered(): void
    {
        self::assertSame('', $this->password([])->getHeaderLine('Set-Cookie'));
        self::assertSame([], $this->rows());
    }

    public function testWithTwoFactorOffThePasswordStepRemembers(): void
    {
        $response = $this->password(['remember' => '1']);

        self::assertSame('/admin', $response->getHeaderLine('Location'));
        self::assertCount(1, $this->rows());
        self::assertSame('Firefox on macOS', $this->rows()[0]['label']);
        self::assertStringNotContainsString('Gecko', serialize($this->rows()));
        self::assertStringNotContainsString('203.0.113.5', serialize($this->rows()));
    }

    public function testWithTwoFactorOnOnlyTheCompleteLoginRemembers(): void
    {
        $this->useTwoFactor();
        foreach ([
            $this->password(['remember' => '1']),
            $this->get('/admin/totp'),
            $this->code('000000', true),
        ] as $response) {
            self::assertSame('', $response->getHeaderLine('Set-Cookie'));
            self::assertSame([], $this->rows());
        }

        self::assertSame('/admin', $this->code($this->goodCode(), true)->getHeaderLine('Location'));
        self::assertCount(1, $this->rows());
        self::assertNotNull($this->cookie);
    }

    public function testTheCodeStepDecides(): void
    {
        $this->useTwoFactor();
        $this->password(['remember' => '1']);
        $this->code($this->goodCode(), false);

        self::assertSame([], $this->rows());
    }

    // --- The cookie -----------------------------------------------------------

    public function testTheCookieOverHttp(): void
    {
        $expires = gmdate('D, d M Y H:i:s', $this->clock->now() + 30 * self::DAY);
        self::assertMatchesRegularExpression(
            '/\Aosf_device=[0-9a-f]{32}\.[0-9a-f]{64}; Expires=' . $expires . ' GMT; Max-Age=2592000; Path=\/; HttpOnly; SameSite=Strict\z/',
            $this->password(['remember' => '1'])->getHeaderLine('Set-Cookie')
        );
    }

    public function testTheCookieOverHttps(): void
    {
        $this->https = true;
        self::assertMatchesRegularExpression(
            '/\A__Host-osf_device=[^;]+; Expires=[^;]+; Max-Age=2592000; Path=\/; HttpOnly; SameSite=Strict; Secure\z/',
            $this->password(['remember' => '1'])->getHeaderLine('Set-Cookie')
        );
        $this->newSession();
        self::assertSame(200, $this->get('/admin')->getStatusCode());
    }

    public function testUsingADeviceDoesNotMoveItsEnd(): void
    {
        $this->password(['remember' => '1']);
        $end = $this->rows()[0]['expires_at'];
        $this->clock->advance(20 * self::DAY);
        $this->newSession();

        self::assertStringContainsString('; Max-Age=' . 10 * self::DAY . ';', $this->get('/admin')->getHeaderLine('Set-Cookie'));
        self::assertSame($end, $this->rows()[0]['expires_at']);

        $this->clock->advance(10 * self::DAY);
        $this->newSession();
        $response = $this->get('/admin');
        self::assertSame('/admin/login', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
    }

    // --- Signing in with it ---------------------------------------------------

    public function testADeviceStartsASessionWithoutPasswordOrCode(): void
    {
        $this->useTwoFactor();
        $this->password([]);
        $this->code($this->goodCode(), true);
        $before = $this->cookie;
        $this->newSession();

        self::assertSame(200, $this->get('/admin/account')->getStatusCode());
        self::assertNotSame($before, $this->cookie, 'the validator is replaced');
        self::assertSame(1, $this->session->regenerateCount());

        $after = $this->cookie;
        $this->get('/admin/account');
        self::assertSame($after, $this->cookie, 'but only for a new session');
    }

    public function testTheLoginPageSignsADeviceInToo(): void
    {
        $this->password(['remember' => '1']);
        $this->newSession();
        self::assertSame('/admin', $this->get('/admin/login')->getHeaderLine('Location'));
    }

    public function testADeviceGoesOnAfterTheIdleAndTheTwelveHourLimit(): void
    {
        $this->password(['remember' => '1']);
        $this->clock->advance(2 * 3600 + 1);
        self::assertSame(200, $this->get('/admin')->getStatusCode());

        for ($i = 0; $i < 13; $i++) {
            $this->clock->advance(3600);
            self::assertSame(200, $this->get('/admin')->getStatusCode(), "hour {$i}");
        }
        self::assertGreaterThan($this->clock->now() - 12 * 3600, $this->session->get('auth.login_at'));
    }

    public function testWithoutADeviceTheLimitsEndTheSession(): void
    {
        $this->password([]);
        $this->clock->advance(2 * 3600 + 1);
        self::assertSame('/admin/login', $this->get('/admin')->getHeaderLine('Location'));
    }

    public function testTabsThatOpenTogetherAllStaySignedIn(): void
    {
        $this->password(['remember' => '1']);
        $old = $this->cookie;
        $this->newSession();
        $this->get('/admin');
        $new = $this->cookie;

        for ($tab = 0; $tab < 3; $tab++) {
            $this->clock->advance(20);
            $this->newSession();
            $this->cookie = $old; // sent before the first answer was there
            $response = $this->get('/admin');
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('', $response->getHeaderLine('Set-Cookie'), 'must not overwrite the new cookie');
        }

        $this->newSession();
        $this->cookie = $new;
        self::assertSame(200, $this->get('/admin')->getStatusCode());
    }

    public function testAStolenOldCookieEndsTheDeviceAndItsSessions(): void
    {
        $this->password(['remember' => '1']);
        $stolen = $this->cookie;
        $this->newSession();
        $this->get('/admin');
        $owner = [$this->session, $this->cookie];

        $this->clock->advance(61);
        $this->newSession();
        $this->cookie = $stolen;
        self::assertSame('/admin/login', $this->get('/admin')->getHeaderLine('Location'));
        self::assertSame([], $this->rows());

        $this->newSession($owner[0]);
        $this->cookie = $owner[1];
        self::assertSame('/admin/login', $this->get('/admin')->getHeaderLine('Location'), 'a full login is needed');
    }

    public function testBrokenCookiesAreRefused(): void
    {
        $this->password(['remember' => '1']);
        $good = (string) $this->cookie;
        foreach (['', 'x', str_repeat('a', 32) . '.' . str_repeat('b', 64), $good . '0', strtoupper($good), "' OR 1=1 --"] as $bad) {
            $this->newSession();
            $this->cookie = $bad;
            self::assertSame('/admin/login', $this->get('/admin')->getHeaderLine('Location'), $bad);
        }
        self::assertCount(1, $this->rows(), 'a guess with no known selector removes nothing');
    }

    public function testAnInactiveOrDeletedAdminGetsNoSession(): void
    {
        foreach (['UPDATE admins SET is_active = 0', 'DELETE FROM admins'] as $sql) {
            $this->setUp();
            $this->cookie = null;
            $this->password(['remember' => '1']);
            $this->db->execute($sql); // the device's row is still there
            $this->newSession();
            self::assertSame('/admin/login', $this->get('/admin')->getHeaderLine('Location'));
        }
    }

    public function testAPostWithAnExpiredSessionIsNotCarriedOut(): void
    {
        $this->password(['remember' => '1']);
        $csrf = $this->csrf('/admin/account');
        $this->newSession();

        $this->request('POST', '/admin/account/name', ['_csrf' => $csrf, 'display_name' => 'Changed']);
        self::assertSame('The Boss', $this->admins->findById($this->id)['display_name'] ?? null);
    }

    // --- The account page -----------------------------------------------------

    public function testTheAccountPageListsTheDevices(): void
    {
        self::assertStringNotContainsString('Remove all', $this->accountAfterLogin());
        $this->password(['remember' => '1']);
        $this->clock->advance(3 * self::DAY);
        $this->newSession();
        $this->cookie = null;
        $this->password(['remember' => '1'], 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 Safari/537.36');

        $body = (string) $this->get('/admin/account')->getBody();
        preg_match_all('~<tr>\s*<td data-label="Device">.*?</tr>~s', $body, $rows);
        self::assertCount(2, $rows[0]);
        $text = array_map(static fn (string $row): string => trim((string) preg_replace('/\s+/', ' ', strip_tags($row))), $rows[0]);
        self::assertSame([
            'Chrome on Windows this device 2023-11-17 22:13 2023-11-17 22:13 2023-12-17 22:13 Remove',
            'Firefox on macOS 2023-11-14 22:13 2023-11-14 22:13 2023-12-14 22:13 Remove',
        ], $text);
        self::assertStringContainsString('Remove all', $body);
        foreach ($this->rows() as $row) {
            self::assertStringNotContainsString($row['selector'], $body);
        }
    }

    public function testRemovingAnotherDeviceSignsItOut(): void
    {
        $this->password(['remember' => '1']);
        $other = [$this->session, $this->cookie];
        $this->newSession();
        $this->cookie = null;
        $this->password(['remember' => '1']);

        $response = $this->post("/admin/account/devices/{$this->rows()[0]['id']}/remove");
        self::assertSame('/admin/account#devices', $response->getHeaderLine('Location'));
        self::assertCount(1, $this->rows());
        self::assertSame(200, $this->get('/admin/account')->getStatusCode());

        $this->newSession($other[0]);
        $this->cookie = $other[1];
        self::assertSame('/admin/login', $this->get('/admin')->getHeaderLine('Location'));
    }

    public function testRemovingThisDeviceOrAllLeavesThisSession(): void
    {
        foreach (['this', 'all'] as $which) {
            $this->password(['remember' => '1']);
            $path = $which === 'all' ? 'remove-all' : $this->rows()[0]['id'] . '/remove';
            $response = $this->post('/admin/account/devices/' . $path);

            self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
            self::assertSame([], $this->rows());
            self::assertSame(200, $this->get('/admin/account')->getStatusCode());
            $this->newSession();
            self::assertSame('/admin/login', $this->get('/admin')->getHeaderLine('Location'));
        }
    }

    public function testNobodyCanRemoveTheDeviceOfAnotherAdminOrWithoutAToken(): void
    {
        $this->password(['remember' => '1']);
        $id = $this->rows()[0]['id'];
        foreach (["{$id}/remove", 'remove-all'] as $path) {
            $this->request('POST', "/admin/account/devices/{$path}", ['_csrf' => 'wrong']);
            self::assertCount(1, $this->rows());
        }

        $this->admins->createAdmin('second@example.com', 'Second', self::PASSWORD);
        $this->newSession();
        $this->cookie = null;
        $this->password(['email' => 'second@example.com']);
        self::assertStringNotContainsString('Firefox on macOS', (string) $this->get('/admin/account')->getBody());
        $this->post("/admin/account/devices/{$id}/remove");
        $this->post('/admin/account/devices/remove-all');
        self::assertCount(1, $this->rows());
    }

    // --- What removes devices -------------------------------------------------

    public function testLogOutRemovesThisDeviceOnly(): void
    {
        $this->password(['remember' => '1']);
        $this->newSession();
        $this->cookie = null;
        $this->password(['remember' => '1']);
        $mine = $this->cookie;

        $response = $this->post('/admin/logout');
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
        self::assertCount(1, $this->rows());
        $this->cookie = $mine;
        self::assertSame('/admin/login', $this->get('/admin')->getHeaderLine('Location'));
    }

    public function testLogOutWorksWhenTheSessionHasJustExpired(): void
    {
        $this->password(['remember' => '1']);
        $csrf = $this->csrf('/admin/account');
        $this->clock->advance(3 * 3600);
        $this->request('POST', '/admin/logout', ['_csrf' => $csrf]);

        self::assertSame([], $this->rows());
        self::assertSame('/admin/login', $this->get('/admin')->getHeaderLine('Location'));
    }

    public function testASecondLoginReplacesThisBrowsersDevice(): void
    {
        $this->password(['remember' => '1']);
        $old = $this->rows()[0]['selector'];
        $this->clock->advance(61);
        // As when the browser signs in as somebody else.
        $page = $this->cookie;
        $this->newSession();
        $this->cookie = null;
        $csrf = $this->csrf('/admin/login');
        $this->cookie = $page;
        $this->request('POST', '/admin/login', ['_csrf' => $csrf, 'email' => 'boss@example.com', 'password' => self::PASSWORD]);

        self::assertNotContains($old, array_column($this->rows(), 'selector'));
        self::assertSame([], $this->rows(), 'the box was not ticked this time');
    }

    /** @dataProvider changes */
    public function testAChangeOnThePagesRemovesAllDevicesAndKeepsThisSession(string $what): void
    {
        if ($what === 'two-factor off') {
            $this->useTwoFactor();
        }
        $this->login(true);
        $this->newSession();
        $this->cookie = null;
        $this->clock->advance(30);
        $this->login(true);
        self::assertCount(2, $this->rows());
        $this->clock->advance(30);

        $again = ['current_password' => self::PASSWORD];
        $response = match ($what) {
            'password'       => $this->post('/admin/account/password', $again + ['new_password' => 'a-new-long-password', 'confirm_password' => 'a-new-long-password']),
            'email'          => $this->post('/admin/account/email', $again + ['email' => 'new@example.com']),
            'two-factor on'  => $this->enrol(),
            'two-factor off' => $this->post('/admin/totp/disable', $again + ['code' => $this->goodCode()], '/admin/totp/setup'),
        };

        self::assertLessThan(400, $response->getStatusCode());
        self::assertSame([], $this->rows(), $what);
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
        self::assertSame(200, $this->get('/admin/account')->getStatusCode(), 'this session goes on');
    }

    /** @return array<string, array{string}> */
    public static function changes(): array
    {
        return ['password' => ['password'], 'email' => ['email'], 'on' => ['two-factor on'], 'off' => ['two-factor off']];
    }

    public function testDeactivatingAnAdminRemovesTheirDevices(): void
    {
        $this->password(['remember' => '1']);
        $theirs = $this->cookie;
        $this->admins->createAdmin('second@example.com', 'Second', self::PASSWORD);
        $this->newSession();
        $this->cookie = null;
        $this->password(['email' => 'second@example.com']);

        $this->post("/admin/admins/{$this->id}/deactivate", [], '/admin/admins');
        self::assertSame([], $this->rows());
        $this->post("/admin/admins/{$this->id}/reactivate", [], '/admin/admins');
        $this->newSession();
        $this->cookie = $theirs;
        self::assertSame('/admin/login', $this->get('/admin')->getHeaderLine('Location'), 'reactivating does not bring them back');
    }

    // --- Secrets ----------------------------------------------------------------

    public function testNoPlainTokenIsStoredOrLogged(): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'osf_log_');
        $previous = ini_set('error_log', $log);
        try {
            $this->password(['remember' => '1']);
            $tokens = [$this->cookie];
            $this->newSession();
            $this->get('/admin');
            $tokens[] = $this->cookie;
            // An error while signing in with the device is logged.
            $this->db->execute('ALTER TABLE remembered_devices RENAME TO broken');
            $this->newSession();
            self::assertSame(500, $this->get('/admin')->getStatusCode());
            $logged = (string) file_get_contents($log);
            $this->db->execute('ALTER TABLE broken RENAME TO remembered_devices');
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        self::assertStringContainsString('remembered_devices', $logged);
        $stored = '';
        foreach ($this->db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'") as $table) {
            $stored .= serialize($this->db->fetchAll("SELECT * FROM {$table['name']}"));
        }
        foreach ($tokens as $token) {
            [$selector, $validator] = explode('.', (string) $token);
            self::assertStringContainsString($selector, $stored);
            self::assertStringNotContainsString($validator, $stored);
            self::assertStringNotContainsString($validator, $logged . serialize($this->session->all()));
            self::assertStringNotContainsString($selector, $logged);
        }
    }

    // --- Harness ------------------------------------------------------------

    private function assertBox(string $body, bool $ticked): void
    {
        self::assertSame(1, preg_match('~<input type="checkbox" id="remember"[^>]*>~', $body, $m), 'the box is there');
        self::assertSame($ticked, str_contains($m[0], 'checked'));
        self::assertStringContainsString('Keep me signed in on this device for 30 days', $body);
        self::assertStringContainsString('Do not use this on a shared computer.', $body);
    }

    private function accountAfterLogin(): string
    {
        $this->password([]);
        $body = (string) $this->get('/admin/account')->getBody();
        $this->newSession();

        return $body;
    }

    /** Another browser session: the session cookie is gone, the device cookie is not. */
    private function newSession(?FakeSession $session = null): void
    {
        $this->session = $session ?? new FakeSession();
        $config = Config::fromValues(['APP_ENV' => 'production', 'APP_SECRET' => 'remember-secret']);
        $this->app = AppFactory::create($config, $this->db, null, $this->clock, null, null, $this->session);
    }

    private function useTwoFactor(): void
    {
        $this->secret = $this->totp->generateSecret();
        $this->admins->setTotp($this->id, $this->secret);
        $this->admins->enableTotp($this->id);
    }

    private function enrol(): ResponseInterface
    {
        $body = (string) $this->get('/admin/totp/setup')->getBody();
        self::assertSame(1, preg_match('/secret=([A-Z2-7]+)/', $body, $m));
        $this->secret = $m[1];

        return $this->post('/admin/totp/setup', ['code' => $this->goodCode()], '/admin/totp/setup');
    }

    private function goodCode(): string
    {
        return $this->totp->codeAt($this->secret, $this->clock->now());
    }

    private function login(bool $remember): void
    {
        $response = $this->password($remember ? ['remember' => '1'] : []);
        if ($response->getHeaderLine('Location') === '/admin/totp') {
            $this->code($this->goodCode(), $remember);
        }
        self::assertSame(200, $this->get('/admin/account')->getStatusCode());
    }

    /** @param array<string, string> $fields */
    private function password(array $fields, string $browser = self::FIREFOX): ResponseInterface
    {
        return $this->request('POST', '/admin/login', $fields + [
            '_csrf' => $this->csrf('/admin/login'), 'email' => 'boss@example.com', 'password' => self::PASSWORD,
        ], $browser);
    }

    private function code(string $code, bool $remember): ResponseInterface
    {
        return $this->request('POST', '/admin/totp', ['_csrf' => $this->csrf('/admin/totp'), 'code' => $code]
            + ($remember ? ['remember' => '1'] : []));
    }

    /** @param array<string, string> $fields */
    private function post(string $path, array $fields = [], string $from = '/admin/account'): ResponseInterface
    {
        return $this->request('POST', $path, $fields + ['_csrf' => $this->csrf($from)]);
    }

    private function get(string $path): ResponseInterface
    {
        return $this->request('GET', $path);
    }

    /** @param array<string, string> $body */
    private function request(string $method, string $path, array $body = [], string $browser = self::FIREFOX): ResponseInterface
    {
        $name = $this->https ? '__Host-osf_device' : 'osf_device';
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, $path, ['REMOTE_ADDR' => '203.0.113.5'] + ($this->https ? ['HTTPS' => 'on'] : []))
            ->withHeader('User-Agent', $browser)
            ->withCookieParams($this->cookie === null ? [] : [$name => $this->cookie])
            ->withParsedBody($body);
        $response = $this->app->handle($request);
        self::assertLessThanOrEqual(1, count($response->getHeader('Set-Cookie')));
        if (preg_match('/^' . $name . '=([^;]*)/', $response->getHeaderLine('Set-Cookie'), $m) === 1) {
            $this->cookie = $m[1] === '' ? null : $m[1];
        }

        return $response;
    }

    private function csrf(string $path): string
    {
        self::assertSame(1, preg_match('/name="_csrf" value="([a-f0-9]+)"/', (string) $this->get($path)->getBody(), $m), $path);

        return $m[1];
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return $this->db->fetchAll('SELECT * FROM remembered_devices ORDER BY id');
    }
}
