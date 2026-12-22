<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Http;

use OpenSendForm\Install\Paths;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real public/index.php under PHP's own web server on hosts that are
 * broken in some way. A visitor must never get an empty page, a path or a trace.
 */
final class BrokenHostTest extends TestCase
{
    private const ENV = ['APP_ENV' => 'production', 'APP_SECRET' => 'broken-host-secret', 'XDEBUG_MODE' => 'off'];

    private string $base;
    /** @var resource|null */
    private $server = null;
    private int $port = 0;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/osf_broken_' . bin2hex(random_bytes(6));
        mkdir($this->base . '/var', 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        chmod($this->base . '/var', 0775);
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    // --- Before installation -------------------------------------------------

    public function testWithoutSqliteTheHostingCheckIsShown(): void
    {
        // PHP answers "could not find driver" for this, as it does without pdo_sqlite.
        $this->serve(['DB_DSN' => 'missingdriver:/x']);

        self::assertSame(302, $this->get('/')[0]);
        self::assertSame(200, $this->get('/install')[0]);
        [$status, $body] = $this->get('/install/requirements');
        self::assertSame(200, $status);
        self::assertStringContainsString('Hosting check', $body);
    }

    public function testWithAnUnwritableVarFolderTheHostingCheckGivesItsAdvice(): void
    {
        $this->makeVarReadOnly();
        $this->serve(['DB_DSN' => 'sqlite:' . $this->base . '/var/data/opensendform.sqlite']);

        [$status, $body] = $this->get('/install/requirements');

        self::assertSame(200, $status);
        self::assertStringContainsString('Action needed', $body);
        self::assertStringContainsString('must be writable', $body);
        $this->assertNothingLeaks($body);
    }

    public function testAFreshCopyPassesTheFolderCheck(): void
    {
        // var/data does not exist yet: the installer makes it.
        $this->serve(['DB_DSN' => 'sqlite:' . $this->base . '/var/data/opensendform.sqlite']);

        self::assertStringNotContainsString('Action needed</span>', $this->get('/install/requirements')[1]);
    }

    // --- After installation --------------------------------------------------

    /**
     * @dataProvider brokenDatabases
     */
    public function testABrokenDatabaseGivesThePlainErrorPageAndALogEntry(string $dsn, string $cause): void
    {
        $this->install();
        $this->serve(['DB_DSN' => str_replace('{base}', $this->base, $dsn)]);

        [$status, $body] = $this->get('/admin/login');
        self::assertSame(500, $status);
        self::assertStringContainsString('<h1>Something went wrong</h1>', $body);
        $this->assertNothingLeaks($body);

        [$status, $body] = $this->get('/v1/form/some-key/token', 'application/json');
        self::assertSame(500, $status);
        self::assertSame('server_error', json_decode($body, true)['error']['code']);
        $this->assertNothingLeaks($body);

        self::assertStringContainsString($cause, $this->log());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function brokenDatabases(): array
    {
        return [
            'no driver'      => ['missingdriver:/x', 'could not find driver'],
            'cannot be read' => ['sqlite:/nonexistent-osf-folder/x.sqlite', 'unable to open database file'],
        ];
    }

    public function testBrokenSettingsGiveThePlainErrorPageAndALogEntry(): void
    {
        $this->install();
        file_put_contents($this->base . '/var/config.php', '<?php return [ this is broken');
        $this->serve([]);

        [$status, $body] = $this->get('/admin/login');

        self::assertSame(500, $status);
        self::assertStringContainsString('<h1>Something went wrong</h1>', $body);
        $this->assertNothingLeaks($body);
        self::assertStringContainsString('config.php', $this->log());
    }

    public function testAMissingPageIsNotLoggedAsAnError(): void
    {
        $this->install();
        $this->serve(['DB_DSN' => 'sqlite:' . $this->base . '/db.sqlite']);

        self::assertSame(404, $this->get('/nowhere')[0]);
        self::assertStringNotContainsString('openSendForm error', $this->log());
    }

    // --- Harness -------------------------------------------------------------

    private function install(): void
    {
        $paths = Paths::underBase($this->base);
        file_put_contents($paths->configPath, "<?php return ['APP_ENV' => 'production'];\n");
        file_put_contents($paths->lockPath, '{}');
        (new MigrationRunner(Database::connect('sqlite:' . $this->base . '/db.sqlite'), $paths->migrationsPath))->migrate();
    }

    private function makeVarReadOnly(): void
    {
        chmod($this->base . '/var', 0555);
        if (is_writable($this->base . '/var')) {
            self::markTestSkipped('This user can write anywhere.');
        }
    }

    /**
     * display_errors is on, as on a badly set up host: nothing may leak anyway.
     *
     * @param array<string, string> $env
     */
    private function serve(array $env): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $public = dirname(__DIR__, 2) . '/public';
        $server = proc_open(
            [
                PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=1', '-d', 'error_log=' . $this->base . '/error.log',
                '-S', '127.0.0.1:' . $this->port, '-t', $public, $public . '/index.php',
            ],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env + self::ENV + ['OSF_BASE_DIR' => $this->base] + getenv()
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

    /**
     * @return array{int, string}
     */
    private function get(string $path, string $accept = 'text/html'): array
    {
        $body = file_get_contents('http://127.0.0.1:' . $this->port . $path, false, stream_context_create(['http' => [
            'header'          => 'Accept: ' . $accept,
            'ignore_errors'   => true,
            'follow_location' => 0,
        ]]));
        preg_match('~^HTTP/\S+ (\d+)~', $http_response_header[0], $m);

        return [(int) $m[1], (string) $body];
    }

    private function log(): string
    {
        return is_file($this->base . '/error.log') ? (string) file_get_contents($this->base . '/error.log') : '';
    }

    private function assertNothingLeaks(string $body): void
    {
        foreach ([$this->base, dirname(__DIR__, 2), '.php', '#0 ', 'PDOException', 'Stack trace', 'Warning'] as $marker) {
            self::assertStringNotContainsString($marker, $body);
        }
    }
}
