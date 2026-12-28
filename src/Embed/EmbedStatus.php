<?php

declare(strict_types=1);

namespace OpenSendForm\Embed;

/**
 * Whether the embed code on the website is still the current one.
 *
 * openSendForm cannot see the website. It compares the current code with the code
 * that the admin last copied, of which it keeps a fingerprint, the settings
 * behind it and the installation's address at the time (forms.embed_copied).
 *
 * The admin panel may be opened at more than one address. The comparison uses the
 * address in the copied code, so another address is never a change; it is
 * reported separately, in $copiedUrl.
 */
final class EmbedStatus
{
    /** Nothing to say. */
    public const NONE = 'none';
    /** The settings changed: the website needs the new code. */
    public const CHANGED = 'changed';
    /** Same settings, but an upgrade brought newer code. The old code keeps working. */
    public const NEWER = 'newer';
    /** A form from before 0.6.0, and nobody has copied the code since. */
    public const LEGACY = 'legacy';

    /**
     * @param string $notice      One of the constants.
     * @param string $fingerprint Of the code that $parts and the comparison are about.
     * @param array<int, array{name: string, why: string, code: string}> $parts What to replace.
     * @param array<int, string> $removed   Lines to take out.
     * @param string             $copiedUrl The address in the copied code, if it is not the current one.
     */
    private function __construct(
        public readonly string $notice,
        public readonly string $fingerprint = '',
        public readonly array $parts = [],
        public readonly array $removed = [],
        public readonly string $copiedUrl = ''
    ) {
    }

    /**
     * @param array<string, mixed> $form    A hydrated form (see FormRepository).
     * @param string               $baseUrl The address the admin panel is open at.
     */
    public static function of(array $form, string $baseUrl): self
    {
        if ($baseUrl === '') {
            return new self(self::NONE);
        }
        $copied = self::copied($form);
        if ($copied === null) {
            return new self($form['embed_notice'] === 1 ? self::LEGACY : self::NONE);
        }

        $url = $copied['url'];
        $copiedUrl = $url === $baseUrl ? '' : $url;
        $fingerprint = self::fingerprint($form, $url);
        $settings = EmbedCode::settings($form);
        if ($settings === self::copiedSettings($form)) {
            $notice = $fingerprint === $copied['fingerprint'] ? self::NONE : self::NEWER;

            return new self($notice, $fingerprint, [], [], $copiedUrl);
        }

        $nojs = $settings['nojs'] !== $copied['nojs'];
        $why = array_filter([
            $settings['contact'] !== $copied['contact'] ? 'contact email' : '',
            $nojs ? 'sending without JavaScript' : '',
            $settings['turnstile'] !== $copied['turnstile'] ? 'Turnstile' : '',
        ]);
        $parts = $removed = [];
        if ($why !== []) {
            $parts[] = [
                'name' => 'The opening form tag',
                'why'  => implode(', ', $why),
                'code' => EmbedCode::formTag($url, (string) $form['form_key'], $settings['contact'], $settings['nojs'], $settings['turnstile']),
            ];
        }
        if ($settings['consent'] === '' && $copied['consent'] !== '') {
            $removed[] = EmbedCode::consent($copied['consent']);
        } elseif ($settings['consent'] !== $copied['consent']) {
            $parts[] = [
                'name' => 'The consent tick box, above the notice',
                'why'  => $copied['consent'] === '' ? 'new' : 'its text',
                'code' => EmbedCode::consent($settings['consent']),
            ];
        }
        $why = array_filter([
            $settings['owner'] !== $copied['owner'] ? 'website owner' : '',
            $settings['privacy'] !== $copied['privacy'] ? 'privacy policy address' : '',
        ]);
        if ($why !== []) {
            $parts[] = [
                'name' => 'The notice about personal details, above the button',
                'why'  => implode(', ', $why),
                'code' => EmbedCode::notice($settings['owner'], $settings['privacy']),
            ];
        }
        if ($nojs && $settings['nojs']) {
            $removed[] = EmbedCode::NOTE;
        } elseif ($nojs) {
            $parts[] = [
                'name' => 'A new line above the button',
                'why'  => 'sending without JavaScript',
                'code' => EmbedCode::NOTE,
            ];
        }
        if ($nojs) {
            $parts[] = [
                'name' => 'The button',
                'why'  => $settings['nojs'] ? 'without the word disabled' : 'with the word disabled',
                'code' => EmbedCode::button($settings['nojs']),
            ];
        }
        if ($copied['script'] !== self::hash(EmbedCode::script())) {
            $parts[] = ['name' => 'The script', 'why' => 'improved in an upgrade', 'code' => EmbedCode::script()];
        }

        return new self(self::CHANGED, $fingerprint, $parts, $removed, $copiedUrl);
    }

    /**
     * What to remember when the code with this fingerprint was copied: the code
     * for the current address, or for the address of the last copied code. Null
     * if it is neither, because the settings changed in the meantime.
     *
     * @param array<string, mixed> $form
     * @return array{fingerprint: string, url: string, contact: string, nojs: bool, turnstile: bool, owner: string, privacy: string, consent: string, script: string}|null
     */
    public static function recordFor(array $form, string $baseUrl, string $fingerprint): ?array
    {
        foreach ([$baseUrl, self::copied($form)['url'] ?? ''] as $url) {
            if ($url !== '' && hash_equals(self::fingerprint($form, $url), $fingerprint)) {
                return ['fingerprint' => $fingerprint, 'url' => $url]
                    + EmbedCode::settings($form)
                    + ['script' => self::hash(EmbedCode::script())];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $form */
    public static function fingerprint(array $form, string $baseUrl): string
    {
        return self::hash(EmbedCode::forForm($form, $baseUrl));
    }

    /**
     * The settings behind the last copied code, or null if none is recorded.
     *
     * @param array<string, mixed> $form
     * @return array{contact: string, nojs: bool, turnstile: bool, owner: string, privacy: string, consent: string}|null
     */
    public static function copiedSettings(array $form): ?array
    {
        $copied = self::copied($form);

        return $copied === null ? null : array_intersect_key($copied, EmbedCode::settings($form));
    }

    /**
     * @param array<string, mixed> $form
     * @return array{fingerprint: string, url: string, contact: string, nojs: bool, turnstile: bool, owner: string, privacy: string, consent: string, script: string}|null
     */
    private static function copied(array $form): ?array
    {
        $record = $form['embed_copied'] ?? null;
        if (!is_array($record) || !is_string($record['url'] ?? null) || $record['url'] === '') {
            return null;
        }

        return [
            'fingerprint' => (string) ($record['fingerprint'] ?? ''),
            'url'         => $record['url'],
            'contact'     => (string) ($record['contact'] ?? ''),
            'nojs'        => (bool) ($record['nojs'] ?? false),
            // Not recorded before format 2. That code works either way, so it is no change.
            'turnstile'   => (bool) ($record['turnstile'] ?? EmbedCode::settings($form)['turnstile']),
            // Not recorded before these existed: that code has no notice and no tick box.
            'owner'       => (string) ($record['owner'] ?? ''),
            'privacy'     => (string) ($record['privacy'] ?? ''),
            'consent'     => (string) ($record['consent'] ?? ''),
            'script'      => (string) ($record['script'] ?? ''),
        ];
    }

    private static function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
