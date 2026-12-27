<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Update;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\RememberedDevices;
use OpenSendForm\Auth\Totp;
use OpenSendForm\Storage\Database;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\ReleaseFixture;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Migration 016 on a database that the released 0.8.0 made (tests/fixtures/0.8.0.sql),
 * with an administrator who was signed in, and back again. That the session file itself
 * is taken over is in Http\SessionFolderTest.
 */
final class UpgradeFrom080Test extends TestCase
{
    private ReleaseFixture $fixture;
    private FakeSession $session;
    private string $before;
    private ?string $cookie = null;

    protected function setUp(): void
    {
        $this->fixture = new ReleaseFixture(
            '0.8.0',
            ['migrations/016_remembered_devices.sql' => null],
            (string) file_get_contents(dirname(__DIR__) . '/fixtures/0.8.0.sql')
        );
        $this->before = $this->dump();
        $this->session = $this->signedInUnder080(1);
    }

    protected function tearDown(): void
    {
        $this->fixture->destroy();
    }

    public function testTheOpenSessionGoesOnBeforeAndAfterTheDatabaseIsUpgraded(): void
    {
        // The new code is in place, the database is still the old one.
        self::assertSame(200, $this->request('GET', '/admin/account')->getStatusCode());

        $this->upgrade();
        self::assertSame(200, $this->request('GET', '/admin/account')->getStatusCode());
        self::assertSame(0, $this->session->destroyCount());
        self::assertSame([], $this->fixture->database()->fetchAll('SELECT * FROM remembered_devices'));
    }

    public function testSigningInWorksOnTheOldDatabaseAndRemembersNothingYet(): void
    {
        $this->session = new FakeSession();
        $this->signIn();
        self::assertSame(200, $this->request('GET', '/admin/account')->getStatusCode());
        self::assertNull($this->cookie);

        // Every change that removes devices works too.
        $response = $this->request('POST', '/admin/account/password', [
            'current_password' => ReleaseFixture::PASSWORD, 'new_password' => 'a-new-long-password', 'confirm_password' => 'a-new-long-password',
        ], '/admin/account');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame(302, $this->request('POST', '/admin/logout', [], '/admin/account')->getStatusCode());
    }

    public function testAfterTheUpgradeADeviceCanBeRemembered(): void
    {
        $this->upgrade();
        $this->session = new FakeSession();
        $this->signIn();
        self::assertNotNull($this->cookie);
        $this->session = new FakeSession();
        self::assertSame(200, $this->request('GET', '/admin/account')->getStatusCode());
    }

    public function testRollingBackPutsTheOldDatabaseBackAndSigningInStillWorks(): void
    {
        $this->upgrade();
        $this->session = new FakeSession();
        $this->signIn();
        $devices = new RememberedDevices($this->fixture->database(), $this->fixture->clock);
        self::assertCount(1, $devices->listFor(2));

        $upgrader = $this->fixture->upgrader('0.9.0');
        self::assertTrue($upgrader->rollbackRestoresDatabase());
        self::assertSame('rolled_back', $upgrader->rollBack()['status']);
        self::assertSame('0.8.0', $this->fixture->liveVersion());
        self::assertSame($this->before, $this->dump());

        // The request that rolls back ends in the new code, on the old database.
        self::assertSame(200, $this->request('GET', '/admin/account')->getStatusCode());
        $this->session = new FakeSession();
        self::assertSame('/admin/login', $this->request('GET', '/admin')->getHeaderLine('Location'));
        $this->signIn();
        self::assertSame(200, $this->request('GET', '/admin/account')->getStatusCode());
    }

    private function upgrade(): void
    {
        $upgrader = $this->fixture->upgrader();
        $upgrader->stage($this->fixture->zip('0.9.0'));
        $upgrader->start();
        self::assertSame('done', $this->fixture->run()['status']);
    }

    /** The session keys that 0.8.0 sets. */
    private function signedInUnder080(int $admin): FakeSession
    {
        $session = new FakeSession();
        $session->set('auth.admin_id', $admin);
        $session->set('auth.login_at', $this->fixture->clock->now() - 3600);
        $session->set('auth.last_seen', $this->fixture->clock->now() - 60);

        return $session;
    }

    /** As the administrator with two-factor authentication, with the box ticked. */
    private function signIn(): void
    {
        $this->fixture->clock->advance(30); // each code works once
        $this->request('POST', '/admin/login', ['email' => 'second@example.com', 'password' => ReleaseFixture::PASSWORD], '/admin/login');
        $code = (new Totp())->codeAt('JBSWY3DPEHPK3PXP', $this->fixture->clock->now());
        $response = $this->request('POST', '/admin/totp', ['code' => $code, 'remember' => '1'], '/admin/totp');
        self::assertSame('/admin', $response->getHeaderLine('Location'));
    }

    /** @param array<string, string> $body */
    private function request(string $method, string $path, array $body = [], ?string $from = null): ResponseInterface
    {
        if ($from !== null) {
            preg_match('/name="_csrf" value="([a-f0-9]+)"/', (string) $this->request('GET', $from)->getBody(), $m);
            $body['_csrf'] = $m[1] ?? '';
        }
        $app = AppFactory::create($this->fixture->config(), $this->fixture->database(), null, $this->fixture->clock, null, null, $this->session);
        $response = $app->handle(
            (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '203.0.113.5'])
                ->withCookieParams($this->cookie === null ? [] : ['osf_device' => $this->cookie])
                ->withParsedBody($body)
        );
        if (preg_match('/^osf_device=([^;]*)/', $response->getHeaderLine('Set-Cookie'), $m) === 1) {
            $this->cookie = $m[1] === '' ? null : $m[1];
        }

        return $response;
    }

    private function dump(): string
    {
        $db = Database::connect('sqlite:' . $this->fixture->dbPath);
        $all = [];
        foreach ($db->fetchAll("SELECT name, sql FROM sqlite_master WHERE type = 'table' ORDER BY name") as $table) {
            $all[$table['name']] = [$table['sql'], $db->fetchAll('SELECT * FROM "' . $table['name'] . '"')];
        }

        return serialize($all);
    }
}
