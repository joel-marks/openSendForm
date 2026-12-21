<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Update;

use OpenSendForm\Tests\Support\ReleaseFixture;
use OpenSendForm\Update\UpgradeException;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Which zips are refused, and that a refused one leaves nothing behind.
 */
final class ReleasePackageTest extends TestCase
{
    private ReleaseFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new ReleaseFixture();
    }

    protected function tearDown(): void
    {
        $this->fixture->destroy();
    }

    public function testAGoodReleaseIsUnpackedWithTheRightModes(): void
    {
        $upgrader = $this->fixture->upgrader();
        $staged = $upgrader->stage($this->fixture->zip('1.1.0', [
            'migrations/900_more.sql' => 'CREATE TABLE more (id INTEGER);',
        ]));

        self::assertSame('1.1.0', $staged['version']);
        self::assertSame(1, $staged['pending_migrations']);
        self::assertSame($staged, $upgrader->staged());

        $root = $this->fixture->app . '/var/upgrade/staged/osf-php';
        self::assertSame(0755, fileperms($root . '/bin/osf') & 0777);
        self::assertSame(0644, fileperms($root . '/public/index.php') & 0777);
        self::assertSame(0755, fileperms($root . '/src/Deep') & 0777);
        self::assertStringContainsString('denied', (string) file_get_contents($this->fixture->app . '/var/upgrade/.htaccess'));
    }

    /**
     * @dataProvider hostileZips
     *
     * @param \Closure(ReleaseFixture): string $build
     */
    public function testAHostileOrWrongZipIsRefused(\Closure $build, string $reason): void
    {
        $before = $this->fixture->code();
        $upgrader = $this->fixture->upgrader();

        try {
            $upgrader->stage($build($this->fixture));
            self::fail('Expected a refusal.');
        } catch (UpgradeException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
        }

        self::assertNull($upgrader->staged());
        self::assertDirectoryDoesNotExist($this->fixture->app . '/var/upgrade/staged');
        self::assertFileDoesNotExist($this->fixture->app . '/var/upgrade/evil.php');
        self::assertFileDoesNotExist($this->fixture->app . '/evil.php');
        self::assertSame($before, $this->fixture->code());
    }

    /**
     * @return array<string, array{\Closure(ReleaseFixture): string, string}>
     */
    public static function hostileZips(): array
    {
        $adding = static fn (string $name): \Closure => static fn (ReleaseFixture $f): string => $f->zip(
            '1.1.0',
            [],
            static function (ZipArchive $zip) use ($name): void {
                $zip->addFromString($name, '<?php evil();');
            }
        );

        return [
            'traversal'         => [$adding('osf-php/../../evil.php'), 'unsafe file path'],
            'absolute path'     => [$adding('/tmp/evil.php'), 'unsafe file path'],
            'windows path'      => [$adding('osf-php\\..\\evil.php'), 'unsafe file path'],
            'drive letter'      => [$adding('C:/evil.php'), 'unsafe file path'],
            'second top folder' => [$adding('other/evil.php'), 'not an openSendForm release'],
            'extra file'        => [$adding('osf-php/public/evil.php'), 'not part of the release'],
            'symlink'           => [static fn (ReleaseFixture $f): string => $f->zip('1.1.0', [], static function (ZipArchive $zip): void {
                $zip->setExternalAttributesName('osf-php/src/Deep/Thing.php', ZipArchive::OPSYS_UNIX, 0120777 << 16);
            }), 'link or special file'],
            'missing file'      => [static fn (ReleaseFixture $f): string => $f->zip('1.1.0', [], static function (ZipArchive $zip): void {
                $zip->deleteName('osf-php/src/Deep/Thing.php');
            }), 'incomplete'],
            'tampered file'     => [static fn (ReleaseFixture $f): string => $f->zip('1.1.0', [], static function (ZipArchive $zip): void {
                $zip->addFromString('osf-php/public/index.php', '<?php evil();');
            }), 'damaged or has been changed'],
            'tampered manifest' => [static fn (ReleaseFixture $f): string => $f->zip('1.1.0', [], static function (ZipArchive $zip): void {
                $zip->addFromString('osf-php/MANIFEST.json', (string) $zip->getFromName('osf-php/MANIFEST.json') . ' ');
            }), 'signature'],
            'unsigned'          => [static fn (ReleaseFixture $f): string => $f->zip('1.1.0', [], null, false), 'not signed'],
            'no manifest'       => [static fn (ReleaseFixture $f): string => $f->zip('1.1.0', [], static function (ZipArchive $zip): void {
                $zip->deleteName('osf-php/MANIFEST.json');
            }), 'not signed'],
            'wrong key'         => [static fn (ReleaseFixture $f): string => $f->zip(
                '1.1.0',
                [],
                null,
                true,
                sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())
            ), 'signature'],
            'same version'      => [static fn (ReleaseFixture $f): string => $f->zip('1.0.0'), 'already installed'],
            'downgrade'         => [static fn (ReleaseFixture $f): string => $f->zip('0.9.0'), 'older than the installed version'],
            'version mismatch'  => [static fn (ReleaseFixture $f): string => $f->zip('1.1.0', [
                'src/Version.php' => "<?php final class Version { public const STRING = '0.5.0'; }",
            ]), 'not an openSendForm release'],
            'no version file'   => [static fn (ReleaseFixture $f): string => $f->zip('1.1.0', ['src/Version.php' => null]), 'not an openSendForm release'],
            'needs newer PHP'   => [static fn (ReleaseFixture $f): string => $f->zip('1.1.0', [
                'composer.json' => '{"require": {"php": ">=99.0"}}',
            ]), 'needs PHP 99.0'],
            'not a zip'         => [static function (ReleaseFixture $f): string {
                file_put_contents($f->base . '/fake.zip', 'hello');

                return $f->base . '/fake.zip';
            }, 'could not be opened as a zip'],
        ];
    }

    /**
     * @dataProvider sourceArchives
     */
    public function testGithubsSourceArchiveIsNamedAsSuch(string $folder, string $file): void
    {
        $path = $this->fixture->base . '/source.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addEmptyDir($folder);
        foreach (['.github/workflows/ci.yml', 'composer.json', 'public/assets/vendor/qrcode.js', 'src/Version.php'] as $name) {
            $zip->addFromString($folder . '/' . $name, 'x');
        }
        $zip->close();

        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage(
            "This is GitHub's 'Source code' download, not the release. Download {$file} instead."
        );
        $this->fixture->upgrader()->stage($path);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function sourceArchives(): array
    {
        return [
            'tag'            => ['openSendForm-1.1.0', 'osf-php-v1.1.0.zip'],
            'branch'         => ['openSendForm-main', 'osf-php-vX.Y.Z.zip'],
            'not an upgrade' => ['openSendForm-1.0.0', 'osf-php-vX.Y.Z.zip'],
        ];
    }

    public function testSomeOtherZipIsNotCalledASourceArchive(): void
    {
        $path = $this->fixture->base . '/photos.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('photos-1.1.0/cat.jpg', 'x');
        $zip->close();

        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage('not an openSendForm release');
        $this->fixture->upgrader()->stage($path);
    }

    public function testAFileChangedAfterTheCheckStopsTheStart(): void
    {
        $upgrader = $this->fixture->upgrader();
        $upgrader->stage($this->fixture->zip('1.1.0'));
        file_put_contents($this->fixture->app . '/var/upgrade/staged/osf-php/src/evil.php', '<?php');

        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage('damaged');
        $upgrader->start();
    }
}
