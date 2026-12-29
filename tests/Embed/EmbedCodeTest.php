<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Embed;

use OpenSendForm\Embed\EmbedCode;
use OpenSendForm\Form\PrivacySettings;
use OpenSendForm\Version;
use PHPUnit\Framework\TestCase;

/**
 * The generated embed code and its starter script. How they behave is tested in
 * real browsers: tests/browser/embed-resilience.mjs.
 */
final class EmbedCodeTest extends TestCase
{
    /** The starter is pasted into every page with a form. */
    private const STARTER_CEILING = 11264;

    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    public function testByDefaultTheFormCannotLeaveTheWebsite(): void
    {
        $form = self::formPart(EmbedCode::build('https://forms.example.com/', 'osf_KEY'));

        self::assertStringContainsString('data-osf-key="osf_KEY" data-osf-url="https://forms.example.com"', $form);
        self::assertDoesNotMatchRegularExpression('/\s(action|method|formaction)=/', $form);
        self::assertStringContainsString('<button type="submit" disabled>', $form);
        self::assertStringContainsString('<p data-osf-note>This form needs JavaScript.</p>', $form);
        self::assertStringContainsString('name="_osf_hp"', $form);
        self::assertStringNotContainsString('data-osf-nojs', $form);
    }

    public function testAllowNojsKeepsTheNativeForm(): void
    {
        $form = self::formPart(EmbedCode::build('https://forms.example.com', 'osf_KEY', true));

        self::assertStringContainsString(
            '<form action="https://forms.example.com/v1/form/osf_KEY/submit" method="post" data-osf-nojs',
            $form
        );
        self::assertStringContainsString('<button type="submit">', $form);
        self::assertStringNotContainsString('needs JavaScript', $form);
    }

    /** The starter can only make room for the widget if the code says that it will come. */
    public function testOnlyAFormWithTurnstileIsMarked(): void
    {
        $with = self::formPart(EmbedCode::build('https://f.example', 'osf_KEY', false, true));
        $without = self::formPart(EmbedCode::build('https://f.example', 'osf_KEY'));

        self::assertStringContainsString(' data-osf-load="focus" data-osf-turnstile>', $with);
        self::assertSame($without, str_replace(' data-osf-turnstile', '', $with));
        self::assertStringNotContainsString('turnstile', $without);
        // The Turnstile keys are not part of the code.
        $form = ['form_key' => 'osf_KEY', 'turnstile_sitekey' => 'the-site-key', 'turnstile_secret' => 'the-secret'];
        self::assertDoesNotMatchRegularExpression('/the-(site|secret)/', EmbedCode::forForm($form, 'https://f.example'));
    }

    /** Always square, whatever a website once set for it. */
    public function testTheBoxIsSquare(): void
    {
        foreach ([EmbedCode::starter(), self::read('public/embed/osf.js')] as $script) {
            self::assertMatchesRegularExpression('/\.osf-cf\{[^}]*border-radius:0!important\}/', $script);
            // The rows of older starters bring their own rules; osf.js must not reach them.
            self::assertDoesNotMatchRegularExpression('/\.osf-row[>{]/', $script);
        }
    }

    /**
     * The box must be the same whether the starter or osf.js makes it, but for the background: the
     * starter labels the empty box, and osf.js keeps the grey one for code without a label.
     */
    public function testBothScriptsHaveTheSameRulesForTheTurnstileRow(): void
    {
        self::assertSame(1, preg_match('/`(\.osf-bar\{.*?)`/s', EmbedCode::starter(), $m));
        $rules = array_slice(explode("\n", $m[1]), 0, 6);
        self::assertStringStartsWith('@container', $rules[5]);
        $osf = str_replace('background:#f8f8f8;', '', self::read('public/embed/osf.js'));
        foreach ($rules as $rule) {
            self::assertStringContainsString("'{$rule}',", $osf);
        }
        self::assertStringContainsString("'background:none;position:relative'", EmbedCode::starter());
    }

    /** Approved by Joel (DECISIONS.md): our wrapper only, and nothing that changes the size. */
    public function testTheWidgetsBorderIsSoftenedByAMaskOnly(): void
    {
        self::assertSame(1, preg_match_all('/\.osf-in\{(mask:[^}]*)\}/', self::read('public/embed/osf.js'), $m));
        self::assertDoesNotMatchRegularExpression('/;|padding|border/', $m[1][0]);
        self::assertStringNotContainsString('mask', EmbedCode::starter());
    }

    public function testValuesAreEscaped(): void
    {
        $form = self::formPart(EmbedCode::build("https://f.example/?'\"", 'osf_KEY'));

        self::assertStringContainsString('data-osf-url="https://f.example/?&#039;&quot;"', $form);
    }

    // --- The notice and the consent tick box ----------------------------------------

    /**
     * Every combination of the settings, each with exactly its own lines.
     *
     * @dataProvider combinations
     */
    public function testEveryCombinationOfTheSettings(
        string $owner, string $url, bool $consent, string $label, bool $turnstile, bool $nojs
    ): void {
        $code = EmbedCode::forForm([
            'form_key' => 'osf_KEY', 'allow_nojs' => $nojs ? 1 : 0,
            'turnstile_sitekey' => $turnstile ? 'site' : null, 'turnstile_secret' => $turnstile ? 'secret' : null,
            'website_owner' => $owner, 'privacy_url' => $url, 'consent' => $consent ? 1 : 0, 'consent_label' => $label,
        ], 'https://f.example');
        $form = self::formPart($code);

        $notice = '  <p data-osf-notice><small>' . ($owner === '' ? 'We' : 'Example Ltd') . ' will use your details to respond to your message.'
            . ' Our form system normally deletes its copy once the message has been delivered.'
            . ($url === '' ? '' : ' <a href="https://example.com/privacy" target="_blank" rel="noopener">Privacy policy</a>')
            . "</small></p>\n";
        $text = $label !== '' ? 'I say yes.'
            : 'I agree that ' . ($owner === '' ? 'you' : 'Example Ltd') . ' may use my details to respond to my message.';
        $box = $consent ? "  <label><input type=\"checkbox\" name=\"consent\" value=\"yes\" required> {$text}</label>\n" : '';
        $native = $nojs && !$turnstile;
        $end = $box . $notice
            . ($native ? "  <button type=\"submit\">Send</button>\n" : "  <p data-osf-note>This form needs JavaScript.</p>\n  <button type=\"submit\" disabled>Send</button>\n");

        self::assertStringEndsWith("autocomplete=\"off\">\n" . $end, $form);
        self::assertSame($consent ? 1 : 0, substr_count($form, 'name="consent"'));
        self::assertStringNotContainsString('checked', $form);
        self::assertSame($turnstile, str_contains($form, 'data-osf-turnstile'));
        self::assertSame($native, str_contains($form, 'data-osf-nojs'));
    }

    /** @return iterable<string, array{string, string, bool, string, bool, bool}> */
    public static function combinations(): iterable
    {
        foreach (['', 'Example Ltd'] as $owner) {
            foreach (['', 'https://example.com/privacy'] as $url) {
                foreach ([[false, ''], [false, 'I say yes.'], [true, ''], [true, 'I say yes.']] as [$consent, $label]) {
                    foreach ([false, true] as $turnstile) {
                        foreach ([false, true] as $nojs) {
                            $row = [$owner, $url, $consent, $label, $turnstile, $nojs];
                            yield (string) json_encode($row) => $row;
                        }
                    }
                }
            }
        }
    }

    public function testHostileValuesStayText(): void
    {
        $evil = '"><script>alert(1)</script>\'&amp; {{7*7}} {% x %} [gallery] </p></form>';
        $privacy = PrivacySettings::fromInput($evil, "https://example.com/?a=1&b='onclick=x", true, $evil);
        $form = self::formPart(EmbedCode::forForm([
            'form_key' => 'osf_KEY', 'website_owner' => $privacy->owner, 'privacy_url' => $privacy->policyUrl,
            'consent' => 1, 'consent_label' => $privacy->consentLabel,
        ], 'https://f.example'));

        self::assertDoesNotMatchRegularExpression('/<script|\{|\}|\[|<\/form/', $form);
        self::assertSame(1, substr_count($form, '</p>' . "\n  <p data-osf-note"));

        $dom = new \DOMDocument();
        self::assertTrue($dom->loadHTML('<?xml encoding="utf-8" ?>' . $form . '</form>', LIBXML_NOERROR));
        $xpath = new \DOMXPath($dom);
        self::assertSame(0, $xpath->query('//script | //*[@onclick]')->length);
        self::assertStringStartsWith($evil . ' will use your details', $xpath->query('//p[@data-osf-notice]')->item(0)->textContent);
        self::assertSame(' ' . $evil, $xpath->query('//label[input[@name="consent"]]')->item(0)->textContent);
        self::assertSame("https://example.com/?a=1&b='onclick=x", $xpath->query('//p/small/a/@href')->item(0)->nodeValue);
    }

    public function testTheStarterIsSmallAndSafeToInline(): void
    {
        $starter = EmbedCode::starter();

        self::assertLessThanOrEqual(self::STARTER_CEILING, strlen($starter));
        self::assertStringNotContainsStringIgnoringCase('</script', $starter);
        self::assertStringNotContainsString('<!--', $starter);
        // Would be read as a template tag by some site generators.
        self::assertDoesNotMatchRegularExpression('/\{\{|\{%/', $starter);
        self::assertDoesNotMatchRegularExpression('/[^\x00-\x7F]/', $starter);
        // One "openSendForm" installation is as good as another: no address is built in.
        self::assertStringNotContainsString('app.opensendform', $starter);
    }

    /**
     * WordPress alters scripts in page content: it reads "<" up to the next ">" as a
     * tag and escapes every "&" in it, also in a Custom HTML block (wptexturize), and
     * its classic editor adds <p> around block tags and at blank lines (wpautop). A
     * starter with none of these comes through unchanged. Write && as a ternary or an
     * early return, turn a comparison around, and make elements with createElement.
     */
    public function testWordPressHasNothingToAlterInTheStarter(): void
    {
        $starter = EmbedCode::starter();

        self::assertStringNotContainsString('&', $starter);
        self::assertStringNotContainsString('<', $starter);
        self::assertDoesNotMatchRegularExpression('/\n[ \t]*\n/', $starter, 'no blank lines');
        self::assertStringNotContainsString(']]>', $starter);
        self::assertStringEndsWith("\n", $starter);
        // The script's own tags are the only ones around it.
        self::assertSame("<script>\n{$starter}</script>", EmbedCode::script());
    }

    public function testTheStarterParsesUnderNode(): void
    {
        if (trim((string) shell_exec('command -v node 2>/dev/null')) === '') {
            self::markTestSkipped('node is not available to run the --check parse gate.');
        }
        exec('node --check ' . escapeshellarg(dirname(__DIR__, 2) . '/templates/embed/starter.js') . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }

    /** Old embed code has no starter; osf.js then says the same things. */
    public function testBothScriptsUseTheSameWording(): void
    {
        $osf = self::read('public/embed/osf.js');
        foreach ([
            'This form is not available right now',
            'It could not connect.',
            ' If you use a VPN or privacy tool, that may be why.',
            'Your message has not been sent',
            'This form cannot send right now',
            'The form lost its connection.',
            ' Everything you typed is still here.',
            'We could not confirm that your message was sent',
            'It may not have arrived.',
            'Connected again. ',
            'We could not confirm your last message. Press Send to send it again.',
            'Your message has not been sent yet. Press Send to try again.',
            'to Website addresses in openSendForm.',
            'This form is working again.',
            'https://opensendform.com/guides/',
        ] as $text) {
            self::assertStringContainsString($text, EmbedCode::starter());
            self::assertStringContainsString($text, $osf);
        }
    }

    /** The email button is gone, and so is the address, also for a form that had one. */
    public function testNoEmailAddressOrButtonIsInTheCode(): void
    {
        $code = EmbedCode::forForm(['form_key' => 'osf_KEY', 'contact_email' => 'old@example.com'], 'https://f.example');

        self::assertDoesNotMatchRegularExpression('/contact|mailto|old@example\.com|by email/i', $code);
        self::assertStringNotContainsString('clipboard', $code);
        self::assertStringNotContainsString('Copy message', $code);
        self::assertStringContainsString("'Try again'", $code);
        self::assertStringContainsString("'Back to form'", $code);
    }

    public function testNeitherScriptSubmitsNatively(): void
    {
        foreach ([EmbedCode::starter(), self::read('public/embed/osf.js')] as $script) {
            self::assertDoesNotMatchRegularExpression('/form\.submit\s*\(|setAttribute\(\s*\'action\'/', $script);
        }
    }

    /** New embed code for every release would tell every site owner to copy it again. */
    public function testTheCodeHasAFormatNumberAndNotTheAppVersion(): void
    {
        $code = EmbedCode::build('https://forms.example.com', 'osf_KEY');

        self::assertStringContainsString(' data-osf-embed="3" data-osf-load="focus"', $code);
        self::assertStringNotContainsString('data-osf-v', $code);
        self::assertStringNotContainsString(Version::STRING, $code);
        self::assertStringContainsString("/embed/osf.js\${fault ? '?retry=' + Date.now() : ''}`", $code);
        self::assertStringNotContainsString('?v=', $code);
    }

    public function testTheReadmeShowsTheGeneratedCode(): void
    {
        $readme = self::read('README.md');

        self::assertStringContainsString(
            "```html\n" . EmbedCode::build('https://forms.example.com', 'osf_YOURKEY') . "```",
            $readme
        );
    }

    public function testTheManualTestPageUsesTheCurrentStarter(): void
    {
        self::assertStringContainsString("<script>\n" . EmbedCode::starter() . '</script>', self::read('tests/embed-manual.html'));
    }

    private static function formPart(string $code): string
    {
        self::assertStringContainsString("</form>\n<script>\n" . EmbedCode::starter() . '</script>', $code);

        return (string) strstr($code, '</form>', true);
    }
}
