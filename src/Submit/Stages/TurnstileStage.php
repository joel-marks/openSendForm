<?php

declare(strict_types=1);

namespace OpenSendForm\Submit\Stages;

use OpenSendForm\Security\MonitorStamp;
use OpenSendForm\Submit\Stage;
use OpenSendForm\Submit\SubmitContext;
use OpenSendForm\Submit\SubmitOutcome;
use OpenSendForm\Turnstile\TurnstileFaults;
use OpenSendForm\Turnstile\TurnstileResult;
use OpenSendForm\Turnstile\TurnstileVerifierInterface;
use Throwable;

/**
 * Stage (g'): optional Cloudflare Turnstile check, between the submit-token
 * stage and email validation.
 *
 * Turnstile is enabled per form: only when the looked-up form carries BOTH a
 * sitekey and a secret. When it does not, this stage returns instantly
 * (no verify call is made). When it does:
 *  - a missing client token (reserved field _osf_cf) is an honest
 *    400 turnstile_required;
 *  - a token Cloudflare positively rejects is an honest 400 turnstile_failed
 *    (the embed JS re-renders the widget);
 *  - a VALID token, or an UNAVAILABLE verify call (unreachable/timeout/
 *    malformed), lets the submission proceed — the fail-open policy, since
 *    the other defences remain in force. So does a configuration fault (a
 *    refused secret, no curl), but that one is recorded for the admin.
 *
 * The one exception is the server's own canary, which cannot solve a challenge: a
 * valid monitor stamp skips this stage (and only this one) and marks the
 * submission synthetic. Any other stamp is ignored.
 */
final class TurnstileStage implements Stage
{
    private TurnstileVerifierInterface $verifier;

    public function __construct(TurnstileVerifierInterface $verifier, private ?MonitorStamp $stamps = null, private ?TurnstileFaults $faults = null)
    {
        $this->verifier = $verifier;
    }

    public function process(SubmitContext $context): ?SubmitOutcome
    {
        $form = $context->form ?? [];
        if ($this->stamps?->consume($context->monitorStamp, (string) ($form['form_key'] ?? ''))) {
            $context->monitorStamped = true;

            return null;
        }

        $sitekey = (string) ($form['turnstile_sitekey'] ?? '');
        $secret = (string) ($form['turnstile_secret'] ?? '');

        // Disabled unless the form has BOTH a sitekey and a secret. Skip
        // instantly — no network call.
        if ($sitekey === '' || $secret === '') {
            return null;
        }

        $token = $context->turnstileToken;
        if ($token === null || $token === '') {
            return SubmitOutcome::error(400, 'turnstile_required', 'The Turnstile challenge response is missing.');
        }

        $result = $this->verifier->verify($secret, $token, $context->remoteIp);

        try {
            $this->faults?->record((int) ($form['id'] ?? 0), $result);
        } catch (Throwable) {
            // Bookkeeping only: it must never cost a submission.
        }

        if ($result === TurnstileResult::INVALID) {
            return SubmitOutcome::error(400, 'turnstile_failed', 'The Turnstile challenge could not be verified. Please try again.');
        }

        // Anything else proceeds (fail open unless VALID). Only a
        // positive answer counts as a passed spam check.
        $context->turnstileVerified = $result === TurnstileResult::VALID;

        return null;
    }
}
