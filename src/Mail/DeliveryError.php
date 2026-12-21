<?php

declare(strict_types=1);

namespace OpenSendForm\Mail;

/**
 * Puts a stored SMTP error (submissions.last_error) into plain language.
 */
final class DeliveryError
{
    private const SUMMARY_CAP = 200;

    /**
     * Why the canary's message, sent from and to the service address, failed.
     */
    public static function forCanary(string $error, string $serviceAddress): string
    {
        // PHPMailer's words for a refused RCPT TO. It drops the reply code, so a
        // temporary refusal (such as greylisting) can only be told by its text.
        if (stripos($error, 'The following recipients failed') !== false
            && preg_match('/gr[ae]y-?list|temporar|try again|try later/i', $error) !== 1) {
            return "The service address {$serviceAddress} rejected the check message. "
                . 'It must be a real mailbox that accepts mail; see Email settings.';
        }

        return 'The check message could not be sent: ' . self::summary($error);
    }

    /**
     * The error without our own and PHPMailer's prefixes, on one short line.
     */
    public static function summary(string $error): string
    {
        $error = (string) preg_replace('/^\s*(Mail delivery failed:\s*)?(SMTP Error:\s*)?/i', '', $error);

        return self::oneLine($error);
    }

    public static function oneLine(string $text): string
    {
        $text = trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/', ' ', $text));

        return mb_strlen($text) > self::SUMMARY_CAP ? mb_substr($text, 0, self::SUMMARY_CAP) . '...' : $text;
    }
}
