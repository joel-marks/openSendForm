<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Release;

use OpenSendForm\Tests\Support\ReleaseFixture;
use OpenSendForm\Version;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The website in docs/ and Node tooling must never reach a release: the build
 * leaves them out, and the verifier refuses a zip that has them.
 */
final class ReleaseContentsTest extends TestCase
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
        $this->dir = sys_get_temp_dir() . '/osf_contents_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        osf_rrmdir($this->dir);
    }

    public function testTheBuildLeavesThemOut(): void
    {
        foreach (['docs', 'docs-internal', 'node_modules', 'package.json', 'package-lock.json'] as $path) {
            self::assertContains($path, osf_build_exclusions());
        }
    }

    /** The admin panel copies this file, so a release without it is broken. */
    public function testTheInstructionsForAiToolsShip(): void
    {
        $file = 'templates/embed/osf-integration.md';
        self::assertFileExists(dirname(__DIR__, 2) . '/' . $file);
        self::assertContains($file, osf_verify_required());
        foreach (osf_build_exclusions() as $excluded) {
            self::assertFalse($file === $excluded || str_starts_with($file, $excluded . '/'), $excluded);
        }
        self::assertStringContainsString($file, $this->verify([]), 'the verifier must miss it in an incomplete zip');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unwanted(): array
    {
        return [
            'docs'                => ['docs/astro.config.mjs', 'excluded path present: docs'],
            'node_modules'        => ['node_modules/a/index.js', 'excluded path present: node_modules'],
            'package.json'        => ['package.json', 'excluded path present: package.json'],
            'nested node_modules' => ['public/node_modules/a.js', 'Node tooling present: public/node_modules'],
            'nested package.json' => ['vendor/a/b/package.json', 'Node tooling present: vendor/a/b/package.json'],
        ];
    }

    #[DataProvider('unwanted')]
    public function testTheVerifierRefusesAZipThatHasThem(string $file, string $problem): void
    {
        self::assertStringContainsString($problem, $this->verify([$file => 'x']));
    }

    public function testTheVerifierSaysNothingAboutThemInACleanZip(): void
    {
        $output = $this->verify([]);
        self::assertStringNotContainsString('excluded path present', $output);
        self::assertStringNotContainsString('Node tooling', $output);
    }

    /**
     * Run the real script on a small zip. It fails for other reasons too, since
     * the zip is not a whole release; only the messages matter here.
     *
     * @param array<string, string> $files
     */
    private function verify(array $files): string
    {
        $root = dirname(__DIR__, 2);
        $files += ['src/Version.php' => (string) file_get_contents($root . '/src/Version.php')];
        ReleaseFixture::write($this->dir . '/osf-php', $files);
        $zip = $this->dir . '/osf-php-v' . Version::STRING . '.zip';
        osf_zip_dir($this->dir, 'osf-php', $zip);

        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/verify-release.php') . ' '
                . escapeshellarg($zip) . ' 2>&1',
            $lines,
            $code
        );
        self::assertSame(1, $code);

        return implode("\n", $lines);
    }
}
