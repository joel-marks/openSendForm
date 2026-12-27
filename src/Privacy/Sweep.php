<?php

declare(strict_types=1);

namespace OpenSendForm\Privacy;

use OpenSendForm\Auth\AuthService;
use OpenSendForm\Auth\RememberedDevices;
use OpenSendForm\Auth\SessionFiles;
use OpenSendForm\Clock\Clock;
use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\RateLimit\RateLimiter;
use OpenSendForm\Storage\AppState;
use OpenSendForm\Storage\Database;
use OpenSendForm\Submission\DeliveryStates;
use OpenSendForm\Submission\SubmissionRepository;
use OpenSendForm\Update\DatabaseCopies;
use Throwable;

/**
 * Deletes everything whose time has passed. This is the only place that does so:
 *
 *   undelivered messages       when their form's period (1 to 5 days) is over
 *   delivery records           30 days after the message was delivered or deleted
 *   the monitor's submissions  after MONITOR_RETENTION_DAYS, at most 30 days
 *   database copies            30 days after an upgrade or rollback made them
 *   rate limit rows            when their window has passed
 *   remembered devices         30 days after the login
 *   sign-in sessions           2 hours after they were last used
 *
 * (A delivered message is deleted by the delivery itself, at once.)
 *
 * Both cron jobs run it. So do, at most once an hour, a submission (after the visitor
 * has the reply) and a visit to the dashboard, because not every site has cron.
 */
final class Sweep
{
    public const RECORD_DAYS = 30;
    public const COPY_DAYS = 30;

    /** How often requests may run it. */
    public const INTERVAL_SECONDS = 3600;

    private AppState $state;

    /**
     * @param string|null $copiesDir   Where the database copies are; null for nowhere.
     * @param string|null $sessionsDir Where the sessions are; null for nowhere.
     */
    public function __construct(
        private Database $db,
        private Clock $clock,
        private Config $config,
        private ?string $copiesDir,
        private ?string $sessionsDir = null
    ) {
        $this->state = new AppState($db);
    }

    /**
     * Run it unless something else did within the last hour.
     *
     * @param bool $compact See run().
     */
    public function runIfDue(bool $compact): void
    {
        if ($this->state->claim(AppState::LAST_SWEEP, $this->clock->now(), self::INTERVAL_SECONDS)) {
            $this->run($compact);
        }
    }

    /**
     * Delete what is due. One part that fails does not stop the others.
     *
     * @param bool $compact Also compact the database, if an upgrade left that to do.
     *                      Not from a visitor's request: it locks the database.
     *
     * @return array{expired: int, records: int, synthetic: int, errors: list<string>}
     */
    public function run(bool $compact = true): array
    {
        $now = $this->clock->now();
        $submissions = new SubmissionRepository($this->db, $this->clock);
        $forms = new FormRepository($this->db, $this->clock);
        $result = ['expired' => 0, 'records' => 0, 'synthetic' => 0, 'errors' => []];

        $parts = [
            'undelivered messages' => function () use ($submissions, &$result): void {
                $submissions->startPeriodOfOlderMessages();
                $result['expired'] = $submissions->expireDue();
            },
            'delivery records' => function () use ($submissions, $forms, $now, &$result): void {
                (new DeliveryStates($submissions, $forms))->remember();
                $result['records'] = $submissions->deleteFinishedBefore(self::daysBefore($now, self::RECORD_DAYS));
                $result['synthetic'] = $submissions->purgeSyntheticOlderThan(
                    self::daysBefore($now, min($this->config->monitorRetentionDays(), self::RECORD_DAYS))
                );
            },
            'errors of an older version' => function () use ($submissions): void {
                if ($this->state->get(AppState::CLEAN_ERRORS) !== null) {
                    $submissions->cleanStoredErrors($this->config->mailFromAddress());
                    $this->state->remove(AppState::CLEAN_ERRORS);
                }
            },
            'rate limit rows' => function () use ($now): void {
                RateLimiter::deleteExpired($this->db, $now);
            },
            'remembered devices' => function (): void {
                (new RememberedDevices($this->db, $this->clock))->deleteExpired();
            },
            'sessions in var/sessions' => function () use ($now): void {
                if ($this->sessionsDir !== null
                    && SessionFiles::deleteOlderThan($this->sessionsDir, $now - AuthService::IDLE_SECONDS) > 0) {
                    throw new \RuntimeException('the files could not be deleted; check their permissions');
                }
            },
            'database copies in var/backups' => function () use ($now): void {
                $copies = $this->copiesDir === null ? null : new DatabaseCopies($this->copiesDir);
                if (($copies?->deleteOlderThan($now - self::COPY_DAYS * 86400)['failed'] ?? 0) > 0) {
                    throw new \RuntimeException('the files could not be deleted; check their permissions');
                }
            },
            'time of this run' => function () use ($now): void {
                $this->state->set(AppState::LAST_SWEEP, (string) $now);
            },
        ];
        foreach ($parts as $name => $part) {
            try {
                $part();
            } catch (Throwable $e) {
                $result['errors'][] = $name . ': ' . Redact::forLog($e->getMessage());
            }
        }

        if ($compact) {
            $this->compact();
        }

        return $result;
    }

    /**
     * Rewrite the SQLite file once after an upgrade, so that nothing an older version
     * deleted without overwriting it is still in there. Must run outside a
     * transaction. If it fails (the disk may be full) the next run tries again.
     */
    public function compact(): bool
    {
        try {
            if ($this->state->get(AppState::COMPACT) !== null) {
                if ($this->db->driver() === 'sqlite') {
                    $this->db->pdo()->exec('VACUUM');
                }
                $this->state->remove(AppState::COMPACT);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function daysBefore(int $now, int $days): string
    {
        return gmdate('Y-m-d H:i:s', $now - $days * 86400);
    }
}
