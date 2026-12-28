<?php

declare(strict_types=1);

namespace OpenSendForm\Form;

use InvalidArgumentException;

/**
 * What a form tells visitors about their details: the website owner's name, the
 * address of the privacy policy, and the optional consent tick box. Checked and
 * tidied here, for the admin panel and the command line alike. All of it is public.
 */
final class PrivacySettings
{
    /** The most characters that each value can have. */
    public const OWNER_MAX = 100;
    public const URL_MAX = 500;
    public const LABEL_MAX = 300;

    /** @param string $consentLabel Empty for the standard text. */
    private function __construct(
        public readonly string $owner,
        public readonly string $policyUrl,
        public readonly bool $consent,
        public readonly string $consentLabel
    ) {
    }

    /**
     * @param array<int, string> $origins  The website addresses of the form, normalised. A
     *                                     policy on one of them is kept as a path.
     * @param string             $savedUrl The saved policy. As long as it is not changed, it
     *                                     stays as it is.
     *
     * @throws InvalidArgumentException if a value cannot be used.
     */
    public static function fromInput(
        string $owner,
        string $policyUrl,
        bool $consent,
        string $consentLabel,
        array $origins = [],
        string $savedUrl = ''
    ): self {
        return new self(
            self::line($owner, self::OWNER_MAX, 'website owner'),
            trim($policyUrl) === $savedUrl ? $savedUrl : self::url($policyUrl, $origins),
            $consent,
            self::line($consentLabel, self::LABEL_MAX, 'text of the consent tick box')
        );
    }

    /**
     * As saved.
     *
     * @param array<string, mixed> $form A hydrated form (see FormRepository).
     */
    public static function ofForm(array $form): self
    {
        return new self(
            (string) ($form['website_owner'] ?? ''),
            (string) ($form['privacy_url'] ?? ''),
            (int) ($form['consent'] ?? 0) === 1,
            (string) ($form['consent_label'] ?? '')
        );
    }

    /** The text beside the tick box, or empty when there is no tick box. */
    public function consentText(): string
    {
        if (!$this->consent) {
            return '';
        }

        return $this->consentLabel !== '' ? $this->consentLabel : self::defaultConsentText($this->owner);
    }

    public static function defaultConsentText(string $owner): string
    {
        return 'I agree that ' . ($owner === '' ? 'you' : $owner) . ' may use my details to respond to my message.';
    }

    /** One line of text, without control characters. */
    private static function line(string $value, int $max, string $what): string
    {
        $value = trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/', ' ', $value));
        // Also fails for text that is not UTF-8.
        if (preg_match('/^.{0,' . $max . '}$/u', $value) !== 1) {
            throw new InvalidArgumentException("The {$what} can have {$max} characters at most.");
        }

        return $value;
    }

    /**
     * A path from the root of the website, which works on every website address of the
     * form, or a full https address elsewhere. It becomes a link on somebody's
     * website, so everything else is refused.
     *
     * @param array<int, string> $origins
     */
    private static function url(string $value, array $origins): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        // Browsers show letters such as "å" in a path as they are. They are sent like this.
        $value = (string) preg_replace_callback(
            '/[\x80-\xFF]+/',
            static fn (array $m): string => rawurlencode($m[0]),
            $value
        );
        if (preg_match('/[\s\x00-\x1F\x7F"<>\\\\`{}|^\[\]]/', $value) !== 1) {
            $url = self::pathOnWebsite($value, $origins) ?? self::elsewhere($value) ?? self::path($value);
            // "//example.com" would be another website.
            if ($url !== null && !str_starts_with($url, '//') && strlen($url) <= self::URL_MAX) {
                return $url;
            }
        }

        throw new InvalidArgumentException(
            'The privacy policy must be a page on your website, such as /privacy, or a full address that starts with https://.'
        );
    }

    /**
     * What follows one of the form's own website addresses, typed with or without https://.
     *
     * @param array<int, string> $origins
     */
    private static function pathOnWebsite(string $value, array $origins): ?string
    {
        foreach ($origins as $origin) {
            foreach ([$origin, (string) preg_replace('#^https?://#', '', $origin)] as $start) {
                $rest = substr($value, strlen($start));
                if (strncasecmp($value, $start, strlen($start)) === 0 && ($rest === '' || strpbrk($rest[0], '/?#') !== false)) {
                    return str_starts_with($rest, '/') ? $rest : '/' . $rest;
                }
            }
        }

        return null;
    }

    private static function elsewhere(string $value): ?string
    {
        $parts = parse_url($value);

        return filter_var($value, FILTER_VALIDATE_URL) !== false
            && is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && !isset($parts['user'])
            && !isset($parts['pass'])
            ? $value
            : null;
    }

    private static function path(string $value): ?string
    {
        if (str_starts_with($value, '/')) {
            return $value;
        }
        // "mailto:x" has another scheme, and "example.org/privacy" is on another website.
        $otherSite = '~^(?:[a-z][a-z0-9+.-]*:|www\.|[^/?#]+\.[a-z]{2,}/)~i';

        return preg_match($otherSite, $value) === 1 ? null : '/' . $value;
    }
}
