<?php

declare(strict_types=1);

namespace OpenSendForm\Auth;

/**
 * A short name for a device, such as "Firefox on macOS". Only words from the lists
 * below can come out, so nothing else of the browser's own text is ever stored.
 */
final class DeviceLabel
{
    /** The first match counts: most browsers also name the ones they resemble. */
    private const BROWSERS = [
        'Edge'             => '~\bEdg(?:e|A|iOS)?/~',
        'Opera'            => '~\b(?:OPR|Opera)\b~',
        'Samsung Internet' => '~\bSamsungBrowser/~',
        'Firefox'          => '~\b(?:Firefox|FxiOS)/~',
        'Chrome'           => '~\b(?:Chrome|CriOS|Chromium)/~',
        'Safari'           => '~\bSafari/~',
    ];

    private const SYSTEMS = [
        'iPhone'   => '~\biPhone\b~',
        'iPad'     => '~\biPad\b~',
        'Android'  => '~\bAndroid\b~',
        'Windows'  => '~\bWindows\b~',
        'ChromeOS' => '~\bCrOS\b~',
        'macOS'    => '~\bMacintosh\b~',
        'Linux'    => '~\bLinux\b~',
    ];

    public static function from(string $userAgent): string
    {
        return (self::match(self::BROWSERS, $userAgent) ?? 'Unknown browser')
            . ' on ' . (self::match(self::SYSTEMS, $userAgent) ?? 'an unknown system');
    }

    /** @param array<string, string> $names */
    private static function match(array $names, string $userAgent): ?string
    {
        foreach ($names as $name => $pattern) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $name;
            }
        }

        return null;
    }
}
