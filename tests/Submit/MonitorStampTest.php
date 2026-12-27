<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Submit;

use OpenSendForm\AppFactory;
use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Security\MonitorStamp;
use OpenSendForm\Security\SubmitToken;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Submit\SubmitContext;
use OpenSendForm\Tests\Support\FakeDnsChecker;
use OpenSendForm\Tests\Support\FakeMailer;
use OpenSendForm\Tests\Support\FakeTurnstileVerifier;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/** The monitor stamp skips Turnstile for the server's own canary and nobody else. */
final class MonitorStampTest extends TestCase
{
    private const SECRET = 'monitor-secret';
    private const T0 = 1_700_000_000;

    private Database $db;
    private FixedClock $clock;
    private string $key;
    private string $otherKey;

    protected function setUp(): void
    {
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $this->clock = new FixedClock(self::T0);
        $forms = new FormRepository($this->db);
        $this->key = (string) $forms->createForm('A', 'owner@example.com', ['https://example.com'])['form_key'];
        $this->otherKey = (string) $forms->createForm('B', 'owner@example.com', ['https://example.com'])['form_key'];
        $this->db->execute("UPDATE forms SET turnstile_sitekey = 'k', turnstile_secret = 's'");
    }

    public function testValidStampPassesAndIsSyntheticAndDark(): void
    {
        $mailer = new FakeMailer();
        self::assertSame('ok', $this->submit(MonitorStamp::issue(self::SECRET, $this->key, self::T0), mailer: $mailer));

        $row = $this->db->fetchOne('SELECT * FROM submissions');
        self::assertSame(1, (int) $row['is_synthetic']);
        self::assertSame('noreply@service.example', $mailer->lastCall()['to']);
    }

    public function testWindowBoundary(): void
    {
        self::assertSame('ok', $this->submit(MonitorStamp::issue(self::SECRET, $this->key, self::T0 - 120)));
        self::assertSame('turnstile_required', $this->submit(MonitorStamp::issue(self::SECRET, $this->key, self::T0 - 121)));
        self::assertSame('turnstile_required', $this->submit(MonitorStamp::issue(self::SECRET, $this->key, self::T0 + 121)));
    }

    public function testReplayedStampIsRejectedForItsWholeWindow(): void
    {
        $stamp = MonitorStamp::issue(self::SECRET, $this->key, self::T0);
        self::assertSame('ok', $this->submit($stamp));
        self::assertSame('turnstile_required', $this->submit($stamp));

        $this->clock->advance(120);
        $this->submit(MonitorStamp::issue(self::SECRET, $this->key, self::T0 + 120)); // prunes
        self::assertSame('turnstile_required', $this->submit($stamp));

        $this->clock->advance(1);
        $this->submit(MonitorStamp::issue(self::SECRET, $this->key, self::T0 + 121));
        $left = $this->db->fetchOne("SELECT COUNT(*) AS c FROM rate_counters WHERE bucket LIKE '121:monitor-nonce-%'");
        self::assertSame(2, (int) $left['c'], 'expired nonces are removed');
    }

    public function testForgedWrongFormAndMissingStampsAreRejected(): void
    {
        $good = MonitorStamp::issue(self::SECRET, $this->key, self::T0);
        foreach ([
            null,
            '',
            'junk',
            self::SECRET,
            MonitorStamp::issue('guess', $this->key, self::T0),
            MonitorStamp::issue(self::SECRET, $this->otherKey, self::T0),
            (self::T0 + 1) . substr($good, 10),
        ] as $stamp) {
            self::assertSame('turnstile_required', $this->submit($stamp));
        }
        self::assertNull($this->db->fetchOne('SELECT id FROM submissions'));
    }

    public function testNoBypassWithoutAConfiguredSecret(): void
    {
        self::assertSame('turnstile_required', $this->submit(MonitorStamp::issue('', $this->key, self::T0), ''));
    }

    public function testStampDoesNotSkipOtherStages(): void
    {
        $stamp = MonitorStamp::issue(self::SECRET, $this->key, self::T0);
        self::assertSame('origin_not_allowed', $this->submit($stamp, origin: 'https://evil.example'));
        $this->submit($stamp, extra: [SubmitContext::FIELD_HONEYPOT => 'bot']);
        self::assertNull($this->db->fetchOne('SELECT id FROM submissions'));
    }

    public function testBadStampOnANonTurnstileFormIsAnOrdinarySubmission(): void
    {
        $this->db->execute("UPDATE forms SET turnstile_sitekey = '', turnstile_secret = ''");
        self::assertSame('ok', $this->submit('junk'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT is_synthetic FROM submissions')['is_synthetic']);
    }

    /** @param array<string, string> $extra */
    private function submit(
        ?string $stamp,
        string $secret = self::SECRET,
        string $origin = 'https://example.com',
        array $extra = [],
        ?FakeMailer $mailer = null
    ): string {
        $config = Config::fromValues([
            'APP_ENV' => 'testing', 'APP_SECRET' => 'app-secret', 'MONITOR_SECRET' => $secret,
            'MAIL_FROM_ADDRESS' => 'noreply@service.example',
            'RATE_IP_PER_MINUTE' => '1000', 'RATE_FORM_PER_HOUR' => '1000',
        ]);
        $app = AppFactory::create($config, $this->db, new FakeDnsChecker(true), $this->clock, $mailer ?? new FakeMailer(), new FakeTurnstileVerifier());

        $now = $this->clock->now();
        $this->clock->set($now - 60);
        $token = $app->getContainer()->get(SubmitToken::class)->issue($this->key);
        $this->clock->set($now);

        $fields = [SubmitContext::FIELD_TOKEN => $token, 'email' => 'a@example.com', 'message' => 'hi'] + $extra;
        if ($stamp !== null) {
            $fields[SubmitContext::FIELD_MONITOR_STAMP] = $stamp;
        }
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://localhost/v1/form/' . $this->key . '/submit', ['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeader('Origin', $origin)
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        $request->getBody()->write(http_build_query($fields));
        $request->getBody()->rewind();
        $json = json_decode((string) $app->handle($request)->getBody(), true);

        return ($json['ok'] ?? false) === true ? 'ok' : (string) $json['error']['code'];
    }
}
