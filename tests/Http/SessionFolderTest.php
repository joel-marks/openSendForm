<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Http;

use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Clock\SystemClock;
use OpenSendForm\Config;
use OpenSendForm\Install\Paths;
use OpenSendForm\Privacy\Sweep;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use PHPUnit\Framework\TestCase;

/**
 * PHP's real sessions, through the real public/index.php under PHP's own web server,
 * on a host that cleans up sessions after one second at every request.
 */
final class SessionFolderTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple';

    private string $base;
    private Database $db;
    /** @var resource|null */
    private $server = null;
    private int $port = 0;
    /** @var array<string, string> */
    private array $cookies = [];

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/osf_sessions_' . bin2hex(random_bytes(6));
        mkdir($this->base . '/var', 0775, true);
        mkdir($this->base . '/shared', 0777);
        $paths = Paths::underBase($this->base);
        file_put_contents($paths->configPath, "<?php return ['APP_SECRET' => 'session-secret'];\n");
        file_put_contents($paths->lockPath, '{}');
        $this->db = Database::connect('sqlite:' . $this->base . '/db.sqlite');
        (new MigrationRunner($this->db, $paths->migrationsPath))->migrate();
        $hasher = new PasswordHasher();
        (new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher)))
            ->createAdmin('boss@example.com', 'The Boss', self::PASSWORD);
        $this->serve();
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        exec('chmod -R u+rwx ' . escapeshellarg($this->base) . '; rm -rf ' . escapeshellarg($this->base));
    }

    public function testSessionsAreInVarWithSafePermissionsAndSurviveTheHostsCleaning(): void
    {
        $this->login();

        self::assertSame(0700, fileperms($this->dir()) & 0777);
        self::assertStringContainsString('Require all denied', (string) file_get_contents($this->dir() . '/.htaccess'));
        self::assertCount(1, $this->files());
        self::assertSame(0600, fileperms($this->files()[0]) & 0777);
        self::assertStringNotContainsString($this->cookies['PHPSESSID'], $this->files()[0], 'the name does not give the id away');
        self::assertSame([], glob($this->base . '/shared/*'), 'nothing in the shared folder');

        // Older than the host's one second, and than PHP's usual 24 minutes.
        touch($this->files()[0], time() - 7000);
        self::assertSame(200, $this->request('/admin')[0]);
        clearstatcache();
        self::assertGreaterThan(time() - 60, filemtime($this->files()[0]), 'using it counts');
    }

    public function testTheSweepDeletesSessionsThatAreOver(): void
    {
        $this->login();
        [$over] = $this->files();
        $this->cookies = [];
        $this->login();
        self::assertCount(2, $this->files());
        touch($over, time() - 7201);
        file_put_contents($this->dir() . '/notes.txt', 'x');
        touch($this->dir() . '/notes.txt', time() - 99999);

        $sweep = new Sweep($this->db, new SystemClock(), Config::fromValues([]), null, $this->dir());
        self::assertSame([], $sweep->run()['errors']);
        clearstatcache();
        self::assertFileDoesNotExist($over);
        self::assertCount(1, $this->files());
        self::assertFileExists($this->dir() . '/notes.txt');
        self::assertSame(200, $this->request('/admin')[0]);
    }

    public function testLogOutDeletesTheSession(): void
    {
        $this->login();
        $old = $this->cookies;
        $this->request('/admin/logout', ['_csrf' => $this->csrf('/admin')]);
        $this->cookies = $old;

        self::assertSame(302, $this->request('/admin')[0]);
    }

    public function testAnUnknownSessionIdIsNotAdopted(): void
    {
        foreach ([str_repeat('a', 32), '../../../var/config', 'x'] as $id) {
            $this->cookies = ['PHPSESSID' => $id];
            self::assertSame(200, $this->request('/admin/login')[0]);
            self::assertNotSame($id, $this->cookies['PHPSESSID']);
        }
    }

    // --- Sessions from before 0.9.0 -------------------------------------------

    public function testASessionThatWasOpenDuringTheUpgradeGoesOn(): void
    {
        $file = $this->oldSession();
        $before = (string) file_get_contents($file);

        self::assertSame(200, $this->request('/admin')[0]);
        self::assertSame(str_repeat('b', 32), $this->cookies['PHPSESSID']);
        self::assertSame($before, file_get_contents($file), 'left as it was, for a roll back');
        // Deleted by the other site's cleaning: we no longer need it.
        unlink($file);
        self::assertSame(200, $this->request('/admin')[0]);
    }

    public function testLoggingOutOfSuchASessionIsFinal(): void
    {
        $this->oldSession();
        $old = $this->cookies;
        $this->request('/admin/logout', ['_csrf' => $this->csrf('/admin')]);
        $this->cookies = $old;

        self::assertSame(302, $this->request('/admin')[0]);
    }

    public function testAnOldSessionThatIsOverIsRefused(): void
    {
        $this->oldSession(time() - 7300);
        self::assertSame(302, $this->request('/admin')[0]);
    }

    public function testOldSessionsAreNoLongerTakenAfterTwelveHours(): void
    {
        $this->request('/admin/login');
        $this->oldSession();
        touch($this->dir() . '/.htaccess', time() - 12 * 3600 - 5);

        self::assertSame(302, $this->request('/admin')[0]);
    }

    // --- Remembered devices with real sessions ----------------------------------

    public function testADeviceSignsInWhenTheSessionFileIsGone(): void
    {
        $this->login(['remember' => '1']);
        self::assertArrayHasKey('osf_device', $this->cookies);
        array_map('unlink', $this->files());

        self::assertSame(200, $this->request('/admin')[0]);
        unset($this->cookies['PHPSESSID']);
        self::assertSame(200, $this->request('/admin')[0]);
        self::assertSame(200, $this->request('/admin/account')[0]);
    }

    // --- Harness -----------------------------------------------------------------

    /** A signed-in session as 0.8.0 left it in PHP's own folder. */
    private function oldSession(?int $lastSeen = null): string
    {
        $file = $this->base . '/shared/sess_' . str_repeat('b', 32);
        $now = time();
        file_put_contents($file, 'csrf.token|s:64:"' . str_repeat('c', 64) . '";auth.login_at|i:' . ($lastSeen ?? $now)
            . ';auth.last_seen|i:' . ($lastSeen ?? $now) . ';auth.admin_id|i:1;');
        chmod($file, 0600);
        $this->cookies = ['PHPSESSID' => str_repeat('b', 32)];

        return $file;
    }

    private function dir(): string
    {
        return $this->base . '/var/sessions';
    }

    /** @return list<string> */
    private function files(): array
    {
        clearstatcache();

        return glob($this->dir() . '/sess_*') ?: [];
    }

    /** @param array<string, string> $fields */
    private function login(array $fields = []): void
    {
        $this->request('/admin/login', $fields + [
            '_csrf' => $this->csrf('/admin/login'), 'email' => 'boss@example.com', 'password' => self::PASSWORD,
        ]);
        self::assertSame(200, $this->request('/admin')[0]);
    }

    private function csrf(string $path): string
    {
        self::assertSame(1, preg_match('/name="_csrf" value="([a-f0-9]+)"/', $this->request($path)[1], $m));

        return $m[1];
    }

    /**
     * @param array<string, string>|null $post
     *
     * @return array{int, string}
     */
    private function request(string $path, ?array $post = null): array
    {
        $cookies = implode('; ', array_map(static fn (string $n, string $v): string => "{$n}={$v}", array_keys($this->cookies), $this->cookies));
        $body = (string) file_get_contents('http://127.0.0.1:' . $this->port . $path, false, stream_context_create(['http' => [
            'method'          => $post === null ? 'GET' : 'POST',
            'header'          => "Accept: text/html\r\nContent-Type: application/x-www-form-urlencoded\r\nCookie: {$cookies}",
            'content'         => $post === null ? '' : http_build_query($post),
            'ignore_errors'   => true,
            'follow_location' => 0,
        ]]));
        foreach ($http_response_header as $header) {
            if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $header, $m) === 1) {
                if ($m[2] === '' || $m[2] === 'deleted') {
                    unset($this->cookies[$m[1]]);
                } else {
                    $this->cookies[$m[1]] = $m[2];
                }
            }
        }
        preg_match('~^HTTP/\S+ (\d+)~', $http_response_header[0], $m);

        return [(int) $m[1], $body];
    }

    private function serve(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $public = dirname(__DIR__, 2) . '/public';
        $server = proc_open(
            [
                PHP_BINARY, '-d', 'session.save_path=' . $this->base . '/shared', '-d', 'session.gc_maxlifetime=1',
                '-d', 'session.gc_probability=1', '-d', 'session.gc_divisor=1',
                '-S', '127.0.0.1:' . $this->port, '-t', $public, $public . '/index.php',
            ],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [
                'APP_ENV' => 'production', 'DB_DSN' => 'sqlite:' . $this->base . '/db.sqlite', 'XDEBUG_MODE' => 'off',
                'UPDATE_CHECK_ENABLED' => 'false', 'OSF_BASE_DIR' => $this->base,
            ] + getenv()
        );
        self::assertIsResource($server);
        $this->server = $server;
        for ($i = 0; $i < 100; $i++) {
            $connection = @fsockopen('127.0.0.1', $this->port);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(50_000);
        }
        self::fail('The test server did not start.');
    }
}
