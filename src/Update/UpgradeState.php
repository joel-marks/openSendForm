<?php

declare(strict_types=1);

namespace OpenSendForm\Update;

/**
 * The progress of an upgrade, kept in var/upgrade/state.json.
 *
 * STABLE CONTRACT. The old version writes this file and, once the new files are
 * in place, the new version reads it and carries on; after a rollback the old
 * version reads what the new one wrote. Every future release must honour schema
 * version 1: keep these keys, step names and statuses, and only ever add keys
 * that older code can ignore.
 *
 *   schema_version      1
 *   status              running | done | failed | rolling_back | rolled_back
 *   from_version        the version being replaced
 *   to_version          the version being installed
 *   database            sqlite | mysql
 *   steps               step name => pending | running | done | failed, in STEPS order
 *   old_entries         top-level names moved to .osf-previous/
 *   new_entries         top-level names moved in from the staging folder
 *   old_public          names in public/ that belong to the old release
 *   new_public          names in public/ that belong to the new release
 *   backup              file name in var/backups/, or null
 *   schema_before       migration versions applied before the upgrade
 *   migrations_applied  migration files the upgrade applied
 *   swap_started        whether any code may have been moved
 *   swapped_at          unix time the new files were in place, or null
 *   manual_rollback     whether an administrator asked for the rollback
 *   rolled_back         whether the previous version was fully restored
 *   error               null, or {step, message, detail, rollback_problem}
 *   created_at, updated_at  unix times
 */
final class UpgradeState
{
    public const SCHEMA_VERSION = 1;

    public const STEPS = [
        'maintenance_on',
        'backup_db',
        'swap_code',
        'migrate',
        'health_check',
        'maintenance_off',
        'cleanup',
    ];

    public const LABELS = [
        'maintenance_on'  => 'Pause your forms',
        'backup_db'       => 'Back up the database',
        'swap_code'       => 'Put the new files in place',
        'migrate'         => 'Update the database',
        'health_check'    => 'Check that everything works',
        'maintenance_off' => 'Turn your forms back on',
        'cleanup'         => 'Tidy up',
    ];

    public function __construct(private string $path)
    {
    }

    /**
     * @throws UpgradeException when the file was written by an unknown schema.
     *
     * @return array<string, mixed>|null Null when no upgrade has been started.
     */
    public function load(): ?array
    {
        $raw = is_file($this->path) ? @file_get_contents($this->path) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        if (($data['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw new UpgradeException(
                'The saved upgrade progress (var/upgrade/state.json) was written by a version this one does not understand.'
            );
        }

        return $data + [
            'status'             => 'failed',
            'from_version'       => '',
            'to_version'         => '',
            'database'           => 'sqlite',
            'steps'              => [],
            'old_entries'        => [],
            'new_entries'        => [],
            'old_public'         => [],
            'new_public'         => [],
            'backup'             => null,
            'schema_before'      => [],
            'migrations_applied' => [],
            'swap_started'       => false,
            'swapped_at'         => null,
            'manual_rollback'    => false,
            'rolled_back'        => false,
            'error'              => null,
            'created_at'         => 0,
            'updated_at'         => 0,
        ];
    }

    /**
     * @param array<string, mixed> $state
     *
     * @throws UpgradeException when it cannot be written.
     */
    public function save(array $state): void
    {
        $json = json_encode(
            $state,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        $tmp = $this->path . '.tmp';
        if ($json === false || @file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $this->path)) {
            throw new UpgradeException('Could not save the upgrade progress: the var folder is not writable, or the disk is full.');
        }
    }
}
