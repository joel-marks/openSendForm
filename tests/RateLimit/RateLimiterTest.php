<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\RateLimit;

use OpenSendForm\RateLimit\RateLimiter;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\FixedClock;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
    private Database $db;
    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $this->clock = new FixedClock(1_700_000_000);
    }

    private function limiter(): RateLimiter
    {
        return new RateLimiter($this->db, $this->clock, 'test-secret');
    }

    public function testAllowsUpToLimitThenBlocksWithinWindow(): void
    {
        $limiter = $this->limiter();

        // Limit of 3 per 60s window.
        self::assertTrue($limiter->hit('ip:x', 3, 60));  // 1
        self::assertTrue($limiter->hit('ip:x', 3, 60));  // 2
        self::assertTrue($limiter->hit('ip:x', 3, 60));  // 3
        self::assertFalse($limiter->hit('ip:x', 3, 60)); // 4 -> blocked
        self::assertFalse($limiter->hit('ip:x', 3, 60)); // still blocked
    }

    public function testCounterResetsInNextWindow(): void
    {
        $limiter = $this->limiter();

        self::assertTrue($limiter->hit('ip:x', 1, 60));
        self::assertFalse($limiter->hit('ip:x', 1, 60));

        // Advance into the next aligned window.
        $this->clock->advance(60);

        self::assertTrue($limiter->hit('ip:x', 1, 60));
    }

    public function testBucketsAreIndependent(): void
    {
        $limiter = $this->limiter();

        self::assertTrue($limiter->hit('ip:a', 1, 60));
        self::assertFalse($limiter->hit('ip:a', 1, 60));

        // A different bucket has its own counter.
        self::assertTrue($limiter->hit('ip:b', 1, 60));
    }

    public function testWindowWidthsAreIndependentAcrossBuckets(): void
    {
        $limiter = $this->limiter();

        // A short (per-minute) bucket and a long (per-hour) bucket coexist.
        self::assertTrue($limiter->hit('ip:x', 1, 60));
        self::assertTrue($limiter->hit('form:y', 2, 3600));

        // Advancing one minute rolls the per-minute window but not the hour.
        $this->clock->advance(60);

        self::assertTrue($limiter->hit('ip:x', 1, 60));    // fresh minute window
        self::assertTrue($limiter->hit('form:y', 2, 3600)); // 2nd hit, still under 2? -> equals limit, allowed
        self::assertFalse($limiter->hit('form:y', 2, 3600)); // 3rd hit -> blocked
    }

    public function testPrunesStaleWindowsForBucket(): void
    {
        $limiter = $this->limiter();

        $limiter->hit('ip:x', 5, 60);
        self::assertSame(1, $this->rowCount());

        // Next window: the previous window's row is pruned opportunistically.
        $this->clock->advance(60);
        $limiter->hit('ip:x', 5, 60);

        self::assertSame(1, $this->rowCount());
    }

    /** Two first submissions at the same moment: neither may fail, and both count. */
    public function testAnotherRequestThatMakesTheRowFirstDoesNotBreakThisOne(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'osf-rate-');
        try {
            // Makes the same row just before the first INSERT, as a request beside this one would.
            $pdo = new class ('sqlite:' . $file) extends PDO {
                public int $raced = 0;

                public function prepare(string $query, array $options = []): PDOStatement|false
                {
                    if (str_starts_with($query, 'INSERT INTO rate_counters') && $this->raced++ === 0) {
                        $bucket = '60:' . hash_hmac('sha256', "rate limit bucket\nip:x", 'test-secret');
                        $this->exec("INSERT INTO rate_counters VALUES ('{$bucket}', 1699999980, 1)");
                    }

                    return parent::prepare($query, $options);
                }
            };
            $this->db = new Database($pdo);
            (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
            $limiter = $this->limiter();

            self::assertTrue($limiter->hit('ip:x', 3, 60)); // 1 was the other request, this is 2
            self::assertSame(1, $pdo->raced);
            self::assertTrue($limiter->hit('ip:x', 3, 60));
            self::assertFalse($limiter->hit('ip:x', 3, 60));
            self::assertSame(1, $this->rowCount());
        } finally {
            unlink($file);
        }
    }

    public function testAnInsertThatFailsForAnotherReasonIsNotHidden(): void
    {
        $this->db->execute("CREATE TRIGGER broken BEFORE INSERT ON rate_counters BEGIN SELECT RAISE(ABORT, 'disk'); END");

        $this->expectException(PDOException::class);
        $this->limiter()->hit('ip:x', 3, 60);
    }

    private function rowCount(): int
    {
        $row = $this->db->fetchOne('SELECT COUNT(*) AS c FROM rate_counters');

        return (int) $row['c'];
    }
}
