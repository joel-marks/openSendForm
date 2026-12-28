<?php

declare(strict_types=1);

namespace OpenSendForm\Tests;

use OpenSendForm\Form\FormRepository;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Turnstile\TurnstileKeys;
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

    /** Deletes the public contact addresses, and keeps their column for an older version. */
    public function testMigration018(): void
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
        foreach ([[null, null], ['site', 'secret'], ['site', '']] as $i => [$sitekey, $secret]) {
            $db->execute(
                "INSERT INTO forms (form_key, name, recipient_email, allowed_origins, contact_email, turnstile_sitekey, turnstile_secret, created_at, updated_at)
                 VALUES (:key, 'A', 'a@example.com', '[]', 'public@example.com', :sitekey, :secret, '2026-01-01', '2026-01-01')",
                ['key' => 'osf_' . $i, 'sitekey' => $sitekey, 'secret' => $secret]
            );
        }

        (new MigrationRunner($db, $this->migrationsPath()))->migrate();

        $rows = $db->fetchAll('SELECT * FROM forms ORDER BY id');
        self::assertArrayHasKey('contact_email', $rows[0]);
        self::assertSame([null], array_values(array_unique(array_column($rows, 'contact_email'))));
        self::assertSame('a@example.com', $rows[0]['recipient_email']);
        // On for a form with both keys; the others were never switched.
        self::assertSame([null, 1, null], array_map(
            static fn (mixed $on): ?int => $on === null ? null : (int) $on,
            array_column($rows, 'turnstile_enabled')
        ));
        $forms = array_map([TurnstileKeys::class, 'on'], (new FormRepository($db))->listForms());
        self::assertSame([false, true, false], $forms);
    }
}
