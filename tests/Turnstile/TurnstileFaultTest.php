<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Turnstile;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Install\ConfigWriter;
use OpenSendForm\Monitor\MonitorRepository;
use OpenSendForm\Monitor\MonitorService;
use OpenSendForm\Security\SubmitToken;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Submission\SubmissionRepository;
use OpenSendForm\Submit\SubmitContext;
use OpenSendForm\Tests\Support\FakeDnsChecker;
use OpenSendForm\Tests\Support\FakeMailer;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\FakeSleeper;
use OpenSendForm\Tests\Support\FakeTurnstileVerifier;
use OpenSendForm\Tests\Support\FixedClock;
use OpenSendForm\Tests\Support\InProcessHttpClient;
use OpenSendForm\Turnstile\TurnstileFaults;
use OpenSendForm\Turnstile\TurnstileKeys;
use OpenSendForm\Turnstile\TurnstileResult;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * A Turnstile set-up that cannot work (Cloudflare refuses the secret key, or PHP
 * has no curl) is not an outage: submissions are still accepted, but the fault is
 * recorded, shown to the admin, and mailed once when it starts and once when it ends.
 */
final class TurnstileFaultTest extends TestCase
{
    private const APP_SECRET = 'turnstile-fault-app-secret';
    private const PASSWORD = 'correct-horse-battery-staple';
    private const CF_SECRET = '0xTHE-SECRET-KEY';
    private const NEW_SECRET = '0xANOTHER-SECRET-KEY';

    private Database $db;
    private FixedClock $clock;
    private FormRepository $forms;
    private FakeTurnstileVerifier $verifier;
    private FakeMailer $alerts;
    private Config $config;
    private App $app;
    private int $formId;
    private string $formKey;

    protected function setUp(): void
    {
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $hasher = new PasswordHasher(PASSWORD_BCRYPT);
        (new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher)))
            ->createAdmin('boss@example.com', 'The Boss', self::PASSWORD);

        $this->clock = new FixedClock(1_700_000_000);
        $this->verifier = new FakeTurnstileVerifier();
        $this->alerts = new FakeMailer();
        $this->config = Config::fromValues([
            'APP_ENV'           => 'testing',
            'APP_SECRET'        => self::APP_SECRET,
            'MONITOR_SECRET'    => 'monitor-secret',
            'MONITOR_BASE_URL'  => 'http://localhost:8080',
            'MAIL_FROM_ADDRESS' => 'noreply@service.example',
            'RATE_IP_PER_MINUTE' => '1000',
        ]);
        $this->app = AppFactory::create(
            $this->config,
            $this->db,
            new FakeDnsChecker(true),
            $this->clock,
            new FakeMailer(),
            $this->verifier,
            new FakeSession()
        );

        $this->forms = new FormRepository($this->db);
        $form = $this->forms->createForm('Contact', 'owner@example.com', ['https://example.com']);
        $this->formId = (int) $form['id'];
        $this->formKey = (string) $form['form_key'];
        $this->forms->setTurnstile($this->formId, '0xSITE', self::CF_SECRET);
    }

    // --- Submissions --------------------------------------------------------

    /**
     * @dataProvider faults
     */
    public function testTheSubmissionIsAcceptedAndTheAdminIsWarned(TurnstileResult $fault, string $explanation): void
    {
        $this->submit($fault);

        self::assertSame(1, $this->submissions());
        $this->login();
        $dashboard = $this->get('/admin');
        self::assertStringContainsString('Turnstile is not protecting', $dashboard);
        self::assertStringContainsString('Contact', $dashboard);
        self::assertStringContainsString($explanation, $dashboard);
        $edit = $this->get("/admin/forms/{$this->formId}/edit");
        self::assertStringContainsString('Turnstile is not protecting this form', $edit);
        self::assertStringContainsString($explanation, $edit);
        self::assertStringNotContainsString(self::CF_SECRET, $dashboard . $edit);
        self::assertStringContainsString('not working', $this->get('/admin/forms'));
    }

    /**
     * @return array<string, array{TurnstileResult, string}>
     */
    public static function faults(): array
    {
        return [
            'secret refused' => [TurnstileResult::SECRET_REJECTED, 'does not accept the secret key'],
            'no curl'        => [TurnstileResult::CURL_MISSING, 'curl'],
        ];
    }

    public function testAnOutageIsNotAFaultAndDoesNotEndOne(): void
    {
        $this->submit(TurnstileResult::UNAVAILABLE);
        $this->login();
        self::assertStringNotContainsString('Turnstile is not protecting', $this->get('/admin'));

        $this->submit(TurnstileResult::SECRET_REJECTED);
        $this->submit(TurnstileResult::UNAVAILABLE);
        self::assertStringContainsString('Turnstile is not protecting', $this->get('/admin'));
    }

    /**
     * @dataProvider answers
     */
    public function testAnyRealAnswerEndsTheFault(TurnstileResult $answer, int $status): void
    {
        $this->submit(TurnstileResult::SECRET_REJECTED);
        $this->submit($answer, $status);

        $this->login();
        self::assertStringNotContainsString('Turnstile is not protecting', $this->get('/admin'));
        self::assertStringNotContainsString('Turnstile is not protecting', $this->get("/admin/forms/{$this->formId}/edit"));
    }

    /**
     * @return array<string, array{TurnstileResult, int}>
     */
    public static function answers(): array
    {
        return ['passed' => [TurnstileResult::VALID, 200], 'failed challenge' => [TurnstileResult::INVALID, 400]];
    }

    public function testAProblemWithRecordingTheFaultNeverCostsASubmission(): void
    {
        $this->db->execute('DROP TABLE monitor_checks');

        $this->submit(TurnstileResult::SECRET_REJECTED);

        self::assertSame(1, $this->submissions());
    }

    public function testAFaultIsNoEvidenceThatTheCronJobsRun(): void
    {
        $this->submit(TurnstileResult::SECRET_REJECTED);

        self::assertFalse((new MonitorRepository($this->db))->hasAnyCheck());
    }

    // --- Alerts -------------------------------------------------------------

    public function testOneAlertWhenItStartsAndOneWhenItEnds(): void
    {
        self::assertSame([], $this->alertsAfterARun());

        $this->submit(TurnstileResult::SECRET_REJECTED);
        $this->submit(TurnstileResult::SECRET_REJECTED);
        $started = $this->alertsAfterARun();
        self::assertCount(1, $started);
        self::assertSame('boss@example.com', $started[0]['to']);
        self::assertStringContainsString('TURNSTILE OFF: Contact', $started[0]['subject']);
        self::assertStringContainsString('does not accept the secret key', $started[0]['textBody']);
        self::assertStringNotContainsString(self::CF_SECRET, $started[0]['textBody']);

        // Still broken, for another reason even: nothing new to say.
        $this->submit(TurnstileResult::CURL_MISSING);
        self::assertSame([], $this->alertsAfterARun());

        $this->submit(TurnstileResult::VALID);
        $ended = $this->alertsAfterARun();
        self::assertCount(1, $ended);
        self::assertStringContainsString('RECOVERED: Contact', $ended[0]['subject']);

        self::assertSame([], $this->alertsAfterARun());
    }

    // --- Saving keys --------------------------------------------------------

    public function testARefusedSecretIsNotSaved(): void
    {
        $this->login();
        $this->verifier->returns(TurnstileResult::SECRET_REJECTED);

        $response = $this->save(['turnstile_secret' => self::NEW_SECRET, 'name' => 'Renamed']);

        self::assertSame(422, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('Cloudflare does not accept this', $body);
        self::assertStringNotContainsString(self::NEW_SECRET, $body);
        $form = (array) $this->forms->findById($this->formId);
        self::assertSame([self::CF_SECRET, 'Contact'], [$form['turnstile_secret'], $form['name']]);

        // The same for a form that does not exist yet.
        $response = $this->save(['turnstile_secret' => self::NEW_SECRET], '/admin/forms');
        self::assertSame(422, $response->getStatusCode());
        self::assertCount(1, $this->forms->listForms());
    }

    public function testAnAcceptedSecretIsSavedAndEndsTheFault(): void
    {
        $this->submit(TurnstileResult::SECRET_REJECTED);
        $this->alertsAfterARun();
        $this->login();
        // The made-up token is refused, which shows that the secret was fine.
        $this->verifier->returns(TurnstileResult::INVALID);

        self::assertSame(302, $this->save(['turnstile_secret' => self::NEW_SECRET])->getStatusCode());

        self::assertSame(self::NEW_SECRET, $this->verifier->calls[1]['secret']);
        self::assertSame(self::NEW_SECRET, $this->forms->findById($this->formId)['turnstile_secret']);
        $dashboard = $this->get('/admin');
        self::assertStringNotContainsString('Turnstile is not protecting', $dashboard);
        self::assertStringNotContainsString('could not be checked', $dashboard);
        self::assertCount(1, $this->alertsAfterARun());
    }

    public function testDuringAnOutageTheSecretIsSavedWithANotice(): void
    {
        $this->login();
        $this->verifier->returns(TurnstileResult::UNAVAILABLE);

        self::assertSame(302, $this->save(['turnstile_secret' => self::NEW_SECRET])->getStatusCode());

        self::assertSame(self::NEW_SECRET, $this->forms->findById($this->formId)['turnstile_secret']);
        self::assertStringContainsString('could not be checked', $this->get('/admin/forms'));
    }

    public function testWithoutCurlTurnstileCannotBeTurnedOn(): void
    {
        $this->login();
        $this->verifier->returns(TurnstileResult::CURL_MISSING);

        $response = $this->save(['turnstile_secret' => self::NEW_SECRET], '/admin/forms');

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Turnstile cannot be turned on', (string) $response->getBody());
        self::assertCount(1, $this->forms->listForms());
    }

    public function testOtherEditsNeedNoCheckAndStayPossible(): void
    {
        $this->login();
        $this->verifier->returns(TurnstileResult::CURL_MISSING);

        self::assertSame(302, $this->save(['name' => 'Renamed'])->getStatusCode());

        self::assertSame(0, $this->verifier->callCount());
        self::assertSame('Renamed', $this->forms->findById($this->formId)['name']);
    }

    public function testSavingAgainRechecksAFaultyForm(): void
    {
        $this->submit(TurnstileResult::CURL_MISSING);
        $this->login();

        // Not fixed yet: the form can still be edited, and the warning stays.
        self::assertSame(302, $this->save(['name' => 'Renamed'])->getStatusCode());
        self::assertStringContainsString('Turnstile is not protecting', $this->get('/admin'));

        $this->verifier->returns(TurnstileResult::INVALID);
        $this->save([]);
        self::assertStringNotContainsString('Turnstile is not protecting', $this->get('/admin'));
    }

    public function testTurningTurnstileOffEndsTheFault(): void
    {
        $this->submit(TurnstileResult::SECRET_REJECTED);
        $this->login();

        $this->save(['turnstile_sitekey' => '']);

        self::assertStringNotContainsString('Turnstile is not protecting', $this->get('/admin'));
    }

    public function testTheSwitchKeepsTheKeysAndEndsTheFault(): void
    {
        $this->submit(TurnstileResult::SECRET_REJECTED);
        $this->alertsAfterARun();
        $this->login();
        $calls = $this->verifier->callCount();

        self::assertSame(302, $this->save(['turnstile_on' => '0'])->getStatusCode());

        $form = (array) $this->forms->findById($this->formId);
        self::assertSame([0, '0xSITE', self::CF_SECRET], [$form['turnstile_enabled'], $form['turnstile_sitekey'], $form['turnstile_secret']]);
        self::assertSame($calls, $this->verifier->callCount(), 'Cloudflare is not asked about a form that does not use it.');
        foreach (['/admin', '/admin/forms', "/admin/forms/{$this->formId}/edit"] as $page) {
            self::assertStringNotContainsString('not protecting', $this->get($page));
        }
        self::assertStringContainsString('RECOVERED', $this->alertsAfterARun()[0]['subject']);

        // On again, with the saved secret: asked first, and refused.
        $this->verifier->returns(TurnstileResult::SECRET_REJECTED);
        $response = $this->save(['turnstile_on' => '1']);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Cloudflare does not accept', (string) $response->getBody());
        self::assertSame(0, $this->forms->findById($this->formId)['turnstile_enabled']);

        $this->verifier->returns(TurnstileResult::INVALID);
        self::assertSame(302, $this->save(['turnstile_on' => '1'])->getStatusCode());
        self::assertTrue(TurnstileKeys::on((array) $this->forms->findById($this->formId)));
    }

    public function testOnWithoutBothKeysIsRefusedAndKeepsWhatWasTyped(): void
    {
        $this->forms->setTurnstile($this->formId, null, null);
        $this->login();
        foreach ([['', ''], ['0xNEW', ''], ['', 'typed']] as [$sitekey, $secret]) {
            $response = $this->save(['turnstile_on' => '1', 'turnstile_sitekey' => $sitekey, 'turnstile_secret' => $secret, 'name' => 'Renamed']);
            self::assertSame(422, $response->getStatusCode());
            $body = (string) $response->getBody();
            self::assertStringContainsString('Turnstile needs both a site key and a secret key. Enter both, or turn it off.', $body);
            self::assertStringContainsString('value="Renamed"', $body);
            self::assertMatchesRegularExpression('~id="turnstile_on"[^>]* checked>~', $body);
        }
        self::assertSame('Contact', $this->forms->findById($this->formId)['name']);
        self::assertSame(0, $this->verifier->callCount());
    }

    public function testClearingTheSiteKeyWhileOffDeletesBothKeys(): void
    {
        $this->login();
        $this->save(['turnstile_on' => '0', 'turnstile_sitekey' => '']);

        $form = (array) $this->forms->findById($this->formId);
        self::assertSame([0, null, null], [$form['turnstile_enabled'], $form['turnstile_sitekey'], $form['turnstile_secret']]);
    }

    public function testANewFormDoesNotInheritTheFaultOfADeletedOne(): void
    {
        $this->submit(TurnstileResult::SECRET_REJECTED);
        $this->alertsAfterARun();
        $this->login();
        $this->post("/admin/forms/{$this->formId}/delete", []);

        // SQLite gives the next form the same id.
        self::assertSame($this->formId, (int) $this->forms->createForm('Next', 'a@example.com', ['https://a.example'])['id']);
        self::assertStringNotContainsString('Turnstile is not protecting', $this->get('/admin'));
        self::assertSame([], $this->alertsAfterARun());
    }

    // --- Harness ------------------------------------------------------------

    private function submit(TurnstileResult $result, int $expected = 200): void
    {
        $this->verifier->returns($result);
        $token = (new SubmitToken(self::APP_SECRET, $this->clock, 3, 3600))->issue($this->formKey);
        $this->clock->advance(5);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', "/v1/form/{$this->formKey}/submit", ['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withHeader('Origin', 'https://example.com');
        $request->getBody()->write(http_build_query([
            SubmitContext::FIELD_TOKEN     => $token,
            SubmitContext::FIELD_TURNSTILE => 'cf-token',
            'email'                        => 'ada@example.com',
        ]));
        $request->getBody()->rewind();

        self::assertSame($expected, $this->app->handle($request)->getStatusCode());
    }

    private function submissions(): int
    {
        return (int) ($this->db->fetchOne('SELECT COUNT(*) AS c FROM submissions WHERE is_synthetic = 0')['c'] ?? 0);
    }

    /**
     * One run of the hourly monitor.
     *
     * @return array<int, array<string, mixed>> The emails it sent.
     */
    private function alertsAfterARun(): array
    {
        $before = count($this->alerts->calls);
        $hasher = new PasswordHasher(PASSWORD_BCRYPT);
        $summary = (new MonitorService(
            new InProcessHttpClient($this->app, 'http://localhost:8080'),
            $this->forms,
            new SubmissionRepository($this->db),
            new MonitorRepository($this->db),
            $this->alerts,
            new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher)),
            $this->config,
            new ConfigWriter(sys_get_temp_dir() . '/osf-unused-config.php'),
            $this->clock,
            new FakeSleeper($this->clock),
            new TurnstileFaults($this->db, $this->clock)
        ))->run();
        $sent = array_slice($this->alerts->calls, $before);
        self::assertSame($sent !== [], $summary['state_changed']);
        self::assertStringContainsString($sent === [] ? 'Healthy' : 'Turnstile', MonitorService::headline($summary));

        return $sent;
    }

    private function login(): void
    {
        $this->post('/admin/login', ['email' => 'boss@example.com', 'password' => self::PASSWORD], '/admin/login');
    }

    /**
     * @param array<string, string> $changes
     */
    private function save(array $changes, ?string $path = null): ResponseInterface
    {
        return $this->post($path ?? "/admin/forms/{$this->formId}", $changes + [
            'name'              => 'Contact',
            'recipient'         => 'owner@example.com',
            'origins'           => 'https://example.com',
            'retention_days'    => '4',
            'is_active'         => '1',
            'turnstile_sitekey' => '0xSITE',
            'turnstile_secret'  => '',
        ]);
    }

    /**
     * @param array<string, string> $data
     */
    private function post(string $path, array $data, string $csrfPage = '/admin/forms/new'): ResponseInterface
    {
        self::assertSame(1, preg_match('/name="_csrf" value="([a-f0-9]+)"/', $this->get($csrfPage), $m));

        return $this->app->handle(
            (new ServerRequestFactory())->createServerRequest('POST', $path, ['REMOTE_ADDR' => '203.0.113.5'])
                ->withParsedBody($data + ['_csrf' => $m[1]])
        );
    }

    private function get(string $path): string
    {
        return (string) $this->app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', $path, ['REMOTE_ADDR' => '203.0.113.5'])
        )->getBody();
    }
}
