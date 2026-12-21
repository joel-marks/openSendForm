<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Admin;

use OpenSendForm\Admin\AdminRoutes;
use OpenSendForm\Admin\SubNav;
use OpenSendForm\AppFactory;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Config;
use OpenSendForm\Install\Paths;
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
 * The left sub-navigation of the Status and Email sections, the pages it leads
 * to, and the addresses those pages had before 0.5.0.
 */
final class SubNavTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple';

    private string $base;
    private FakeSession $session;
    private FakeHttpClient $http;
    private App $app;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/osf_subnav_' . bin2hex(random_bytes(6));
        mkdir($this->base . '/var', 0775, true);
        touch($this->base . '/var/config.php');
        touch($this->base . '/var/install.lock');

        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $hasher = new PasswordHasher(PASSWORD_BCRYPT, ['cost' => 4]);
        (new AdminRepository($db, $hasher, new RecoveryCodes($hasher)))
            ->createAdmin('boss@example.com', 'The Boss', self::PASSWORD);

        $this->session = new FakeSession();
        $this->http = new FakeHttpClient(FakeHttpClient::release('99.0.0'));
        $this->app = AppFactory::create(
            Config::fromValues(['APP_ENV' => 'dev', 'APP_SECRET' => 'subnav-secret']),
            $db,
            null,
            new FixedClock(),
            null,
            null,
            $this->session,
            Paths::underBase($this->base),
            new FakeDnsResolver(),
            null,
            $this->http
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->base . '/var/*') ?: [] as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
        rmdir($this->base . '/var');
        rmdir($this->base);
    }

    /**
     * @dataProvider pages
     */
    public function testEachPageRendersWithItsOwnItemActive(string $section, string $slug, string $label): void
    {
        $this->http->answer = FakeHttpClient::release(Version::STRING); // so no update dot
        $this->login();
        $response = $this->send('GET', "/admin/{$section}/{$slug}");
        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();

        // The class the narrow-viewport rule hangs on.
        self::assertSame(1, substr_count($body, '<div class="osf-subnav-layout">'));

        $nav = $this->subNav($body);
        self::assertStringContainsString('aria-label="' . SubNav::SECTIONS[$section]['label'] . '"', $nav);
        self::assertSame(1, preg_match_all('~<a class="osf-subnav-link" href="([^"]+)" aria-current="page"><svg.*?</svg> ([^<]+)</a>~', $nav, $m));
        self::assertSame(["/admin/{$section}/{$slug}", $label], [$m[1][0], $m[2][0]]);
        self::assertSame(count(SubNav::SECTIONS[$section]['pages']), substr_count($nav, '<svg'), 'Every item has an icon.');

        // The top tab of the section stays marked too.
        self::assertMatchesRegularExpression(
            '~<a class="osf-tab-link" href="/admin/' . $section . '/[a-z]+" aria-current="page">~',
            $body
        );
        self::assertSame(2, substr_count($body, 'aria-current="page"'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function pages(): iterable
    {
        foreach (SubNav::SECTIONS as $section => $data) {
            foreach ($data['pages'] as $slug => $page) {
                yield "{$section}/{$slug}" => [$section, $slug, $page['label']];
            }
        }
    }

    public function testTheItemsAndTheirOrder(): void
    {
        self::assertSame(
            ['environment', 'security', 'mail', 'database', 'updates', 'upgrade', 'monitoring', 'scheduled-tasks'],
            array_keys(SubNav::SECTIONS['status']['pages'])
        );
        self::assertSame(['settings', 'deliverability'], array_keys(SubNav::SECTIONS['email']['pages']));
        foreach (self::pages() as [$section, $slug, $label]) {
            self::assertSame(str_replace(' ', '-', strtolower($label)), $slug, $section);
        }
    }

    public function testOnlyStatusAndEmailHaveASubNavigation(): void
    {
        self::assertSame(['email', 'status'], array_keys(SubNav::SECTIONS));
        self::assertStringNotContainsString('osf-subnav', $this->get('/admin/login'));

        $this->login();
        foreach (['/admin', '/admin/forms', '/admin/submissions', '/admin/admins', '/admin/account'] as $path) {
            self::assertStringNotContainsString('osf-subnav', $this->get($path), $path);
        }
    }

    public function testTheTopTabsInOrder(): void
    {
        $this->login();
        preg_match_all('~<a class="osf-tab-link" href="([^"]+)"[^>]*><svg.*?</svg> ([^<]+)</a>~', $this->get('/admin'), $m);

        self::assertSame(['Dashboard', 'Forms', 'Submissions', 'Email', 'Admins', 'Status'], $m[2]);
        self::assertSame(['/admin/email/settings', '/admin/status/environment'], [$m[1][3], $m[1][5]]);
    }

    // --- Old addresses ----------------------------------------------------

    /**
     * @dataProvider moved
     */
    public function testAnOldAddressRedirectsPermanently(string $from, string $to): void
    {
        self::assertSame('/admin/login', $this->send('GET', $from)->getHeaderLine('Location'), 'Signed out.');

        $this->login();
        $response = $this->send('GET', $from);
        self::assertSame(301, $response->getStatusCode());
        self::assertSame($to, $response->getHeaderLine('Location'));
        // Or a browser would go on redirecting after a rollback to 0.4.x.
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));

        self::assertSame($to . '?dkim_selector=s1', $this->send('GET', $from . '?dkim_selector=s1')->getHeaderLine('Location'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function moved(): iterable
    {
        yield 'status' => ['/admin/status', '/admin/status/environment'];
        yield 'email' => ['/admin/email', '/admin/email/settings'];
        yield 'mail' => ['/admin/mail', '/admin/email/settings'];
        yield 'deliverability' => ['/admin/deliverability', '/admin/email/deliverability'];
        foreach (['', '/confirm', '/progress', '/rollback'] as $page) {
            yield "upgrade{$page}" => ['/admin/upgrade' . $page, '/admin/status/upgrade' . $page];
        }
    }

    public function testEveryRedirectIsCoveredAndSectionsOpenOnTheirFirstPage(): void
    {
        self::assertCount(count(AdminRoutes::MOVED), iterator_to_array(self::moved()));
        foreach (SubNav::SECTIONS as $section => $data) {
            self::assertSame(
                SubNav::url($section, (string) array_key_first($data['pages'])),
                AdminRoutes::MOVED['/' . $section]
            );
        }
    }

    /**
     * @dataProvider removedPosts
     */
    public function testAnOldPostAddressIsGone(string $path): void
    {
        $this->login();
        self::assertSame(1, preg_match('/name="_csrf" value="([a-f0-9]+)"/', $this->get('/admin'), $m));

        $status = $this->send('POST', $path, ['_csrf' => $m[1]])->getStatusCode();
        self::assertContains($status, [404, 405]);
        self::assertSame([], $this->http->requests);
        self::assertSame('', file_get_contents($this->base . '/var/config.php'), 'Nothing was saved.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function removedPosts(): iterable
    {
        foreach ([
            '/mail', '/mail/test', '/mail/check', '/mail/enable', '/mail/cron-done',
            '/upgrade', '/upgrade/start', '/upgrade/step', '/upgrade/rollback', '/status/update-check',
        ] as $path) {
            yield $path => ['/admin' . $path];
        }
    }

    public function testNoTemplateLinksToAnOldAddress(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (array_merge(glob($root . '/templates/*/*.php') ?: [], [$root . '/src/Admin/appbar.php']) as $file) {
            self::assertDoesNotMatchRegularExpression(
                '~["\'(]/admin/(mail|deliverability|upgrade|status|email)(?=["\'#?)]|/(test|check|enable|cron-done|confirm|start|step|progress|rollback|update-check)\b)~',
                (string) file_get_contents($file),
                $file
            );
        }
    }

    // --- Update dot -------------------------------------------------------

    /**
     * @dataProvider updates
     */
    public function testAKnownUpdateMarksTheUpgradeItemOnly(string $name, string $tone, string $text): void
    {
        $this->login();
        self::assertStringNotContainsString('osf-update-dot', $this->subNav($this->get('/admin/status/environment')));

        $this->http->answer = FakeHttpClient::release('99.0.0', ['name' => $name]);
        $page = $this->get('/admin/status/updates');
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page, $m);
        $this->send('POST', '/admin/status/updates/check', ['_csrf' => $m[1]]);

        $nav = $this->subNav($this->get('/admin/status/environment'));
        self::assertSame(1, substr_count($nav, 'osf-update-dot--'));
        self::assertMatchesRegularExpression(
            '~href="/admin/status/upgrade"><svg.*?</svg> Upgrade <span class="osf-update-dot osf-update-dot--' . $tone
                . '" aria-hidden="true"></span><span class="osf-visually-hidden">' . $text . '</span></a>~',
            $nav
        );
        self::assertStringNotContainsString('osf-update-dot', $this->subNav($this->get('/admin/email/settings')));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function updates(): array
    {
        return [
            'ordinary' => ['v99.0.0', 'warning', 'Update available'],
            'security' => ['v99.0.0 - Security release', 'danger', 'Security update available'],
        ];
    }

    // --- Stylesheet -------------------------------------------------------

    public function testTheStylesUseTokensAndStackOnNarrowScreens(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/admin.css');
        self::assertSame(1, preg_match('~/\* --- Sub-navigation:.*?\*/(.*?)/\* Icon-only theme toggle~s', $css, $m));
        $css = $m[1];

        self::assertMatchesRegularExpression(
            '/\.osf-subnav-layout \{[^}]*grid-template-columns: minmax\(0, 1fr\);\s*gap: var\(--osf-layout-gap\)/s',
            $css
        );
        self::assertMatchesRegularExpression(
            '/@media \(min-width: 48rem\) \{\s*\.osf-subnav-layout \{ grid-template-columns: var\(--osf-subnav-width\) minmax\(0, 1fr\); \}/',
            $css
        );
        preg_match('/\.osf-subnav-link\[aria-current="page"\] \{([^}]*)\}/s', $css, $active);
        self::assertStringContainsString('background: var(--osf-bg-raised)', $active[1] ?? '');
        self::assertStringContainsString('border-left-color: var(--osf-accent-emphasis)', $active[1] ?? '');
        self::assertMatchesRegularExpression('/\.osf-subnav-link:focus-visible \{[^}]*var\(--osf-focus-ring\)/s', $css);
        self::assertDoesNotMatchRegularExpression('/\d(px|pt)\b/', $css, 'Sizes are in rem or em.');
    }

    // --- Helpers ----------------------------------------------------------

    private function subNav(string $body): string
    {
        self::assertSame(1, preg_match_all('~<nav class="osf-subnav".*?</nav>~s', $body, $m));

        return $m[0][0];
    }

    private function login(): void
    {
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $this->get('/admin/login'), $m);
        $this->send('POST', '/admin/login', ['_csrf' => $m[1], 'email' => 'boss@example.com', 'password' => self::PASSWORD]);
    }

    private function get(string $path): string
    {
        return (string) $this->send('GET', $path)->getBody();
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
