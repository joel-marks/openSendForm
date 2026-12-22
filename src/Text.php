<?php

declare(strict_types=1);

namespace OpenSendForm;

/**
 * Text handling for the pages and messages that must keep working when the host
 * has turned mbstring off, since they are what tells the admin about it.
 */
final class Text
{
    /**
     * Cut a text to $length characters, adding $ending when something was cut.
     * Without mbstring the length is counted in bytes, never splitting a character.
     */
    public static function limit(string $text, int $length, string $ending = ''): string
    {
        if (function_exists('mb_substr')) {
            return mb_strlen($text) > $length ? mb_substr($text, 0, $length) . $ending : $text;
        }
        if (strlen($text) <= $length) {
            return $text;
        }

        // The last character may have been cut in half, so it goes.
        return preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/D', '', substr($text, 0, $length)) . $ending;
    }
}
