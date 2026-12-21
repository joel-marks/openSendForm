<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Support;

use OpenSendForm\Config;
use OpenSendForm\Mail\SmtpReply;
use OpenSendForm\Mail\SmtpSession;
use RuntimeException;

/**
 * A scriptable mail server that records the commands it gets.
 */
final class FakeSmtpSession implements SmtpSession
{
    /** @var list<string> */
    public array $commands = [];
    public ?Config $config = null;
    public ?string $connectError = null;
    public SmtpReply $mailReply;
    public SmtpReply $rcptReply;

    public function __construct(int $rcptCode = 250, string $rcptText = 'OK')
    {
        $this->mailReply = new SmtpReply(250, 'OK');
        $this->rcptReply = new SmtpReply($rcptCode, $rcptText);
    }

    public function open(Config $config): void
    {
        $this->config = $config;
        $this->commands[] = 'open';
        if ($this->connectError !== null) {
            throw new RuntimeException($this->connectError);
        }
    }

    public function mailFrom(string $address): SmtpReply
    {
        $this->commands[] = 'MAIL ' . $address;

        return $this->mailReply;
    }

    public function rcptTo(string $address): SmtpReply
    {
        $this->commands[] = 'RCPT ' . $address;

        return $this->rcptReply;
    }

    public function close(): void
    {
        $this->commands[] = 'close';
    }
}
