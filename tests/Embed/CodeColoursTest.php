<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Embed;

use OpenSendForm\Embed\CodeColours;
use OpenSendForm\Embed\EmbedCode;
use PHPUnit\Framework\TestCase;

final class CodeColoursTest extends TestCase
{
    /** @dataProvider codes */
    public function testTheTextIsExactlyThePlainCode(string $code): void
    {
        $html = CodeColours::html($code);

        self::assertSame($code, self::text($html));
        // Nothing but the colours is markup, so nothing in the code can be.
        self::assertSame('', preg_replace('~<span class="osf-syntax-[a-z]+">|</span>|[^<>]+~', '', $html));
    }

    /** @return iterable<string, array{string}> */
    public static function codes(): iterable
    {
        foreach ([false, true] as $nojs) {
            foreach ([false, true] as $turnstile) {
                yield "embed code {$nojs}/{$turnstile}" => [EmbedCode::build(
                    'https://forms.example.com',
                    'osf_KEY',
                    $nojs,
                    $turnstile,
                    'Bäckerei "Müller" <b> & {{x}} 🙂',
                    '/privacy?a=1&b=2',
                    '<script>alert(1)</script>'
                )];
            }
        }
        foreach (glob(dirname(__DIR__) . '/browser/fixtures/starter-*.js') ?: [] as $file) {
            yield basename($file) => ['<script>' . file_get_contents($file) . '</script>'];
        }
        yield 'nothing' => [''];
        yield 'text' => ["5 > 4 < 6 & \"x\" '\n\t"];
        yield 'an open tag' => ['<form data-osf-key="x'];
        yield 'an open string' => ["<script>const a = 'x;\n`y</script>"];
        yield 'an open comment' => ['<!-- x <script>/* y</script>'];
        yield 'markup in the code' => ['<p title="</span><img src=x onerror=alert(1)>">'];
    }

    public function testTextThatIsNotUtf8IsShownWithoutColoursAndEscaped(): void
    {
        $html = CodeColours::html("<b>\xFF</b>");
        self::assertStringNotContainsString('<', $html);
        self::assertStringContainsString('&lt;b&gt;', $html);
    }

    public function testTheKindsOfCodeAreTold(): void
    {
        $html = CodeColours::html(
            "<!-- note --><form data-osf-key=\"osf_KEY\" disabled>for you\n<script>\n// const x\n"
            . "const load = (a) => a / 2 / 3 + 'if' + `\${1}` + a.return; if (/a'b/.test(a)) return null;\n</script>"
        );
        $found = static function (string $kind) use ($html): array {
            preg_match_all('~<span class="osf-syntax-' . $kind . '">(.*?)</span>~s', $html, $m);

            return array_map(self::text(...), $m[1]);
        };

        self::assertSame(['<!-- note -->', '// const x'], $found('comment'));
        self::assertSame(['<form', '>', '<script', '>', '</script', '>'], $found('tag'));
        self::assertSame(['data-osf-key', 'disabled'], $found('attribute'));
        self::assertSame(['"osf_KEY"', "'if'", '`${1}`', "/a'b/"], $found('string'));
        self::assertSame(['const', 'if', 'return', 'null'], $found('keyword'));
    }

    /** At least 4.5:1 on the background of the code box, in both themes. */
    public function testTheColoursCanBeRead(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/tokens.css');
        [$dark, $light] = explode('[data-theme="light"] {', $css);
        foreach (['dark' => $dark, 'light' => $light] as $theme => $block) {
            preg_match_all('/--osf-syntax-([a-z]+):\s*(#[0-9a-f]{6})/', $block, $m);
            self::assertSame(['tag', 'attribute', 'string', 'comment', 'keyword'], $m[1], $theme);
            preg_match('/--osf-bg-inset:\s*(#[0-9a-f]{6})/', $block, $background);
            foreach ($m[2] as $i => $colour) {
                $pair = [self::luminance($colour), self::luminance($background[1])];
                self::assertGreaterThanOrEqual(4.5, (max($pair) + 0.05) / (min($pair) + 0.05), "{$theme} {$m[1][$i]}");
            }
        }
    }

    private static function luminance(string $hex): float
    {
        $sum = 0.0;
        foreach ([0.2126, 0.7152, 0.0722] as $i => $weight) {
            $c = hexdec(substr($hex, 1 + 2 * $i, 2)) / 255;
            $sum += $weight * ($c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4);
        }

        return $sum;
    }

    private static function text(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
