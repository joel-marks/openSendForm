<?php

declare(strict_types=1);

namespace OpenSendForm\Security;

use OpenSendForm\Clock\Clock;
use OpenSendForm\Storage\Database;
use PDOException;

/**
 * The monitor stamp: proof that a submission comes from this server's own
 * canary, which cannot solve a Turnstile challenge.
 *
 * Format: "timestamp.nonce.signature", the signature being
 * HMAC-SHA256(MONITOR_SECRET, form key + timestamp + nonce). A stamp is good for
 * one form, once, within WINDOW_SECONDS. Without a MONITOR_SECRET nothing
 * verifies.
 *
 * Used nonces live in rate_counters under their own bucket prefix, whose primary
 * key makes claiming one atomic and which needs no migration.
 */
final class MonitorStamp
{
    public const WINDOW_SECONDS = 120;

    /** Starts with the seconds that the row is needed, as in RateLimiter. */
    private const BUCKET_PREFIX = (self::WINDOW_SECONDS + 1) . ':monitor-nonce-';

    public function __construct(private Database $db, private Clock $clock, private string $secret)
    {
    }

    public static function issue(string $secret, string $formKey, int $timestamp): string
    {
        $nonce = bin2hex(random_bytes(16));

        return $timestamp . '.' . $nonce . '.' . self::sign($secret, $formKey, (string) $timestamp, $nonce);
    }

    /** Whether the stamp is valid for this form. A valid stamp is used up. */
    public function consume(?string $stamp, string $formKey): bool
    {
        if ($this->secret === '' || $stamp === null
            || preg_match('/\A(\d{1,12})\.([0-9a-f]{32})\.([0-9a-f]{64})\z/', $stamp, $m) !== 1
        ) {
            return false;
        }

        [, $timestamp, $nonce, $signature] = $m;
        if (!hash_equals(self::sign($this->secret, $formKey, $timestamp, $nonce), $signature)) {
            return false;
        }

        $now = $this->clock->now();
        if (abs($now - (int) $timestamp) > self::WINDOW_SECONDS) {
            return false;
        }

        return $this->claim($nonce, (int) $timestamp, $now);
    }

    private function claim(string $nonce, int $timestamp, int $now): bool
    {
        try {
            $this->db->execute(
                'DELETE FROM rate_counters WHERE bucket LIKE :prefix AND window_start < :oldest',
                ['prefix' => self::BUCKET_PREFIX . '%', 'oldest' => $now - self::WINDOW_SECONDS]
            );
            $this->db->execute(
                'INSERT INTO rate_counters (bucket, window_start, count) VALUES (:bucket, :window_start, 1)',
                ['bucket' => self::BUCKET_PREFIX . $nonce, 'window_start' => $timestamp]
            );

            return true;
        } catch (PDOException) {
            return false; // already used, or not recordable: no bypass either way
        }
    }

    private static function sign(string $secret, string $formKey, string $timestamp, string $nonce): string
    {
        return hash_hmac('sha256', $formKey . "\n" . $timestamp . "\n" . $nonce, $secret);
    }
}
