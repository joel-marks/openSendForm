<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Mail;

use OpenSendForm\Mail\MessageBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Direct, hostile-input coverage of the message builder — the last line of
 * defence for the mail security policy. Every case here targets a way a
 * submitter might try to reach a header or bloat the message.
 */
final class MessageBuilderTest extends TestCase
{
    private MessageBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new MessageBuilder('forms.example.net');
    }

    // --- Subject ----------------------------------------------------------

    public function testSubjectIsBuiltFromTheFormName(): void
    {
        self::assertSame(
            'New form submission: Contact form',
            $this->builder->buildSubject('Contact form')
        );
    }

    public function testSubjectStripsNewlinesAndControlChars(): void
    {
        $subject = $this->builder->buildSubject("Contact\r\nBcc: evil@example.com\x00\tX");

        self::assertStringNotContainsString("\r", $subject);
        self::assertStringNotContainsString("\n", $subject);
        self::assertStringNotContainsString("\x00", $subject);
        self::assertStringNotContainsString("\t", $subject);
        // Collapsed to a single harmless line.
        self::assertSame('New form submission: Contact Bcc: evil@example.com X', $subject);
    }

    public function testSubjectFallsBackWhenFormNameIsEmpty(): void
    {
        self::assertSame('New form submission', $this->builder->buildSubject("  \r\n  "));
    }

    public function testSubjectIsCapped(): void
    {
        $subject = $this->builder->buildSubject(str_repeat('A', 5000));

        self::assertLessThanOrEqual(MessageBuilder::NAME_CAP + 32 + 16, mb_strlen($subject));
        self::assertStringContainsString('[truncated]', $subject);
    }

    // --- Reply-To ---------------------------------------------------------

    public function testValidEmailFieldBecomesReplyTo(): void
    {
        self::assertSame(
            'ada@example.com',
            $this->builder->extractReplyTo(['email' => '  ada@example.com  '])
        );
    }

    public function testHeaderInjectionInEmailFieldYieldsNoReplyTo(): void
    {
        $hostile = "ada@example.com\r\nBcc: victim@example.com";

        self::assertNull($this->builder->extractReplyTo(['email' => $hostile]));
    }

    public function testMissingOrInvalidEmailYieldsNoReplyTo(): void
    {
        self::assertNull($this->builder->extractReplyTo([]));
        self::assertNull($this->builder->extractReplyTo(['email' => 'not-an-email']));
        self::assertNull($this->builder->extractReplyTo(['email' => ['array' => 'value']]));
    }

    // --- Body -------------------------------------------------------------

    public function testTextPartMirrorsTheLayout(): void
    {
        $message = $this->builder->build(
            ['name' => 'Contact'],
            ['first_name' => 'Ada', 'email' => 'ada@example.com', 'message' => "Hello\nthere"],
            'https://example.com',
            '2026-12-21 14:05:09'
        );

        self::assertSame(
            "New message from Contact\n\n"
            . "First name: Ada\n\n"
            . "Email: ada@example.com\n\n"
            . "Message:\n    Hello\n    there\n\n"
            . "Reply to this email to respond to ada@example.com\n\n"
            . "----\n"
            . "Site: https://example.com\n"
            . "Received: 21 December 2026, 14:05 UTC\n"
            . "Relayed by forms.example.net\n"
            . "Powered by openSendForm (https://opensendform.com)\n",
            $message->textBody()
        );
    }

    public function testHtmlPartHasHeadingRowsInOrderAndFooter(): void
    {
        $html = $this->builder->build(
            ['name' => 'Contact'],
            ['first_name' => 'Ada', 'message' => "one\ntwo"],
            'https://example.com',
            '2026-12-21 14:05:09'
        )->htmlBody();

        self::assertStringContainsString('New message from Contact', $html);
        self::assertLessThan(strpos($html, '>Message<'), strpos($html, '>First name<'));
        self::assertStringContainsString("one<br />\ntwo", $html);
        self::assertStringContainsString('Received: 21 December 2026, 14:05 UTC', $html);
        self::assertStringContainsString(
            '>Site: https://example.com<br>Received: 21 December 2026, 14:05 UTC<br>Relayed by forms.example.net<br>Powered by '
            . '<a href="https://opensendform.com" style="color:#4b5563;text-decoration:underline;">openSendForm</a></p>',
            $html
        );
        self::assertSame(1, substr_count($html, '<a '));
        self::assertStringNotContainsString('Reply to this email', $html);
        self::assertStringNotContainsString('Spam check', $html);
    }

    public function testFooterWithNothingButTheProjectLink(): void
    {
        $message = (new MessageBuilder())->build(['name' => 'Contact'], ['message' => 'Hi']);

        self::assertMatchesRegularExpression('~<p [^>]*>Powered by <a ~', $message->htmlBody());
        self::assertStringEndsWith("\n\n----\nPowered by openSendForm (https://opensendform.com)\n", $message->textBody());
    }

    public function testHtmlPartLoadsNothingExternalAndUsesOnlyHexColours(): void
    {
        $html = $this->builder->build(['name' => 'Contact'], ['message' => 'Hi'])->htmlBody();

        self::assertDoesNotMatchRegularExpression('/<(img|link|script|style|iframe)\b|url\(|@import|rgba?\(|var\(/i', $html);
    }

    public function testMarkupAndScriptRenderAsInertText(): void
    {
        $hostile = '<script>alert(1)</script><img src=x onerror="alert(2)">';
        $html = $this->builder->build(
            ['name' => '<b>Form</b>'],
            ['<i>label</i>' => $hostile, 'email' => 'not"<an>email'],
            '"><script>'
        )->htmlBody();

        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('<i>', $html);
        self::assertStringNotContainsString('<an>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testSpamCheckLineNeedsTheVerifiedMarker(): void
    {
        $verified = $this->builder->build(['name' => 'C'], ['_osf_turnstile_verified' => true]);

        self::assertStringContainsString('Spam check: passed (Cloudflare Turnstile)', $verified->textBody());
        self::assertStringContainsString('Spam check: passed (Cloudflare Turnstile)', $verified->htmlBody());
        self::assertStringNotContainsString('turnstile_verified', $verified->textBody() . $verified->htmlBody());
    }

    public function testWidgetAndInternalFieldsAreNeverListed(): void
    {
        // Covers submissions stored before 0.2.2 and retried afterwards.
        $message = $this->builder->build(['name' => 'C'], [
            'cf-turnstile-response' => 'TOKEN-A',
            'g-recaptcha-response'  => 'TOKEN-B',
            '_osf_cf'               => 'TOKEN-C',
        ]);

        self::assertStringNotContainsString('TOKEN-', $message->textBody() . $message->htmlBody());
    }

    public function testFieldNamesCannotIntroduceTheirOwnLine(): void
    {
        $body = $this->text(["na\r\nme: injected" => 'value']);

        self::assertStringContainsString('Na me: injected: value', $body);
        self::assertStringNotContainsString("na\nme", strtolower($body));
    }

    public function testBodyStripsControlCharsFromValuesButKeepsNewlines(): void
    {
        $body = $this->text(['message' => "line one\r\nline two\x00\x07 end"]);

        self::assertStringContainsString("Message:\n    line one\n    line two end", $body);
        self::assertStringNotContainsString("\x00", $body);
        self::assertStringNotContainsString("\x07", $body);
        self::assertStringNotContainsString("\r", $body);
    }

    public function testBodyTruncatesVeryLongValues(): void
    {
        $body = $this->text(['message' => str_repeat('x', 20000)]);

        self::assertStringContainsString('[truncated]', $body);
        self::assertLessThan(20000, mb_strlen($body));
        self::assertGreaterThanOrEqual(MessageBuilder::VALUE_CAP, mb_strlen($body));
    }

    public function testBodyHandlesNoFields(): void
    {
        self::assertStringContainsString('(no fields were submitted)', $this->text([]));
    }

    public function testBlankFieldNameIsLabelledUnnamed(): void
    {
        self::assertStringContainsString('(unnamed): orphan value', $this->text(['' => 'orphan value']));
    }

    // --- build() aggregate ------------------------------------------------

    public function testBuildAssemblesAllParts(): void
    {
        $message = $this->builder->build(
            ['name' => 'Contact'],
            ['email' => 'ada@example.com', 'message' => 'Hi']
        );

        self::assertSame('New form submission: Contact', $message->subject());
        self::assertSame('ada@example.com', $message->replyTo());
        self::assertStringContainsString('Message: Hi', $message->textBody());
        self::assertStringContainsString('>Hi<', $message->htmlBody());
    }

    /**
     * @param array<string,mixed> $fields
     */
    private function text(array $fields): string
    {
        return $this->builder->build(['name' => 'Contact'], $fields)->textBody();
    }
}
