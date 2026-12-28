<?php

declare(strict_types=1);

namespace OpenSendForm\Embed;

/**
 * Colours embed code for the admin panel: tags, attributes, strings, comments and
 * basic script keywords, as <span class="osf-syntax-..."> around escaped text.
 *
 * Only for reading. Every character of the code is in the result, in order, so
 * the text that is selected or copied is exactly the plain code. It knows the
 * code that EmbedCode makes, and is no general highlighter: what it does not
 * recognise stays without a colour.
 */
final class CodeColours
{
    private const HTML = '~
        (?<comment><!--.*?-->)
      | (?<tag></?[a-z][a-z0-9-]*|/?>)
      | (?<string>(?<==)"[^"]*")
      | (?<attribute>(?<=\s)[a-z][a-z0-9-]*(?=[^<>]*>))
      | (?<other>[^<>"\s]+|\s+|.)
    ~xsui';

    private const SCRIPT = '~
        (?<comment>//[^\n]*|/\*.*?\*/)
      | (?<string>\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|`(?:[^`\\\\]|\\\\.)*`
          |(?<=[(,=:\[!&|?{};]|[(,=:\[!&|?{};]\x20)/(?![*/])(?:[^/\\\\\n\[]|\\\\.|\[(?:[^\]\\\\\n]|\\\\.)*\])+/[a-z]*)
      | (?<keyword>(?<![\w$.])(?:async|await|break|case|catch|const|continue|default|do|else|finally|for|function|if
          |in|instanceof|let|new|of|return|switch|throw|try|typeof|var|void|while|true|false|null|undefined|this)(?![\w$:]))
      | (?<other>[\w$]+|\s+|.)
    ~xsu';

    /** @return string HTML, safe to print. */
    public static function html(string $code): string
    {
        $html = '';
        foreach (preg_split('~(?<=<script>)(.*?)(?=</script>)~s', $code, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$code] as $i => $part) {
            $html .= self::colour($part, $i % 2 === 0 ? self::HTML : self::SCRIPT);
        }

        return $html;
    }

    private static function colour(string $code, string $pattern): string
    {
        $html = preg_replace_callback($pattern, static function (array $match): string {
            $text = htmlspecialchars($match[0], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            foreach (['comment', 'tag', 'string', 'attribute', 'keyword'] as $kind) {
                if (($match[$kind] ?? '') !== '') {
                    return '<span class="osf-syntax-' . $kind . '">' . $text . '</span>';
                }
            }

            return $text;
        }, $code);

        // Null for text that is not UTF-8: then without colours.
        return $html ?? htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
