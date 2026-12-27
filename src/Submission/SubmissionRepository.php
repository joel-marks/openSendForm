<?php

declare(strict_types=1);

namespace OpenSendForm\Submission;

use OpenSendForm\Clock\Clock;
use OpenSendForm\Clock\SystemClock;
use OpenSendForm\Mail\RetrySchedule;
use OpenSendForm\Privacy\Redact;
use OpenSendForm\Storage\Database;

/**
 * Data-access layer for submissions.
 *
 * openSendForm passes messages on; it does not keep them. The message (content) is
 * stored only while it still has to be delivered: it is deleted the moment it has
 * been sent, and at expires_at when that never worked. What stays for a while is the
 * delivery record: form, website, times, status, and the last error without email
 * addresses. The visitor's IP address and browser are never stored. Privacy\Sweep
 * decides when things are deleted.
 *
 * All access goes through prepared statements on the Database wrapper.
 */
final class SubmissionRepository
{
    /** The period of a message whose form is gone, in days. */
    private const DEFAULT_KEEP_DAYS = 3;

    /** Real messages that still have to be delivered. */
    private const WAITING = "is_synthetic = 0 AND status IN ('received', 'failed') AND content IS NOT NULL";

    private Database $db;
    private Clock $clock;

    public function __construct(Database $db, ?Clock $clock = null)
    {
        $this->db = $db;
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * Record a submission for a form. It expires after the form's period.
     *
     * @return int The new submission id.
     */
    public function recordSubmission(
        int $formId,
        ?string $origin,
        ?string $contentJson = null,
        string $status = 'received',
        bool $isSynthetic = false
    ): int {
        $now = $this->clock->now();

        // remote_ip is no longer used, but older schemas demand a value.
        $this->db->execute(
            "INSERT INTO submissions
                (form_id, created_at, expires_at, remote_ip, origin, status, content, is_synthetic)
             VALUES
                (:form_id, :created_at, :expires_at, '', :origin, :status, :content, :is_synthetic)",
            [
                'form_id'      => $formId,
                'created_at'   => self::time($now),
                'expires_at'   => self::time($now + $this->keepDays($formId) * 86400),
                'origin'       => $origin,
                'status'       => $status,
                'content'      => $contentJson,
                'is_synthetic' => $isSynthetic ? 1 : 0,
            ]
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    // --- Expiry -----------------------------------------------------------

    /**
     * Give undelivered messages from an older version, which have no expiry yet, a
     * full period from now. Those the older version had given up on are tried again.
     *
     * @return int Messages that got a period.
     */
    public function startPeriodOfOlderMessages(): int
    {
        $forms = $this->db->fetchAll(
            'SELECT DISTINCT form_id FROM submissions WHERE expires_at IS NULL AND content IS NOT NULL'
        );
        $now = $this->clock->now();
        $changed = 0;
        foreach ($forms as $form) {
            $scope = 'form_id = :form_id AND expires_at IS NULL AND content IS NOT NULL';
            $this->db->execute(
                "UPDATE submissions SET status = 'failed', next_attempt_at = :now WHERE {$scope} AND status = 'dead'",
                ['now' => self::time($now), 'form_id' => (int) $form['form_id']]
            );
            $changed += $this->db->execute(
                "UPDATE submissions SET expires_at = :expires WHERE {$scope} AND status IN ('received', 'failed')",
                [
                    'expires' => self::time($now + $this->keepDays((int) $form['form_id']) * 86400),
                    'form_id' => (int) $form['form_id'],
                ]
            )->rowCount();
        }

        return $changed;
    }

    /**
     * Delete the messages that have expired, and give up on them.
     *
     * @return int Real messages given up on (the monitor's own do not count).
     */
    public function expireDue(): int
    {
        $due = "status IN ('received', 'failed') AND expires_at <= :now";
        $now = ['now' => self::time($this->clock->now())];
        $row = $this->db->fetchOne("SELECT COUNT(*) AS c FROM submissions WHERE is_synthetic = 0 AND {$due}", $now);
        $this->db->execute(
            "UPDATE submissions SET status = 'dead', content = NULL, next_attempt_at = NULL WHERE {$due}",
            $now
        );
        // No message may outlive its delivery, whatever wrote the row (an older
        // version put back by hand, say).
        $this->db->execute(
            "UPDATE submissions SET content = NULL
              WHERE content IS NOT NULL AND (status = 'sent' OR (status = 'dead' AND expires_at IS NOT NULL))"
        );

        return (int) ($row['c'] ?? 0);
    }

    /**
     * Delete the records of messages that were delivered, or given up on, before the
     * cutoff. Messages that still have to be delivered are never touched.
     *
     * @param string $cutoff 'Y-m-d H:i:s' UTC.
     */
    public function deleteFinishedBefore(string $cutoff): int
    {
        return $this->db->execute(
            "DELETE FROM submissions
              WHERE (status = 'sent' OR (status = 'dead' AND content IS NULL))
                AND COALESCE(CASE WHEN status = 'dead' THEN expires_at END, last_attempt_at, created_at) <= :cutoff",
            ['cutoff' => $cutoff]
        )->rowCount();
    }

    /**
     * The form's period was changed: move the expiry of its waiting messages, and
     * their next attempt where that no longer fits. Any that have expired because of
     * it are deleted by the next sweep.
     */
    public function movePeriod(int $formId, int $days): void
    {
        if ($days === 0) {
            return;
        }
        $now = $this->clock->now();
        $rows = $this->db->fetchAll(
            'SELECT id, status, expires_at, next_attempt_at FROM submissions
              WHERE form_id = :form_id AND expires_at IS NOT NULL AND ' . self::WAITING,
            ['form_id' => $formId]
        );
        foreach ($rows as $row) {
            $expires = self::unix((string) $row['expires_at']) + $days * 86400;
            $next = $row['next_attempt_at'] === null ? null : self::unix((string) $row['next_attempt_at']);
            $this->db->execute(
                'UPDATE submissions SET expires_at = :expires, next_attempt_at = :next WHERE id = :id',
                [
                    'expires' => self::time($expires),
                    'next'    => $row['status'] === 'failed' ? self::time(RetrySchedule::moved($next, $now, $expires)) : null,
                    'id'      => (int) $row['id'],
                ]
            );
        }
    }

    /**
     * Messages of a form that are not delivered yet, and when the first is deleted.
     * One that came in within the last hour and was not tried yet does not count: it
     * may be on its way right now.
     *
     * @return array{count: int, first: ?string}
     */
    public function waiting(int $formId): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS c, MIN(expires_at) AS first FROM submissions
              WHERE form_id = :form_id AND ' . self::WAITING . " AND (status = 'failed' OR created_at <= :before)",
            ['form_id' => $formId, 'before' => self::time($this->clock->now() - 3600)]
        );

        return ['count' => (int) ($row['c'] ?? 0), 'first' => isset($row['first']) ? (string) $row['first'] : null];
    }

    /**
     * Messages of a form that were deleted undelivered after the given time.
     *
     * @param string $after 'Y-m-d H:i:s' UTC, or '' for all that are on record.
     *
     * @return array{count: int, last: ?string}
     */
    public function deletedUndelivered(int $formId, string $after): array
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS c, MAX(expires_at) AS last FROM submissions
              WHERE form_id = :form_id AND is_synthetic = 0 AND status = 'dead' AND expires_at > :after",
            ['form_id' => $formId, 'after' => $after]
        );

        return ['count' => (int) ($row['c'] ?? 0), 'last' => isset($row['last']) ? (string) $row['last'] : null];
    }

    /**
     * Take the email addresses out of the errors that an older version stored.
     */
    public function cleanStoredErrors(string $serviceAddress): void
    {
        $rows = $this->db->fetchAll(
            "SELECT s.id, s.last_error, f.recipient_email FROM submissions s LEFT JOIN forms f ON f.id = s.form_id
              WHERE s.last_error LIKE '%@%' OR s.last_error LIKE '%!%40%' ESCAPE '!'"
        );
        foreach ($rows as $row) {
            $this->db->execute('UPDATE submissions SET last_error = :error WHERE id = :id', [
                'error' => Redact::emails((string) $row['last_error'], [(string) $row['recipient_email'], $serviceAddress]),
                'id'    => (int) $row['id'],
            ]);
        }
    }

    // --- The monitor's own submissions ------------------------------------

    /**
     * Delete synthetic submissions created before a portable 'Y-m-d H:i:s' UTC
     * cutoff. Called by the monitor to auto-purge its own probes after a short
     * retention. Only ever touches is_synthetic = 1 rows, so real submissions
     * are never affected regardless of the cutoff.
     *
     * @return int Rows deleted.
     */
    public function purgeSyntheticOlderThan(string $cutoff): int
    {
        return $this->db->execute(
            'DELETE FROM submissions WHERE is_synthetic = 1 AND created_at < :cutoff',
            ['cutoff' => $cutoff]
        )->rowCount();
    }

    /**
     * The newest synthetic submission for a form with an id greater than
     * $afterId, or null. The monitor captures the pre-check high-water id, then
     * uses this to find the exact row its POST created so it can poll delivery.
     *
     * @return array<string, mixed>|null
     */
    public function newestSyntheticForForm(int $formId, int $afterId): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM submissions
              WHERE form_id = :form_id AND is_synthetic = 1 AND id > :after_id
              ORDER BY id DESC
              LIMIT 1',
            ['form_id' => $formId, 'after_id' => $afterId]
        );
    }

    /**
     * The highest synthetic submission id for a form (0 when none). Used as the
     * pre-check high-water mark so a subsequent probe row can be told apart.
     */
    public function maxSyntheticId(int $formId): int
    {
        $row = $this->db->fetchOne(
            'SELECT MAX(id) AS m FROM submissions WHERE form_id = :form_id AND is_synthetic = 1',
            ['form_id' => $formId]
        );

        return (int) ($row['m'] ?? 0);
    }

    /**
     * The most recent REAL (non-synthetic) submission for a form that has
     * reached a delivery outcome - 'sent', 'failed' or 'dead' - or null when
     * the form has no such real traffic yet ('received'/never-attempted rows do
     * not count, as they carry no delivery verdict). Ordered by id DESC so a
     * newer successful submission supersedes an older failed one: this is the
     * form's "last real delivery outcome", as long as its record exists: read it
     * through DeliveryStates, which remembers it afterwards. Never selects content.
     *
     * @return array<string, mixed>|null
     */
    public function latestRealDeliveryOutcomeForForm(int $formId): ?array
    {
        return $this->db->fetchOne(
            "SELECT id, form_id, status, created_at, last_attempt_at, expires_at
               FROM submissions
              WHERE form_id = :form_id AND is_synthetic = 0
                AND status IN ('sent', 'failed', 'dead')
              ORDER BY id DESC
              LIMIT 1",
            ['form_id' => $formId]
        );
    }

    /**
     * Find a submission by id, or null.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM submissions WHERE id = :id',
            ['id' => $id]
        );
    }

    /**
     * Delete a single submission by id.
     *
     * @return int Number of rows deleted (0 or 1).
     */
    public function deleteById(int $id): int
    {
        $statement = $this->db->execute(
            'DELETE FROM submissions WHERE id = :id',
            ['id' => $id]
        );

        return $statement->rowCount();
    }

    /**
     * Delete every submission belonging to one form. Used by the form-deletion
     * cascade, which deletes submissions first (so the count is reportable)
     * and then the form row.
     *
     * @return int Number of rows deleted.
     */
    public function deleteAllForForm(int $formId): int
    {
        $statement = $this->db->execute(
            'DELETE FROM submissions WHERE form_id = :form_id',
            ['form_id' => $formId]
        );

        return $statement->rowCount();
    }

    /**
     * Delete submissions in bulk. With no status, every submission is removed;
     * with a status, only rows in that status. The scope is status-only (never
     * per form) — the admin "Delete all" respects the current STATUS filter.
     *
     * @return int Number of rows deleted.
     */
    public function deleteAll(?string $status = null): int
    {
        if ($status === null) {
            return $this->db->execute('DELETE FROM submissions')->rowCount();
        }

        $statement = $this->db->execute(
            'DELETE FROM submissions WHERE status = :status',
            ['status' => $status]
        );

        return $statement->rowCount();
    }

    /**
     * Mark a submission delivered, and delete the message at once.
     */
    public function markSent(int $id, int $attempts, string $attemptedAt): void
    {
        $this->db->execute(
            'UPDATE submissions
                SET status = :status,
                    attempts = :attempts,
                    last_attempt_at = :attempted_at,
                    next_attempt_at = NULL,
                    last_error = NULL,
                    content = NULL
             WHERE id = :id',
            [
                'status'       => 'sent',
                'attempts'     => $attempts,
                'attempted_at' => $attemptedAt,
                'id'           => $id,
            ]
        );
    }

    /**
     * Mark a delivery attempt failed and schedule the next retry, if any is left
     * before the message expires.
     */
    public function markFailed(
        int $id,
        int $attempts,
        string $error,
        string $attemptedAt,
        ?string $nextAttemptAt
    ): void {
        $this->db->execute(
            'UPDATE submissions
                SET status = :status,
                    attempts = :attempts,
                    last_error = :error,
                    last_attempt_at = :attempted_at,
                    next_attempt_at = :next_attempt_at
             WHERE id = :id',
            [
                'status'          => 'failed',
                'attempts'        => $attempts,
                'error'           => $error,
                'attempted_at'    => $attemptedAt,
                'next_attempt_at' => $nextAttemptAt,
                'id'              => $id,
            ]
        );
    }

    /**
     * Give up on a submission and delete its message.
     */
    public function markDead(int $id, int $attempts, string $error, string $attemptedAt): void
    {
        $this->db->execute(
            'UPDATE submissions
                SET status = :status,
                    attempts = :attempts,
                    last_error = :error,
                    last_attempt_at = :attempted_at,
                    next_attempt_at = NULL,
                    content = NULL
             WHERE id = :id',
            [
                'status'       => 'dead',
                'attempts'     => $attempts,
                'error'        => $error,
                'attempted_at' => $attemptedAt,
                'id'           => $id,
            ]
        );
    }

    /**
     * Submissions the retry sweep should re-attempt now. Two kinds qualify:
     *
     *  - 'failed' submissions whose scheduled next_attempt_at has come due
     *    (<= $now) — the normal backoff-driven retry, and
     *  - 'received' submissions with attempts = 0 — accepted but NEVER
     *    attempted (stored while mail was disabled or SMTP was unavailable
     *    pre-attempt). They have no next_attempt_at because no attempt ever
     *    failed to schedule one; they are treated as immediately due, with no
     *    backoff, so enabling mail later finally delivers them.
     *
     * Expired messages do not qualify, and neither do the monitor's own: each of
     * those tests one moment, and a later delivery would say nothing.
     *
     * Comparison is lexicographic on the portable 'Y-m-d H:i:s' UTC text,
     * which sorts chronologically, so no dialect date arithmetic is needed.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findDueForRetry(string $now): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM submissions
              WHERE is_synthetic = 0 AND content IS NOT NULL
                AND (expires_at IS NULL OR expires_at > :expired)
                AND ((status = 'failed'
                      AND next_attempt_at IS NOT NULL
                      AND next_attempt_at <= :now)
                  OR (status = 'received' AND attempts = 0))
              ORDER BY next_attempt_at ASC, id ASC",
            ['expired' => $now, 'now' => $now]
        );
    }

    /**
     * Summary rows for the CLI listing: never any submitted content.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSummaries(?string $status = null, int $limit = 100): array
    {
        $sql = 'SELECT s.id, s.form_id, f.form_key, f.name AS form_name,
                       s.created_at, s.status, s.attempts
                  FROM submissions s
                  LEFT JOIN forms f ON f.id = s.form_id';
        $params = [];

        if ($status !== null) {
            $sql .= ' WHERE s.status = :status';
            $params['status'] = $status;
        }

        // $limit is cast to int here (never interpolated from user text), so
        // it is safe to inline — some drivers reject a bound LIMIT parameter.
        $sql .= ' ORDER BY s.id DESC LIMIT ' . max(1, $limit);

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Count submissions created at or after a portable 'Y-m-d H:i:s' UTC
     * cutoff (used for the dashboard's "today" figure — the caller derives
     * the cutoff from the clock so it stays testable).
     */
    public function countSince(string $cutoff): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS c FROM submissions WHERE created_at >= :cutoff AND is_synthetic = 0',
            ['cutoff' => $cutoff]
        );

        return (int) ($row['c'] ?? 0);
    }

    /**
     * Count submissions in a given status. Synthetic monitor probes are
     * excluded so the dashboard figures reflect only real traffic.
     */
    public function countByStatus(string $status): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS c FROM submissions WHERE status = :status AND is_synthetic = 0',
            ['status' => $status]
        );

        return (int) ($row['c'] ?? 0);
    }

    /**
     * Most recent submissions in any of the given statuses, newest first.
     * Metadata only (never content); includes last_error for the dashboard's
     * problem list.
     *
     * @param array<int, string> $statuses
     * @return array<int, array<string, mixed>>
     */
    public function recentByStatuses(array $statuses, int $limit): array
    {
        if ($statuses === []) {
            return [];
        }

        [$placeholders, $params] = self::inClause($statuses, 'st');

        $sql = 'SELECT s.id, s.form_id, f.form_key, f.name AS form_name,
                       s.created_at, s.status, s.attempts, s.last_error
                  FROM submissions s
                  LEFT JOIN forms f ON f.id = s.form_id
                 WHERE s.status IN (' . $placeholders . ')
                   AND s.is_synthetic = 0
                 ORDER BY s.id DESC
                 LIMIT ' . max(1, $limit);

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * One page of submissions for the admin table, filtered optionally by
     * status and/or form, newest first. Metadata only — content is never
     * selected, only whether there still is any (has_content).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listPage(?string $status, ?int $formId, int $limit, int $offset, bool $syntheticOnly = false): array
    {
        [$where, $params] = self::filter($status, $formId, $syntheticOnly);

        $sql = 'SELECT s.id, s.form_id, f.form_key, f.name AS form_name,
                       s.created_at, s.status, s.attempts, s.last_error, s.expires_at,
                       CASE WHEN s.content IS NULL THEN 0 ELSE 1 END AS has_content
                  FROM submissions s
                  LEFT JOIN forms f ON f.id = s.form_id'
            . $where
            . ' ORDER BY s.id DESC'
            . ' LIMIT ' . max(1, $limit)
            . ' OFFSET ' . max(0, $offset);

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Total submissions matching the same optional status/form filter, for
     * pagination.
     */
    public function countFiltered(?string $status, ?int $formId, bool $syntheticOnly = false): int
    {
        [$where, $params] = self::filter($status, $formId, $syntheticOnly);

        $row = $this->db->fetchOne('SELECT COUNT(*) AS c FROM submissions s' . $where, $params);

        return (int) ($row['c'] ?? 0);
    }

    /**
     * Build a WHERE fragment (leading space, or empty) and its bound params
     * for the optional status/form filter shared by listPage/countFiltered.
     *
     * Synthetic monitor probes are hidden by default (is_synthetic = 0); pass
     * $syntheticOnly to invert that and show ONLY probes (is_synthetic = 1),
     * which is how the admin "synthetic" filter view exposes them.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function filter(?string $status, ?int $formId, bool $syntheticOnly = false): array
    {
        $conditions = [$syntheticOnly ? 's.is_synthetic = 1' : 's.is_synthetic = 0'];
        $params = [];

        if ($status !== null && $status !== '') {
            $conditions[] = 's.status = :status';
            $params['status'] = $status;
        }
        if ($formId !== null) {
            $conditions[] = 's.form_id = :form_id';
            $params['form_id'] = $formId;
        }

        $where = ' WHERE ' . implode(' AND ', $conditions);

        return [$where, $params];
    }

    /**
     * Build a placeholder list and bound params for a values IN (...) clause,
     * keeping every value parameterised.
     *
     * @param array<int, string> $values
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function inClause(array $values, string $prefix): array
    {
        $placeholders = [];
        $params = [];
        foreach (array_values($values) as $i => $value) {
            $name = $prefix . $i;
            $placeholders[] = ':' . $name;
            $params[$name] = $value;
        }

        return [implode(', ', $placeholders), $params];
    }

    /** The form's period: how many days an undelivered message is kept. */
    private function keepDays(int $formId): int
    {
        $row = $this->db->fetchOne('SELECT retention_days FROM forms WHERE id = :id', ['id' => $formId]);

        return $row === null ? self::DEFAULT_KEEP_DAYS : (int) $row['retention_days'];
    }

    /**
     * A unix time in the portable, lexicographically-sortable form (UTC).
     */
    private static function time(int $unix): string
    {
        return gmdate('Y-m-d H:i:s', $unix);
    }

    private static function unix(string $time): int
    {
        return (int) strtotime($time . ' UTC');
    }
}
