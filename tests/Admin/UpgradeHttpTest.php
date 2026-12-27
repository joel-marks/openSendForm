<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Admin;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\Totp;
use OpenSendForm\Monitor\HttpResponse;
use OpenSendForm\Tests\Support\FakeHttpClient;
use OpenSendForm\Tests\Support\FakeProbe;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\ReleaseFixture;
use OpenSendForm\Update\UpdateChecker;
use OpenSendForm\Update\UpgradePreflight;
use OpenSendForm\Version;
use OpenSendForm\Update\Upgrader;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * The Upgrade page driven through the app, on a throwaway installation.
 */
final class UpgradeHttpTest extends TestCase
{
    private const GOOD_INI = ['file_uploads' => '1', 'upload_max_filesize' => '8M', 'post_max_size' => '8M'];

    private ReleaseFixture $fixture;
    private FakeSession $session;
    private FakeHttpClient $github;
    private App $app;

    protected function setUp(): void
    {
        $this->fixture = new ReleaseFixture();
        $this->session = new FakeSession();
        $this->github = new FakeHttpClient(FakeHttpClient::releases([]));
        $this->app = $this->app();
        $this->post('/admin/login', ['email' => 'boss@example.com', 'password' => ReleaseFixture::PASSWORD], '/admin/login');
    }

    protected function tearDown(): void
    {
        $this->fixture->destroy();
    }

    public function testTheWholeUpgradeAndRollback(): void
    {
        $page = $this->get('/admin/status/upgrade');
        self::assertStringContainsString('Is your site ready?', $page);
        self::assertStringNotContainsString('name="code"', $page);
        self::assertStringNotContainsString('Roll back', $page);

        $response = $this->upload($this->fixture->zip('1.1.0', ['migrations/900_more.sql' => 'CREATE TABLE more (id INTEGER);']));
        self::assertSame('/admin/status/upgrade/confirm', $response->getHeaderLine('Location'));
        self::assertFileDoesNotExist($this->fixture->app . '/var/upgrade/upload.zip');

        $confirm = $this->get('/admin/status/upgrade/confirm');
        self::assertStringContainsString('1.0.0 &rarr; 1.1.0', $confirm);
        self::assertStringContainsString('will get 1 update.', $confirm);
        self::assertStringContainsString('https://github.com/joel-marks/openSendForm/releases/tag/v1.1.0', $confirm);
        self::assertStringContainsString('Your database is backed up first', $confirm);
        self::assertStringNotContainsString('backup_acknowledged', $confirm);

        $response = $this->post('/admin/status/upgrade/start', [], '/admin/status/upgrade/confirm');
        self::assertSame('/admin/status/upgrade/progress', $response->getHeaderLine('Location'));

        $progress = $this->get('/admin/status/upgrade/progress');
        self::assertStringContainsString('data-upgrade="running" data-next="maintenance_on"', $progress);
        self::assertStringContainsString('/assets/upgrade.js?v=', $progress);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/', $progress);
        self::assertSame('/admin/status/upgrade/progress', $this->send('GET', '/admin/status/upgrade')->getHeaderLine('Location'));

        // As upgrade.js does it, with the server switching to the new code.
        $next = 'maintenance_on';
        do {
            $answer = $this->step($next);
            self::assertTrue($answer['ok']);
            if ($next === 'maintenance_on') {
                self::assertSame(503, $this->send('GET', '/admin/forms')->getStatusCode());
                self::assertStringContainsString('Done', $this->get('/admin/status/upgrade/progress'), 'A reload shows the truth.');
            }
            if ($next === 'swap_code') {
                self::assertTrue($this->step('migrate')['wait'], 'The old code must not go on.');
                $this->app = $this->app('1.1.0');
            }
            $next = $answer['next'];
        } while ($answer['status'] === 'running');

        self::assertSame('done', $answer['status']);
        $done = $this->get('/admin/status/upgrade/progress');
        self::assertStringContainsString('openSendForm is now 1.1.0', $done);
        self::assertStringContainsString('href="/admin/status/environment"', $done);
        self::assertStringContainsString('Roll back to 1.0.0', $done);
        self::assertStringNotContainsString('data-upgrade=', $done);
        self::assertStringContainsString('Roll back to 1.0.0', $this->get('/admin/status/upgrade'));

        // Without the copy that going back needs, the pages say so and refuse.
        $copy = glob($this->fixture->app . '/var/backups/*.sqlite')[0];
        rename($copy, $copy . '.away');
        foreach (['', '/progress'] as $path) {
            $page = $this->get('/admin/status/upgrade' . $path);
            self::assertStringNotContainsString('href="/admin/status/upgrade/rollback"', $page);
        }
        self::assertStringContainsString(htmlspecialchars(Upgrader::ROLLBACK_EXPIRED, ENT_QUOTES), $this->get('/admin/status/upgrade'));
        self::assertSame(302, $this->send('GET', '/admin/status/upgrade/rollback')->getStatusCode());
        rename($copy . '.away', $copy);

        $rollback = $this->get('/admin/status/upgrade/rollback');
        self::assertStringContainsString('will be lost', $rollback);
        $response = $this->post('/admin/status/upgrade/rollback', ['current_password' => 'wrong'], '/admin/status/upgrade/rollback');
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('1.1.0', $this->fixture->liveVersion());

        $response = $this->post('/admin/status/upgrade/rollback', ['current_password' => ReleaseFixture::PASSWORD], '/admin/status/upgrade/rollback');
        self::assertSame('/admin/upgrade/progress', $response->getHeaderLine('Location'), 'The address 0.4.x knows too.');
        $this->app = $this->app('1.0.0');
        self::assertSame('1.0.0', $this->fixture->liveVersion());
        self::assertStringContainsString('openSendForm is back to 1.0.0', $this->get('/admin/status/upgrade/progress'));
    }

    public function testAFailedUpgradeSaysWhatHappened(): void
    {
        $this->upload($this->fixture->zip('1.1.0', ['migrations/900_broken.sql' => 'THIS <b>IS</b> NOT SQL;']));
        $this->post('/admin/status/upgrade/start', [], '/admin/status/upgrade/confirm');
        foreach (['maintenance_on', 'backup_db', 'swap_code'] as $step) {
            $this->step($step);
        }
        $this->app = $this->app('1.1.0');

        self::assertSame('failed', $this->step('migrate')['status']);
        $page = $this->get('/admin/status/upgrade/progress');
        self::assertStringContainsString('The upgrade did not work', $page);
        self::assertStringContainsString('It stopped at &quot;Update the database&quot;', str_replace('"', '&quot;', $page));
        self::assertStringContainsString('Version 1.0.0 was put back automatically', $page);
        self::assertStringContainsString('What to do next', $page);
        self::assertStringNotContainsString('<b>IS</b>', $page);
    }

    // --- Who may do it ----------------------------------------------------

    public function testEveryRouteNeedsASignedInAdmin(): void
    {
        $this->session = new FakeSession();
        $this->app = $this->app();

        foreach (['', '/confirm', '/progress', '/rollback'] as $path) {
            self::assertSame('/admin/login', $this->send('GET', '/admin/status/upgrade' . $path)->getHeaderLine('Location'));
        }
        foreach (['', '/start', '/step', '/rollback'] as $path) {
            self::assertSame('/admin/login', $this->send('POST', '/admin/status/upgrade' . $path, [])->getHeaderLine('Location'));
        }
    }

    public function testUploadingNeedsTheCurrentPassword(): void
    {
        $response = $this->upload($this->fixture->zip('1.1.0'), ['current_password' => 'wrong']);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('That is not your current password.', (string) $response->getBody());
        self::assertNull($this->fixture->upgrader()->staged());
    }

    public function testUploadPasswordFailuresShareLoginsEmailRateLimit(): void
    {
        // Low per-email cap so the shared lockout trips fast. setUp()'s own
        // successful login already spent the first of three shared slots.
        $config = ['RATE_LOGIN_PER_EMAIL' => '3'];
        $uploaderSession = $this->session;

        // An anonymous session's failed LOGIN spends the second slot.
        $this->session = new FakeSession();
        $this->app = $this->app(null, $config);
        $csrf = $this->csrf('/admin/login');
        $login = $this->send('POST', '/admin/login', [
            '_csrf' => $csrf, 'email' => 'boss@example.com', 'password' => 'wrong',
        ]);
        self::assertSame(401, $login->getStatusCode());

        // Back to the uploader's own (already signed-in) session: a
        // wrong-password UPLOAD re-auth spends the third and last slot.
        $this->session = $uploaderSession;
        $this->app = $this->app(null, $config);
        $response = $this->upload($this->fixture->zip('1.1.0'), ['current_password' => 'wrong']);
        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('That is not your current password.', (string) $response->getBody());

        // The shared lockout now refuses the upload even with the right
        // password, with the same message and status as a locked-out login.
        $response = $this->upload($this->fixture->zip('1.1.0'));
        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('Too many attempts. Please try again later.', (string) $response->getBody());
        self::assertNull($this->fixture->upgrader()->staged());
    }

    public function testRollbackPasswordFailuresShareLoginsEmailRateLimitEvenBeforeAnyUpgrade(): void
    {
        // No upgrade has happened yet, so a bad rollback redirects away
        // without showing an error — but it still spends a shared rate-limit
        // slot, same as a failed login would.
        $config = ['RATE_LOGIN_PER_EMAIL' => '2'];
        $this->app = $this->app(null, $config);

        $csrf = $this->csrf('/admin/status/upgrade');
        $redirect = $this->send('POST', '/admin/status/upgrade/rollback', [
            '_csrf' => $csrf, 'current_password' => 'wrong',
        ]);
        self::assertSame('/admin/status/upgrade', $redirect->getHeaderLine('Location'));

        // setUp()'s login spent the first slot, the rollback attempt above
        // spent the second; a fresh login now trips the shared lockout.
        $this->session = new FakeSession();
        $this->app = $this->app(null, $config);
        $csrf = $this->csrf('/admin/login');
        $login = $this->send('POST', '/admin/login', [
            '_csrf' => $csrf, 'email' => 'boss@example.com', 'password' => ReleaseFixture::PASSWORD,
        ]);
        self::assertSame(429, $login->getStatusCode());
        self::assertStringContainsString('Too many attempts. Please try again later.', (string) $login->getBody());
    }

    public function testUploadingNeedsACodeWhenTwoFactorIsOn(): void
    {
        $totp = new Totp();
        $secret = $totp->generateSecret();
        $this->fixture->database()->execute(
            'UPDATE admins SET totp_secret = :s, totp_enabled = 1',
            ['s' => $secret]
        );
        self::assertStringContainsString('name="code"', $this->get('/admin/status/upgrade'));

        $zip = $this->fixture->zip('1.1.0');
        self::assertSame(401, $this->upload($zip)->getStatusCode());
        self::assertSame(401, $this->upload($zip, ['code' => '000000'])->getStatusCode());

        $code = $totp->codeAt($secret, $this->fixture->clock->now());
        self::assertSame(302, $this->upload($zip, ['code' => $code])->getStatusCode());
        $replay = $this->upload($zip, ['code' => $code]);
        self::assertSame(401, $replay->getStatusCode(), 'A code works once.');
        self::assertStringContainsString('That code has already been used.', (string) $replay->getBody());
    }

    public function testEveryActionNeedsACsrfToken(): void
    {
        self::assertSame(400, $this->upload($this->fixture->zip('1.1.0'), ['_csrf' => 'wrong'])->getStatusCode());
        self::assertNull($this->fixture->upgrader()->staged());

        $this->upload($this->fixture->zip('1.1.0'));
        $this->send('POST', '/admin/status/upgrade/start', ['_csrf' => 'wrong']);
        self::assertNull($this->fixture->upgrader()->state());

        $this->post('/admin/status/upgrade/start', [], '/admin/status/upgrade/confirm');
        self::assertSame(403, $this->send('POST', '/admin/status/upgrade/step', ['_csrf' => 'wrong'])->getStatusCode());
        self::assertSame('pending', $this->fixture->upgrader()->state()['steps']['maintenance_on'] ?? null);
    }

    public function testOnlyTheSessionThatUploadedCanStartAndNotForever(): void
    {
        $this->upload($this->fixture->zip('1.1.0'));
        $uploader = $this->session;

        $this->session = new FakeSession();
        $this->app = $this->app();
        $this->post('/admin/login', ['email' => 'boss@example.com', 'password' => ReleaseFixture::PASSWORD], '/admin/login');
        self::assertSame('/admin/status/upgrade', $this->send('GET', '/admin/status/upgrade/confirm')->getHeaderLine('Location'));
        $this->post('/admin/status/upgrade/start', [], '/admin/status/upgrade');
        self::assertNull($this->fixture->upgrader()->state());

        $this->session = $uploader;
        $this->app = $this->app();
        self::assertSame(200, $this->send('GET', '/admin/status/upgrade/confirm')->getStatusCode());
        $this->fixture->clock->advance(1200);
        self::assertSame(200, $this->send('GET', '/admin/status/upgrade/confirm')->getStatusCode());
        $this->fixture->clock->advance(700);
        self::assertSame('/admin/status/upgrade', $this->send('GET', '/admin/status/upgrade/confirm')->getHeaderLine('Location'));
    }

    // --- What is refused --------------------------------------------------

    public function testAPreflightBlockerDisablesTheUpload(): void
    {
        $zip = $this->fixture->zip('1.1.0');
        self::assertStringNotContainsString('<fieldset disabled>', $this->get('/admin/status/upgrade'));

        $this->setPreflight(['upload_max_filesize' => '1M'] + self::GOOD_INI);
        $page = $this->get('/admin/status/upgrade');
        self::assertStringContainsString('<fieldset disabled>', $page);
        self::assertStringContainsString('MultiPHP INI Editor', $page);
        self::assertSame(409, $this->upload($zip)->getStatusCode());
        self::assertNull($this->fixture->upgrader()->staged());
    }

    public function testABadZipOrUploadIsExplained(): void
    {
        $response = $this->upload($this->fixture->zip('1.1.0', [], null, false));
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('This zip is not signed', (string) $response->getBody());

        foreach ([UPLOAD_ERR_NO_FILE => 'Choose the release zip', UPLOAD_ERR_INI_SIZE => 'larger than this site accepts'] as $code => $text) {
            $response = $this->upload(null, [], $code);
            self::assertStringContainsString($text, (string) $response->getBody());
        }
    }

    public function testMysqlMustBeAcknowledged(): void
    {
        $mysql = ['DB_DSN' => 'mysql:host=db;dbname=osf'];
        $this->app = $this->app(null, $mysql);
        $this->upload($this->fixture->zip('1.1.0'));
        self::assertStringContainsString('not backed up automatically', $this->get('/admin/status/upgrade/confirm'));

        $response = $this->post('/admin/status/upgrade/start', [], '/admin/status/upgrade/confirm');
        self::assertSame('/admin/status/upgrade/confirm', $response->getHeaderLine('Location'));
        self::assertNull($this->fixture->upgrader()->state());

        $this->post('/admin/status/upgrade/start', ['backup_acknowledged' => '1'], '/admin/status/upgrade/confirm');
        self::assertSame('mysql', $this->fixture->upgrader()->state()['database'] ?? null);
    }

    public function testTheDownloadStepNamesTheFile(): void
    {
        $sourceWarning = "Do not use the 'Source code' downloads on GitHub.";
        $page = $this->get('/admin/status/upgrade');
        $toReleases = '~<a href="https://github.com/joel-marks/openSendForm/releases" role="button" class="secondary"[^>]*><svg.*?</svg> Open the releases page</a>~';
        self::assertMatchesRegularExpression($toReleases, $page);
        self::assertStringContainsString($sourceWarning, $page);

        $zipUrl = 'https://github.com/joel-marks/openSendForm/releases/download/v99.0.0/osf-php-v99.0.0.zip';
        $this->knownRelease(['latest_version' => '99.0.0', 'zip_url' => $zipUrl]);
        $page = $this->get('/admin/status/upgrade');
        self::assertStringContainsString('<code>osf-php-v99.0.0.zip</code>', $page);
        self::assertMatchesRegularExpression('~<a href="' . preg_quote($zipUrl, '~') . '" role="button" class="secondary"[^>]*><svg.*?</svg> Download osf-php-v99\.0\.0\.zip</a>~', $page);
        self::assertStringContainsString($sourceWarning, $page);
        self::assertDoesNotMatchRegularExpression($toReleases, $page);
        self::assertStringNotContainsString('already have this version', $page);

        $this->knownRelease(['latest_version' => Version::STRING, 'zip_url' => $zipUrl]);
        self::assertStringContainsString('already have this version', $this->get('/admin/status/upgrade'));

        // Without GitHub's word for it, the page must not say there is nothing newer.
        self::assertStringContainsString('nothing to upgrade right now', $this->get('/admin/status/upgrade'));
        $this->github->answer = new HttpResponse(500, '');
        $this->fixture->clock->advance(UpdateChecker::PAGE_MAX_AGE_SECONDS);
        $page = $this->get('/admin/status/upgrade');
        self::assertStringNotContainsString('nothing to upgrade right now', $page);
        self::assertStringContainsString('could not check for a newer one', $page);
        $this->github->answer = FakeHttpClient::releases([]);

        // Left over from before an upgrade, so of no use.
        $this->knownRelease(['latest_version' => '0.0.1', 'zip_url' => $zipUrl]);
        self::assertMatchesRegularExpression($toReleases, $this->get('/admin/status/upgrade'));

        // A release without the zip: its own page is the best there is.
        $release = 'https://github.com/joel-marks/openSendForm/releases/tag/v99.0.0';
        $this->knownRelease(['latest_version' => '99.0.0', 'release_url' => $release]);
        self::assertStringContainsString('<a href="' . $release . '" role="button" class="secondary"', $this->get('/admin/status/upgrade'));
    }

    public function testTheScriptUsesAddressesThatSurviveAChangeOfVersion(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/upgrade.js');

        self::assertStringContainsString("fetch('/admin/status/upgrade/step'", $js);
        self::assertStringContainsString("LANDING = '/admin/upgrade/progress'", $js);
        self::assertSame(2, substr_count($js, 'window.location.assign(LANDING)'));
        self::assertStringNotContainsString('location.reload', $js);
    }

    /**
     * @param array<string, string> $state
     */
    private function knownRelease(array $state): void
    {
        file_put_contents($this->fixture->paths->updateCheckPath(), json_encode($state));
    }

    public function testOpeningThePageLooksForANewRelease(): void
    {
        $this->github->answer = FakeHttpClient::release('99.0.0');

        self::assertStringContainsString('Download osf-php-v99.0.0.zip', $this->get('/admin/status/upgrade'));
        $this->get('/admin/status/upgrade');
        self::assertCount(1, $this->github->requests);
    }

    public function testStatusLinksHere(): void
    {
        self::assertStringContainsString('href="/admin/status/upgrade"', $this->get('/admin/status/updates'));
    }

    // --- Helpers ----------------------------------------------------------

    /**
     * @param array<string, string> $config
     */
    private function app(?string $running = null, array $config = []): App
    {
        $db = $this->fixture->database();
        $this->app = AppFactory::create(
            $this->fixture->config($config),
            $db,
            null,
            $this->fixture->clock,
            null,
            null,
            $this->session,
            $this->fixture->paths,
            new \OpenSendForm\Tests\Support\FakeDnsResolver(),
            null,
            $this->github,
            $this->fixture->upgrader($running, $config, $db)
        );
        $this->setPreflight(self::GOOD_INI);

        return $this->app;
    }

    /**
     * @param array<string, string> $ini
     */
    private function setPreflight(array $ini): void
    {
        $probe = new FakeProbe();
        $probe->extensions = ['zip' => true, 'mbstring' => true, 'sodium' => true];
        $container = $this->app->getContainer();
        self::assertInstanceOf(\DI\Container::class, $container);
        $container->set(
            UpgradePreflight::class,
            new UpgradePreflight($probe, $this->fixture->app, $this->fixture->app . '/var', $ini, 1e9, 1_000_000)
        );
    }

    /**
     * @param array<string, string> $fields
     */
    private function upload(?string $zip, array $fields = [], int $error = UPLOAD_ERR_OK): ResponseInterface
    {
        if ($zip !== null) {
            copy($zip, $zip .= '.upload'); // handling an upload moves the file away
        }
        $file = new UploadedFile(
            $zip === null
                ? (new StreamFactory())->createStream('')
                : (new StreamFactory())->createStreamFromFile($zip),
            'release.zip',
            'application/zip',
            $zip === null ? 0 : (int) filesize($zip),
            $error
        );
        $fields += [
            '_csrf'            => $this->csrf('/admin/status/upgrade'),
            'current_password' => ReleaseFixture::PASSWORD,
        ];
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/admin/status/upgrade', ['REMOTE_ADDR' => '203.0.113.5'])
            ->withParsedBody($fields)
            ->withUploadedFiles(['release' => $file]);

        return $this->app->handle($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function step(string $step): array
    {
        self::assertSame(1, preg_match('/data-csrf="([a-f0-9]+)"/', $this->get('/admin/status/upgrade/progress'), $m));
        $response = $this->send('POST', '/admin/status/upgrade/step', ['_csrf' => $m[1], 'step' => $step]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true);
    }

    private function csrf(string $page): string
    {
        self::assertSame(1, preg_match('/name="_csrf" value="([a-f0-9]+)"/', $this->get($page), $m));

        return $m[1];
    }

    private function get(string $path): string
    {
        return (string) $this->send('GET', $path)->getBody();
    }

    /**
     * @param array<string, string> $body
     */
    private function post(string $path, array $body, string $formPage): ResponseInterface
    {
        return $this->send('POST', $path, $body + ['_csrf' => $this->csrf($formPage)]);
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
