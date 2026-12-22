<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Install;

use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Install\ConfigWriter;
use OpenSendForm\Install\InstallerException;
use OpenSendForm\Install\InstallerService;
use OpenSendForm\Install\Paths;
use OpenSendForm\Tests\Support\FakeDbConnector;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Atomic writes when the target folder is reached through a symlink, as on a
 * host whose home directory is linked. The test makes its own symlink, so it
 * does not depend on how the system temp dir happens to be laid out.
 */
final class SymlinkedFolderTest extends TestCase
{
    private string $root;
    private string $real;
    private string $link;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/osf-symlink-' . bin2hex(random_bytes(6));
        $this->real = $this->root . '/real';
        $this->link = $this->root . '/link';
        mkdir($this->real . '/var', 0775, true);
        self::assertTrue(symlink($this->real, $this->link));
    }

    protected function tearDown(): void
    {
        @chmod($this->real . '/var', 0775);
        unlink($this->link);
        $this->removeTree($this->root);
    }

    private function removeTree(string $dir): void
    {
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }

    public function testConfigWriterWritesThroughASymlinkedFolder(): void
    {
        (new ConfigWriter($this->link . '/var/config.php'))->save(['SMTP_HOST' => 'mail.example.com']);

        $writer = new ConfigWriter($this->real . '/var/config.php');
        self::assertSame('mail.example.com', $writer->fileValue('SMTP_HOST'));
        self::assertSame(0600, fileperms($this->real . '/var/config.php') & 0777);
        self::assertSame([], glob($this->real . '/var/.osf-*'));
    }

    public function testInstallerCommitWritesThroughASymlinkedFolder(): void
    {
        $paths = Paths::underBase($this->link, dirname(__DIR__, 2) . '/migrations');
        $installer = $this->installer($paths);

        $installer->commit($installer->prepareDatabase(['db_driver' => 'sqlite']));

        $written = Paths::underBase($this->real, dirname(__DIR__, 2) . '/migrations');
        self::assertFileExists($written->configPath);
        self::assertFileExists($written->lockPath);
        self::assertSame([], glob($this->real . '/var/.osf-*'));
    }

    public function testConfigWriterRejectsATempFileOutsideTheFolder(): void
    {
        $path = $this->link . '/var/config.php';

        $this->assertStrayTempFileRejected(new ConfigWriter($path), $path, RuntimeException::class);
    }

    public function testInstallerRejectsATempFileOutsideTheFolder(): void
    {
        $paths = Paths::underBase($this->link, dirname(__DIR__, 2) . '/migrations');

        $this->assertStrayTempFileRejected($this->installer($paths), $paths->configPath, InstallerException::class);
    }

    /**
     * A folder with write but no search permission passes is_writable(), yet
     * nothing can be created in it, so tempnam falls back to the system temp dir.
     *
     * @param class-string<\Throwable> $expected
     */
    private function assertStrayTempFileRejected(object $writer, string $path, string $expected): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores folder permissions.');
        }

        $pattern = realpath(sys_get_temp_dir()) . '/.osf-*';
        $before = glob($pattern);
        chmod($this->real . '/var', 0600);

        try {
            (new ReflectionMethod($writer, 'atomicWrite'))->invoke($writer, $path, 'content');
            self::fail('Expected the stray temp file to be rejected.');
        } catch (RuntimeException $e) {
            self::assertInstanceOf($expected, $e);
            self::assertStringContainsString('Could not create a temporary file', $e->getMessage());
        }

        self::assertSame($before, glob($pattern), 'The stray temp file must be removed.');
    }

    private function installer(Paths $paths): InstallerService
    {
        $hasher = new PasswordHasher(PASSWORD_BCRYPT);

        return new InstallerService($paths, new FakeDbConnector(), $hasher, new RecoveryCodes($hasher));
    }
}
