<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Mail;

use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Mail\DeliveryService;
use OpenSendForm\Mail\MessageBuilder;
use OpenSendForm\Mail\RetrySchedule;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Submission\SubmissionRepository;
use OpenSendForm\Tests\Support\FakeMailer;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Behavioural coverage of the delivery service: the success path, the
 * failure/backoff scheduling until the message expires, and the retry sweep selecting only due items. A fixed clock makes every
 * scheduled timestamp exact; the fake mailer means no real SMTP is touched.
 */
final class DeliveryServiceTest extends TestCase
{
    private const T0 = 1_700_000_000;

    private Database $db;
    private FixedClock $clock;
    private FakeMailer $mailer;
    private FormRepository $forms;
    private SubmissionRepository $submissions;
    /** @var array<string,mixed> */
    private array $form;

    protected function setUp(): void
    {
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();

        $this->clock = new FixedClock(self::T0);
        $this->mailer = new FakeMailer();
        $this->forms = new FormRepository($this->db, $this->clock);
        $this->submissions = new SubmissionRepository($this->db, $this->clock);

        $this->form = $this->forms->createForm('Contact', 'owner@example.com', ['https://example.com']);
    }

    public function testSuccessMarksSentAndSendsExpectedMessage(): void
    {
        $id = $this->storeSubmission(['name' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hi']);

        $result = $this->service()->attemptDelivery($id);

        self::assertSame(DeliveryService::RESULT_SENT, $result);

        $row = $this->submissions->findById($id);
        self::assertSame('sent', $row['status']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertSame(gmdate('Y-m-d H:i:s', self::T0), $row['last_attempt_at']);
        self::assertNull($row['next_attempt_at']);
        self::assertNull($row['last_error']);

        self::assertSame(1, $this->mailer->callCount());
        $call = $this->mailer->lastCall();
        self::assertSame('owner@example.com', $call['to']);
        self::assertSame('ada@example.com', $call['replyTo']);
        self::assertStringContainsString('Contact', $call['subject']);
        self::assertStringContainsString('Message: Hi', $call['textBody']);
    }

    public function testFailureMarksFailedAndSchedulesFirstBackoff(): void
    {
        $this->mailer->alwaysFail('smtp down');
        $id = $this->storeSubmission(['name' => 'Ada']);

        $result = $this->service()->attemptDelivery($id);

        self::assertSame(DeliveryService::RESULT_FAILED, $result);

        $row = $this->submissions->findById($id);
        self::assertSame('failed', $row['status']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertSame('smtp down', $row['last_error']);
        self::assertSame(gmdate('Y-m-d H:i:s', self::T0), $row['last_attempt_at']);
        // Backoff list '1,5,30': first failure waits 1 minute.
        self::assertSame(gmdate('Y-m-d H:i:s', self::T0 + 60), $row['next_attempt_at']);
    }

    /**
     * Try whenever an attempt is due, on a mail server that never works.
     *
     * @dataProvider periods
     *
     * @param list<int> $early The first attempts, in minutes after the submission.
     */
    public function testAMessageIsTriedUntilItExpires(int $days, array $early): void
    {
        $this->mailer->alwaysFail('smtp down');
        $this->forms->setKeepDays((int) $this->form['id'], $days);
        $id = $this->storeSubmission(['name' => 'Ada']);
        // MAIL_MAX_ATTEMPTS of an older version's config file means nothing any more.
        $service = $this->service(Config::fromEnvironment(['MAIL_MAX_ATTEMPTS' => '2']));

        $at = [];
        while (true) {
            self::assertSame(DeliveryService::RESULT_FAILED, $service->attemptDelivery($id));
            $at[] = ($this->clock->now() - self::T0) / 60;
            self::assertSame('{"name":"Ada"}', $this->content($id), 'kept for the next attempt');
            $next = $this->submissions->findById($id)['next_attempt_at'];
            if ($next === null) {
                break;
            }
            $this->clock->set((int) strtotime($next . ' UTC') - 1);
            self::assertSame(0, $service->retryDue()['attempted']);
            $this->clock->advance(1);
        }

        $end = $days * 1440;
        self::assertSame($early, array_slice($at, 0, 5)); // 1, 5, 30 and 120 minutes apart
        self::assertSame($end - 120, end($at), 'a last attempt shortly before it expires');
        $gaps = [];
        for ($i = 5; $i < count($at); $i++) {
            $gaps[] = $at[$i] - $at[$i - 1];
        }
        self::assertLessThanOrEqual(360, array_pop($gaps));
        self::assertSame(array_fill(0, count($gaps), 360), $gaps, 'every 6 hours');

        // Nothing is due after that, and an attempt by hand after the expiry sends
        // nothing: it deletes the message.
        $this->clock->set(self::T0 + $end * 60 - 1);
        self::assertSame(0, $service->retryDue()['attempted']);
        self::assertNotNull($this->content($id));
        $this->clock->advance(1);
        self::assertSame(0, $service->retryDue()['attempted']);
        self::assertSame(DeliveryService::RESULT_DEAD, $service->attemptDelivery($id));
        self::assertSame(count($at), $this->mailer->callCount());
        self::assertNull($this->content($id));
        $row = $this->submissions->findById($id);
        self::assertSame(['dead', 'smtp down', null], [$row['status'], $row['last_error'], $row['next_attempt_at']]);
    }

    /** @return array<string, array{int, list<int>}> */
    public static function periods(): array
    {
        return array_map(static fn (int $days): array => [$days, [0, 1, 6, 36, 156]], ['1 day' => 1, '3 days' => 3, '5 days' => 5]);
    }

    public function testTheConfiguredWaitsComeFirst(): void
    {
        self::assertSame(self::T0 + 7 * 60, RetrySchedule::next(1, self::T0, self::T0 + 86400, [7]));
        self::assertSame(self::T0 + 6 * 3600, RetrySchedule::next(2, self::T0, self::T0 + 86400, [7]));
    }

    public function testRetryByHandAfterTheLastAttemptPlansNoMore(): void
    {
        $expires = self::T0 + 3600;
        self::assertNull(RetrySchedule::next(9, self::T0, $expires, [1]));
        self::assertSame($expires - 600, RetrySchedule::next(1, $expires - 660, $expires, [1]));
    }

    public function testStoredErrorsNameOnlyTheRecipientAndTheServiceAddress(): void
    {
        $this->mailer->alwaysFail(
            '550 <ada@visitor.example>, "ada l"@visitor.example and ada%40visitor.example rejected by noreply@localhost for OWNER@example.com.'
        );
        $id = $this->storeSubmission(['email' => 'ada@visitor.example']);
        $this->service()->attemptDelivery($id);

        $error = $this->submissions->findById($id)['last_error'];
        self::assertStringNotContainsString('visitor.example', $error);
        self::assertStringContainsString('rejected by noreply@localhost for OWNER@example.com.', $error);
    }

    public function testTheMonitorsOwnMessageIsTriedOnceOnly(): void
    {
        $this->mailer->alwaysFail('smtp down');
        $id = $this->submissions->recordSubmission((int) $this->form['id'], null, '{"message":"probe"}', 'received', true);

        self::assertSame(DeliveryService::RESULT_DEAD, $this->service()->attemptDelivery($id));
        self::assertNull($this->content($id));
        $this->clock->advance(7200);
        self::assertSame(0, $this->service()->retryDue()['attempted']);
    }

    public function testAMessageThatIsGoneIsNeverSentEmpty(): void
    {
        $id = $this->storeSubmission(['name' => 'Ada']);
        $this->service()->attemptDelivery($id);

        self::assertSame(DeliveryService::RESULT_SKIPPED, $this->service()->attemptDelivery($id));
        self::assertSame(1, $this->mailer->callCount());
    }

    public function testRetryDueReattemptsOnlyDueItems(): void
    {
        $service = $this->service();

        $due = $this->storeSubmission(['name' => 'Due']);
        $notYet = $this->storeSubmission(['name' => 'Later']);

        // One is due in the past, one scheduled far in the future.
        $this->submissions->markFailed($due, 1, 'err', gmdate('Y-m-d H:i:s', self::T0), '2000-01-01 00:00:00');
        $this->submissions->markFailed($notYet, 1, 'err', gmdate('Y-m-d H:i:s', self::T0), '2999-01-01 00:00:00');

        $summary = $service->retryDue();

        self::assertSame(1, $summary['attempted']);
        self::assertSame(1, $summary[DeliveryService::RESULT_SENT]);
        self::assertSame('sent', $this->submissions->findById($due)['status']);
        self::assertSame('failed', $this->submissions->findById($notYet)['status']);
        self::assertSame(1, $this->mailer->callCount());
    }

    public function testRetryDueUsesClockWhenNoCutoffGiven(): void
    {
        $service = $this->service();
        $id = $this->storeSubmission(['name' => 'Ada']);
        $this->submissions->markFailed($id, 1, 'err', gmdate('Y-m-d H:i:s', self::T0), gmdate('Y-m-d H:i:s', self::T0 + 60));

        // Before the scheduled time: nothing due.
        $before = $service->retryDue();
        self::assertSame(0, $before['attempted']);

        // Advance past the schedule: now due.
        $this->clock->advance(120);
        $after = $service->retryDue();
        self::assertSame(1, $after['attempted']);
        self::assertSame(1, $after[DeliveryService::RESULT_SENT]);
    }

    public function testRetryDueSweepsNeverAttemptedReceivedWhenMailEnabled(): void
    {
        // A submission accepted while mail was off stays 'received' with
        // attempts = 0 and no next_attempt_at. With mail now enabled the sweep
        // must treat it as immediately due and deliver it.
        $service = $this->service();
        $id = $this->storeSubmission(['email' => 'ada@example.com', 'message' => 'Hi']);

        $summary = $service->retryDue();

        self::assertSame(1, $summary['attempted']);
        self::assertSame(1, $summary[DeliveryService::RESULT_SENT]);

        $row = $this->submissions->findById($id);
        self::assertSame('sent', $row['status']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertSame(1, $this->mailer->callCount());
    }

    public function testRetryDueSkipsReceivedWhenMailStillDisabled(): void
    {
        // Same never-attempted row, but mail is still disabled: the sweep must
        // skip it untouched — no attempt burned, no backoff started.
        $config = Config::fromEnvironment([
            'MAIL_ENABLED'               => '0',
            'MAIL_RETRY_BACKOFF_MINUTES' => '1,5,30',
        ]);
        $service = $this->service($config);
        $id = $this->storeSubmission(['email' => 'ada@example.com', 'message' => 'Hi']);

        $summary = $service->retryDue();

        self::assertSame(1, $summary['attempted']);
        self::assertSame(1, $summary[DeliveryService::RESULT_SKIPPED]);
        self::assertSame(0, $summary[DeliveryService::RESULT_SENT]);

        $row = $this->submissions->findById($id);
        self::assertSame('received', $row['status']);
        self::assertSame(0, (int) $row['attempts']);
        self::assertNull($row['next_attempt_at']);
        self::assertNull($row['last_attempt_at']);
        self::assertSame(0, $this->mailer->callCount());
    }

    public function testMissingSubmissionIsSkipped(): void
    {
        self::assertSame(DeliveryService::RESULT_SKIPPED, $this->service()->attemptDelivery(999));
        self::assertSame(0, $this->mailer->callCount());
    }

    public function testTheMessageIsDeletedAtOnceOnSuccess(): void
    {
        $id = $this->storeSubmission(['name' => 'Ada']);

        self::assertSame(DeliveryService::RESULT_SENT, $this->service()->attemptDelivery($id));
        self::assertNull($this->content($id));
    }

    // --- Helpers ----------------------------------------------------------

    private function service(?Config $config = null): DeliveryService
    {
        $config ??= Config::fromEnvironment([
            'MAIL_RETRY_BACKOFF_MINUTES' => '1,5,30',
        ]);

        return new DeliveryService(
            $this->submissions,
            $this->forms,
            new MessageBuilder(),
            $this->mailer,
            $config,
            $this->clock
        );
    }

    /** The stored message, read from the database itself. */
    private function content(int $id): ?string
    {
        return $this->db->fetchOne('SELECT content FROM submissions WHERE id = :id', ['id' => $id])['content'];
    }

    /**
     * @param array<string,string> $fields
     */
    private function storeSubmission(array $fields): int
    {
        return $this->submissions->recordSubmission(
            (int) $this->form['id'],
            'https://example.com',
            (string) json_encode($fields),
            'received'
        );
    }
}
