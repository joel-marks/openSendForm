<?php

declare(strict_types=1);

namespace OpenSendForm\Tests;

use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use PHPUnit\Framework\TestCase;

final class SchemaMigrationsTest extends TestCase
{
    private function migrationsPath(): string
    {
        return dirname(__DIR__) . '/migrations';
    }

    public function testFormsAndSubmissionsMigrationsApply(): void
    {
        $db = Database::connect('sqlite::memory:');
        $runner = new MigrationRunner($db, $this->migrationsPath());

        $applied = $runner->migrate();

        self::assertContains('002_create_forms.sql', $applied);
        self::assertContains('003_create_submissions.sql', $applied);
        self::assertContains('004_create_rate_counters.sql', $applied);
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18], $runner->appliedVersions());

        // All tables now exist and are queryable.
        self::assertTableExists($db, 'forms');
        self::assertTableExists($db, 'submissions');
        self::assertTableExists($db, 'rate_counters');
    }

    public function testMigrationsAreIdempotent(): void
    {
        $db = Database::connect('sqlite::memory:');
        $runner = new MigrationRunner($db, $this->migrationsPath());

        $runner->migrate();
        $secondRun = $runner->migrate();

        self::assertSame([], $secondRun);
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18], $runner->appliedVersions());
    }

    public function testSubmissionsIndexExists(): void
    {
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, $this->migrationsPath()))->migrate();

        $row = $db->fetchOne(
            "SELECT name FROM sqlite_master WHERE type = 'index' AND name = :name",
            ['name' => 'idx_submissions_form_created']
        );

        self::assertNotNull($row);
    }

    public function testTurnstileColumnsExistOnForms(): void
    {
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, $this->migrationsPath()))->migrate();

        $columns = array_column(
            $db->fetchAll('PRAGMA table_info(forms)'),
            'name'
        );

        self::assertContains('turnstile_sitekey', $columns);
        self::assertContains('turnstile_secret', $columns);
    }

    public function testAllowNojsColumnExistsOnForms(): void
    {
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, $this->migrationsPath()))->migrate();

        $columns = array_column(
            $db->fetchAll('PRAGMA table_info(forms)'),
            'name'
        );

        self::assertContains('allow_nojs', $columns);
        self::assertContains('contact_email', $columns);
        self::assertSame([], array_diff(['website_owner', 'privacy_url', 'consent', 'consent_label'], $columns));
    }

    public function testMonitorCheckKindColumnExists(): void
    {
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, $this->migrationsPath()))->migrate();

        $columns = array_column(
            $db->fetchAll('PRAGMA table_info(monitor_checks)'),
            'name'
        );

        // Migration 012: the canary/form kind discriminator (defaults 'canary'
        // so historical rows keep their meaning).
        self::assertContains('kind', $columns);
    }

    public function testAdminsTableExistsWithExpectedColumns(): void
    {
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, $this->migrationsPath()))->migrate();

        self::assertTableExists($db, 'admins');

        $columns = array_column($db->fetchAll('PRAGMA table_info(admins)'), 'name');
        foreach (
            ['id', 'email', 'display_name', 'password_hash', 'totp_secret',
             'totp_enabled', 'recovery_codes', 'is_active', 'created_at',
             'updated_at', 'last_login_at', 'totp_last_timestep'] as $column
        ) {
            self::assertContains($column, $columns);
        }
    }

    private static function assertTableExists(Database $db, string $table): void
    {
        $row = $db->fetchOne(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = :name",
            ['name' => $table]
        );

        self::assertNotNull($row, "Expected table '{$table}' to exist.");
    }

    /** Migration 018 deletes the public contact addresses, and keeps the column for an older version. */
    public function testTheContactEmailsAreDeleted(): void
    {
        $db = Database::connect('sqlite::memory:');
        $old = sys_get_temp_dir() . '/osf_before18_' . bin2hex(random_bytes(6));
        mkdir($old);
        foreach (glob($this->migrationsPath() . '/0*.sql') ?: [] as $file) {
            if ((int) basename($file) < 18) {
                copy($file, $old . '/' . basename($file));
            }
        }
        (new MigrationRunner($db, $old))->migrate();
        exec('rm -rf ' . escapeshellarg($old));
        $db->execute(
            "INSERT INTO forms (form_key, name, recipient_email, allowed_origins, contact_email, created_at, updated_at)
             VALUES ('osf_a', 'A', 'a@example.com', '[]', 'public@example.com', '2026-01-01', '2026-01-01')"
        );

        (new MigrationRunner($db, $this->migrationsPath()))->migrate();

        $row = $db->fetchOne('SELECT * FROM forms');
        self::assertArrayHasKey('contact_email', $row);
        self::assertNull($row['contact_email']);
        self::assertSame('a@example.com', $row['recipient_email']);
    }
}
