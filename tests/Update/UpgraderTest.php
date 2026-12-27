<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Update;

use OpenSendForm\Privacy\Sweep;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\ReleaseFixture;
use OpenSendForm\Update\Maintenance;
use OpenSendForm\Update\UpgradeException;
use OpenSendForm\Update\Upgrader;
use OpenSendForm\Update\UpgradeState;
use PHPUnit\Framework\TestCase;

/**
 * The upgrade state machine on a throwaway installation: every step, failures
 * with the rollback checked file by file, interruptions, and going back by hand.
 */
final class UpgraderTest extends TestCase
{
    private const ADDS_TABLE = ['migrations/900_more.sql' => 'CREATE TABLE more (id INTEGER);'];

    private ReleaseFixture $fixture;
    private string $app;

    protected function setUp(): void
    {
        $this->fixture = new ReleaseFixture();
        $this->app = $this->fixture->app;
    }

    protected function tearDown(): void
    {
        $this->fixture->destroy();
    }

    public function testEachStepDoesItsPart(): void
    {
        $old = $this->fixture->code();
        $this->begin(self::ADDS_TABLE);
        $upgrader = $this->fixture->upgrader();
        self::assertFalse($this->maintenance()->active());

        $upgrader->step('maintenance_on');
        self::assertTrue($this->maintenance()->active());

        $state = $upgrader->step('backup_db');
        self::assertSame('20231114-221320.sqlite', $state['backup']);
        $backup = $this->app . '/var/backups/' . $state['backup'];
        self::assertFileEquals($this->fixture->dbPath, $backup);
        self::assertSame(0600, fileperms($backup) & 0777);
        self::assertFileExists($this->app . '/var/backups/.htaccess');

        $upgrader->step('swap_code');
        self::assertSame('1.1.0', $this->fixture->liveVersion());
        self::assertSame("<?php // 1.0.0\n", file_get_contents($this->app . '/.osf-previous/public/index.php'));
        self::assertStringContainsString('denied', (string) file_get_contents($this->app . '/.osf-previous/.htaccess'));
        self::assertDirectoryExists($this->app . '/var/data');

        $new = $this->fixture->upgrader('1.1.0');
        $state = $new->step('migrate');
        self::assertSame(['900_more.sql'], $state['migrations_applied']);

        $new->step('health_check');
        self::assertTrue($this->maintenance()->active());
        $new->step('maintenance_off');
        self::assertFalse($this->maintenance()->active());

        $state = $new->step('cleanup');
        self::assertSame('done', $state['status']);
        self::assertSame(array_fill_keys(UpgradeState::STEPS, 'done'), $state['steps']);
        self::assertDirectoryDoesNotExist($this->app . '/var/upgrade/staged');
        self::assertSame('1.0.0', $new->rollbackVersion());
        self::assertNotSame($old, $this->fixture->code());
    }

    public function testFilesTheReleaseDroppedAreGoneAndStrangersAreLeftAlone(): void
    {
        ReleaseFixture::write($this->app, [
            'templates/dropped.php'         => 'old',
            'othersite/index.php'           => 'not ours',
            '.well-known/acme/x'            => 'not ours',
            'public/.user.ini'              => 'upload_max_filesize=8M',
            'public/.well-known/acme/token' => 'abc',
        ]);
        $this->begin();
        self::assertSame('done', $this->fixture->run()['status']);

        self::assertFileDoesNotExist($this->app . '/templates/dropped.php');
        self::assertStringEqualsFile($this->app . '/othersite/index.php', 'not ours');
        self::assertStringEqualsFile($this->app . '/.well-known/acme/x', 'not ours');
        self::assertStringEqualsFile($this->app . '/public/.user.ini', 'upload_max_filesize=8M');
        self::assertStringEqualsFile($this->app . '/public/.well-known/acme/token', 'abc');

        ReleaseFixture::write($this->app, ['public/google123.html' => 'added later']);
        self::assertTrue($this->fixture->upgrader('1.1.0')->rollBack()['rolled_back']);
        self::assertStringEqualsFile($this->app . '/templates/dropped.php', 'old');
        self::assertStringEqualsFile($this->app . '/public/.user.ini', 'upload_max_filesize=8M');
        self::assertStringEqualsFile($this->app . '/public/.well-known/acme/token', 'abc');
        self::assertStringEqualsFile($this->app . '/public/google123.html', 'added later');
    }

    public function testThePhpVersionCpanelSetIsCarriedOver(): void
    {
        $handler = "# php -- BEGIN cPanel-generated handler, do not edit\n"
            . "<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php81 .php\n</IfModule>\n"
            . "# php -- END cPanel-generated handler, do not edit\n";
        file_put_contents($this->app . '/public/.htaccess', "# rules 1.0.0\n\n" . $handler);
        $this->begin();
        $this->fixture->run();

        $rules = (string) file_get_contents($this->app . '/public/.htaccess');
        self::assertStringStartsWith('# rules 1.1.0', $rules);
        self::assertSame(1, substr_count($rules, trim($handler)));

        // Changed after the upgrade: going back keeps the newer choice.
        file_put_contents($this->app . '/public/.htaccess', str_replace('php81', 'php83', $rules));
        $this->fixture->upgrader('1.1.0')->rollBack();
        $rules = (string) file_get_contents($this->app . '/public/.htaccess');
        self::assertStringStartsWith('# rules 1.0.0', $rules);
        self::assertStringContainsString('php83', $rules);
        self::assertStringNotContainsString('php81', $rules);
    }

    // --- Failures ---------------------------------------------------------

    public function testAFailedBackupChangesNothing(): void
    {
        $before = $this->fixture->code();
        $this->begin();
        $this->fixture->run('backup_db');
        file_put_contents($this->app . '/var/backups', 'in the way');

        $state = $this->fixture->run();

        self::assertSame(['failed', 'backup_db', false], [$state['status'], $state['error']['step'], $state['rolled_back']]);
        self::assertSame($before, $this->fixture->code());
        self::assertFalse($this->maintenance()->active());
    }

    public function testAFailureHalfWayThroughTheSwapIsUndone(): void
    {
        $before = $this->fixture->code();
        $this->begin(['zebra/file.txt' => 'new top-level folder', 'aardvark.txt' => 'new top-level file']);
        $this->fixture->run('swap_code');
        // An obstacle that only shows up once most entries have been moved.
        ReleaseFixture::write($this->app, ['zebra/occupied.txt' => 'x']);
        $state = json_decode((string) file_get_contents($this->app . '/var/upgrade/state.json'), true);
        self::assertNotContains('zebra', $state['old_entries']);

        $state = $this->fixture->run();

        self::assertSame(['failed', 'swap_code', true], [$state['status'], $state['error']['step'], $state['rolled_back']]);
        self::assertStringContainsString('zebra', $state['error']['message']);
        $after = $this->fixture->code();
        unset($after['zebra/occupied.txt']);
        self::assertSame($before, $after);
        self::assertFalse($this->maintenance()->active());
        self::assertNull($this->fixture->upgrader()->rollbackVersion());
    }

    public function testAFailedMigrationRestoresTheCodeAndTheDatabase(): void
    {
        $before = $this->fixture->code();
        $dump = $this->dump();
        $this->begin(self::ADDS_TABLE + ['migrations/901_broken.sql' => 'THIS IS NOT SQL;']);

        $state = $this->fixture->run();

        self::assertSame(['failed', 'migrate', true], [$state['status'], $state['error']['step'], $state['rolled_back']]);
        self::assertStringContainsString('syntax error', $state['error']['detail']);
        self::assertSame('1.0.0', $this->fixture->liveVersion());
        self::assertSame($before, $this->fixture->code());
        self::assertSame($dump, $this->dump(), 'The table from migration 900 must be gone again.');
        self::assertFalse($this->maintenance()->active());
    }

    public function testAFailedHealthCheckRestoresTheCodeAndTheDatabase(): void
    {
        $before = $this->fixture->code();
        $dump = $this->dump();
        $this->begin(self::ADDS_TABLE);
        $this->fixture->run('health_check');
        self::assertNotSame($dump, $this->dump());
        file_put_contents($this->app . '/var/config.php', '<?php return "broken";');

        $state = $this->fixture->run();

        self::assertSame(['failed', 'health_check', true], [$state['status'], $state['error']['step'], $state['rolled_back']]);
        self::assertStringContainsString('var/config.php', $state['error']['message']);
        self::assertSame($before, $this->fixture->code());
        self::assertSame($dump, $this->dump());
    }

    public function testARollbackThatCannotFinishSaysSo(): void
    {
        $this->begin(['migrations/901_broken.sql' => 'THIS IS NOT SQL;']);
        $this->fixture->run('migrate');
        $upgrader = $this->fixture->upgrader('1.1.0');
        // The old code has vanished from the backup folder and from the site.
        rename($this->app . '/.osf-previous/bin', $this->fixture->base . '/gone');
        rename($this->app . '/bin', $this->fixture->base . '/gone2');

        $state = $upgrader->step();

        self::assertSame(['failed', false], [$state['status'], $state['rolled_back']]);
        self::assertStringContainsString('bin is missing', $state['error']['rollback_problem']);
        self::assertSame('1.0.0', $this->fixture->liveVersion(), 'Everything else is still restored.');
        self::assertDirectoryExists($this->app . '/.osf-previous');
        self::assertFalse($this->maintenance()->active());
    }

    // --- Interruptions ----------------------------------------------------

    /**
     * @dataProvider steps
     */
    public function testAnUpgradeCutOffDuringAnyStepCarriesOn(string $step): void
    {
        $this->begin(self::ADDS_TABLE);
        $this->fixture->run($step);

        // As if the server died after doing the work, before recording it.
        $path = $this->app . '/var/upgrade/state.json';
        $before = (string) file_get_contents($path);
        $this->fixture->upgrader($this->fixture->liveVersion())->step();
        $interrupted = json_decode($before, true);
        $interrupted['steps'][$step] = 'running';
        if ($step === 'swap_code') {
            $interrupted['swap_started'] = true;
        }
        file_put_contents($path, json_encode($interrupted));

        $state = $this->fixture->run();
        self::assertSame('done', $state['status'], json_encode($state['error']) ?: '');
        self::assertSame('1.1.0', $this->fixture->liveVersion());
        self::assertSame("<?php // 1.0.0\n", file_get_contents($this->app . '/.osf-previous/public/index.php'));
        self::assertSame(0, (new MigrationRunner($this->fixture->database(), $this->app . '/migrations'))->pendingCount());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function steps(): array
    {
        return array_combine(UpgradeState::STEPS, array_map(static fn (string $s): array => [$s], UpgradeState::STEPS));
    }

    public function testASwapCutOffBetweenTwoRenamesCarriesOn(): void
    {
        $this->begin();
        $state = $this->fixture->run('swap_code');
        // Do the first renames by hand: all of the old away, one of the new in.
        mkdir($this->app . '/.osf-previous');
        foreach ($state['old_entries'] as $entry) {
            rename($this->app . '/' . $entry, $this->app . '/.osf-previous/' . $entry);
        }
        rename($this->app . '/var/upgrade/staged/osf-php/bin', $this->app . '/bin');
        $this->saveState(['swap_started' => true] + $state);

        self::assertSame('done', $this->fixture->upgrader()->step()['steps']['swap_code']);
        self::assertSame('done', $this->fixture->run()['status']);
    }

    public function testARollbackThatWasCutOffIsFinished(): void
    {
        $before = $this->fixture->code();
        $this->begin();
        $state = $this->fixture->run('migrate');
        rename($this->app . '/src', $this->app . '/var/upgrade/src-gone');
        rename($this->app . '/.osf-previous/src', $this->app . '/src');
        $this->saveState(['status' => 'rolling_back'] + $state);

        $state = $this->fixture->upgrader()->step();

        self::assertTrue($state['rolled_back']);
        self::assertSame($before, $this->fixture->code());
    }

    public function testSubmissionsReceivedAfterMaintenanceLapsedAreInTheBackup(): void
    {
        $this->begin(self::ADDS_TABLE + ['migrations/901_broken.sql' => 'THIS IS NOT SQL;']);
        $this->fixture->run('migrate');
        $this->fixture->clock->advance(Maintenance::EXPIRES_AFTER_SECONDS);
        $this->rename('Changed while the upgrade was forgotten');

        self::assertTrue($this->fixture->run()['rolled_back']);
        self::assertSame('Changed while the upgrade was forgotten', $this->adminName());
    }

    public function testTheOldCodeWaitsForTheNewCodeThenGivesUp(): void
    {
        $this->begin();
        $this->fixture->run('migrate');
        $old = $this->fixture->upgrader('1.0.0');

        self::assertSame('running', $old->step('migrate')['status']);
        self::assertTrue($old->waiting());

        $this->fixture->clock->advance(120);
        $state = $old->step('migrate');
        self::assertFalse($old->waiting());
        self::assertTrue($state['rolled_back']);
        self::assertStringContainsString('not running the new version', $state['error']['message']);
    }

    public function testARepeatedRequestDoesNotRunTheNextStep(): void
    {
        $this->begin();
        $upgrader = $this->fixture->upgrader();
        $upgrader->step('maintenance_on');
        $state = $upgrader->step('maintenance_on');

        self::assertSame('pending', $state['steps']['backup_db']);
    }

    public function testOnlyOneRequestAtATime(): void
    {
        $this->begin();
        $lock = fopen($this->app . '/var/upgrade/lock', 'c');
        self::assertNotFalse($lock);
        flock($lock, LOCK_EX);

        try {
            $this->fixture->upgrader()->step();
            self::fail('Expected a refusal.');
        } catch (UpgradeException $e) {
            self::assertSame(Upgrader::BUSY, $e->getCode());
        } finally {
            fclose($lock);
        }
    }

    public function testNoSecondUpgradeWhileOneIsRunning(): void
    {
        $this->begin();

        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage('already in progress');
        $this->fixture->upgrader()->stage($this->fixture->zip('1.2.0'));
    }

    // --- Going back by hand -----------------------------------------------

    public function testRollingBackWithoutSchemaChangesKeepsNewData(): void
    {
        $before = $this->fixture->code();
        $this->begin();
        $this->fixture->run();
        $this->rename('Renamed after the upgrade');
        $upgrader = $this->fixture->upgrader('1.1.0');
        self::assertFalse($upgrader->rollbackRestoresDatabase());

        $state = $upgrader->rollBack();

        self::assertSame(['rolled_back', true], [$state['status'], $state['rolled_back']]);
        self::assertSame($before, $this->fixture->code());
        self::assertSame('Renamed after the upgrade', $this->adminName());
        self::assertNull($this->fixture->upgrader('1.0.0')->rollbackVersion());
    }

    public function testRollingBackASchemaChangeRestoresTheBackupAndKeepsACopy(): void
    {
        $dump = $this->dump();
        $this->begin(self::ADDS_TABLE);
        $backup = $this->fixture->run()['backup'];
        $this->rename('Renamed after the upgrade');
        $upgrader = $this->fixture->upgrader('1.1.0');
        self::assertTrue($upgrader->rollbackRestoresDatabase());

        $upgrader->rollBack();

        self::assertSame($dump, $this->dump());
        self::assertSame('The Boss', $this->adminName());
        $copy = Database::connect('sqlite:' . $this->app . '/var/backups/'
            . str_replace('.sqlite', '-before-rollback.sqlite', $backup));
        self::assertSame('Renamed after the upgrade', $copy->fetchOne('SELECT display_name FROM admins')['display_name'] ?? null);
    }

    public function testGoingBackIsRefusedOnceTheCopyItNeedsHasExpired(): void
    {
        $this->begin(self::ADDS_TABLE);
        $this->fixture->run();
        $upgrader = $this->fixture->upgrader('1.1.0');
        $sweep = new Sweep($this->fixture->database(), $this->fixture->clock, $this->fixture->config(), $this->app . '/var/backups');

        $this->fixture->clock->advance(30 * 86400 - 60);
        $sweep->run();
        self::assertFalse($upgrader->rollbackExpired());
        $this->fixture->clock->advance(60);
        $sweep->run();
        self::assertSame([], glob($this->app . '/var/backups/*.sqlite*'));
        self::assertTrue($upgrader->rollbackExpired());

        $code = $this->fixture->code();
        try {
            $upgrader->rollBack();
            self::fail('Expected a refusal.');
        } catch (UpgradeException $e) {
            self::assertSame(Upgrader::ROLLBACK_EXPIRED, $e->getMessage());
        }
        self::assertSame($code, $this->fixture->code());
        self::assertFalse($this->maintenance()->active());
        self::assertSame('done', $upgrader->state()['status']);
    }

    public function testGoingBackWithoutSchemaChangesNeedsNoCopy(): void
    {
        $this->begin();
        $this->fixture->run();
        array_map('unlink', glob($this->app . '/var/backups/*.sqlite'));

        self::assertFalse($this->fixture->upgrader('1.1.0')->rollbackExpired());
        self::assertTrue($this->fixture->upgrader('1.1.0')->rollBack()['rolled_back']);
    }

    public function testOnlyTheThreeNewestBackupsAreKeptAfterASuccessfulUpgrade(): void
    {
        ReleaseFixture::write($this->app, [
            'var/backups/20230101-000000.sqlite'                     => 'x',
            'var/backups/20230201-000000.sqlite'                     => 'x',
            'var/backups/20230201-000000-before-rollback.sqlite'     => 'x',
            'var/backups/20230201-000000-before-rollback.sqlite-wal' => 'x',
            'var/backups/20230301-000000.sqlite'                     => 'x',
            'var/backups/20230301-000000-before-rollback.sqlite'     => 'x',
            'var/backups/my-own-copy.sqlite'                         => 'x',
        ]);
        $this->begin(self::ADDS_TABLE);
        $this->fixture->run('cleanup');
        self::assertCount(8, glob($this->app . '/var/backups/*.sqlite*'), 'nothing goes before the upgrade succeeded');

        $state = $this->fixture->run();

        self::assertSame('done', $state['status']);
        self::assertSame([
            '20230301-000000-before-rollback.sqlite',
            '20230301-000000.sqlite',
            '20231114-221320.sqlite',
            'my-own-copy.sqlite',
        ], array_map('basename', glob($this->app . '/var/backups/*.sqlite*')));
        self::assertTrue($this->fixture->upgrader('1.1.0')->rollBack()['rolled_back']);
    }

    public function testThisUpgradesBackupIsKeptEvenWhenOthersLookNewer(): void
    {
        foreach (['01', '02', '03', '04'] as $month) {
            ReleaseFixture::write($this->app, ["var/backups/2099{$month}01-000000.sqlite" => 'x']);
        }
        $this->begin();
        $backup = $this->fixture->run()['backup'];

        self::assertFileExists($this->app . '/var/backups/' . $backup);
        self::assertCount(Upgrader::BACKUPS_KEPT, glob($this->app . '/var/backups/*.sqlite'));
    }

    public function testAFailedUpgradeDeletesNoBackups(): void
    {
        foreach (['01', '02', '03', '04'] as $month) {
            ReleaseFixture::write($this->app, ["var/backups/2023{$month}01-000000.sqlite" => 'x']);
        }
        $this->begin(['migrations/900_more.sql' => 'NOT SQL;']);

        self::assertSame('failed', $this->fixture->run()['status']);
        self::assertCount(5, glob($this->app . '/var/backups/*.sqlite'));
    }

    public function testAnUploadDoesNotEndTheChanceToGoBackButAnUpgradeReplacesIt(): void
    {
        $this->begin();
        $this->fixture->run();
        $upgrader = $this->fixture->upgrader('1.1.0');
        $upgrader->stage($this->fixture->zip('1.2.0'));
        self::assertSame('1.0.0', $upgrader->rollbackVersion());

        $upgrader->start();
        $this->fixture->run();
        self::assertSame('1.1.0', $this->fixture->upgrader('1.2.0')->rollbackVersion());
    }

    public function testThereIsNothingToGoBackToAtFirst(): void
    {
        $this->expectException(UpgradeException::class);
        $this->fixture->upgrader()->rollBack();
    }

    // --- MySQL ------------------------------------------------------------

    public function testMysqlNeedsAnAcknowledgementAndIsNeverRestored(): void
    {
        // The engine only looks at the DSN; the connection here is still SQLite.
        $config = ['DB_DSN' => 'mysql:host=db;dbname=osf'];
        $upgrader = $this->fixture->upgrader(null, $config);
        self::assertFalse($upgrader->backsUpDatabase());
        $upgrader->stage($this->fixture->zip('1.1.0', self::ADDS_TABLE + ['migrations/901_broken.sql' => 'NOPE;']));

        try {
            $upgrader->start();
            self::fail('Expected a refusal.');
        } catch (UpgradeException $e) {
            self::assertStringContainsString('MySQL', $e->getMessage());
        }

        self::assertSame('mysql', $upgrader->start(true)['database']);
        foreach (['maintenance_on', 'backup_db', 'swap_code'] as $step) {
            $state = $upgrader->step($step);
        }
        self::assertNull($state['backup']);
        self::assertDirectoryDoesNotExist($this->app . '/var/backups');

        $state = $this->fixture->upgrader('1.1.0', $config)->step('migrate');
        self::assertTrue($state['rolled_back']);
        self::assertSame('1.0.0', $this->fixture->liveVersion());
        self::assertStringContainsString('CREATE TABLE more', $this->dump(), 'The database is left as it is.');
    }

    // --- The state file ---------------------------------------------------

    /**
     * Version 0.4.0 wrote this after its swap. Every later version must be able
     * to carry on from it: do not edit this fixture, add another one instead.
     */
    public function testAStateWrittenByVersion040IsHonoured(): void
    {
        $this->begin();
        $this->fixture->run('migrate');
        $applied = implode(',', range(1, 12));
        file_put_contents($this->app . '/var/upgrade/state.json', <<<JSON
        {"schema_version":1,"status":"running","from_version":"1.0.0","to_version":"1.1.0","database":"sqlite",
        "steps":{"maintenance_on":"done","backup_db":"done","swap_code":"done","migrate":"pending",
        "health_check":"pending","maintenance_off":"pending","cleanup":"pending"},
        "old_entries":["bin","migrations","public","src","templates","vendor","composer.json","INSTALL.txt"],
        "new_entries":["MANIFEST.json","MANIFEST.json.sig","INSTALL.txt","bin","composer.json","migrations","public","src","templates","vendor"],
        "old_public":[],"new_public":[".htaccess","assets","index.php"],"backup":"20231114-221320.sqlite",
        "schema_before":[{$applied}],"migrations_applied":[],"swap_started":true,"swapped_at":1700000000,
        "manual_rollback":false,"rolled_back":false,"error":null,"created_at":1700000000,"updated_at":1700000000}
        JSON);

        self::assertSame('done', $this->fixture->run()['status']);
        self::assertTrue($this->fixture->upgrader('1.1.0')->rollBack()['rolled_back']);
        self::assertSame('1.0.0', $this->fixture->liveVersion());
    }

    public function testAnUnknownStateSchemaIsRefused(): void
    {
        $this->begin();
        $this->saveState(['schema_version' => 2]);

        $this->expectException(UpgradeException::class);
        $this->fixture->upgrader()->step();
    }

    // --- Maintenance flag -------------------------------------------------

    public function testTheMaintenanceFlagExpiresByItself(): void
    {
        $flag = $this->maintenance();
        $flag->on();
        $this->fixture->clock->advance(899);
        self::assertTrue($flag->active());
        $this->fixture->clock->advance(1);
        self::assertFalse($flag->active());

        $flag->on();
        self::assertTrue($flag->active());
        file_put_contents($this->fixture->paths->maintenancePath(), 'garbage');
        self::assertFalse($flag->active());
    }

    // --- Helpers ----------------------------------------------------------

    /**
     * @param array<string, string|null> $changes
     */
    private function begin(array $changes = []): void
    {
        $upgrader = $this->fixture->upgrader();
        $upgrader->stage($this->fixture->zip('1.1.0', $changes));
        $upgrader->start();
    }

    /**
     * @param array<string, mixed> $state
     */
    private function saveState(array $state): void
    {
        file_put_contents($this->app . '/var/upgrade/state.json', json_encode($state));
    }

    private function maintenance(): Maintenance
    {
        return new Maintenance($this->fixture->paths->maintenancePath(), $this->fixture->clock);
    }

    private function rename(string $name): void
    {
        $this->fixture->database()->execute('UPDATE admins SET display_name = :n', ['n' => $name]);
    }

    private function adminName(): ?string
    {
        return $this->fixture->database()->fetchOne('SELECT display_name FROM admins')['display_name'] ?? null;
    }

    private function dump(): string
    {
        $db = $this->fixture->database();

        return (string) json_encode([
            $db->fetchAll('SELECT name, sql FROM sqlite_master ORDER BY name'),
            $db->fetchAll('SELECT version FROM schema_migrations ORDER BY version'),
            $db->fetchAll('SELECT * FROM admins'),
        ]);
    }
}
