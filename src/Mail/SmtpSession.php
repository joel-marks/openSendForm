<?php

declare(strict_types=1);

namespace OpenSendForm\Mail;

use OpenSendForm\Config;

/**
 * The few SMTP commands MailboxChecker needs. There is deliberately no way to
 * send a message through it. Tests supply a fake.
 */
interface SmtpSession
{
    /**
     * Connect, start encryption and sign in as the configuration says.
     *
     * @throws \RuntimeException when any of that fails.
     */
    public function open(Config $config): void;

    public function mailFrom(string $address): SmtpReply;

    public function rcptTo(string $address): SmtpReply;

    /** RSET and QUIT. Never throws; harmless when nothing is open. */
    public function close(): void;
}
