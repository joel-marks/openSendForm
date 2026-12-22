<?php

declare(strict_types=1);

namespace OpenSendForm\Turnstile;

/*
 * Loaded with auto_prepend_file by CLI tests, so that it takes the place of the
 * real verifier and bin/osf never contacts Cloudflare. OSF_TEST_TURNSTILE names
 * the TurnstileResult case to answer.
 */
require_once dirname(__DIR__, 2) . '/src/Turnstile/TurnstileResult.php';
require_once dirname(__DIR__, 2) . '/src/Turnstile/TurnstileVerifierInterface.php';

final class CurlTurnstileVerifier implements TurnstileVerifierInterface
{
    public function verify(string $secret, string $token, string $remoteIp): TurnstileResult
    {
        return constant(TurnstileResult::class . '::' . getenv('OSF_TEST_TURNSTILE'));
    }
}
