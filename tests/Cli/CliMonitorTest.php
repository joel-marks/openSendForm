<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Cli;

use OpenSendForm\Form\FormRepository;
use OpenSendForm\Storage\Database;
use PHPUnit\Framework\TestCase;

/**
 * Exercises `bin/osf monitor:run` and `monitor:status` for real by shelling out
 * with OSF_BASE_DIR pointed at a throwaway install. With no forms the run needs
 * no network: it generates and writes back MONITOR_SECRET, purges nothing,
 * checks nothing and exits 0 — proving the wiring, the config write-back and the
 * usage text without a live server.
 */
final class CliMonitorTest extends TestCase
{
    private string $base;
    private string $osf;
    private string $configPath;
    private string $dbPath;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/osf_monitor_cli_' . bin2hex(random_bytes(6));
        mkdir($this->base . '/var/data', 0775, true);
        $this->osf = dirname(__DIR__, 2) . '/bin/osf';
        $this->configPath = $this->base . '/var/config.php';
        $this->dbPath = $this->base . '/var/data/test.sqlite';
        $this->markInstalled();
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->base);
    }

    public function testUsageListsMonitorCommands(): void
    {
        $result = $this->osf([]);

        // No command -> usage on stderr, exit 1.
        self::assertSame(1, $result['code']);
        self::assertStringContainsString('monitor:run', $result['stderr']);
        self::assertStringContainsString('monitor:status', $result['stderr']);
        self::assertStringContainsString('monitor:run', $result['stderr']);
    }

    public function testStatusWithNoFormsReportsNothingToMonitor(): void
    {
        $result = $this->osf(['monitor:status']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('Monitoring status', $result['stdout']);
        self::assertStringContainsString('No active forms to monitor.', $result['stdout']);
        // Empty-state guidance points at the next action.
        self::assertStringContainsString('Create your first form', $result['stdout']);
    }

    public function testRunWithNoFormsGeneratesSecretAndExitsZero(): void
    {
        $result = $this->osf(['monitor:run']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('Monitoring run', $result['stdout']);
        self::assertStringContainsString('Generated MONITOR_SECRET', $result['stdout']);
        // Plain-language empty-state verdict + machine-parsable detail line.
        self::assertStringContainsString('No forms yet', $result['stdout']);
        self::assertStringContainsString('canary not run (no active forms)', $result['stdout']);

        // The secret was written back to the config file.
        $written = require $this->configPath;
        self::assertArrayHasKey('MONITOR_SECRET', $written);
        self::assertNotSame('', (string) $written['MONITOR_SECRET']);

        // A second run finds the secret already present (no regeneration).
        $second = $this->osf(['monitor:run']);
        self::assertSame(0, $second['code'], $second['stderr']);
        self::assertStringNotContainsString('Generated MONITOR_SECRET', $second['stdout']);
    }

    public function testQuietRunWithNoFormsPrintsNothing(): void
    {
        // Nothing noteworthy (no state change) -> --quiet prints
        // nothing at all, so cPanel sends no mail. Exit code unchanged (0).
        $result = $this->osf(['monitor:run', '--quiet']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame('', $result['stdout']);
        self::assertSame('', $result['stderr']);

        // The secret was still generated and written back, just silently.
        $written = require $this->configPath;
        self::assertNotSame('', (string) ($written['MONITOR_SECRET'] ?? ''));
    }

    public function testQuietPrintsAFailureOnceAndPlainRunsEveryTime(): void
    {
        self::assertSame(0, $this->osf(['migrate'])['code']);
        (new FormRepository(Database::connect('sqlite:' . $this->dbPath)))
            ->createForm('Contact', 'owner@example.com', ['https://example.com']);
        // Nothing listens on port 1, so the canary fails at once.
        $env = ['MONITOR_BASE_URL' => 'http://127.0.0.1:1'];

        $first = $this->osf(['monitor:run', '--quiet'], $env);
        self::assertStringContainsString('PROBLEM', $first['stdout']);
        self::assertStringContainsString('could not alert', $first['stderr']); // no admin to mail
        self::assertSame(1, $first['code']);

        $repeat = $this->osf(['monitor:run', '--quiet'], $env);
        self::assertSame([0, '', ''], [$repeat['code'], $repeat['stdout'], $repeat['stderr']]);

        self::assertStringContainsString('still failing', $this->osf(['monitor:run'], $env)['stdout']);

        // The cause is in monitor:status too.
        self::assertMatchesRegularExpression('/\(FAILED\)\n  token fetch failed: .+\n\nPer-form/', $this->osf(['monitor:status'], $env)['stdout']);
    }

    public function testQuietRunStillRejectsUnknownOptions(): void
    {
        $result = $this->osf(['monitor:run', '--nope']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('Unknown option: --nope', $result['stderr']);
    }

    public function testNonQuietRunWithNoFormsStillPrintsAndReportsRuntime(): void
    {
        $result = $this->osf(['monitor:run']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('Monitoring run', $result['stdout']);
        // The one-line runtime summary is present on non-quiet output.
        self::assertStringContainsString('runtime:', $result['stdout']);
    }

    public function testRunIncludesTheUpdateCheckSilently(): void
    {
        // An unusable repo name fails before any request, so this proves the
        // wiring (attempted, recorded, silent, exit 0) without the network.
        $result = $this->osf(['monitor:run', '--quiet'], [
            'UPDATE_CHECK_ENABLED' => 'true',
            'UPDATE_REPO'          => 'not a repo',
        ]);

        self::assertSame([0, '', ''], [$result['code'], $result['stdout'], $result['stderr']]);
        $cache = json_decode((string) file_get_contents($this->base . '/var/update-check.json'), true);
        self::assertStringContainsString('UPDATE_REPO', $cache['last_error']);
        self::assertNotNull($cache['checked_at']);
    }

    public function testRunLeavesUpdatesAloneWhenDisabled(): void
    {
        $this->osf(['monitor:run']);

        self::assertFileDoesNotExist($this->base . '/var/update-check.json');
    }

    public function testUpdateCheckCommandReportsFailureAndDisabledState(): void
    {
        $failed = $this->osf(['update:check'], ['UPDATE_CHECK_ENABLED' => '1', 'UPDATE_REPO' => 'not a repo']);
        self::assertSame(1, $failed['code']);
        self::assertStringContainsString('Could not check for updates', $failed['stderr']);

        $disabled = $this->osf(['update:check']);
        self::assertSame(0, $disabled['code']);
        self::assertStringContainsString('turned off', $disabled['stdout']);
    }

    private function markInstalled(): void
    {
        file_put_contents(
            $this->configPath,
            "<?php\nreturn ['DB_DSN' => 'sqlite:{$this->dbPath}'];\n"
        );
        file_put_contents(
            $this->base . '/var/install.lock',
            json_encode(['installed_at' => '2026-09-09 10:00:00', 'version' => '0.1.0']) . "\n"
        );
    }

    /**
     * @param array<int, string>    $args
     * @param array<string, string> $extraEnv
     * @return array{code:int, stdout:string, stderr:string}
     */
    private function osf(array $args, array $extraEnv = []): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->osf);
        foreach ($args as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

        $env = getenv();
        $env['OSF_BASE_DIR'] = $this->base;
        $env['XDEBUG_MODE'] = 'off';
        // Never contact GitHub from the test suite.
        $env['UPDATE_CHECK_ENABLED'] = 'false';
        $env = $extraEnv + $env;

        $process = proc_open($cmd, $descriptors, $pipes, null, $env);
        self::assertIsResource($process);

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
