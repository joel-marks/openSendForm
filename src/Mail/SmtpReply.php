<?php

declare(strict_types=1);

namespace OpenSendForm\Mail;

/**
 * What a mail server answered to one command. Code 0 means no usable answer.
 */
final class SmtpReply
{
    public function __construct(public readonly int $code, public readonly string $text = '')
    {
    }
}
