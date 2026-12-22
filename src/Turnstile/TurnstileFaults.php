<?php

declare(strict_types=1);

namespace OpenSendForm\Turnstile;

use OpenSendForm\Clock\Clock;
use OpenSendForm\Storage\Database;

/**
 * Remembers, per form, that Turnstile cannot work because of its set-up.
 *
 * Kept as rows of monitor_checks, written only when something changes. The
 * newest KIND_STATE row of a form is its state now (ok, or the name of the fault
 * in detail); the newest KIND_ALERTED row is the state the admin was last mailed
 * about, which is how the hourly monitor mails once per change.
 */
final class TurnstileFaults
{
    private const KIND_STATE = 'turnstile';
    private const KIND_ALERTED = 'turnstile_alerted';

    public function __construct(private Database $db, private Clock $clock)
    {
    }

    /**
     * Note what a check with Cloudflare said. An outage says nothing about the
     * set-up, so it changes nothing.
     */
    public function record(int $formId, TurnstileResult $result): void
    {
        if ($result === TurnstileResult::UNAVAILABLE) {
            return;
        }

        $this->write($formId, self::KIND_STATE, $result->fault() === null ? null : $result);
    }

    /**
     * The form's keys were replaced or removed, so an earlier fault is over.
     */
    public function clear(int $formId): void
    {
        $this->write($formId, self::KIND_STATE, null);
    }

    /**
     * Drop everything about a deleted form: SQLite may reuse its id.
     */
    public function forget(int $formId): void
    {
        $this->db->execute(
            'DELETE FROM monitor_checks WHERE form_id = :id AND kind IN (:state, :alerted)',
            ['id' => $formId, 'state' => self::KIND_STATE, 'alerted' => self::KIND_ALERTED]
        );
    }

    public function current(int $formId): ?TurnstileResult
    {
        return $this->read($formId, self::KIND_STATE);
    }

    /**
     * Whether the fault started or ended since the last call that returned true.
     */
    public function changedSinceAlert(int $formId): bool
    {
        $now = $this->current($formId);
        if (($now === null) === ($this->read($formId, self::KIND_ALERTED) === null)) {
            return false;
        }
        $this->write($formId, self::KIND_ALERTED, $now);

        return true;
    }

    private function write(int $formId, string $kind, ?TurnstileResult $fault): void
    {
        if ($this->read($formId, $kind) === $fault) {
            return;
        }

        $this->db->execute(
            'INSERT INTO monitor_checks (form_id, checked_at, ok, detail, kind)
             VALUES (:form_id, :checked_at, :ok, :detail, :kind)',
            [
                'form_id'    => $formId,
                'checked_at' => gmdate('Y-m-d H:i:s', $this->clock->now()),
                'ok'         => $fault === null ? 1 : 0,
                'detail'     => $fault?->name,
                'kind'       => $kind,
            ]
        );
    }

    private function read(int $formId, string $kind): ?TurnstileResult
    {
        $row = $this->db->fetchOne(
            'SELECT detail FROM monitor_checks WHERE form_id = :id AND kind = :kind ORDER BY id DESC LIMIT 1',
            ['id' => $formId, 'kind' => $kind]
        );

        return match ($row['detail'] ?? null) {
            TurnstileResult::SECRET_REJECTED->name => TurnstileResult::SECRET_REJECTED,
            TurnstileResult::CURL_MISSING->name    => TurnstileResult::CURL_MISSING,
            default                                => null,
        };
    }
}
