<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Docs;

use OpenSendForm\Auth\AuthService;
use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Privacy\Sweep;
use OpenSendForm\RateLimit\RateLimiter;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Submit\Stages\RateLimitStage;
use OpenSendForm\Submit\SubmitContext;
use OpenSendForm\Tests\Support\FixedClock;
use OpenSendForm\Update\UpdateChecker;
use OpenSendForm\Update\Upgrader;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Every period in the data protection guide must be the one in the code. Each is
 * listed here with the words around it, built from the constants. A period that is
 * not on the list fails too, so a new one cannot be added without its source.
 */
final class DataProtectionGuideTest extends TestCase
{
    /** A number (digits or a word) with a unit of time. */
    private const PERIOD = '/\b(?:\d+|an?|one|two|three|four|five|six|seven|ten|twelve|fourteen|thirty|sixty|ninety)[ -]+'
        . '(?:second|minute|hour|day|week|month|year)s?\b/i';

    public function testEveryPeriodInTheGuideIsTheOneInTheCode(): void
    {
        self::assertSame([], self::problems(self::guide(), self::phrases()));
    }

    public function testADifferentPeriodIsFound(): void
    {
        $phrases = self::phrases();
        foreach (array_keys($phrases) as $phrase) {
            // The guide changes, the code does not.
            $changed = preg_replace_callback('/\d+/', static fn (array $m): string => (string) ($m[0] + 1), $phrase);
            $guide = str_replace($phrase, (string) $changed, self::guide());
            self::assertNotSame([], self::problems($guide, $phrases), $phrase);
        }

        // A period that nobody has traced to the code.
        self::assertNotSame([], self::problems(self::guide() . "\nLogs are deleted after two weeks.", $phrases));
    }

    /**
     * What the guide must say, and how often.
     *
     * @return array<string, int>
     */
    private static function phrases(): array
    {
        $min = FormRepository::KEEP_DAYS_MIN;
        $max = FormRepository::KEEP_DAYS_MAX;
        $keep = FormRepository::KEEP_DAYS_DEFAULT;
        $others = array_values(array_diff(range($min, $max), [$keep]));
        $lastOther = array_pop($others);
        $record = Sweep::RECORD_DAYS;
        $copy = Sweep::COPY_DAYS;
        $copies = Upgrader::BACKUPS_KEPT;
        $defaults = Config::fromValues([]);
        $test = min($defaults->monitorRetentionDays(), Sweep::RECORD_DAYS);
        $login = self::whole($defaults->rateLoginWindowSeconds(), 60);
        [$ip, $form] = self::sendingWindows();
        $ip = self::whole($ip, 60);
        $form = self::whole($form, 3600);
        $idle = self::whole(self::sessionDefault('idleTimeoutSeconds'), 60);
        $session = self::whole(self::sessionDefault('absoluteTimeoutSeconds'), 3600);
        $sweep = self::whole(Sweep::INTERVAL_SECONDS, 3600);
        $update = self::whole(UpdateChecker::INTERVAL_SECONDS, 3600);

        return [
            // In short
            "is kept for {$min} to {$max} days, as you choose for each form" => 1,
            "A record of each delivery, without the message, is deleted after {$record} days" => 1,
            // How information flows
            "deleted at the first clean-up after {$ip} minute |" => 1,
            "| {$keep} days, unless you set the form to " . implode(', ', $others) . " or {$lastOther} days |" => 1,
            "| {$record} days after the message was delivered or deleted |" => 2, // also in What is stored
            "| {$copy} days, and only the {$copies} newest." => 1,
            // What is stored
            "Otherwise after {$keep} days, or the {$min} to {$max} days that you set for the form |" => 1,
            "| After {$ip} minute for the IP address and {$form} hour for the form, at the next clean-up |" => 1,
            "| After {$copy} days. An upgrade also deletes all but the {$copies} newest |" => 1,
            "| After {$login} minutes, at the next clean-up |" => 1,
            "after {$idle} minutes without use, and after {$session} hours in any case" => 1,
            "the record after {$test} days |" => 1,
            "if it has not run for {$sweep} hour." => 1,
            // Third parties
            "| Every {$update} hours, and when an administrator opens the update pages." => 1,
            // Rights of individuals
            "They are deleted after {$copy} days." => 1,
            // Checklist: the law, not the code
            'within 72 hours of finding out' => 1,
            // Text to copy
            "your message is kept for up to [{$keep} days]" => 1,
            "without your message, is deleted after {$record} days" => 1,
            "Undelivered messages: [{$keep} days]. Delivery records without the message: {$record} days."
                . " Copies of the database made by upgrades: {$copy} days." => 1,
        ];
    }

    /**
     * @param array<string, int> $phrases
     *
     * @return list<string>
     */
    private static function problems(string $guide, array $phrases): array
    {
        $problems = [];
        foreach ($phrases as $phrase => $count) {
            if (substr_count($guide, $phrase) !== $count) {
                $problems[] = "The code says that the guide must have this {$count} time(s): {$phrase}";
            }
        }
        foreach (explode("\n", str_replace(array_keys($phrases), '', $guide)) as $line) {
            if (preg_match(self::PERIOD, $line, $m) === 1) {
                $problems[] = "\"{$m[0]}\" is not traced to the code: {$line}";
            }
        }

        return $problems;
    }

    private static function guide(): string
    {
        return (string) file_get_contents(
            dirname(__DIR__, 2) . '/docs/src/content/docs/guides/data-protection.mdx'
        );
    }

    /**
     * The windows of the sending limits, as the rows really carry them.
     *
     * @return array{0: int, 1: int} Seconds, for the IP address and for the form.
     */
    private static function sendingWindows(): array
    {
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $context = new SubmitContext((new ServerRequestFactory())->createServerRequest('POST', '/'), 'osf_test');
        $context->form = ['form_key' => 'osf_test'];
        (new RateLimitStage(new RateLimiter($db, new FixedClock(), 'secret'), Config::fromValues([])))->process($context);

        $rows = $db->fetchAll('SELECT bucket FROM rate_counters');
        $windows = array_map(static fn (array $row): int => (int) $row['bucket'], $rows);
        sort($windows);
        self::assertCount(2, $windows);

        return [$windows[0], $windows[1]];
    }

    /** AppFactory passes the same values; see testTheSessionTimesAreTheOnesInUse. */
    private static function sessionDefault(string $name): int
    {
        foreach ((new \ReflectionMethod(AuthService::class, '__construct'))->getParameters() as $parameter) {
            if ($parameter->getName() === $name) {
                return (int) $parameter->getDefaultValue();
            }
        }
        self::fail("AuthService has no {$name}");
    }

    public function testTheSessionTimesAreTheOnesInUse(): void
    {
        self::assertMatchesRegularExpression(
            '/rateLoginWindowSeconds\(\),(?:\s*\/\/[^\n]*)*\s*' . self::sessionDefault('idleTimeoutSeconds')
                . ',\s*' . self::sessionDefault('absoluteTimeoutSeconds') . ',/',
            (string) file_get_contents(dirname(__DIR__, 2) . '/src/AppFactory.php')
        );
    }

    private static function whole(int $seconds, int $unit): int
    {
        self::assertSame(0, $seconds % $unit, "The guide needs another unit for {$seconds} seconds");

        return intdiv($seconds, $unit);
    }

    // --- Wording ----------------------------------------------------------

    public function testNothingClaimsToBeCompliant(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [
            'README.md', 'docs/src/content/docs/index.mdx', 'docs/src/content/docs/guides/index.mdx',
            'docs/src/content/docs/guides/data-protection.mdx', 'docs/src/components/DataFlow.astro',
            'templates/admin/form_edit.php', '.github/release-notes/v0.8.0.md',
        ];
        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression(
                '/GDPR[\s-]+compliant|compliant\s+with\s+(?:the\s+)?(?:UK\s+)?GDPR/i',
                (string) file_get_contents($root . '/' . $file),
                $file
            );
        }

        self::assertStringContainsString('designed to support GDPR compliance', self::guide());
        self::assertStringContainsString('This page is information, not legal advice.', self::guide());
    }

    public function testTheReadmeTheLandingPageAndTheFormPageLinkToTheGuide(): void
    {
        $root = dirname(__DIR__, 2);
        $readme = (string) file_get_contents($root . '/README.md');
        self::assertStringContainsString(
            'https://opensendform.com/guides/data-protection/',
            substr($readme, 0, (int) strpos($readme, "\n## "))
        );
        foreach (['docs/src/content/docs/index.mdx', 'docs/src/content/docs/guides/index.mdx', 'templates/admin/form_edit.php'] as $file) {
            self::assertStringContainsString('/guides/data-protection/', (string) file_get_contents($root . '/' . $file), $file);
        }
    }
}
