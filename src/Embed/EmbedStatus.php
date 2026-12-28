<?php

declare(strict_types=1);

namespace OpenSendForm\Embed;

/**
 * Whether the embed code on the website is still the current one.
 *
 * openSendForm cannot see the website. It compares the current code with the code
 * that the admin first copied, or last marked as done, of which it keeps a
 * fingerprint, the settings behind it and the installation's address at the time
 * (forms.embed_copied). That is also enough to show the old lines.
 *
 * The admin panel may be opened at more than one address. The comparison uses the
 * address in the recorded code, so another address is never a change; it is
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
    /** A form from before 0.6.0, and nobody has marked the code as done since. */
    public const LEGACY = 'legacy';

    /**
     * @param string $notice      One of the constants.
     * @param string $fingerprint Of the current code, for the address that the website uses.
     * @param array<int, array{name: string, old: ?string, new: ?string, script: bool}> $changes
     *        Between the recorded code and the current one, in the order of the code. Without
     *        old it is a new line; without new, one to remove. Empty when nothing is recorded.
     * @param string $copiedUrl   The address in the recorded code, if it is not the current one.
     */
    private function __construct(
        public readonly string $notice,
        public readonly string $fingerprint = '',
        public readonly array $changes = [],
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
            $notice = $form['embed_notice'] === 1 ? self::LEGACY : self::NONE;

            return new self($notice, self::fingerprint($form, $baseUrl));
        }

        $url = $copied['url'];
        $fingerprint = self::fingerprint($form, $url);
        $notice = match (true) {
            EmbedCode::settings($form) !== self::copiedSettings($form) => self::CHANGED,
            $fingerprint !== $copied['fingerprint']                    => self::NEWER,
            default                                                    => self::NONE,
        };

        return new self(
            $notice,
            $fingerprint,
            $notice === self::NONE ? [] : self::changes($copied, $form),
            $url === $baseUrl ? '' : $url
        );
    }

    /**
     * @param array<string, mixed> $copied From copied().
     * @param array<string, mixed> $form
     *
     * @return array<int, array{name: string, old: ?string, new: ?string, script: bool}>
     */
    private static function changes(array $copied, array $form): array
    {
        $now = EmbedCode::settings($form);
        $consent = static fn (string $text): ?string => $text === '' ? null : EmbedCode::consent($text);
        $script = EmbedCode::script();
        $lines = [
            [
                'The opening form tag',
                self::oldFormTag($copied, (string) $form['form_key']),
                EmbedCode::formTag($copied['url'], (string) $form['form_key'], $now['nojs'], $now['turnstile']),
            ],
            ['The consent tick box, above the notice', $consent($copied['consent']), $consent($now['consent'])],
            [
                'The notice about personal details, above the button',
                $copied['notice'] ? self::oldNotice($copied) : null,
                EmbedCode::notice($now['owner'], $now['privacy']),
            ],
            [
                'The line for visitors without JavaScript, above the button',
                $copied['nojs'] ? null : EmbedCode::NOTE,
                $now['nojs'] ? null : EmbedCode::NOTE,
            ],
            ['The button', EmbedCode::button($copied['nojs']), EmbedCode::button($now['nojs'])],
        ];

        $changes = [];
        foreach ($lines as [$name, $old, $new]) {
            if ($old !== $new) {
                $changes[] = ['name' => $name, 'old' => $old, 'new' => $new, 'script' => false];
            }
        }
        if ($copied['script'] !== self::hash($script)) {
            $changes[] = ['name' => 'The script', 'old' => null, 'new' => $script, 'script' => true];
        }

        return $changes;
    }

    /**
     * The opening form tag as the version of that time made it. Up to 0.9 it had
     * format 1, up to 0.11 format 2, and up to 0.10 it could have the public contact email.
     *
     * @param array<string, mixed> $copied From copied().
     */
    private static function oldFormTag(array $copied, string $formKey): string
    {
        $tag = EmbedCode::formTag($copied['url'], $formKey, $copied['nojs'], $copied['format'] > 1 && $copied['turnstile']);
        $format = ' data-osf-embed="' . $copied['format'] . '"';
        $tag = str_replace(
            ' data-osf-embed="' . EmbedCode::FORMAT . '" data-osf-load="focus"',
            $format . ($copied['format'] === 1 ? '' : ' data-osf-load="focus"'),
            $tag
        );

        return $copied['contact'] === '' ? $tag : substr($tag, 0, -1) . "\n      data-osf-contact=\""
            . htmlspecialchars($copied['contact'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
    }

    /**
     * The notice as the version of that time made it: without <small> before format 3.
     *
     * @param array<string, mixed> $copied From copied().
     */
    private static function oldNotice(array $copied): string
    {
        $notice = EmbedCode::notice($copied['owner'], $copied['privacy']);

        return $copied['format'] < 3 ? str_replace(['<p data-osf-notice><small>', '</small></p>'], ['<p data-osf-notice>', '</p>'], $notice) : $notice;
    }

    /**
     * What to remember about the code with this fingerprint: the code for the
     * current address, or for the address of the recorded code. Null if it is
     * neither, because the settings changed in the meantime.
     *
     * @param array<string, mixed> $form
     * @return array{fingerprint: string, url: string, nojs: bool, turnstile: bool, owner: string, privacy: string, consent: string, script: string, format: int}|null
     */
    public static function recordFor(array $form, string $baseUrl, string $fingerprint): ?array
    {
        foreach ([$baseUrl, self::copied($form)['url'] ?? ''] as $url) {
            if ($url !== '' && hash_equals(self::fingerprint($form, $url), $fingerprint)) {
                return ['fingerprint' => $fingerprint, 'url' => $url]
                    + EmbedCode::settings($form)
                    + ['script' => self::hash(EmbedCode::script()), 'format' => EmbedCode::FORMAT];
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
     * The settings behind the recorded code, or null if none is recorded.
     *
     * @param array<string, mixed> $form
     * @return array{nojs: bool, turnstile: bool, owner: string, privacy: string, consent: string}|null
     */
    public static function copiedSettings(array $form): ?array
    {
        $copied = self::copied($form);

        return $copied === null ? null : array_intersect_key($copied, EmbedCode::settings($form));
    }

    /**
     * @param array<string, mixed> $form
     * @return array{fingerprint: string, url: string, nojs: bool, turnstile: bool, owner: string, privacy: string,
     *               consent: string, script: string, format: int, notice: bool, contact: string}|null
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
            'nojs'        => (bool) ($record['nojs'] ?? false),
            // Not recorded before format 2. That code works either way, so it is no change.
            'turnstile'   => (bool) ($record['turnstile'] ?? EmbedCode::settings($form)['turnstile']),
            // Not recorded before these existed: that code has no notice and no tick box.
            'owner'       => (string) ($record['owner'] ?? ''),
            'privacy'     => (string) ($record['privacy'] ?? ''),
            'consent'     => (string) ($record['consent'] ?? ''),
            'script'      => (string) ($record['script'] ?? ''),
            // Only to show the old lines.
            'format'      => (int) ($record['format'] ?? (isset($record['turnstile']) ? 2 : 1)),
            'notice'      => isset($record['owner']),
            'contact'     => (string) ($record['contact'] ?? ''),
        ];
    }

    private static function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
