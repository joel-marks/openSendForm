<?php

declare(strict_types=1);

namespace OpenSendForm\Turnstile;

use InvalidArgumentException;
use OpenSendForm\Form\FormRepository;

/**
 * Saves a form's Turnstile keys, after asking Cloudflare about a new secret.
 * The admin panel and the command line both save through here.
 */
final class TurnstileKeys
{
    /** No real token: Cloudflare judges the secret first, whatever the token. */
    private const TOKEN = 'osf-secret-check';

    public const NOT_CHECKED = 'Cloudflare could not be reached, so the Turnstile secret key was saved but could '
        . 'not be checked. If it is wrong, the dashboard warns you after the first submission.';

    public function __construct(
        private TurnstileVerifierInterface $verifier,
        private TurnstileFaults $faults,
        private FormRepository $forms
    ) {
    }

    /**
     * Ask Cloudflare about a secret that is about to be saved.
     *
     * @return bool False when Cloudflare could not be reached.
     *
     * @throws InvalidArgumentException when Turnstile could not work with it.
     */
    public function check(string $secret): bool
    {
        $result = $this->verifier->verify($secret, self::TOKEN, '');

        return match ($result) {
            TurnstileResult::SECRET_REJECTED => throw new InvalidArgumentException(
                'Cloudflare does not accept this Turnstile secret key, so nothing was saved. Copy the secret key '
                . '(not the site key) from the Turnstile page in your Cloudflare account and try again.'
            ),
            TurnstileResult::CURL_MISSING => throw new InvalidArgumentException(
                'Turnstile cannot be turned on: the PHP "curl" extension is missing, so Cloudflare cannot be '
                . 'asked. Turn on "curl" in your hosting control panel, or ask your host to, and try again.'
            ),
            default => $result !== TurnstileResult::UNAVAILABLE,
        };
    }

    /**
     * Save a pair that check() has passed, or the unchanged one. An unchanged
     * pair with a known fault is asked about again, so that saving the form shows
     * at once whether the fault is fixed.
     *
     * @return bool False when there is no such form.
     */
    public function save(int $formId, ?string $sitekey, ?string $secret): bool
    {
        $before = $this->forms->findById($formId)['turnstile_secret'] ?? null;
        $saved = $this->forms->setTurnstile($formId, $sitekey, $secret);

        if ($secret === null || $secret !== $before) {
            $this->faults->clear($formId);
        } elseif ($this->faults->current($formId) !== null) {
            $this->faults->record($formId, $this->verifier->verify($secret, self::TOKEN, ''));
        }

        return $saved;
    }
}
