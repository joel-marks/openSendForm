<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Privacy;

use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Privacy\Sweep;
use OpenSendForm\RateLimit\RateLimiter;
use OpenSendForm\Storage\AppState;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Submission\SubmissionRepository;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Every promise about how long something is kept, proven on the database and the
 * files themselves: there one second before, gone at the time.
 */
final class SweepTest extends TestCase
{
    private const T0 = 1_700_000_000;
    private const DAY = 86400;

    private Database $db;
    private FixedClock $clock;
    private FormRepository $forms;
    private SubmissionRepository $submissions;
    private Sweep $sweep;
    private string $dir;
    private int $form;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/osf_sweep_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/backups', 0775, true);
        $this->db = Database::connect('sqlite:' . $this->dir . '/osf.sqlite');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $this->clock = new FixedClock(self::T0);
        $this->forms = new FormRepository($this->db, $this->clock);
        $this->submissions = new SubmissionRepository($this->db, $this->clock);
        $this->sweep = new Sweep($this->db, $this->clock, Config::fromValues([]), $this->dir . '/backups');
        $this->form = (int) $this->forms->createForm('Contact', 'owner@example.com', ['https://example.com'])['id'];
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    // --- Undelivered messages ---------------------------------------------

    /** @dataProvider periodsAndStates */
    public function testAnUndeliveredMessageIsDeletedWhenItsPeriodIsOver(int $days, string $status): void
    {
        $this->forms->setKeepDays($this->form, $days);
        $id = $this->submissions->recordSubmission($this->form, null, '{"message":"Secret"}', $status);

        $this->at($days * self::DAY - 1);
        self::assertSame(['{"message":"Secret"}', $status], $this->row($id));
        $this->at($days * self::DAY);
        self::assertSame([null, 'dead'], $this->row($id));
        self::assertStringNotContainsString('Secret', $this->file(), 'overwritten in the file too');
    }

    /** @return array<string, array{int, string}> */
    public static function periodsAndStates(): array
    {
        return ['1 day' => [1, 'failed'], '3 days' => [3, 'failed'], '5 days' => [5, 'failed'], 'never tried' => [3, 'received']];
    }

    public function testANewPeriodAlsoAppliesToMessagesThatWait(): void
    {
        $other = (int) $this->forms->createForm('Other', 'o@example.com', ['https://example.com'])['id'];
        $failed = $this->submissions->recordSubmission($this->form, null, '{}', 'failed');
        $sent = $this->submissions->recordSubmission($this->form, null, null, 'sent');
        $elsewhere = $this->submissions->recordSubmission($other, null, '{}', 'failed');
        $this->submissions->markFailed($failed, 5, 'x', self::time(0), self::time(3 * self::DAY - 7200));

        // The next attempt moves along when the new period would end before it.
        $this->forms->setKeepDays($this->form, 1);
        self::assertSame([self::time(self::DAY), self::time(self::DAY - 7200)], $this->times($failed));
        $this->forms->updateForm($this->form, 'Contact', 'owner@example.com', ['https://example.com'], 5, true, false, null, false);
        self::assertSame([self::time(5 * self::DAY), self::time(self::DAY - 7200)], $this->times($failed));

        self::assertSame(self::time(3 * self::DAY), $this->times($sent)[0]);
        self::assertSame(self::time(3 * self::DAY), $this->times($elsewhere)[0]);
    }

    /** @dataProvider badPeriods */
    public function testOnlyOneToFiveDaysAreAccepted(int $days): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->forms->setKeepDays($this->form, $days);
    }

    /** @return list<array{int}> */
    public static function badPeriods(): array
    {
        return [[0], [6], [-1]];
    }

    // --- Delivery records -------------------------------------------------

    public function testRecordsGoThirtyDaysAfterTheMessageWasDeliveredOrDeleted(): void
    {
        $sent = $this->submissions->recordSubmission($this->form, null, '{}');
        $dead = $this->submissions->recordSubmission($this->form, null, '{}', 'failed'); // deleted after 3 days
        $this->submissions->markSent($sent, 1, self::time(self::DAY));

        $this->at(31 * self::DAY - 1);
        self::assertCount(2, $this->db->fetchAll('SELECT id FROM submissions'));
        $this->at(31 * self::DAY);
        self::assertSame([['id' => $dead]], $this->db->fetchAll('SELECT id FROM submissions'));
        $this->at(33 * self::DAY);
        self::assertSame([], $this->db->fetchAll('SELECT id FROM submissions'));
        self::assertSame('dead', $this->forms->findById($this->form)['last_delivery']['status']);
    }

    public function testTheMonitorsOwnSubmissionsGoSooner(): void
    {
        $this->submissions->recordSubmission($this->form, null, null, 'sent', true);
        $this->submissions->recordSubmission($this->form, null, null, 'sent');

        $this->at(2 * self::DAY + 1);
        self::assertSame(1, $this->rows('submissions'), 'only the real one is left');

        // The setting cannot keep them for longer than other records.
        $this->submissions->recordSubmission($this->form, null, null, 'sent', true);
        $config = Config::fromValues(['MONITOR_RETENTION_DAYS' => '900']);
        $this->clock->advance(30 * self::DAY + 1);
        (new Sweep($this->db, $this->clock, $config, null))->run();
        self::assertSame(0, $this->rows('submissions'));
    }

    // --- Rate limits ------------------------------------------------------

    public function testRateLimitRowsGoWhenTheirWindowHasPassed(): void
    {
        $this->clock->set(1_699_999_200); // the start of an hour
        $limiter = new RateLimiter($this->db, $this->clock, 'secret');
        $limiter->hit('ip:203.0.113.7', 5, 60);
        $limiter->hit('adminlogin:email:boss@example.com', 5, 3600);
        $this->db->execute("INSERT INTO rate_counters (bucket, window_start, count) VALUES ('ip:old', 1, 1)");

        $this->clock->advance(59);
        $this->sweep->run();
        self::assertSame(2, $this->rows('rate_counters'), 'only the row of an older version is gone');
        $this->clock->advance(1);
        $this->sweep->run();
        self::assertSame(1, $this->rows('rate_counters'));
        self::assertTrue($limiter->hit('adminlogin:email:boss@example.com', 2, 3600), 'still counts');
        self::assertFalse($limiter->hit('adminlogin:email:boss@example.com', 2, 3600));
        $this->clock->advance(3540);
        $this->sweep->run();
        self::assertSame(0, $this->rows('rate_counters'));
    }

    // --- Database copies --------------------------------------------------

    public function testOwnDatabaseCopiesGoAfterThirtyDaysAndNothingElseDoes(): void
    {
        $old = gmdate('Ymd-His', self::T0);
        $foreign = ['my-copy.sqlite', "{$old}.sqlite.bak", "x{$old}.sqlite", "{$old}.zip", '.htaccess', "{$old}-old.sqlite"];
        $own = ["{$old}.sqlite", "{$old}.sqlite-wal", "{$old}.sqlite.tmp", "{$old}-before-rollback.sqlite"];
        foreach ([...$foreign, ...$own] as $name) {
            touch($this->dir . '/backups/' . $name, self::T0);
        }
        file_put_contents($this->dir . '/outside.sqlite', 'x');
        symlink($this->dir . '/outside.sqlite', $this->dir . '/backups/20200101-000000.sqlite');
        mkdir($this->dir . '/backups/20200102-000000.sqlite');
        // A rollback names the copy after the upgrade it undoes, however long ago.
        touch($this->dir . '/backups/20200103-000000-before-rollback.sqlite', self::T0 + self::DAY);

        $this->at(30 * self::DAY - 1);
        self::assertSame([], array_diff($own, $this->copies()));
        $this->at(30 * self::DAY);
        self::assertSame([], array_intersect($own, $this->copies()));
        self::assertContains('20200103-000000-before-rollback.sqlite', $this->copies());
        $this->at(31 * self::DAY);

        $left = [...$foreign, '20200101-000000.sqlite', '20200102-000000.sqlite'];
        sort($left);
        self::assertSame($left, $this->copies());
        self::assertFileExists($this->dir . '/outside.sqlite');
    }

    // --- How it runs ------------------------------------------------------

    public function testWithoutCronItRunsAtMostOnceAnHour(): void
    {
        $this->sweep->runIfDue(false);
        $id = $this->submissions->recordSubmission($this->form, null, '{}', 'failed');
        $this->db->execute('UPDATE submissions SET expires_at = :t WHERE id = :id', ['t' => self::time(0), 'id' => $id]);

        $this->clock->advance(3599);
        $this->sweep->runIfDue(false);
        self::assertSame(['{}', 'failed'], $this->row($id));
        $this->clock->advance(1);
        self::assertTrue((new AppState($this->db))->claim(AppState::LAST_SWEEP, $this->clock->now(), 3600));
        $this->sweep->runIfDue(false);
        self::assertSame(['{}', 'failed'], $this->row($id), 'another request has the turn');
        $this->clock->advance(3600);
        $this->sweep->runIfDue(false);
        self::assertSame([null, 'dead'], $this->row($id));
    }

    public function testAClockThatWasWrongDoesNotStopItForever(): void
    {
        (new AppState($this->db))->set(AppState::LAST_SWEEP, (string) (self::T0 + 10 * 365 * self::DAY));

        self::assertTrue((new AppState($this->db))->claim(AppState::LAST_SWEEP, self::T0, 3600));
    }

    public function testOnePartThatFailsDoesNotStopTheOthers(): void
    {
        $id = $this->submissions->recordSubmission($this->form, null, '{}', 'failed');
        $this->db->execute('DROP TABLE rate_counters');
        touch($this->dir . '/backups/20200101-000000.sqlite');
        $this->clock->advance(3 * self::DAY);

        $result = $this->sweep->run();

        self::assertSame([null, 'dead'], $this->row($id));
        self::assertSame([], $this->copies());
        self::assertCount(1, $result['errors']);
        self::assertStringStartsWith('rate limit rows: ', $result['errors'][0]);
    }

    public function testTheDatabaseIsCompactedOnceAndNotForAVisitor(): void
    {
        $state = new AppState($this->db);
        $this->sweep->run(compact: false);
        self::assertSame('1', $state->get(AppState::COMPACT));

        // In a transaction it cannot work, so it stays to be done.
        $this->db->pdo()->beginTransaction();
        self::assertFalse($this->sweep->compact());
        $this->db->pdo()->rollBack();
        self::assertSame('1', $state->get(AppState::COMPACT));

        $this->sweep->run();
        self::assertNull($state->get(AppState::COMPACT));
        self::assertTrue($this->sweep->compact());
    }

    public function testDeletedDataIsOverwritten(): void
    {
        self::assertSame(1, (int) $this->db->pdo()->query('PRAGMA secure_delete')->fetchColumn());
    }

    // --- Helpers ----------------------------------------------------------

    /** Sweep at so many seconds after the start. */
    private function at(int $seconds): void
    {
        $this->clock->set(self::T0 + $seconds);
        self::assertSame([], $this->sweep->run()['errors']);
    }

    private static function time(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', self::T0 + $seconds);
    }

    /** @return array{?string, string} The message and the status. */
    private function row(int $id): array
    {
        return array_values((array) $this->db->fetchOne('SELECT content, status FROM submissions WHERE id = :id', ['id' => $id]));
    }

    /** @return array{?string, ?string} The expiry and the next attempt. */
    private function times(int $id): array
    {
        return array_values((array) $this->db->fetchOne('SELECT expires_at, next_attempt_at FROM submissions WHERE id = :id', ['id' => $id]));
    }

    private function rows(string $table): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) AS c FROM {$table}")['c'];
    }

    private function file(): string
    {
        return (string) file_get_contents($this->dir . '/osf.sqlite');
    }

    /** @return list<string> */
    private function copies(): array
    {
        return array_values(array_diff((array) scandir($this->dir . '/backups'), ['.', '..']));
    }
}
