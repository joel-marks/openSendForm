<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Update;

use OpenSendForm\Install\Requirements;
use OpenSendForm\Tests\Support\FakeProbe;
use OpenSendForm\Update\UpgradePreflight;
use PHPUnit\Framework\TestCase;

final class UpgradePreflightTest extends TestCase
{
    private const GOOD = ['file_uploads' => '1', 'upload_max_filesize' => '2M', 'post_max_size' => '8M'];

    public function testAHealthyHostPasses(): void
    {
        $preflight = $this->preflight();

        self::assertFalse($preflight->blocked());
        self::assertSame([Requirements::PASS], array_values(array_unique(array_column($preflight->checks(), 'status'))));
    }

    /**
     * @dataProvider blockers
     *
     * @param array<string, mixed> $host
     */
    public function testABlockerIsExplained(array $host, string $key, string $advice): void
    {
        $preflight = $this->preflight(...$host);

        self::assertTrue($preflight->blocked());
        $row = array_column($preflight->checks(), null, 'key')[$key];
        self::assertSame(Requirements::FAIL, $row['status']);
        self::assertStringContainsString($advice, $row['remedy']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function blockers(): array
    {
        return [
            'no zip'         => [['extensions' => ['zip' => false]], 'zip', 'Select PHP Version'],
            'no mbstring'    => [['extensions' => ['mbstring' => false]], 'mbstring', 'ask your host'],
            'uploads off'    => [['ini' => ['file_uploads' => '0'] + self::GOOD], 'upload_max_filesize', 'file_uploads'],
            'small upload'   => [['ini' => ['upload_max_filesize' => '1M'] + self::GOOD], 'upload_max_filesize', 'MultiPHP INI Editor'],
            'small post'     => [['ini' => ['post_max_size' => '1024K'] + self::GOOD], 'post_max_size', '"post_max_size" to 8M'],
            'big release'    => [['zipBytes' => 5_000_000], 'upload_max_filesize', 'to 12M'],
            'disk full'      => [['freeBytes' => 1_000_000.0], 'disk', 'free disk space'],
            'big database'   => [['dbBytes' => 600_000_000], 'disk', 'free disk space'],
            'root read-only' => [['readOnly' => '/app'], 'writable', 'the main app folder'],
            'var read-only'  => [['readOnly' => '/app/var'], 'writable', '"var"'],
            'two disks'      => [['sameDisk' => false], 'same_disk', 'by hand'],
        ];
    }

    public function testWithoutSodiumTheFallbackIsMentionedAndNothingIsBlocked(): void
    {
        $preflight = $this->preflight(extensions: ['sodium' => false]);

        self::assertFalse($preflight->blocked());
        $row = array_column($preflight->checks(), null, 'key')['sodium'];
        self::assertSame(Requirements::PASS, $row['status']);
        self::assertStringContainsString('using built-in fallback', $row['label']);
        self::assertStringNotContainsString(
            'fallback',
            array_column($this->preflight()->checks(), null, 'key')['sodium']['label']
        );
    }

    public function testUnknownDiskSpaceIsOnlyAWarning(): void
    {
        $preflight = $this->preflight(freeBytes: null);

        self::assertFalse($preflight->blocked());
        self::assertContains(Requirements::WARN, array_column($preflight->checks(), 'status'));
    }

    public function testTheCommandLineIgnoresUploadLimits(): void
    {
        $preflight = $this->preflight(ini: ['file_uploads' => '0', 'upload_max_filesize' => '1K', 'post_max_size' => '1K']);

        self::assertTrue($preflight->blocked());
        self::assertFalse($preflight->blocked(false));
    }

    public function testNoLimitMeansNoLimit(): void
    {
        self::assertFalse($this->preflight(ini: ['post_max_size' => '0'] + self::GOOD)->blocked());
    }

    /**
     * @param array<string, bool>   $extensions
     * @param array<string, string> $ini
     */
    private function preflight(
        array $extensions = [],
        array $ini = self::GOOD,
        ?float $freeBytes = 1e9,
        int $zipBytes = 1_000_000,
        int $dbBytes = 0,
        bool $sameDisk = true,
        ?string $readOnly = null
    ): UpgradePreflight {
        $probe = new FakeProbe();
        $probe->extensions = $extensions + ['zip' => true, 'mbstring' => true, 'sodium' => true];
        if ($readOnly !== null) {
            $probe->writable[$readOnly] = false;
        }

        return new UpgradePreflight($probe, '/app', '/app/var', $ini, $freeBytes, $zipBytes, $dbBytes, $sameDisk);
    }
}
