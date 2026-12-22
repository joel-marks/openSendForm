<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Mail;

use OpenSendForm\Clock\SystemClock;
use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Mail\DeliveryService;
use OpenSendForm\Mail\MessageBuilder;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Submission\SubmissionRepository;
use OpenSendForm\Tests\Support\FakeMailer;
use OpenSendForm\Tests\Support\WithoutExtension;
use PHPUnit\Framework\TestCase;

/**
 * A host that turns mbstring off after installation: no submission is lost or
 * uses up its retries, the dashboard says what is wrong, and everything is sent
 * once the extension is back.
 */
final class MissingMbstringTest extends TestCase
{
    private string $dbPath;
    private Database $db;
    private int $formId;

    protected function setUp(): void
    {
        $this->dbPath = (string) tempnam(sys_get_temp_dir(), 'osf_mb_');
        $this->db = Database::connect('sqlite:' . $this->dbPath);
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $this->formId = (int) (new FormRepository($this->db))
            ->createForm('Kontakt', 'owner@example.com', ['https://example.com'])['id'];
    }

    protected function tearDown(): void
    {
        unlink($this->dbPath);
    }

    public function testSubmissionsWaitUntrackedAndAreSentOnceItIsBack(): void
    {
        $new = $this->submission('received');
        $failed = $this->submission('failed');
        $this->db->execute(
            "UPDATE submissions SET attempts = 4, next_attempt_at = '2020-01-01 00:00:00' WHERE id = :id",
            ['id' => $failed]
        );

        $retry = WithoutExtension::osf('mbstring', ['mail:retry', '--quiet'], $this->env());

        self::assertSame(0, $retry['code'], $retry['stderr']);
        self::assertStringContainsString('skipped 2', $retry['stdout']);
        self::assertStringContainsString('"mbstring"', $retry['stderr']);
        self::assertSame(['received', 0], $this->state($new));
        self::assertSame(['failed', 4], $this->state($failed));

        $mailer = new FakeMailer();
        $config = Config::fromValues(['APP_ENV' => 'testing', 'APP_SECRET' => 's']);
        $summary = (new DeliveryService(
            new SubmissionRepository($this->db),
            new FormRepository($this->db),
            new MessageBuilder(),
            $mailer,
            $config,
            new SystemClock()
        ))->retryDue();

        self::assertSame(2, $summary['sent']);
        self::assertSame(2, $mailer->callCount());
        self::assertSame(['sent', 1], $this->state($new));
    }

    public function testTheDashboardAndOtherPagesStillWorkAndSayWhatIsWrong(): void
    {
        $this->submission('received');
        $dead = $this->submission('dead');
        $this->db->execute(
            'UPDATE submissions SET last_error = :e WHERE id = :id',
            ['e' => str_repeat('é long error ', 20), 'id' => $dead]
        );

        $result = WithoutExtension::code('mbstring', $this->pagesScript(), $this->env());

        self::assertSame('', $result['stderr']);
        $pages = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([200, 200, 200], array_column($pages, 0));
        [$dashboard, $submissions, $status] = array_column($pages, 1);
        self::assertStringContainsString('"mbstring" extension is missing', html_entity_decode($dashboard));
        self::assertStringContainsString('é long error', $dashboard);
        self::assertStringContainsString('é long error', $submissions);
        self::assertStringContainsString('Text handling (mbstring)', $status);
        self::assertStringContainsString('Action needed', $status);
    }

    /**
     * Signs in and prints three admin pages as JSON.
     */
    private function pagesScript(): string
    {
        return <<<'PHP'
            use OpenSendForm\Auth\AdminRepository;
            use OpenSendForm\Auth\PasswordHasher;
            use OpenSendForm\Auth\RecoveryCodes;

            $db = OpenSendForm\Storage\Database::connect(getenv('DB_DSN'));
            $hasher = new PasswordHasher(PASSWORD_BCRYPT);
            (new AdminRepository($db, $hasher, new RecoveryCodes($hasher)))
                ->createAdmin('boss@example.com', 'The Boss', 'correct-horse-battery-staple');
            $app = OpenSendForm\AppFactory::create(
                OpenSendForm\Config::fromValues(['APP_ENV' => 'testing', 'APP_SECRET' => 's']),
                $db,
                session: new OpenSendForm\Tests\Support\FakeSession()
            );
            $request = static fn (string $method, string $path) => (new Slim\Psr7\Factory\ServerRequestFactory())
                ->createServerRequest($method, $path)->withHeader('Accept', 'text/html');
            preg_match('/name="_csrf" value="(\w+)"/', (string) $app->handle($request('GET', '/admin/login'))->getBody(), $m);
            $app->handle($request('POST', '/admin/login')->withParsedBody(
                ['_csrf' => $m[1], 'email' => 'boss@example.com', 'password' => 'correct-horse-battery-staple']
            ));
            $pages = [];
            foreach (['/admin', '/admin/submissions', '/admin/status/environment'] as $path) {
                $response = $app->handle($request('GET', $path));
                $pages[] = [$response->getStatusCode(), (string) $response->getBody()];
            }
            echo json_encode($pages);
            PHP;
    }

    private function submission(string $status): int
    {
        return (new SubmissionRepository($this->db))
            ->recordSubmission($this->formId, '203.0.113.7', null, null, '{"message":"Hej"}', $status);
    }

    /**
     * @return array{string, int}
     */
    private function state(int $id): array
    {
        $row = (array) (new SubmissionRepository($this->db))->findById($id);

        return [(string) $row['status'], (int) $row['attempts']];
    }

    /**
     * @return array<string, string>
     */
    private function env(): array
    {
        return ['DB_DSN' => 'sqlite:' . $this->dbPath, 'XDEBUG_MODE' => 'off'];
    }
}
