#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * bin/sign-release.php [zip] - sign a release zip.
 *
 * Runs in CI or the dev container, never shipped. Reads the base64 ed25519
 * secret key from the environment variable OSF_RELEASE_SIGNING_KEY and writes
 * <zip>.sig, a base64 detached signature. The key is never printed. The default
 * zip is dist/osf-php-v{VERSION}.zip.
 */

require_once __DIR__ . '/release_lib.php';

/**
 * @throws RuntimeException when the key or the zip is unusable.
 *
 * @return string The path of the signature file.
 */
function osf_sign_file(string $zipPath, string $secretBase64): string
{
    $secret = base64_decode(trim($secretBase64), true);
    if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        throw new RuntimeException('OSF_RELEASE_SIGNING_KEY is missing or is not a base64 ed25519 secret key.');
    }

    $contents = is_file($zipPath) ? @file_get_contents($zipPath) : false;
    if ($contents === false) {
        throw new RuntimeException("Cannot read zip: {$zipPath}");
    }

    $signature = base64_encode(sodium_crypto_sign_detached($contents, $secret));
    sodium_memzero($secret);
    if (@file_put_contents($zipPath . '.sig', $signature . "\n") === false) {
        throw new RuntimeException("Cannot write {$zipPath}.sig");
    }

    return $zipPath . '.sig';
}

/**
 * @param array<int, string> $argv
 */
function osf_sign_main(array $argv): int
{
    $root = dirname(__DIR__);

    try {
        $zip = $argv[1] ?? $root . '/dist/osf-php-v' . osf_release_version($root . '/src/Version.php') . '.zip';
        $sig = osf_sign_file($zip, (string) getenv('OSF_RELEASE_SIGNING_KEY'));
    } catch (RuntimeException $e) {
        fwrite(STDERR, 'Signing failed: ' . $e->getMessage() . "\n");
        return 1;
    }

    fwrite(STDOUT, "Signed: {$sig}\n");

    return 0;
}

if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0])
    && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    exit(osf_sign_main($_SERVER['argv']));
}
