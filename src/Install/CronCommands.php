<?php

declare(strict_types=1);

namespace OpenSendForm\Install;

/**
 * The two scheduled-task (cron) commands, built with real absolute paths
 * derived at runtime from this install's own location — the single source for
 * the copy-paste command block shown both by the installer's Scheduled tasks
 * step and by the admin Email settings page post-install.
 *
 * The PHP CLI binary is PHP_BINARY when that names a command-line PHP. Under a web
 * SAPI it is often php-fpm, php-cgi or lsphp, which cron cannot use; then it is
 * the common cPanel path and the pages ask the user to confirm it. bin/osf is resolved from the project root two levels up from
 * this file, so the paths point at wherever the app was extracted with no
 * manual entry.
 *
 * Both commands carry --quiet: cPanel emails whatever a cron job prints to
 * stdout, so a quiet run that finds nothing noteworthy prints nothing and sends
 * no mail. Output — and therefore an email — means something needs attention.
 */
final class CronCommands
{
    private const USUAL_BINARY = '/usr/local/bin/php';

    public function __construct(private string $binary = PHP_BINARY)
    {
    }

    /** Whether the PHP path is known to be a command-line PHP, not a guess. */
    public function detected(): bool
    {
        return preg_match('~/php(-cli)?[\d.]*$~D', $this->binary) === 1;
    }

    /** The PHP CLI binary to bake into the cron commands. */
    public function phpBinary(): string
    {
        return $this->detected() ? $this->binary : self::USUAL_BINARY;
    }

    /** The installation's root directory (where the app was extracted). */
    public static function installRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /** Absolute path to this install's bin/osf CLI. */
    public static function osfPath(): string
    {
        return self::installRoot() . '/bin/osf';
    }

    /** The synthetic-monitoring cron command, verbatim and copy-paste ready. */
    public function monitorCommand(): string
    {
        return $this->phpBinary() . ' ' . self::osfPath() . ' monitor:run --quiet';
    }

    /** The mail-retry cron command, verbatim and copy-paste ready. */
    public function retryCommand(): string
    {
        return $this->phpBinary() . ' ' . self::osfPath() . ' mail:retry --quiet';
    }
}
