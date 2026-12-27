<?php

declare(strict_types=1);

namespace OpenSendForm\Storage;

/**
 * Small facts about the installation itself, in the app_state table (migration 015).
 */
final class AppState
{
    /** Unix time of the last sweep. */
    public const LAST_SWEEP = 'last_sweep';

    /** Present while the database still has to be compacted after an upgrade. */
    public const COMPACT = 'compact';

    /** Present while errors stored by an older version still have to be cleaned. */
    public const CLEAN_ERRORS = 'clean_errors';

    public function __construct(private Database $db)
    {
    }

    public function get(string $name): ?string
    {
        $row = $this->db->fetchOne('SELECT value FROM app_state WHERE name = :name', ['name' => $name]);

        return $row === null ? null : (string) $row['value'];
    }

    public function set(string $name, string $value): void
    {
        $this->db->execute(
            $this->get($name) === null
                ? 'INSERT INTO app_state (value, name) VALUES (:value, :name)'
                : 'UPDATE app_state SET value = :value WHERE name = :name',
            ['value' => $value, 'name' => $name]
        );
    }

    public function remove(string $name): void
    {
        $this->db->execute('DELETE FROM app_state WHERE name = :name', ['name' => $name]);
    }

    /**
     * Take the turn to do something that may happen once per interval. Of several
     * requests at the same moment only one gets true. The value is a unix time;
     * those of today all have 10 digits, so comparing them as text is right.
     */
    public function claim(string $name, int $now, int $interval): bool
    {
        return $this->db->execute(
            'UPDATE app_state SET value = :now WHERE name = :name AND (value <= :before OR value > :future)',
            // A time in the future means that the server clock was wrong.
            ['now' => (string) $now, 'name' => $name, 'before' => (string) ($now - $interval), 'future' => (string) $now]
        )->rowCount() === 1;
    }
}
