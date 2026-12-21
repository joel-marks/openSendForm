<?php

declare(strict_types=1);

namespace OpenSendForm\Update;

use OpenSendForm\Clock\Clock;

/**
 * The maintenance flag, var/maintenance: while it is active the public form
 * endpoints answer 503 and the admin panel shows a notice.
 *
 * The flag holds the unix time it was last switched on and stops counting after
 * 15 minutes, so an upgrade that dies can never lock the site for good. A flag
 * that cannot be read counts as off for the same reason.
 */
final class Maintenance
{
    public const EXPIRES_AFTER_SECONDS = 900;

    public const ERROR_CODE = 'maintenance';
    public const MESSAGE = 'Temporarily unavailable, please try again in a minute.';

    public function __construct(private string $path, private Clock $clock)
    {
    }

    /**
     * Switch on, or restart the 15 minutes when already on.
     */
    public function on(): bool
    {
        $tmp = $this->path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $this->clock->now() . "\n") !== false && @rename($tmp, $this->path)) {
            return true;
        }
        @unlink($tmp);

        return false;
    }

    public function off(): void
    {
        @unlink($this->path);
    }

    public function active(): bool
    {
        $raw = is_file($this->path) ? trim((string) @file_get_contents($this->path)) : '';
        if ($raw === '' || !ctype_digit($raw)) {
            return false;
        }

        // A start in the future means the server's clock was changed.
        $age = $this->clock->now() - (int) $raw;

        return $age >= 0 && $age < self::EXPIRES_AFTER_SECONDS;
    }
}
