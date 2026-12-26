<?php

declare(strict_types=1);

namespace OpenSendForm\Embed;

use OpenSendForm\Version;
use RuntimeException;

/**
 * The embed code a site owner pastes into a page: a plain HTML form and the
 * inline starter script (templates/embed/starter.js), which loads osf.js.
 *
 * The form has no action, so it can never take a visitor away from the website,
 * and its button is off until the starter turns it on. A form that allows
 * submissions without JavaScript keeps its action and a working button, and is
 * marked with data-osf-nojs - unless it uses Turnstile, which cannot work
 * without JavaScript, so it gets the default code.
 */
final class EmbedCode
{
    /**
     * @param array<string, mixed> $form    A hydrated form (see FormRepository).
     * @param string               $baseUrl The installation's address.
     */
    public static function forForm(array $form, string $baseUrl): string
    {
        $turnstile = (string) ($form['turnstile_sitekey'] ?? '') !== ''
            && (string) ($form['turnstile_secret'] ?? '') !== '';

        return self::build(
            $baseUrl,
            (string) $form['form_key'],
            (string) ($form['contact_email'] ?? ''),
            (int) ($form['allow_nojs'] ?? 0) === 1 && !$turnstile
        );
    }

    public static function build(
        string $baseUrl,
        string $formKey,
        string $contactEmail = '',
        bool $allowNojs = false,
        string $version = Version::STRING
    ): string {
        $base = rtrim($baseUrl, '/');
        $native = $allowNojs
            ? ' action="' . self::esc($base . '/v1/form/' . $formKey . '/submit') . '" method="post" data-osf-nojs' . "\n     "
            : '';
        $contact = $contactEmail === '' ? '' : "\n      data-osf-contact=\"" . self::esc($contactEmail) . '"';
        $note = $allowNojs ? '' : "  <p data-osf-note>This form needs JavaScript.</p>\n";
        $off = $allowNojs ? '' : ' disabled';

        return '<form' . $native . ' data-osf-key="' . self::esc($formKey) . '" data-osf-url="' . self::esc($base) . '"'
            . ' data-osf-v="' . self::esc($version) . '"' . $contact . ">\n"
            . "  <label>Your email\n"
            . "    <input type=\"email\" name=\"email\" required>\n"
            . "  </label>\n"
            . "  <label>Message\n"
            . "    <textarea name=\"message\" required></textarea>\n"
            . "  </label>\n"
            . "  <input type=\"text\" name=\"_osf_hp\" style=\"display:none\" aria-hidden=\"true\" tabindex=\"-1\" autocomplete=\"off\">\n"
            . $note
            . "  <button type=\"submit\"{$off}>Send</button>\n"
            . "</form>\n"
            . "<script>\n" . self::starter() . "</script>\n";
    }

    public static function starter(): string
    {
        $source = @file_get_contents(dirname(__DIR__, 2) . '/templates/embed/starter.js');
        if ($source === false) {
            throw new RuntimeException('templates/embed/starter.js is missing.');
        }

        return $source;
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
