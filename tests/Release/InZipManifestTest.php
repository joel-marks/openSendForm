<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Release;

use OpenSendForm\Tests\Support\ReleaseFixture;
use OpenSendForm\Update\SignatureVerifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The manifest the release build puts inside the zip, as the build writes it and
 * bin/verify-release.php checks it. Throwaway keys only.
 */
final class InZipManifestTest extends TestCase
{
    private ReleaseFixture $fixture;
    private string $tree;
    private string $secret;
    private SignatureVerifier $verifier;

    public static function setUpBeforeClass(): void
    {
        ob_start(); // the scripts' shebang lines
        require_once dirname(__DIR__, 2) . '/bin/build-release.php';
        require_once dirname(__DIR__, 2) . '/bin/verify-release.php';
        ob_end_clean();
    }

    protected function setUp(): void
    {
        $this->fixture = new ReleaseFixture();
        $this->tree = $this->fixture->base . '/tree';
        ReleaseFixture::write($this->tree, ReleaseFixture::releaseFiles('2.0.0'));
        $pair = sodium_crypto_sign_keypair();
        $this->secret = base64_encode(sodium_crypto_sign_secretkey($pair));
        $this->verifier = new SignatureVerifier([base64_encode(sodium_crypto_sign_publickey($pair))]);
    }

    protected function tearDown(): void
    {
        $this->fixture->destroy();
    }

    public function testASignedManifestCoversEveryFile(): void
    {
        self::assertTrue(osf_build_manifest($this->tree, '2.0.0', $this->secret . "\n"));

        $manifest = json_decode((string) file_get_contents($this->tree . '/MANIFEST.json'), true);
        self::assertSame('2.0.0', $manifest['version']);
        self::assertSame(hash_file('sha256', $this->tree . '/bin/osf'), $manifest['files']['bin/osf']);
        self::assertArrayHasKey('var/.htaccess', $manifest['files']);
        self::assertArrayNotHasKey('MANIFEST.json', $manifest['files']);
        self::assertSame([], osf_verify_manifest($this->tree, '2.0.0', true, $this->verifier));
    }

    public function testAnUnsignedManifestOnlyFailsWhenASignatureIsRequired(): void
    {
        self::assertFalse(osf_build_manifest($this->tree, '2.0.0', ''));
        self::assertFileDoesNotExist($this->tree . '/MANIFEST.json.sig');

        self::assertSame([], osf_verify_manifest($this->tree, '2.0.0', false, $this->verifier));
        self::assertStringContainsString(
            'signature required',
            implode(' ', osf_verify_manifest($this->tree, '2.0.0', true, $this->verifier))
        );
    }

    public function testEveryKindOfMismatchIsReported(): void
    {
        self::assertSame(['MANIFEST.json is missing'], osf_verify_manifest($this->tree, '2.0.0', false, $this->verifier));

        osf_build_manifest($this->tree, '2.0.0', $this->secret);
        file_put_contents($this->tree . '/bin/osf', 'changed');
        file_put_contents($this->tree . '/extra.php', 'extra');
        unlink($this->tree . '/INSTALL.txt');

        $problems = osf_verify_manifest($this->tree, '2.0.1', true, new SignatureVerifier([]));
        $text = implode("\n", $problems);
        self::assertCount(5, $problems);
        foreach (['not a valid signature', '!= source version', 'changed file: bin/osf', 'extra file: extra.php', 'missing file: INSTALL.txt'] as $expected) {
            self::assertStringContainsString($expected, $text);
        }
    }

    public function testABrokenKeyStopsTheBuildInsteadOfShippingUnsigned(): void
    {
        $this->expectException(RuntimeException::class);
        osf_build_manifest($this->tree, '2.0.0', 'nonsense');
    }
}
