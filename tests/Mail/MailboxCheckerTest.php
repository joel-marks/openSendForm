<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Mail;

use OpenSendForm\Config;
use OpenSendForm\Mail\MailboxCheck;
use OpenSendForm\Mail\MailboxChecker;
use OpenSendForm\Mail\SmtpReply;
use OpenSendForm\Tests\Support\FakeSmtpSession;
use PHPUnit\Framework\TestCase;

final class MailboxCheckerTest extends TestCase
{
    private const FROM = 'forms@example.com';

    public function testItAsksAboutTheFromAddressAndThenHangsUp(): void
    {
        $smtp = new FakeSmtpSession();
        $check = $this->check($smtp);

        self::assertSame(MailboxCheck::ACCEPTED, $check->status);
        self::assertSame('success', $check->tone());
        self::assertSame('The mail server accepts mail for forms@example.com.', $check->message());
        self::assertSame(['open', 'MAIL ' . self::FROM, 'RCPT ' . self::FROM, 'close'], $smtp->commands);
    }

    /**
     * @dataProvider recipientReplies
     */
    public function testTheRecipientReplyDecides(int $code, string $status, string $tone): void
    {
        $check = $this->check(new FakeSmtpSession($code, "first\r\nsecond"));

        self::assertSame($status, $check->status);
        self::assertSame($tone, $check->tone());
        self::assertSame('first second', $check->detail);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function recipientReplies(): array
    {
        return [
            'forwarded'        => [251, MailboxCheck::ACCEPTED, 'success'],
            'cannot verify'    => [252, MailboxCheck::INCONCLUSIVE, 'info'],
            'greylisted'       => [451, MailboxCheck::INCONCLUSIVE, 'info'],
            'unknown command'  => [502, MailboxCheck::INCONCLUSIVE, 'info'],
            'no such user'     => [550, MailboxCheck::REJECTED, 'error'],
            'relaying denied'  => [554, MailboxCheck::REJECTED, 'error'],
            'must sign in'     => [530, MailboxCheck::FAILED, 'error'],
            'shutting down'    => [421, MailboxCheck::FAILED, 'error'],
            'connection lost'  => [0, MailboxCheck::FAILED, 'error'],
        ];
    }

    public function testARejectionExplainsTheMailboxAndTheFilter(): void
    {
        $message = $this->check(new FakeSmtpSession(550, 'No Such User Here'))->message();

        foreach ([
            "openSendForm's hourly self-check sends a test message to this address",
            'it must be a real mailbox that accepts mail',
            'Body contains "[openSendForm monitor]" -> Discard Message',
            'Do not discard anything else',
            'a bounce',
            'The mail server said: "No Such User Here"',
        ] as $text) {
            self::assertStringContainsString($text, $message);
        }
    }

    public function testASenderRefusedAtMailFromIsRejectedWithoutARecipient(): void
    {
        $smtp = new FakeSmtpSession();
        $smtp->mailReply = new SmtpReply(550, 'Sender verify failed');

        self::assertSame(MailboxCheck::REJECTED, $this->check($smtp)->status);
        self::assertSame(['open', 'MAIL ' . self::FROM, 'close'], $smtp->commands);
    }

    public function testAConnectionFailureIsReportedAsSuch(): void
    {
        $smtp = new FakeSmtpSession();
        $smtp->connectError = 'SMTP Error: Could not authenticate.';
        $check = $this->check($smtp);

        self::assertSame(MailboxCheck::FAILED, $check->status);
        self::assertSame('Could not check forms@example.com: Could not authenticate.', $check->message());
        self::assertSame(['open', 'close'], $smtp->commands);
    }

    public function testAnUnusableFromAddressNeverReachesTheServer(): void
    {
        $smtp = new FakeSmtpSession();

        self::assertSame(MailboxCheck::FAILED, $this->check($smtp, "a@b.c>\r\nDATA")->status);
        self::assertSame([], $smtp->commands);
    }

    private function check(FakeSmtpSession $smtp, string $from = self::FROM): MailboxCheck
    {
        return (new MailboxChecker($smtp))->check(Config::fromValues(['MAIL_FROM_ADDRESS' => $from]));
    }
}
