<?php

declare(strict_types=1);

namespace OpenSendForm\Mail;

/**
 * When a message that could not be delivered is tried again: after the first waits
 * (MAIL_RETRY_BACKOFF_MINUTES), then every 6 hours, with a last attempt shortly
 * before the message expires. Only the expiry ends the retries.
 */
final class RetrySchedule
{
    public const LATER_WAIT_SECONDS = 6 * 3600;

    /** The last attempt. Early enough for an hourly cron job to make it in time. */
    public const LAST_ATTEMPT_SECONDS = 2 * 3600;

    /**
     * All times are unix times.
     *
     * @param int             $attempts Attempts made so far, at least 1.
     * @param array<int, int> $waits    The first waits, in minutes.
     *
     * @return int|null Null when no attempt is left before the message expires.
     */
    public static function next(int $attempts, int $now, int $expiresAt, array $waits): ?int
    {
        $next = $now + (isset($waits[$attempts - 1]) ? $waits[$attempts - 1] * 60 : self::LATER_WAIT_SECONDS);
        $last = $expiresAt - self::LAST_ATTEMPT_SECONDS;
        if ($now < $last && $next > $last) {
            $next = $last;
        }

        return $next < $expiresAt ? $next : null;
    }

    /**
     * The next attempt after the owner changed the period of a waiting message.
     */
    public static function moved(?int $next, int $now, int $expiresAt): int
    {
        return $next === null ? $now : min($next, max($now, $expiresAt - self::LAST_ATTEMPT_SECONDS));
    }
}
