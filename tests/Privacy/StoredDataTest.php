<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Privacy;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Http\AfterResponse;
use OpenSendForm\Http\ErrorHandler;
use OpenSendForm\Privacy\Redact;
use OpenSendForm\Security\SubmitToken;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Submission\SubmissionRepository;
use OpenSendForm\Submit\SubmitContext;
use OpenSendForm\Tests\Support\FakeDnsChecker;
use OpenSendForm\Tests\Support\FakeMailer;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * What a visit leaves behind, table by table, and the sweep that a submission or a
 * dashboard visit starts on a site without cron.
 */
final class StoredDataTest extends TestCase
{
    private const VISITOR = ['203.0.113.77', '2001:db8::77', 'ada@visitor.example', 'visitor.example', 'BrowserOfAda'];

    private Database $db;
    private FixedClock $clock;
    private FakeMailer $mailer;
    private FakeSession $session;
    private App $app;
    /** @var array<string, mixed> */
    private array $form;

    protected function setUp(): void
    {
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $this->clock = new FixedClock();
        $this->mailer = new FakeMailer();
        $this->form = (new FormRepository($this->db))->createForm('Contact', 'owner@example.com', ['https://example.com']);
        $hasher = new PasswordHasher(PASSWORD_BCRYPT);
        (new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher)))
            ->createAdmin('boss@example.com', 'The Boss', 'correct-horse-battery-staple');
        $this->build();
    }

    public function testADeliveredMessageLeavesNothingAboutTheVisitor(): void
    {
        self::assertSame(200, $this->submit()->getStatusCode());
        self::assertSame(200, $this->submit('2001:db8::77')->getStatusCode());

        self::assertStringContainsString('Hushhush', $this->mailer->lastCall()['textBody'], 'it did arrive');
        $this->assertNowhere([...self::VISITOR, 'Hushhush', 'Adalbert'], $this->everything());
    }

    public function testAFailedDeliveryStoresTheMessageAndNothingElseAboutTheVisitor(): void
    {
        $this->mailer->alwaysFail('550 ada@visitor.example refused by owner@example.com');
        $this->submit();

        $all = $this->everything();
        foreach ($all['submissions'] as &$row) {
            self::assertStringContainsString('Hushhush', $row['content']);
            unset($row['content']);
        }
        $this->assertNowhere(self::VISITOR, $all);
    }

    public function testAFailedSignInStoresNoAddress(): void
    {
        self::assertSame(401, $this->signIn('wrong')->getStatusCode());
        self::assertSame(401, $this->signIn('wrong', 'stranger@visitor.example')->getStatusCode());

        $all = $this->everything();
        self::assertNotSame([], $all['rate_counters']);
        self::assertStringContainsString('boss@example.com', serialize($all['admins']));
        unset($all['admins']); // an account may hold its own address
        $this->assertNowhere(['boss@example.com', ...self::VISITOR], $all);
    }

    public function testTheHashOfAnAddressNeedsTheServersSecret(): void
    {
        $this->submit();
        $names = array_column($this->everything()['rate_counters'], 'bucket');
        foreach ($names as $name) {
            self::assertMatchesRegularExpression('/\A\d+:[0-9a-f]{64}\z/', $name);
            self::assertStringNotContainsString(hash('sha256', '203.0.113.77'), $name);
        }
        $this->db->execute('DELETE FROM rate_counters');
        $this->build(['APP_SECRET' => 'another secret']);
        $this->submit();
        self::assertSame([], array_intersect($names, array_column($this->everything()['rate_counters'], 'bucket')));
    }

    // --- Logs -------------------------------------------------------------

    public function testTheErrorLogNamesNobody(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'osf_log_');
        $before = ini_set('error_log', $log);
        try {
            (new ErrorHandler(new ResponseFactory()))(
                (new ServerRequestFactory())->createServerRequest('GET', '/'),
                new \RuntimeException('Boom for ada@visitor.example at 203.0.113.77 and [2001:db8::77]:25'),
                false,
                true,
                true
            );
            $line = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $before);
            unlink($log);
        }

        self::assertStringContainsString('Boom for [address removed] at [IP address removed]', $line);
        $this->assertNowhere(self::VISITOR, [$line]);
    }

    public function testRedactingKeepsWhatIsNotAnAddress(): void
    {
        $text = 'SQLSTATE[HY000]: at 12:30:45 in Foo::bar version 1.2.3';
        self::assertSame($text, Redact::forLog($text));
    }

    // --- Without cron -----------------------------------------------------

    public function testASubmissionStartsTheSweepAfterTheReply(): void
    {
        $old = $this->expired();

        $response = $this->submit();
        self::assertSame((string) strlen((string) $response->getBody()), $response->getHeaderLine('Content-Length'));
        self::assertNotNull($this->content($old), 'not before the reply is sent');
        $this->afterReply();
        self::assertNull($this->content($old));
        self::assertNotNull($this->db->fetchOne("SELECT 1 FROM app_state WHERE name = 'compact'"), 'never during a visit');

        // Not again within the hour.
        $next = $this->expired();
        $this->submit();
        $this->afterReply();
        self::assertNotNull($this->content($next));
    }

    public function testASweepThatFailsDoesNotReachTheVisitor(): void
    {
        $this->db->execute('DROP TABLE app_state');

        $response = $this->submit();
        self::assertSame([200, '{"ok":true}'], [$response->getStatusCode(), (string) $response->getBody()]);
        $this->expectOutputString('');
        $this->afterReply();
    }

    public function testARefusedRequestStartsNothing(): void
    {
        $old = $this->expired();
        $this->app->handle((new ServerRequestFactory())->createServerRequest('POST', '/v1/form/osf_nope/submit'));
        $this->afterReply();

        self::assertNotNull($this->content($old));
    }

    public function testADashboardVisitStartsTheSweepAndWarns(): void
    {
        $this->signIn('correct-horse-battery-staple');
        $old = $this->expired();
        $waiting = (new SubmissionRepository($this->db, $this->clock))
            ->recordSubmission((int) $this->form['id'], null, '{"message":"Secret"}', 'failed');
        $this->db->execute('UPDATE forms SET name = :n', ['n' => 'Contact <b>']);

        $page = (string) $this->app->handle((new ServerRequestFactory())->createServerRequest('GET', '/admin'))->getBody();

        self::assertNull($this->content($old));
        self::assertNull($this->db->fetchOne("SELECT 1 FROM app_state WHERE name = 'compact'"));
        $text = (string) preg_replace('/\s+/', ' ', strip_tags($page));
        self::assertStringContainsString('1 message from Contact &lt;b&gt; is not delivered yet. It will be deleted at '
            . gmdate('Y-m-d H:i:s', $this->clock->now() + 3 * 86400) . ' UTC if it cannot', $text);
        self::assertStringContainsString('1 message from Contact &lt;b&gt; could not be delivered and was deleted in the last 7 days', $text);
        self::assertStringNotContainsString('Secret', $page);

        $this->clock->advance(2 * 86400); // the session is a fake and does not expire here
        $this->signIn('correct-horse-battery-staple');
        $page = (string) $this->app->handle((new ServerRequestFactory())->createServerRequest('GET', '/admin'))->getBody();
        self::assertStringContainsString('less than 24 hours from now', $page);
        self::assertNotNull($this->content($waiting));
    }

    public function testTheDashboardSaysWhatHappensWhileSendingIsOff(): void
    {
        $this->build(['MAIL_ENABLED' => '0']);
        $this->signIn('correct-horse-battery-staple');
        $get = fn (): string => (string) preg_replace('/\s+/', ' ', (string) $this->app
            ->handle((new ServerRequestFactory())->createServerRequest('GET', '/admin'))->getBody());

        self::assertStringContainsString('each is deleted after the period set for its form (1 to 5 days)', $get());
        $this->session->set('admin.mail_nudge_dismissed', true);
        self::assertStringContainsString('Email sending is off.', $get());
        self::assertStringContainsString('each is deleted after the period set for its form (1 to 5 days)', $get());
    }

    // --- Helpers ----------------------------------------------------------

    /** @param array<string, string> $config */
    private function build(array $config = []): void
    {
        $this->session = new FakeSession();
        $this->app = AppFactory::create(
            Config::fromValues($config + ['APP_ENV' => 'testing', 'APP_SECRET' => 'secret', 'SMTP_HOST' => 'localhost']),
            $this->db,
            new FakeDnsChecker(true),
            $this->clock,
            $this->mailer,
            null,
            $this->session
        );
    }

    private function submit(string $ip = '203.0.113.77'): ResponseInterface
    {
        $token = (new SubmitToken('secret', $this->clock, 3, 3600))->issue($this->form['form_key']);
        $this->clock->advance(3);

        return $this->app->handle((new ServerRequestFactory())
            ->createServerRequest('POST', '/v1/form/' . $this->form['form_key'] . '/submit', ['REMOTE_ADDR' => $ip])
            ->withHeader('Origin', 'https://example.com')
            ->withHeader('User-Agent', 'BrowserOfAda')
            ->withParsedBody([
                SubmitContext::FIELD_TOKEN => $token,
                'name'    => 'Adalbert',
                'email'   => 'ada@visitor.example',
                'message' => 'Hushhush',
            ]));
    }

    private function signIn(string $password, string $email = 'boss@example.com'): ResponseInterface
    {
        $page = (string) $this->app->handle((new ServerRequestFactory())->createServerRequest('GET', '/admin/login'))->getBody();
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page, $m);

        return $this->app->handle((new ServerRequestFactory())
            ->createServerRequest('POST', '/admin/login', ['REMOTE_ADDR' => '203.0.113.77'])
            ->withParsedBody(['_csrf' => $m[1] ?? '', 'email' => $email, 'password' => $password]));
    }

    private function afterReply(): void
    {
        $this->app->getContainer()?->get(AfterResponse::class)->process();
    }

    /** A message whose period is over, but that nothing has deleted yet. */
    private function expired(): int
    {
        $this->clock->advance(-4 * 86400);
        $id = (new SubmissionRepository($this->db, $this->clock))
            ->recordSubmission((int) $this->form['id'], null, '{"message":"Old"}', 'failed');
        $this->clock->advance(4 * 86400);

        return $id;
    }

    private function content(int $id): ?string
    {
        return $this->db->fetchOne('SELECT content FROM submissions WHERE id = :id', ['id' => $id])['content'];
    }

    /** @return array<string, list<array<string, mixed>>> Every row of every table. */
    private function everything(): array
    {
        $all = [];
        foreach ($this->db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'") as $table) {
            $all[$table['name']] = $this->db->fetchAll('SELECT * FROM "' . $table['name'] . '"');
        }

        return $all;
    }

    /**
     * @param list<string>        $needles
     * @param array<mixed, mixed> $haystack
     */
    private function assertNowhere(array $needles, array $haystack): void
    {
        foreach ($needles as $needle) {
            self::assertStringNotContainsStringIgnoringCase($needle, serialize($haystack));
        }
    }
}
