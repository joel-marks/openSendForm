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
     * @throws InvalidArgumentException if a value cannot be used.
     */
    public static function fromInput(string $owner, string $policyUrl, bool $consent, string $consentLabel): self
    {
        return new self(
            self::line($owner, self::OWNER_MAX, 'website owner'),
            self::url($policyUrl),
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
     * It becomes a link on somebody's website, so only a plain https address will do.
     */
    private static function url(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        // Browsers show letters such as "å" in a path as they are. They are sent like this.
        $url = (string) preg_replace_callback(
            '/[\x80-\xFF]+/',
            static fn (array $m): string => rawurlencode($m[0]),
            $value
        );
        $parts = parse_url($url);
        if (
            strlen($url) > self::URL_MAX
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || preg_match('/[\s\x00-\x1F\x7F"<>\\\\`{}|^\[\]]/', $url) === 1
            || !is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new InvalidArgumentException(
                'The privacy policy address must be a full address that starts with https://, such as https://example.com/privacy.'
            );
        }

        return $url;
    }
}
