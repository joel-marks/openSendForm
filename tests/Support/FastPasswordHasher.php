<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Support;

use OpenSendForm\Auth\PasswordHasher;

/**
 * Real hashes at the lowest bcrypt cost, for fixtures that need many of them.
 */
final class FastPasswordHasher extends PasswordHasher
{
    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }
}
