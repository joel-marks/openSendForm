<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Admin;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Config;
use OpenSendForm\Install\Paths;
use OpenSendForm\Monitor\HttpTransportException;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\FakeDnsResolver;
use OpenSendForm\Tests\Support\FakeHttpClient;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\FixedClock;
use OpenSendForm\Version;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * The "new version" banner on the dashboard and the Updates block on the Status
 * tab, driven through the app with a fake GitHub.
 */
final class UpdateNoticeHttpTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple';

    private string $base;
    private Database $db;
    private FakeHttpClient $http;
    private FakeSession $session;
    private FixedClock $clock;
    private App $app;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/osf_notice_' . bin2hex(random_bytes(6));
        mkdir($this->base . '/var', 0775, true);
        touch($this->base . '/var/config.php');
        touch($this->base . '/var/install.lock');

        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $hasher = new PasswordHasher(PASSWORD_BCRYPT);
        (new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher)))
            ->createAdmin('boss@example.com', 'The Boss', self::PASSWORD);

        $this->http = new FakeHttpClient(FakeHttpClient::release('99.0.0'));
        $this->session = new FakeSession();
        $this->clock = new FixedClock();
        $this->app = $this->buildApp();
        $this->post('/admin/login', ['email' => 'boss@example.com', 'password' => self::PASSWORD], '/admin/login');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->base . '/var/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->base . '/var');
        rmdir($this->base);
    }

    public function testOnlyTheUpdatesAndUpgradePagesContactGithub(): void
    {
        foreach (['/admin', '/admin/forms', '/admin/status/environment', '/admin/email/settings'] as $path) {
            self::assertStringNotContainsString('99.0.0', $this->get($path));
        }
        self::assertSame([], $this->http->requests);

        // The answer is on the page that asked for it, and one answer serves both pages.
        self::assertStringContainsString('Update available', $this->get('/admin/status/updates'));
        self::assertStringContainsString('osf-php-v99.0.0.zip', $this->get('/admin/status/upgrade'));
        self::assertCount(1, $this->http->requests);

        $this->clock->advance(299);
        $this->get('/admin/status/updates');
        self::assertCount(1, $this->http->requests);

        $this->clock->advance(1);
        $this->http->answer = FakeHttpClient::release('99.1.0');
        self::assertStringContainsString('osf-php-v99.1.0.zip', $this->get('/admin/status/upgrade'));
        self::assertCount(2, $this->http->requests);
    }

    public function testUpToDateIsOnlySaidOnAFreshAnswer(): void
    {
        $this->http->answer = FakeHttpClient::release(Version::STRING);
        self::assertStringContainsString('Up to date', $this->get('/admin/status/updates'));

        $this->clock->advance(300);
        $this->http->answer = new HttpTransportException('timed out');
        $page = $this->get('/admin/status/updates');
        self::assertStringNotContainsString('Up to date', $page);
        self::assertStringContainsString('timed out', $page);

        // A failing GitHub does not slow down every visit.
        $this->get('/admin/status/updates');
        self::assertCount(2, $this->http->requests);
    }

    public function testCheckNowThenBannerThenDismiss(): void
    {
        $response = $this->post('/admin/status/updates/check', [], '/admin/status/updates');
        self::assertSame('/admin/status/updates', $response->getHeaderLine('Location'));

        $status = $this->get('/admin/status/updates');
        self::assertStringContainsString('openSendForm 99.0.0 is available.', $status);
        self::assertStringContainsString('Update available', $status);
        self::assertStringContainsString('2023-11-14 22:13:20 UTC', $status);

        $dashboard = $this->get('/admin');
        self::assertStringContainsString('openSendForm 99.0.0 is available', $dashboard);
        self::assertStringContainsString('(you have ' . Version::STRING . ')', $dashboard);
        self::assertStringContainsString('/download/v99.0.0/osf-php-v99.0.0.zip"', $dashboard);
        self::assertStringContainsString('/releases/tag/v99.0.0"', $dashboard);
        self::assertStringContainsString('<a href="/admin/status/upgrade" role="button"', $dashboard);

        $this->post('/admin/update/dismiss', ['version' => '99.0.0'], '/admin');
        self::assertStringNotContainsString('99.0.0', $this->get('/admin'));
    }

    public function testBothActionsNeedACsrfToken(): void
    {
        $this->send('POST', '/admin/status/updates/check', ['_csrf' => 'wrong']);
        $this->send('POST', '/admin/status/updates/check', []);
        self::assertSame([], $this->http->requests);

        $this->post('/admin/status/updates/check', [], '/admin/status/updates');
        $this->send('POST', '/admin/update/dismiss', ['_csrf' => 'wrong', 'version' => '99.0.0']);
        self::assertStringContainsString('99.0.0', $this->get('/admin'));
    }

    public function testBothActionsNeedASignedInAdmin(): void
    {
        $this->session = new FakeSession();
        $this->app = $this->buildApp();

        foreach (['/admin/status/updates/check', '/admin/update/dismiss'] as $path) {
            self::assertSame('/admin/login', $this->send('POST', $path, [])->getHeaderLine('Location'));
        }
        self::assertSame([], $this->http->requests);
    }

    public function testASecurityReleaseIsUrgentAndCannotBeDismissed(): void
    {
        $this->http->answer = FakeHttpClient::release('99.0.0', ['name' => 'Security release 99.0.0']);
        $this->post('/admin/status/updates/check', [], '/admin/status/updates');

        $dashboard = $this->get('/admin');
        self::assertMatchesRegularExpression('/osf-flash--error osf-nudge" role="alert">.*?99\.0\.0/s', $dashboard);
        self::assertStringNotContainsString('/admin/update/dismiss', $dashboard);
        self::assertStringContainsString('Security update available', $this->get('/admin/status/updates'));
    }

    public function testASecurityReleaseBehindANewerOneIsStillUrgent(): void
    {
        $this->http->answer = FakeHttpClient::releases([
            FakeHttpClient::entry('99.1.0'),
            FakeHttpClient::entry('99.0.0', ['name' => 'v99.0.0 - Security release']),
        ]);
        $this->post('/admin/status/updates/check', [], '/admin/status/updates');

        $dashboard = $this->get('/admin');
        self::assertMatchesRegularExpression('/osf-flash--error osf-nudge" role="alert">.*?99\.1\.0/s', $dashboard);
        self::assertStringNotContainsString('/admin/update/dismiss', $dashboard);
    }

    public function testTheAccountMenuHasUpgradeBeforeLogOutAndNoDotWhenUpToDate(): void
    {
        $this->http->answer = FakeHttpClient::release(Version::STRING);
        $this->post('/admin/status/updates/check', [], '/admin/status/updates');

        $dashboard = $this->get('/admin');
        self::assertMatchesRegularExpression(
            '~osf-account-panel.*?href="/admin/account".*?<a class="osf-account-item" href="/admin/status/upgrade"><svg.*?</svg> Upgrade</a>.*?Log out~s',
            $dashboard
        );
        self::assertStringNotContainsString('osf-update-dot', $dashboard);
        self::assertStringNotContainsString('pdate available', $dashboard);
    }

    /**
     * @dataProvider updateDots
     */
    public function testAnUpdateMarksTheMenuAndItsToggle(string $name, string $tone, string $text): void
    {
        $this->http->answer = FakeHttpClient::releases([
            FakeHttpClient::entry('99.1.0'),
            FakeHttpClient::entry('99.0.0', ['name' => $name]),
        ]);
        $this->post('/admin/status/updates/check', [], '/admin/status/updates');
        // Dismissing hides the banner, not the dot.
        $this->send('POST', '/admin/update/dismiss', ['version' => '99.1.0']);

        $mark = '<span class="osf-update-dot osf-update-dot--' . $tone . '" aria-hidden="true"></span>'
            . '<span class="osf-visually-hidden">' . $text . '</span>';
        $page = $this->get('/admin/forms');
        self::assertStringContainsString('The Boss ' . $mark, $page);
        self::assertStringContainsString('Upgrade ' . $mark . '</a>', $page);
        self::assertSame(2, substr_count($page, 'osf-update-dot--'));

        $this->app = $this->buildApp(['UPDATE_CHECK_ENABLED' => 'false']);
        self::assertStringNotContainsString('osf-update-dot', $this->get('/admin/forms'));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function updateDots(): array
    {
        return [
            'ordinary'              => ['v99.0.0', 'warning', 'Update available'],
            'security, not newest'  => ['v99.0.0 - Security release', 'danger', 'Security update available'],
        ];
    }

    public function testAFailureShowsOnTheStatusTabOnly(): void
    {
        $this->http->answer = new HttpTransportException('could not <resolve> host');
        $this->post('/admin/status/updates/check', [], '/admin/status/updates');

        self::assertStringContainsString('could not &lt;resolve&gt; host', $this->get('/admin/status/updates'));
        self::assertStringNotContainsString('resolve', $this->get('/admin'));
    }

    public function testWhenDisabledThereIsNoButtonAndNoRequest(): void
    {
        $this->app = $this->buildApp(['UPDATE_CHECK_ENABLED' => 'false']);

        $status = $this->get('/admin/status/updates');
        self::assertStringContainsString('Update checks are turned off', $status);
        self::assertStringNotContainsString('Check now', $status);

        $this->post('/admin/status/updates/check', [], '/admin/totp/setup');
        self::assertSame([], $this->http->requests);
    }

    /**
     * @param array<string, string> $config
     */
    private function buildApp(array $config = []): App
    {
        return AppFactory::create(
            Config::fromValues($config + ['APP_ENV' => 'dev', 'APP_SECRET' => 'update-notice-secret']),
            $this->db,
            null,
            $this->clock,
            null,
            null,
            $this->session,
            Paths::underBase($this->base),
            new FakeDnsResolver(),
            null,
            $this->http
        );
    }

    private function get(string $path): string
    {
        return (string) $this->send('GET', $path)->getBody();
    }

    /**
     * Submit with the CSRF token found on $formPage.
     *
     * @param array<string, string> $body
     */
    private function post(string $path, array $body, string $formPage): ResponseInterface
    {
        self::assertSame(1, preg_match('/name="_csrf" value="([a-f0-9]+)"/', $this->get($formPage), $m));

        return $this->send('POST', $path, $body + ['_csrf' => $m[1]]);
    }

    /**
     * @param array<string, string>|null $body
     */
    private function send(string $method, string $path, ?array $body = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, $path, ['REMOTE_ADDR' => '203.0.113.5']);

        return $this->app->handle($body === null ? $request : $request->withParsedBody($body));
    }
}
