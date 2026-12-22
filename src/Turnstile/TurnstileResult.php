<?php

declare(strict_types=1);

namespace OpenSendForm\Turnstile;

/**
 * The outcome of verifying a Turnstile token with Cloudflare.
 *
 *  - VALID       Cloudflare positively confirmed the token.
 *  - INVALID     Cloudflare positively rejected the token — the one case
 *                that rejects a submission (400 turnstile_failed).
 *  - UNAVAILABLE the verify API was unreachable, timed out or returned
 *                malformed output. The pipeline FAILS OPEN on this: the
 *                submission proceeds and the other defences still apply.
 *  - SECRET_REJECTED Cloudflare does not accept the form's secret key.
 *  - CURL_MISSING    PHP has no curl extension, so nothing can be asked.
 *
 * The last two are configuration faults: no visitor can cause them and they do
 * not pass by themselves. They fail open too, but the admin is told.
 */
enum TurnstileResult
{
    case VALID;
    case INVALID;
    case UNAVAILABLE;
    case SECRET_REJECTED;
    case CURL_MISSING;

    /**
     * What is wrong with the set-up and what to do, for the admin; null when
     * this is not a configuration fault.
     */
    public function fault(): ?string
    {
        return match ($this) {
            self::SECRET_REJECTED => 'Cloudflare does not accept the secret key. Copy the secret key of this '
                . 'site from the Turnstile page in your Cloudflare account and save it on the form.',
            self::CURL_MISSING => 'The PHP "curl" extension is missing, so Cloudflare cannot be asked. Turn on '
                . '"curl" in your hosting control panel, or ask your host to.',
            default => null,
        };
    }
}
