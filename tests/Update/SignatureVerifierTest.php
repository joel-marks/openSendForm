<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Update;

use OpenSendForm\Update\ReleaseKeys;
use OpenSendForm\Update\SignatureVerifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Release signing end to end with throwaway keys: keygen, sign and verify,
 * including the ways a signature must be refused.
 */
final class SignatureVerifierTest extends TestCase
{
    private string $dir;
    private string $zip;
    private string $secret;
    private string $public;

    public static function setUpBeforeClass(): void
    {
        $bin = dirname(__DIR__, 2) . '/bin';
        // Guarded entry points: requiring these only defines functions. The
        // scripts' shebang lines would be echoed, so swallow that output.
        ob_start();
        require_once $bin . '/release-keygen.php';
        require_once $bin . '/sign-release.php';
        require_once $bin . '/verify-release.php';
        ob_end_clean();
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/osf_sig_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->zip = $this->dir . '/release.zip';
        file_put_contents($this->zip, random_bytes(2048));
        [$this->public, $this->secret] = $this->keyPair();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testASignedZipVerifies(): void
    {
        $sig = osf_sign_file($this->zip, $this->secret . "\n");

        self::assertSame($this->zip . '.sig', $sig);
        self::assertTrue((new SignatureVerifier([$this->public]))->verifyFile($this->zip, $sig));
    }

    public function testAnyTrustedKeyIsEnoughDuringARotation(): void
    {
        $sig = osf_sign_file($this->zip, $this->secret);

        self::assertTrue((new SignatureVerifier([$this->keyPair()[0], $this->public]))->verifyFile($this->zip, $sig));
    }

    public function testATamperedZipIsRefused(): void
    {
        $sig = osf_sign_file($this->zip, $this->secret);
        file_put_contents($this->zip, 'x', FILE_APPEND);

        self::assertFalse((new SignatureVerifier([$this->public]))->verifyFile($this->zip, $sig));
    }

    public function testTheWrongKeyIsRefused(): void
    {
        $sig = osf_sign_file($this->zip, $this->secret);

        self::assertFalse((new SignatureVerifier([$this->keyPair()[0]]))->verifyFile($this->zip, $sig));
        self::assertFalse((new SignatureVerifier([]))->verifyFile($this->zip, $sig));
        self::assertFalse((new SignatureVerifier(['not a key', '']))->verifyFile($this->zip, $sig));
    }

    /**
     * @dataProvider malformedSignatures
     */
    public function testAMalformedSignatureIsRefusedWithoutAnError(string $signature): void
    {
        self::assertFalse((new SignatureVerifier([$this->public]))->verify('contents', $signature));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedSignatures(): array
    {
        return [
            'empty'       => [''],
            'not base64'  => ['!!! not base64 !!!'],
            'too short'   => [base64_encode('short')],
            'too long'    => [base64_encode(str_repeat('a', 65))],
            'right shape' => [base64_encode(str_repeat('a', 64))],
        ];
    }

    /**
     * @dataProvider implementations
     */
    public function testTheExtensionAndTheFallbackAgree(bool $native): void
    {
        [$otherPublic] = $this->keyPair();
        $signature = osf_sign_bytes('contents', $this->secret);
        $malformed = base64_encode(str_repeat("\xff", 64));
        // Otherwise the library would hand the work to the extension.
        \ParagonIE_Sodium_Compat::$disableFallbackForUnitTests = !$native;

        try {
            $verifier = new SignatureVerifier([$otherPublic, $this->public], $native);
            self::assertTrue($verifier->verify('contents', $signature));
            self::assertFalse($verifier->verify('contents!', $signature));
            self::assertFalse($verifier->verify('contents', $malformed));
            self::assertFalse($verifier->verify('contents', 'short'));
            self::assertFalse((new SignatureVerifier([$otherPublic], $native))->verify('contents', $signature));

            osf_sign_file($this->zip, $this->secret);
            self::assertNull(osf_verify_signature($this->zip, true, $verifier));
        } finally {
            \ParagonIE_Sodium_Compat::$disableFallbackForUnitTests = false;
        }
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function implementations(): array
    {
        return ['sodium extension' => [true], 'sodium_compat' => [false]];
    }

    public function testMissingFilesAreRefused(): void
    {
        $verifier = new SignatureVerifier([$this->public]);

        self::assertFalse($verifier->verifyFile($this->zip, $this->zip . '.sig'));
        self::assertFalse($verifier->verifyFile($this->dir . '/none.zip', $this->zip));
    }

    public function testSigningRefusesAMissingOrMalformedKey(): void
    {
        foreach (['', 'nonsense', base64_encode('short')] as $key) {
            try {
                osf_sign_file($this->zip, $key);
                self::fail('Expected a refusal.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('OSF_RELEASE_SIGNING_KEY', $e->getMessage());
            }
        }
        self::assertFileDoesNotExist($this->zip . '.sig');
    }

    public function testVerifyScriptChecksAPresentSignatureAndCanRequireOne(): void
    {
        $verifier = new SignatureVerifier([$this->public]);

        self::assertNull(osf_verify_signature($this->zip, false, $verifier));
        self::assertStringContainsString('required', (string) osf_verify_signature($this->zip, true, $verifier));

        osf_sign_file($this->zip, $this->secret);
        self::assertNull(osf_verify_signature($this->zip, true, $verifier));

        file_put_contents($this->zip, 'x', FILE_APPEND);
        self::assertStringContainsString('not a valid', (string) osf_verify_signature($this->zip, false, $verifier));
    }

    public function testKeygenWritesAPrivateSecretAndKeepsOldPublicKeys(): void
    {
        $secretPath = $this->dir . '/signing.key';
        $keysFile = $this->dir . '/ReleaseKeys.php';
        copy(dirname(__DIR__, 2) . '/src/Update/ReleaseKeys.php', $keysFile);

        $this->expectOutputString('');
        osf_keygen($secretPath, $keysFile, [$this->public]);

        self::assertSame(0600, fileperms($secretPath) & 0777);
        $secret = (string) file_get_contents($secretPath);
        $source = (string) file_get_contents($keysFile);
        self::assertStringNotContainsString(trim($secret), $source);
        preg_match_all("/^        '([^']+)',$/m", $source, $m);
        self::assertCount(2, $m[1]);
        self::assertSame($this->public, $m[1][1]);

        $sig = osf_sign_file($this->zip, $secret);
        self::assertTrue((new SignatureVerifier([$m[1][0]]))->verifyFile($this->zip, $sig));
    }

    public function testKeygenNeverReplacesAnExistingSecret(): void
    {
        $secretPath = $this->dir . '/signing.key';
        file_put_contents($secretPath, 'precious');

        try {
            osf_keygen($secretPath, $this->dir . '/unused.php', []);
            self::fail('Expected a refusal.');
        } catch (RuntimeException $e) {
            self::assertSame('precious', file_get_contents($secretPath));
        }
    }

    public function testTheShippedKeysAreWellFormed(): void
    {
        self::assertNotEmpty(ReleaseKeys::TRUSTED);
        foreach (ReleaseKeys::TRUSTED as $key) {
            self::assertSame(SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, strlen((string) base64_decode($key, true)));
        }
    }

    /**
     * @return array{string, string} Base64 public and secret key.
     */
    private function keyPair(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [
            base64_encode(sodium_crypto_sign_publickey($pair)),
            base64_encode(sodium_crypto_sign_secretkey($pair)),
        ];
    }
}
