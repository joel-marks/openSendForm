<?php

declare(strict_types=1);

namespace OpenSendForm\Auth;

/**
 * What TotpVerifier made of a submitted code, with the wording every flow uses.
 *
 * AlreadyUsed is only ever returned for a code that is otherwise valid, so it
 * tells the admin to wait rather than to doubt their authenticator.
 */
enum TotpCheck
{
    case Accepted;
    case Incorrect;
    case AlreadyUsed;

    public function message(): string
    {
        return match ($this) {
            self::Accepted    => '',
            self::Incorrect   => 'That code is incorrect.',
            self::AlreadyUsed => 'That code has already been used. '
                . 'Wait for the next code in your app and try again.',
        };
    }
}
