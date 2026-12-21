<?php

declare(strict_types=1);

namespace OpenSendForm\Mail;

/**
 * The outcome of MailboxChecker::check(), with the words to show for it.
 */
final class MailboxCheck
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    public const INCONCLUSIVE = 'inconclusive';
    public const FAILED = 'failed';

    /**
     * @param string $detail The server's answer or the connection error, on one line.
     */
    public function __construct(
        public readonly string $status,
        public readonly string $address,
        public readonly string $detail = ''
    ) {
    }

    /** The flash type this is shown as. */
    public function tone(): string
    {
        return match ($this->status) {
            self::ACCEPTED     => 'success',
            self::INCONCLUSIVE => 'info',
            default            => 'error',
        };
    }

    public function message(): string
    {
        $answer = $this->detail === '' ? '' : ' The mail server said: "' . $this->detail . '"';

        return match ($this->status) {
            self::ACCEPTED => "The mail server accepts mail for {$this->address}.",
            self::REJECTED => "The mail server rejected {$this->address}. openSendForm's hourly self-check sends a "
                . 'test message to this address, so it must be a real mailbox that accepts mail. In cPanel, create it '
                . 'under Email Accounts, then add an Email Filter for it (From contains "@" -> Discard Message) so it '
                . 'stays empty forever. That filter deletes everything sent to the address: if you also read mail '
                . 'there, use Body contains "[openSendForm monitor]" instead.' . $answer,
            self::INCONCLUSIVE => "The mail server does not say whether {$this->address} is a real mailbox. "
                . 'That is not an error. Just make sure that the mailbox exists.' . $answer,
            default => "Could not check {$this->address}: " . ($this->detail === '' ? 'the mail server did not answer.' : $this->detail),
        };
    }
}
