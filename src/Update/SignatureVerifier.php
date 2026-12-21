<?php

declare(strict_types=1);

namespace OpenSendForm\Update;

use RuntimeException;

/**
 * Checks that a release zip was signed by a trusted openSendForm release key.
 *
 * A signature file holds one base64 ed25519 detached signature over the exact
 * bytes of the zip. It proves who made the file, not that it is the newest or
 * the expected version: a caller that installs a zip must also check the
 * version inside it.
 *
 * Fails closed: anything malformed is simply not valid.
 */
final class SignatureVerifier
{
    private const KEY_BYTES = 32;
    private const SIGNATURE_BYTES = 64;

    /** @var list<string> Raw public keys. */
    private array $keys = [];

    private bool $native;

    /**
     * @param array<int, string> $trustedKeys Base64 public keys.
     * @param bool|null          $native      Use the sodium extension; null means
     *                                        when it is there. Otherwise the bundled
     *                                        paragonie/sodium_compat does the work.
     *
     * @throws RuntimeException when neither is available.
     */
    public function __construct(array $trustedKeys = ReleaseKeys::TRUSTED, ?bool $native = null)
    {
        // Not function_exists(): sodium_compat defines the same functions.
        $this->native = $native ?? extension_loaded('sodium');
        if (!$this->native && !class_exists(\ParagonIE_Sodium_Compat::class)) {
            throw new RuntimeException('Release signatures cannot be checked: the "sodium" PHP extension is off '
                . 'and the built-in fallback in "vendor" is missing.');
        }

        foreach ($trustedKeys as $key) {
            $raw = base64_decode($key, true);
            if ($raw !== false && strlen($raw) === self::KEY_BYTES) {
                $this->keys[] = $raw;
            }
        }
    }

    /**
     * Verify a zip against the signature file next to it.
     */
    public function verifyFile(string $zipPath, string $signaturePath): bool
    {
        $contents = is_file($zipPath) ? @file_get_contents($zipPath) : false;
        $signature = is_file($signaturePath) ? @file_get_contents($signaturePath) : false;

        return $contents !== false && $signature !== false && $this->verify($contents, $signature);
    }

    /**
     * @param string $contents  The signed bytes.
     * @param string $signature Base64 signature; surrounding whitespace is ignored.
     */
    public function verify(string $contents, string $signature): bool
    {
        $raw = base64_decode(trim($signature), true);
        if ($raw === false || strlen($raw) !== self::SIGNATURE_BYTES) {
            return false;
        }

        foreach ($this->keys as $key) {
            if ($this->native
                ? sodium_crypto_sign_verify_detached($raw, $contents, $key)
                : self::verifyWithoutExtension($raw, $contents, $key)) {
                return true;
            }
        }

        return false;
    }

    private static function verifyWithoutExtension(string $signature, string $contents, string $key): bool
    {
        try {
            return \ParagonIE_Sodium_Compat::crypto_sign_verify_detached($signature, $contents, $key);
        } catch (\SodiumException) {
            // The library throws for some malformed signatures and keys.
            return false;
        }
    }
}
