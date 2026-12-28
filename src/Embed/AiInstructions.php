<?php

declare(strict_types=1);

namespace OpenSendForm\Embed;

use RuntimeException;

/**
 * What "Copy AI instructions" copies: the details of one form, its exact embed
 * code, and the general instructions for AI coding tools
 * (templates/embed/osf-integration.md, also published on opensendform.com).
 *
 * The text leaves the admin panel for an outside service, so it holds only what
 * the website shows anyway, plus the form's name and website addresses. It is built
 * from named values, never from the whole form: the recipient, the Turnstile keys
 * and all other settings stay out.
 */
final class AiInstructions
{
    /** The size limit of the general file, in bytes. */
    public const MAX_BYTES = 18432;

    /**
     * @param array<string, mixed> $form    A hydrated form (see FormRepository).
     * @param string               $baseUrl The installation's address.
     */
    public static function forForm(array $form, string $baseUrl): string
    {
        $settings = EmbedCode::settings($form);
        $turnstile = (string) ($form['turnstile_sitekey'] ?? '') !== ''
            && (string) ($form['turnstile_secret'] ?? '') !== '';
        $details = [
            'Form name' => self::line((string) $form['name']),
            'Form key (public)' => (string) $form['form_key'],
            'Address of the openSendForm installation' => rtrim($baseUrl, '/'),
            'Website addresses' => implode(', ', $form['allowed_origins']),
            'Turnstile' => $turnstile ? 'on' : 'off',
            'Allow submissions without JavaScript' => match (true) {
                $settings['nojs'] => 'on',
                (int) ($form['allow_nojs'] ?? 0) === 1 => 'on, but without effect while Turnstile is on',
                default => 'off',
            },
        ];
        if ($settings['contact'] !== '') {
            $details['Public contact email'] = $settings['contact'];
        }
        $details += [
            'Website owner' => $settings['owner'] === '' ? 'not set' : self::line($settings['owner']),
            'Privacy policy address' => $settings['privacy'] === '' ? 'not set' : self::line($settings['privacy']),
            'Consent tick box' => $settings['consent'] === '' ? 'off' : 'on',
        ];

        $text = "# This form\n\n"
            . "The details and the embed code of one form in openSendForm. General instructions follow below.\n\n";
        foreach ($details as $name => $value) {
            $text .= "- {$name}: {$value}\n";
        }

        // Four backticks, as the script contains backticks itself.
        return $text . "\nThe current embed code. Use it exactly as it is:\n\n"
            . "````html\n" . EmbedCode::forForm($form, $baseUrl) . "````\n\n"
            . self::general();
    }

    /** The general instructions, the same for every form. */
    public static function general(): string
    {
        $text = @file_get_contents(dirname(__DIR__, 2) . '/templates/embed/osf-integration.md');
        if ($text === false) {
            throw new RuntimeException('templates/embed/osf-integration.md is missing.');
        }

        return $text;
    }

    /** One line, so that a form's name cannot look like a part of the instructions. */
    private static function line(string $value): string
    {
        return trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/', ' ', $value));
    }
}
