<?php

declare(strict_types=1);

namespace OpenSendForm\Embed;

use OpenSendForm\Form\PrivacySettings;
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
 *
 * data-osf-load="focus": no request to the installation or Cloudflare before the
 * form is used. Opening a link in it, such as the privacy policy, does not count.
 * data-osf-turnstile: the starter makes room for the widget.
 *
 * Above the button is a notice about the visitor's details, as plain HTML, so that
 * the website can style and translate it and it needs no JavaScript. It must never
 * claim more than openSendForm does. The consent tick box is optional; the server
 * does not ask for it, as older code on a website has none.
 *
 * The code changes only with the form's settings (see settings()), the address,
 * or a new starter. It does not contain the app's version.
 */
final class EmbedCode
{
    /** The number in data-osf-embed. Raise it only when the format changes. */
    public const FORMAT = 2;

    /**
     * The form settings that the embed code depends on, as they affect it.
     *
     * @param array<string, mixed> $form A hydrated form (see FormRepository).
     * @return array{contact: string, nojs: bool, turnstile: bool, owner: string, privacy: string, consent: string}
     *         consent: the text of the tick box, empty for none.
     */
    public static function settings(array $form): array
    {
        $turnstile = (string) ($form['turnstile_sitekey'] ?? '') !== ''
            && (string) ($form['turnstile_secret'] ?? '') !== '';

        $privacy = PrivacySettings::ofForm($form);

        return [
            'contact'   => (string) ($form['contact_email'] ?? ''),
            'nojs'      => (int) ($form['allow_nojs'] ?? 0) === 1 && !$turnstile,
            'turnstile' => $turnstile,
            'owner'     => $privacy->owner,
            'privacy'   => $privacy->policyUrl,
            'consent'   => $privacy->consentText(),
        ];
    }

    /**
     * @param array<string, mixed> $form    A hydrated form (see FormRepository).
     * @param string               $baseUrl The installation's address.
     */
    public static function forForm(array $form, string $baseUrl): string
    {
        $settings = self::settings($form);

        return self::build(
            $baseUrl,
            (string) $form['form_key'],
            $settings['contact'],
            $settings['nojs'],
            $settings['turnstile'],
            $settings['owner'],
            $settings['privacy'],
            $settings['consent']
        );
    }

    public static function build(
        string $baseUrl,
        string $formKey,
        string $contactEmail = '',
        bool $allowNojs = false,
        bool $turnstile = false,
        string $owner = '',
        string $privacyUrl = '',
        string $consent = ''
    ): string {
        return self::formTag($baseUrl, $formKey, $contactEmail, $allowNojs, $turnstile) . "\n"
            . "  <label>Your email\n"
            . "    <input type=\"email\" name=\"email\" required>\n"
            . "  </label>\n"
            . "  <label>Message\n"
            . "    <textarea name=\"message\" required></textarea>\n"
            . "  </label>\n"
            . "  <input type=\"text\" name=\"_osf_hp\" style=\"display:none\" aria-hidden=\"true\" tabindex=\"-1\" autocomplete=\"off\">\n"
            . ($consent === '' ? '' : '  ' . self::consent($consent) . "\n")
            . '  ' . self::notice($owner, $privacyUrl) . "\n"
            . ($allowNojs ? '' : '  ' . self::NOTE . "\n")
            . '  ' . self::button($allowNojs) . "\n"
            . "</form>\n"
            . self::script() . "\n";
    }

    /** What happens to the visitor's details. */
    public static function notice(string $owner, string $privacyUrl): string
    {
        // A new tab, so that nobody loses what they typed.
        return '<p data-osf-notice>' . ($owner === '' ? 'We' : self::text($owner))
            . ' will use your details to respond to your message.'
            . ' Our form system normally deletes its copy once the message has been delivered.'
            . ($privacyUrl === '' ? '' : ' <a href="' . self::esc($privacyUrl) . '" target="_blank" rel="noopener">Privacy policy</a>')
            . '</p>';
    }

    /** The consent tick box: required, and never ticked in advance. */
    public static function consent(string $text): string
    {
        return '<label><input type="checkbox" name="consent" value="yes" required> ' . self::text($text) . '</label>';
    }

    /** The line for visitors without JavaScript. */
    public const NOTE = '<p data-osf-note>This form needs JavaScript.</p>';

    /** The opening form tag. */
    public static function formTag(
        string $baseUrl,
        string $formKey,
        string $contactEmail,
        bool $allowNojs,
        bool $turnstile
    ): string {
        $base = rtrim($baseUrl, '/');
        $native = $allowNojs
            ? ' action="' . self::esc($base . '/v1/form/' . $formKey . '/submit') . '" method="post" data-osf-nojs' . "\n     "
            : '';
        $contact = $contactEmail === '' ? '' : "\n      data-osf-contact=\"" . self::esc($contactEmail) . '"';

        return '<form' . $native . ' data-osf-key="' . self::esc($formKey) . '" data-osf-url="' . self::esc($base) . '"'
            . ' data-osf-embed="' . self::FORMAT . '" data-osf-load="focus"' . ($turnstile ? ' data-osf-turnstile' : '')
            . $contact . '>';
    }

    public static function button(bool $allowNojs): string
    {
        return '<button type="submit"' . ($allowNojs ? '' : ' disabled') . '>Send</button>';
    }

    public static function script(): string
    {
        return "<script>\n" . self::starter() . '</script>';
    }

    public static function starter(): string
    {
        $source = @file_get_contents(dirname(__DIR__, 2) . '/templates/embed/starter.js');
        if ($source === false) {
            throw new RuntimeException('templates/embed/starter.js is missing.');
        }

        return $source;
    }

    /** Text that an admin wrote. Braces and square brackets mean something to Astro, Vue, Hugo and WordPress. */
    private static function text(string $value): string
    {
        return strtr(self::esc($value), ['{' => '&#123;', '}' => '&#125;', '[' => '&#91;', ']' => '&#93;']);
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
