<?php

declare(strict_types=1);

namespace OpenSendForm\Privacy;

/**
 * Takes personal data out of error texts before they are stored or logged.
 */
final class Redact
{
    private const ADDRESS = '[address removed]';
    private const IP = '[IP address removed]';

    /** Enough of any error, and it keeps the patterns below fast. */
    private const MAX_BYTES = 4000;

    /**
     * Remove every email address, except the given ones.
     *
     * @param array<int, string> $keep
     */
    public static function emails(string $text, array $keep = []): string
    {
        $keep = array_map(static fn (string $address): string => strtolower(trim($address)), $keep);
        $part = '[^\s<>()\[\],;:"\\\\]+';

        return preg_replace_callback(
            '~(?:"[^"\r\n]*"|' . $part . ')(?:@|%40)(?:\[[^\]\s]*\]|' . $part . ')~i',
            static fn (array $m): string => in_array(strtolower(trim($m[0], "'`.!?")), $keep, true) ? $m[0] : self::ADDRESS,
            substr($text, 0, self::MAX_BYTES)
        ) ?? self::ADDRESS;
    }

    /**
     * For a log line: no email address and no IP address at all.
     */
    public static function forLog(string $text): string
    {
        return preg_replace_callback(
            '~(?<![\w:.])(?:\d{1,3}(?:\.\d{1,3}){3}|[0-9a-f]*:[0-9a-f:]*:[0-9a-f:.]*)(?![\w:])~i',
            static function (array $m): string {
                $ip = rtrim($m[0], '.');

                return $ip !== '::' && filter_var($ip, FILTER_VALIDATE_IP) !== false ? self::IP : $m[0];
            },
            self::emails($text)
        ) ?? self::IP;
    }
}
