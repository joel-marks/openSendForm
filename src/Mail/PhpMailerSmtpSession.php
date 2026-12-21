<?php

declare(strict_types=1);

namespace OpenSendForm\Mail;

use OpenSendForm\Config;
use PHPMailer\PHPMailer\Exception as PhpMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

/**
 * The real SmtpSession, connecting exactly as PhpMailerMailer does for a send.
 */
final class PhpMailerSmtpSession implements SmtpSession
{
    /** Someone is waiting for the page, so shorter than for a real send. */
    private const TIMEOUT_SECONDS = 10;

    private ?PHPMailer $mail = null;

    public function open(Config $config): void
    {
        $mail = new PHPMailer(true);
        (new PhpMailerMailer($config))->configure($mail);
        $mail->Timeout = self::TIMEOUT_SECONDS;
        $mail->getSMTPInstance()->Timelimit = self::TIMEOUT_SECONDS;

        try {
            if (!$mail->smtpConnect()) {
                throw new \RuntimeException('Could not connect to the mail server.');
            }
        } catch (PhpMailerException $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
        $this->mail = $mail;
    }

    public function mailFrom(string $address): SmtpReply
    {
        return $this->command(static fn (SMTP $smtp): bool => $smtp->mail($address));
    }

    public function rcptTo(string $address): SmtpReply
    {
        return $this->command(static fn (SMTP $smtp): bool => $smtp->recipient($address));
    }

    public function close(): void
    {
        $smtp = $this->mail?->getSMTPInstance();
        if ($smtp !== null && $smtp->connected()) {
            $smtp->reset();
            $smtp->quit();
        }
        $this->mail = null;
    }

    /**
     * @param \Closure(SMTP): bool $send
     */
    private function command(\Closure $send): SmtpReply
    {
        $smtp = $this->mail?->getSMTPInstance();
        // Once disconnected, getLastReply() would repeat an older answer.
        if ($smtp === null || !$smtp->connected()) {
            return new SmtpReply(0);
        }
        $send($smtp);

        $reply = $smtp->getLastReply();

        return new SmtpReply((int) substr($reply, 0, 3), (string) preg_replace('/^\d{3}[ -]/m', '', $reply));
    }
}
