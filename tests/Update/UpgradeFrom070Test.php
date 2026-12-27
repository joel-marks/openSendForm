<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Update;

use OpenSendForm\Mail\DeliveryService;
use OpenSendForm\Mail\MessageBuilder;
use OpenSendForm\Monitor\MonitorRepository;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Privacy\Sweep;
use OpenSendForm\Storage\Database;
use OpenSendForm\Submission\SubmissionRepository;
use OpenSendForm\Tests\Support\FakeMailer;
use OpenSendForm\Tests\Support\ReleaseFixture;
use PHPUnit\Framework\TestCase;

/**
 * Migration 015 on a database that the released 0.7.0 made (tests/fixtures/0.7.0.sql),
 * through the upgrade itself, and back again.
 */
final class UpgradeFrom070Test extends TestCase
{
    private const DAY = 86400;

    private ReleaseFixture $fixture;
    private string $before;

    protected function setUp(): void
    {
        $this->fixture = new ReleaseFixture(
            '0.7.0',
            ['migrations/015_data_protection.sql' => null],
            (string) file_get_contents(dirname(__DIR__) . '/fixtures/0.7.0.sql')
        );
        $this->fixture->clock->set(1_700_100_000);
        $this->before = $this->dump();
        self::assertStringContainsString('Secret of Sent', $this->before);
        self::assertStringContainsString('203.0.113.7', $this->before);

        $upgrader = $this->fixture->upgrader();
        $upgrader->stage($this->fixture->zip('0.8.0'));
        $upgrader->start();
        self::assertSame('done', $this->fixture->run()['status']);
    }

    protected function tearDown(): void
    {
        $this->fixture->destroy();
    }

    public function testStoredAddressesBrowsersAndDeliveredMessagesAreGone(): void
    {
        $file = (string) file_get_contents($this->fixture->dbPath);
        foreach ([
            'Secret of Sent', 'Secret of Probe', 'sent@visitor.example', // delivered, or the monitor's own
            '203.0.113.', '2001:db8', '198.51.100.9', 'Browser of', 'adminlogin', // who they were
        ] as $needle) {
            self::assertStringNotContainsString($needle, $file, $needle . ' is still in the database file');
        }

        $db = $this->fixture->database();
        self::assertSame(
            [['retention_days' => 3, 'store_content' => 0]],
            $db->fetchAll('SELECT DISTINCT retention_days, store_content FROM forms')
        );
        self::assertSame([], $db->fetchAll('SELECT * FROM rate_counters'));
        self::assertSame([], $db->fetchAll("SELECT * FROM app_state WHERE name = 'compact'"), 'compacted by the upgrade');
    }

    public function testUndeliveredMessagesGetAFullPeriodFromTheFirstSweep(): void
    {
        $db = $this->fixture->database();
        $clock = $this->fixture->clock;
        $sweep = new Sweep($db, $clock, $this->fixture->config(['MAIL_FROM_ADDRESS' => 'forms@example.com']), null);
        self::assertCount(3, $db->fetchAll('SELECT id FROM submissions WHERE content IS NOT NULL'));

        $clock->advance(20 * self::DAY); // the first sweep may be late
        self::assertSame(['expired' => 0, 'errors' => []], array_intersect_key($sweep->run(), ['expired' => 1, 'errors' => 1]));
        $rows = $db->fetchAll('SELECT status, expires_at FROM submissions WHERE content IS NOT NULL ORDER BY id');
        $expiry = gmdate('Y-m-d H:i:s', $clock->now() + 3 * self::DAY);
        self::assertSame([
            ['status' => 'failed', 'expires_at' => $expiry], // was given up on: gets another chance
            ['status' => 'failed', 'expires_at' => $expiry],
            ['status' => 'received', 'expires_at' => $expiry],
        ], $rows);
        self::assertStringNotContainsString('visitor.example', serialize($db->fetchAll('SELECT last_error FROM submissions')));
        self::assertStringContainsString('refused by owner@example.com', serialize($db->fetchAll('SELECT last_error FROM submissions')));

        $clock->advance(3 * self::DAY - 1);
        $sweep->run();
        self::assertCount(3, $db->fetchAll('SELECT id FROM submissions WHERE content IS NOT NULL'));
        $clock->advance(1);
        self::assertSame(3, $sweep->run()['expired']);
        self::assertSame([], $db->fetchAll('SELECT id FROM submissions WHERE content IS NOT NULL'));
        self::assertStringNotContainsString('Secret of', (string) file_get_contents($this->fixture->dbPath));
    }

    public function testWhatWaitedIsDeliveredAfterTheUpgrade(): void
    {
        $db = $this->fixture->database();
        $config = $this->fixture->config(['SMTP_HOST' => 'localhost']);
        $clock = $this->fixture->clock;
        (new Sweep($db, $clock, $config, null))->run();
        $mailer = new FakeMailer();
        $delivery = new DeliveryService(
            new SubmissionRepository($db, $clock),
            new FormRepository($db, $clock),
            new MessageBuilder(),
            $mailer,
            $config,
            $clock
        );

        self::assertSame(3, $delivery->retryDue()[DeliveryService::RESULT_SENT]);
        foreach (['Dead', 'Failed', 'Received'] as $who) {
            self::assertStringContainsString('Secret of ' . $who, serialize($mailer->calls));
        }
        self::assertStringNotContainsString('Probe', serialize($mailer->calls));
        self::assertSame([], $db->fetchAll('SELECT id FROM submissions WHERE content IS NOT NULL'));
        // The state that the monitor had is still there.
        self::assertSame('failed', (new MonitorRepository($db))->lastPassiveState(2));
    }

    public function testGoingBackPutsTheOldDatabaseBack(): void
    {
        $upgrader = $this->fixture->upgrader('0.8.0');
        self::assertTrue($upgrader->rollbackRestoresDatabase());
        self::assertSame('rolled_back', $upgrader->rollBack()['status']);

        self::assertSame('0.7.0', $this->fixture->liveVersion());
        self::assertSame($this->before, $this->dump());
    }

    private function dump(): string
    {
        $db = Database::connect('sqlite:' . $this->fixture->dbPath);
        $all = [];
        foreach ($db->fetchAll("SELECT name, sql FROM sqlite_master WHERE type = 'table' ORDER BY name") as $table) {
            $all[$table['name']] = [$table['sql'], $db->fetchAll('SELECT * FROM "' . $table['name'] . '"')];
        }

        return serialize($all);
    }
}
