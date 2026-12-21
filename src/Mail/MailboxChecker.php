<?php

declare(strict_types=1);

namespace OpenSendForm\Mail;

use OpenSendForm\Config;
use Throwable;

/**
 * Asks the configured mail server whether it accepts mail for the service's own
 * From address, where the dark canary's hourly message goes.
 *
 * It stops after RCPT TO, so no message is ever sent. Yes means the server takes
 * mail for the address; a server that relays elsewhere may say yes to anything.
 */
final class MailboxChecker
{
    public function __construct(private SmtpSession $session)
    {
    }

    /** Never throws. */
    public function check(Config $config): MailboxCheck
    {
        $address = $config->mailFromAddress();
        if (preg_match('/^[^\s<>@]+@[^\s<>@]+$/D', $address) !== 1) {
            return new MailboxCheck(MailboxCheck::FAILED, $address, 'the From address is not a valid email address.');
        }

        try {
            $this->session->open($config);
            $reply = $this->session->mailFrom($address);
            if ($reply->code === 250) {
                $reply = $this->session->rcptTo($address);
            }

            return new MailboxCheck(self::status($reply->code), $address, DeliveryError::oneLine($reply->text));
        } catch (Throwable $e) {
            return new MailboxCheck(MailboxCheck::FAILED, $address, DeliveryError::summary($e->getMessage()));
        } finally {
            $this->session->close();
        }
    }

    private static function status(int $code): string
    {
        return match (true) {
            $code === 250, $code === 251 => MailboxCheck::ACCEPTED,
            // No answer, shutting down, or a sign-in problem: says nothing about the address.
            $code === 0, $code === 421, $code >= 530 && $code <= 538 => MailboxCheck::FAILED,
            $code >= 550 => MailboxCheck::REJECTED,
            // "Cannot verify" (252), "try later" (4xx), or a command it does not know (50x).
            default => MailboxCheck::INCONCLUSIVE,
        };
    }
}
