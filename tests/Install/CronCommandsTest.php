<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Install;

use OpenSendForm\Install\CronCommands;
use PHPUnit\Framework\TestCase;

/**
 * The cron commands must never name a web-server PHP: cron cannot run one.
 */
final class CronCommandsTest extends TestCase
{
    /**
     * @dataProvider binaries
     */
    public function testOnlyACommandLinePhpIsUsed(string $binary, bool $usable): void
    {
        $cron = new CronCommands($binary);

        self::assertSame($usable, $cron->detected());
        self::assertSame($usable ? $binary : '/usr/local/bin/php', $cron->phpBinary());
        self::assertStringStartsWith($cron->phpBinary() . ' /', $cron->monitorCommand());
        self::assertStringEndsWith('/bin/osf mail:retry --quiet', $cron->retryCommand());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function binaries(): array
    {
        return [
            'plain'         => ['/usr/bin/php', true],
            'cPanel ea-php' => ['/opt/cpanel/ea-php83/root/usr/bin/php', true],
            'versioned'     => ['/usr/bin/php8.3', true],
            'MacPorts'      => ['/opt/local/bin/php83', true],
            'php-cli'       => ['/usr/bin/php-cli', true],
            'FPM'           => ['/opt/cpanel/ea-php83/root/usr/sbin/php-fpm', false],
            'versioned FPM' => ['/usr/sbin/php-fpm8.3', false],
            'CGI'           => ['/opt/cpanel/ea-php83/root/usr/bin/php-cgi', false],
            'LiteSpeed'     => ['/opt/alt/php83/usr/bin/lsphp', false],
            'Apache module' => ['/usr/sbin/httpd', false],
            'unknown'       => ['', false],
        ];
    }

    public function testBothPagesSayWhenThePathIsAGuess(): void
    {
        $guess = new CronCommands('/usr/sbin/php-fpm');
        foreach (['install/scheduled', 'admin/mail'] as $page) {
            $template = (string) file_get_contents(dirname(__DIR__, 2) . "/templates/{$page}.php");
            self::assertStringContainsString("require __DIR__ . '/../_shared/cron_php_note.php'", $template);
        }

        self::assertStringContainsString('Confirm the PHP path', $this->note($guess));
        self::assertStringContainsString('Ask your host', $this->note($guess));
        self::assertStringNotContainsString('php-fpm', $this->note($guess));
        self::assertStringNotContainsString('could not', $this->note(new CronCommands('/usr/bin/php')));
        foreach ([$guess, new CronCommands('/usr/bin/php')] as $cron) {
            self::assertStringContainsString('https://opensendform.com/guides/install', $this->note($cron));
        }
    }

    private function note(CronCommands $cron): string
    {
        require_once dirname(__DIR__, 2) . '/src/Admin/helpers.php';
        ob_start();
        require dirname(__DIR__, 2) . '/templates/_shared/cron_php_note.php';

        return (string) preg_replace('/\s+/', ' ', (string) ob_get_clean());
    }
}
