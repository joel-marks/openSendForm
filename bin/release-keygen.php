#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * bin/release-keygen.php - create an ed25519 release-signing key pair.
 *
 * MAINTAINER tool, never shipped. The public key goes into
 * src/Update/ReleaseKeys.php (commit it); the secret key goes to
 * ~/osf-release-signing.key, mode 0600, outside the repository. The secret is
 * never printed. Store it as the repository secret OSF_RELEASE_SIGNING_KEY.
 */

require_once dirname(__DIR__) . '/src/Update/ReleaseKeys.php';

/**
 * @param array<int, string> $trusted Keys already trusted, kept after the new one.
 *
 * @throws RuntimeException when either file cannot be written.
 */
function osf_keygen(string $secretPath, string $keysFile, array $trusted): void
{
    $pair = sodium_crypto_sign_keypair();
    $public = base64_encode(sodium_crypto_sign_publickey($pair));
    $secret = base64_encode(sodium_crypto_sign_secretkey($pair));
    sodium_memzero($pair);

    // Mode "x" refuses to replace an existing key, and the umask means the file
    // is never readable by others, not even for a moment.
    $umask = umask(0077);
    $handle = @fopen($secretPath, 'x');
    umask($umask);
    if ($handle === false) {
        throw new RuntimeException("Cannot create {$secretPath}. If it already exists, move it away first.");
    }
    $written = fwrite($handle, $secret . "\n");
    $ok = $written === strlen($secret) + 1 && fclose($handle) && chmod($secretPath, 0600);
    sodium_memzero($secret);

    if ($ok) {
        $lines = '';
        foreach ([$public, ...$trusted] as $key) {
            $lines .= "        '{$key}',\n";
        }
        $source = (string) @file_get_contents($keysFile);
        $updated = preg_replace('/(const TRUSTED = \[\n).*?(    \];)/s', '${1}' . $lines . '${2}', $source, 1, $count);
        $ok = $count === 1 && @file_put_contents($keysFile, $updated) !== false;
    }
    if (!$ok) {
        // Half a key pair is useless; remove the file created above.
        @unlink($secretPath);
        throw new RuntimeException("Could not save the key pair (public key file: {$keysFile}).");
    }
}

function osf_keygen_main(): int
{
    $root = (string) realpath(dirname(__DIR__));
    $home = realpath((string) getenv('HOME'));
    if ((string) getenv('HOME') === '' || $home === false || str_starts_with($home . '/', $root . '/')) {
        fwrite(STDERR, "HOME must be a folder outside the repository.\n");
        return 1;
    }
    $secretPath = $home . '/osf-release-signing.key';

    try {
        osf_keygen($secretPath, $root . '/src/Update/ReleaseKeys.php', \OpenSendForm\Update\ReleaseKeys::TRUSTED);
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        return 1;
    }

    fwrite(STDOUT, "Public key added to src/Update/ReleaseKeys.php - commit it.\n");
    fwrite(STDOUT, "Secret key saved to {$secretPath} - back it up and never commit it.\n");
    fwrite(STDOUT, "Store its contents as the GitHub repository secret OSF_RELEASE_SIGNING_KEY.\n");

    return 0;
}

if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0])
    && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    exit(osf_keygen_main());
}
