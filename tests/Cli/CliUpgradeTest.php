<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Cli;

use OpenSendForm\Tests\Support\ReleaseFixture;
use OpenSendForm\Update\Maintenance;
use OpenSendForm\Update\Upgrader;
use OpenSendForm\Version;
use PHPUnit\Framework\TestCase;

/**
 * bin/osf upgrade for real: a copy of this app's own code upgrades itself in
 * separate processes, so the hand-over from the old code to the new is proven.
 */
final class CliUpgradeTest extends TestCase
{
    private const NEXT = '98.7.6';

    private ReleaseFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new ReleaseFixture(Version::STRING);
        ReleaseFixture::write($this->fixture->app, $this->realCode(Version::STRING));
    }

    protected function tearDown(): void
    {
        $this->fixture->destroy();
    }

    public function testUpgradeStatusAndRollback(): void
    {
        $zip = $this->fixture->zip(self::NEXT, $this->realCode(self::NEXT) + [
            'migrations/900_more.sql' => 'CREATE TABLE more (id INTEGER);',
        ]);
        self::assertStringContainsString('No upgrade has been run', $this->osf(['upgrade:status'])['stdout']);

        $result = $this->osf(['upgrade', $zip, '--yes']);
        self::assertSame(0, $result['code'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('Signature valid', $result['stdout']);
        self::assertSame(7, substr_count($result['stdout'], '[done]'), $result['stdout']);
        self::assertStringContainsString('openSendForm is now ' . self::NEXT, $result['stdout']);
        self::assertStringContainsString('openSendForm ' . self::NEXT, $this->osf(['version'])['stdout']);

        $status = $this->osf(['upgrade:status'])['stdout'];
        self::assertStringContainsString('Can roll back to ' . Version::STRING, $status);

        $declined = $this->osf(['upgrade:rollback'], "n\n");
        self::assertSame(1, $declined['code']);
        self::assertStringContainsString('will be lost', $declined['stdout']);
        self::assertSame(self::NEXT, $this->fixture->liveVersion());

        $result = $this->osf(['upgrade:rollback', '--yes']);
        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('openSendForm ' . Version::STRING, $this->osf(['version'])['stdout']);
        self::assertStringContainsString('rolled_back', $this->osf(['upgrade:status'])['stdout']);
        self::assertSame(1, $this->osf(['upgrade:rollback', '--yes'])['code']);
    }

    public function testGoingBackIsRefusedWhenTheDatabaseCopyIsGone(): void
    {
        $zip = $this->fixture->zip(self::NEXT, $this->realCode(self::NEXT) + [
            'migrations/900_more.sql' => 'CREATE TABLE more (id INTEGER);',
        ]);
        self::assertSame(0, $this->osf(['upgrade', $zip, '--yes'])['code']);
        array_map('unlink', glob($this->fixture->app . '/var/backups/*.sqlite'));

        self::assertStringContainsString(Upgrader::ROLLBACK_EXPIRED, $this->osf(['upgrade:status'])['stdout']);
        $result = $this->osf(['upgrade:rollback', '--yes']);
        self::assertSame(1, $result['code']);
        self::assertStringContainsString(Upgrader::ROLLBACK_EXPIRED, $result['stderr']);
        self::assertSame(self::NEXT, $this->fixture->liveVersion());
    }

    public function testAFailedUpgradeExitsNonZeroAndPutsTheOldVersionBack(): void
    {
        $zip = $this->fixture->zip(self::NEXT, $this->realCode(self::NEXT) + ['migrations/900_broken.sql' => 'NOT SQL;']);
        $result = $this->osf(['upgrade', $zip, '--yes']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('[FAILED] Update the database', $result['stdout']);
        self::assertStringContainsString('Version ' . Version::STRING . ' was put back', $result['stderr']);
        self::assertSame(Version::STRING, $this->fixture->liveVersion());
    }

    public function testItAsksFirstAndRefusesABadZip(): void
    {
        $zip = $this->fixture->zip(self::NEXT, $this->realCode(self::NEXT));
        self::assertStringContainsString('Nothing was changed', $this->osf(['upgrade', $zip], "\n")['stdout']);
        self::assertSame(Version::STRING, $this->fixture->liveVersion());

        $unsigned = $this->osf(['upgrade', $this->fixture->zip(self::NEXT, [], null, false), '--yes']);
        self::assertSame(1, $unsigned['code']);
        self::assertStringContainsString('not signed', $unsigned['stderr']);

        self::assertStringContainsString('no upgrade is in progress', $this->osf(['upgrade'])['stderr']);
    }

    public function testAnInterruptedUpgradeCarriesOnWithoutAZip(): void
    {
        $upgrader = $this->fixture->upgrader();
        $upgrader->stage($this->fixture->zip(self::NEXT, $this->realCode(self::NEXT)));
        $upgrader->start();
        $upgrader->step();

        $result = $this->osf(['upgrade']);
        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(self::NEXT, $this->fixture->liveVersion());
    }

    public function testOtherCommandsWaitWhileAnUpgradeIsRunning(): void
    {
        file_put_contents($this->fixture->paths->maintenancePath(), (string) time());

        foreach (['monitor:run', 'mail:retry'] as $cron) {
            $result = $this->osf([$cron, '--quiet']);
            self::assertSame([0, '', ''], [$result['code'], $result['stdout'], $result['stderr']], $cron);
        }
        $result = $this->osf(['form:list']);
        self::assertSame(1, $result['code']);
        self::assertStringContainsString('being upgraded', $result['stderr']);
        self::assertSame(1, $this->osf(['migrate'])['code']);
        self::assertStringContainsString('Maintenance: ON', $this->osf(['upgrade:status'])['stdout']);

        file_put_contents($this->fixture->paths->maintenancePath(), (string) (time() - Maintenance::EXPIRES_AFTER_SECONDS));
        self::assertSame(0, $this->osf(['form:list'])['code']);
    }

    /**
     * This app's own bin/osf and src/, under another version and trusting the
     * test's key. A small autoloader stands in for vendor/.
     *
     * @return array<string, string>
     */
    private function realCode(string $version): array
    {
        $root = dirname(__DIR__, 2);
        $files = [
            'bin/osf'             => (string) file_get_contents($root . '/bin/osf'),
            'vendor/autoload.php' => <<<'PHP'
                <?php
                spl_autoload_register(static function (string $class): void {
                    $file = dirname(__DIR__) . '/src/' . strtr(substr($class, strlen('OpenSendForm\\')), '\\', '/') . '.php';
                    if (str_starts_with($class, 'OpenSendForm\\') && is_file($file)) {
                        require_once $file;
                    }
                });
                interface_exists('Psr\Http\Server\MiddlewareInterface') || eval(
                    'namespace Psr\Http\Server; interface MiddlewareInterface {}'
                );
                PHP,
        ];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($items as $item) {
            $files[substr((string) $item, strlen($root) + 1)] = (string) file_get_contents((string) $item);
        }
        $files['src/Version.php'] = str_replace(Version::STRING, $version, $files['src/Version.php']);
        $files['src/Update/ReleaseKeys.php'] = (string) preg_replace(
            "/TRUSTED = \[.*?\];/s",
            "TRUSTED = ['" . $this->fixture->publicKey . "'];",
            $files['src/Update/ReleaseKeys.php']
        );

        return $files;
    }

    /**
     * @param array<int, string> $args
     *
     * @return array{code:int, stdout:string, stderr:string}
     */
    private function osf(array $args, string $input = ''): array
    {
        $command = array_merge([PHP_BINARY, $this->fixture->app . '/bin/osf'], $args);
        $env = getenv();
        $env['XDEBUG_MODE'] = 'off';
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
