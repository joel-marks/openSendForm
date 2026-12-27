<?php

declare(strict_types=1);

namespace OpenSendForm\Auth;

use OpenSendForm\Clock\Clock;
use OpenSendForm\Clock\SystemClock;
use OpenSendForm\Storage\Database;

/**
 * Devices that stay signed in for 30 days (migration 016).
 *
 * A device proves itself with a selector, which finds the row, and a validator, of
 * which only a hash is stored. Each new session replaces the validator, so a stolen
 * one stops working, and using an old one gives the theft away: the device is then
 * removed. The end date is set at the login and never moves.
 */
final class RememberedDevices
{
    public const DAYS = 30;

    /** How long the previous validator still works, for tabs that open together. */
    public const GRACE_SECONDS = 60;

    private const MIGRATION = 16;

    private Clock $clock;
    private bool $ready = false;

    public function __construct(private Database $db, ?Clock $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * Remember a device, for an admin who has just completed the whole login.
     *
     * @return array{selector: string, validator: string, expires: int}|null Null while
     *         the database has not been upgraded yet.
     */
    public function create(int $adminId, string $label): ?array
    {
        if (!$this->ready()) {
            return null;
        }
        $now = $this->clock->now();
        $token = [
            'selector'  => bin2hex(random_bytes(16)),
            'validator' => bin2hex(random_bytes(32)),
            'expires'   => $now + self::DAYS * 86400,
        ];
        $this->db->execute(
            'INSERT INTO remembered_devices (admin_id, selector, validator_hash, label, created_at, last_used_at, expires_at)
             VALUES (:admin, :selector, :hash, :label, :created, :used, :expires)',
            [
                'admin'    => $adminId,
                'selector' => $token['selector'],
                'hash'     => self::hash($token['validator']),
                'label'    => $label,
                'created'  => self::time($now),
                'used'     => self::time($now),
                'expires'  => self::time($token['expires']),
            ]
        );

        return $token;
    }

    /**
     * Check what a device presents, for a new session, and replace its validator.
     *
     * @return array{admin_id: int, selector: string, validator: ?string, expires: int}|null
     *         The validator is null when another request has just replaced it: the
     *         browser gets the new one from that request. Null when refused.
     */
    public function resume(string $selector, string $validator): ?array
    {
        if (!$this->ready()) {
            return null;
        }
        $now = $this->clock->now();
        $hash = self::hash($validator);

        // Twice, for when another request replaces the validator in between.
        for ($try = 0; $try < 2; $try++) {
            $row = $this->db->fetchOne(
                'SELECT d.* FROM remembered_devices d JOIN admins a ON a.id = d.admin_id
                  WHERE d.selector = :selector AND d.expires_at > :now AND a.is_active = 1',
                ['selector' => $selector, 'now' => self::time($now)]
            );
            if ($row === null) {
                return null;
            }
            $device = [
                'admin_id'  => (int) $row['admin_id'],
                'selector'  => $selector,
                'validator' => null,
                'expires'   => (int) strtotime($row['expires_at'] . ' UTC'),
            ];

            if (hash_equals((string) $row['validator_hash'], $hash)) {
                $device['validator'] = bin2hex(random_bytes(32));
                // The old hash in the condition lets only one of several requests do it.
                $replaced = $this->db->execute(
                    'UPDATE remembered_devices
                        SET validator_hash = :new, previous_hash = :previous, replaced_at = :replaced, last_used_at = :used
                      WHERE id = :id AND validator_hash = :old',
                    [
                        'new'      => self::hash($device['validator']),
                        'previous' => $hash,
                        'replaced' => self::time($now),
                        'used'     => self::time($now),
                        'id'       => $row['id'],
                        'old'      => $hash,
                    ]
                )->rowCount() === 1;
                if ($replaced) {
                    return $device;
                }
                continue;
            }

            if ($row['previous_hash'] !== null && hash_equals((string) $row['previous_hash'], $hash)
                && $row['replaced_at'] >= self::time($now - self::GRACE_SECONDS)) {
                return $device;
            }

            // An old validator: somebody has a copy, and we cannot tell who is who.
            $this->forget($selector);

            return null;
        }

        return null;
    }

    /**
     * Whether this device was removed. Without the table, as after a roll back, that
     * is not known, and the session it belongs to goes on.
     */
    public function isRemoved(string $selector, int $adminId): bool
    {
        return $this->ready() && $this->db->fetchOne(
            'SELECT 1 FROM remembered_devices WHERE selector = :selector AND admin_id = :admin',
            ['selector' => $selector, 'admin' => $adminId]
        ) === null;
    }

    /**
     * The devices of an admin that still work, the newest first.
     *
     * @return list<array{id: int, selector: string, label: string, created_at: string, last_used_at: string, expires_at: string}>
     */
    public function listFor(int $adminId): array
    {
        if (!$this->ready()) {
            return [];
        }

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id']] + $row,
            $this->db->fetchAll(
                'SELECT id, selector, label, created_at, last_used_at, expires_at FROM remembered_devices
                  WHERE admin_id = :admin AND expires_at > :now ORDER BY created_at DESC, id DESC',
                ['admin' => $adminId, 'now' => self::time($this->clock->now())]
            )
        );
    }

    /** Remove one device of an admin. Returns its selector, or null if there is none. */
    public function remove(int $id, int $adminId): ?string
    {
        foreach ($this->listFor($adminId) as $device) {
            if ($device['id'] === $id) {
                $this->forget($device['selector']);

                return $device['selector'];
            }
        }

        return null;
    }

    public function forget(string $selector): void
    {
        if ($this->ready()) {
            $this->db->execute('DELETE FROM remembered_devices WHERE selector = :selector', ['selector' => $selector]);
        }
    }

    public function removeAll(int $adminId): void
    {
        if ($this->ready()) {
            $this->db->execute('DELETE FROM remembered_devices WHERE admin_id = :admin', ['admin' => $adminId]);
        }
    }

    /** For Privacy\Sweep. */
    public function deleteExpired(): void
    {
        if ($this->ready()) {
            $this->db->execute(
                'DELETE FROM remembered_devices WHERE expires_at <= :now',
                ['now' => self::time($this->clock->now())]
            );
        }
    }

    /**
     * Whether the table exists. During an upgrade the new code runs on the old
     * database for a moment, and signing in must work then.
     */
    private function ready(): bool
    {
        return $this->ready = $this->ready || $this->db->fetchOne(
            'SELECT 1 FROM schema_migrations WHERE version = :version',
            ['version' => self::MIGRATION]
        ) !== null;
    }

    private static function hash(string $validator): string
    {
        return hash('sha256', $validator);
    }

    private static function time(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }
}
