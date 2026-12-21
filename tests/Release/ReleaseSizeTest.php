<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Release;

use OpenSendForm\Tests\Support\ReleaseFixture;
use OpenSendForm\Update\UpgradePreflight;
use PHPUnit\Framework\TestCase;

/**
 * The zip has to fit hosts with PHP's default 2M upload limit, so the build
 * leaves out library files that the app never loads.
 */
final class ReleaseSizeTest extends TestCase
{
    private string $dir;

    public static function setUpBeforeClass(): void
    {
        ob_start(); // the scripts' shebang lines
        require_once dirname(__DIR__, 2) . '/bin/build-release.php';
        require_once dirname(__DIR__, 2) . '/bin/verify-release.php';
        ob_end_clean();
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/osf_size_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        osf_rrmdir($this->dir);
    }

    public function testVendorKeepsCodeAndLicencesOnly(): void
    {
        $keep = [
            'autoload.php',
            'composer/LICENSE',
            'a/lib/LICENSE.md',
            'a/lib/src/tests/Used.php',
            'a/lib/src/Thing.php',
            'phpmailer/phpmailer/src/PHPMailer.php',
        ];
        $drop = [
            'a/lib/README.md',
            'a/lib/src/README.md',
            'a/lib/docs/Usage.md',
            'a/lib/tests/ThingTest.php',
            'phpmailer/phpmailer/language/phpmailer.lang-sv.php',
        ];
        ReleaseFixture::write($this->dir, array_fill_keys([...$keep, ...$drop], 'x'));

        osf_prune_vendor($this->dir);

        foreach ($keep as $file) {
            self::assertFileExists($this->dir . '/' . $file);
        }
        foreach ($drop as $file) {
            self::assertFileDoesNotExist($this->dir . '/' . $file);
        }
    }

    public function testAZipTooBigForATwoMegabyteLimitIsRefused(): void
    {
        $zip = $this->dir . '/a.zip';
        file_put_contents($zip, str_repeat('x', OSF_MAX_ZIP_BYTES));
        self::assertNull(osf_verify_size($zip));
        self::assertLessThanOrEqual(UpgradePreflight::bytes('2M'), OSF_MAX_ZIP_BYTES + 1024 * 1024);

        clearstatcache();
        file_put_contents($zip, 'x', FILE_APPEND);
        self::assertStringContainsString('2M limit', (string) osf_verify_size($zip));
    }
}
