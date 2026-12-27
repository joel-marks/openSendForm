<?php

declare(strict_types=1);

namespace OpenSendForm\RateLimit;

use OpenSendForm\Clock\Clock;
use OpenSendForm\Storage\Database;
use PDOException;

/**
 * Fixed-window rate limiter backed by the rate_counters table.
 *
 * Time is divided into aligned windows of a given width. Each call to
 * hit() increments the counter for the current window of a bucket and
 * reports whether the caller is still within its limit. Buckets are free
 * strings (e.g. 'ip:203.0.113.7', 'form:osf_ab...').
 *
 * A bucket is stored as '<window seconds>:<hash>', never as given: it often holds
 * an IP or email address. The hash is keyed with the server's own secret, so the
 * address cannot be found by trying them all. The width in front tells the sweep
 * when the row may go (see deleteExpired()).
 *
 * Portability: the increment is a read-then-write rather than a dialect
 * -specific UPSERT so the same code runs on sqlite and mysql. Under
 * concurrency this can under-count slightly; that is an acceptable trade
 * for a shared-hosting abuse filter.
 */
final class RateLimiter
{
    private Database $db;
    private Clock $clock;

    /**
     * @param string $secret A secret of this server (APP_SECRET).
     */
    public function __construct(Database $db, Clock $clock, private string $secret)
    {
        $this->db = $db;
        $this->clock = $clock;
    }

    /**
     * Register one hit against a bucket and report whether it is allowed.
     *
     * @param string $bucket        Counter name, e.g. 'ip:<addr>'.
     * @param int    $limit         Maximum hits permitted per window.
     * @param int    $windowSeconds Window width in seconds.
     *
     * @return bool True if this hit is within the limit; false if the limit
     *              has been exceeded for the current window.
     */
    public function hit(string $bucket, int $limit, int $windowSeconds): bool
    {
        $bucket = $windowSeconds . ':' . hash_hmac('sha256', "rate limit bucket\n" . $bucket, $this->secret);
        $now = $this->clock->now();
        $windowStart = $now - ($now % $windowSeconds);

        // Opportunistically drop this bucket's stale windows. Scoping the
        // prune to the same bucket keeps it safe when buckets of different
        // window widths share the table.
        $this->db->execute(
            'DELETE FROM rate_counters WHERE bucket = :bucket AND window_start < :window_start',
            ['bucket' => $bucket, 'window_start' => $windowStart]
        );

        $row = $this->db->fetchOne(
            'SELECT count FROM rate_counters WHERE bucket = :bucket AND window_start = :window_start',
            ['bucket' => $bucket, 'window_start' => $windowStart]
        );

        $count = (int) ($row['count'] ?? 0) + 1;
        if ($row === null) {
            try {
                $this->db->execute(
                    'INSERT INTO rate_counters (bucket, window_start, count) VALUES (:bucket, :window_start, 1)',
                    ['bucket' => $bucket, 'window_start' => $windowStart]
                );
            } catch (PDOException $e) {
                // Another request made the row since we looked: that must not refuse this one.
                if ($this->increment($bucket, $windowStart) === 0) {
                    throw $e;
                }
                $count = 2;
            }
        } else {
            $this->increment($bucket, $windowStart);
        }

        return $count <= $limit;
    }

    /**
     * Delete every row whose window has passed. Also covers Security\MonitorStamp,
     * whose rows are named the same way, and rows of older versions, whose names do
     * not start with a number and count as passed.
     *
     * @return int Rows deleted.
     */
    public static function deleteExpired(Database $db, int $now): int
    {
        // The subtraction makes a number of the parameter, which PDO binds as text.
        return $db->execute(
            "DELETE FROM rate_counters WHERE window_start <= :now - (substr(bucket, 1, instr(bucket, ':') - 1) + 0)",
            ['now' => $now]
        )->rowCount();
    }

    /** @return int Rows changed: 0 when the row does not exist. */
    private function increment(string $bucket, int $windowStart): int
    {
        return $this->db->execute(
            'UPDATE rate_counters SET count = count + 1 WHERE bucket = :bucket AND window_start = :window_start',
            ['bucket' => $bucket, 'window_start' => $windowStart]
        )->rowCount();
    }
}
