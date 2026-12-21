<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Admin;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\AuthService;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Auth\Totp;
use OpenSendForm\Config;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\FastPasswordHasher;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Every two-factor flow over HTTP with real codes and a fixed clock, held to the
 * same rules: one drift window, one replay rule, one wording.
 *
 * Uploading and rolling back a release use the same re-authentication; see
 * UpgradeHttpTest.
 */
final class TwoFactorFlowsTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple';
    private const INCORRECT = 'That code is incorrect.';
    private const USED = 'That code has already been used. Wait for the next code in your app and try again.';

    private AdminRepository $admins;
    private RecoveryCodes $recovery;
    private FixedClock $clock;
    private FakeSession $session;
    private App $app;
    private Totp $totp;
    private int $id;
    private string $secret = '';

    protected function setUp(): void
    {
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $hasher = new FastPasswordHasher();
        $this->recovery = new RecoveryCodes($hasher);
        $this->admins = new AdminRepository($db, $hasher, $this->recovery);
        $this->clock = new FixedClock();
        $this->session = new FakeSession();
        $this->totp = new Totp();
        $config = Config::fromValues(['APP_ENV' => 'dev', 'APP_SECRET' => 'two-factor-secret']);
        $this->app = AppFactory::create($config, $db, null, $this->clock, null, null, $this->session);
        $this->id = (int) $this->admins->createAdmin('boss@example.com', 'The Boss', self::PASSWORD)['id'];
    }

    // --- The rules every flow shares ---------------------------------------

    /** @return array<string, array{string}> */
    public static function flows(): array
    {
        return ['enrol' => ['enrol'], 'login' => ['login'], 'regenerate' => ['regenerate'], 'disable' => ['disable']];
    }

    /** @return array<string, array{string, int, bool}> */
    public static function drift(): array
    {
        $cases = [];
        foreach (array_keys(self::flows()) as $flow) {
            foreach ([-2 => false, -1 => true, 0 => true, 1 => true, 2 => false] as $steps => $accepted) {
                $cases["{$flow}, step {$steps}"] = [$flow, $steps, $accepted];
            }
        }

        return $cases;
    }

    /** @dataProvider drift */
    public function testDriftWindow(string $flow, int $steps, bool $accepted): void
    {
        $this->prepare($flow);
        $response = $this->submit($flow, $this->code($steps));

        if ($accepted) {
            $this->assertDone($flow, $response);
        } else {
            $this->assertRefused($flow, $response, self::INCORRECT);
        }
    }

    /** @dataProvider flows */
    public function testAWrongCodeIsIncorrect(string $flow): void
    {
        $this->prepare($flow);
        foreach (['', 'abcdef', $this->wrongCode()] as $code) {
            $this->assertRefused($flow, $this->submit($flow, $code), self::INCORRECT);
        }
    }

    /** @return array<string, array{string}> */
    public static function flowsOnceEnrolled(): array
    {
        return array_diff_key(self::flows(), ['enrol' => true]);
    }

    /** @dataProvider flowsOnceEnrolled */
    public function testACodeUsedElsewhereIsCalledUsedAndTheNextOneWorks(string $flow): void
    {
        $this->prepare($flow);
        // The same code was accepted a moment ago, somewhere else.
        self::assertTrue($this->admins->advanceTotpTimestep($this->id, intdiv($this->clock->now(), 30)));

        $response = $this->submit($flow, $this->code());
        $this->assertRefused($flow, $response, self::USED);
        self::assertStringNotContainsString(self::INCORRECT, (string) $response->getBody());

        $this->clock->advance(30);
        $this->assertDone($flow, $this->submit($flow, $this->code()));
    }

    /** @dataProvider flows */
    public function testEveryPostNeedsACsrfToken(string $flow): void
    {
        $this->prepare($flow);
        foreach ([null, 'wrong'] as $token) {
            $response = $this->submit($flow, $this->code(), ['_csrf' => $token]);
            self::assertSame(400, $response->getStatusCode());
            $this->assertNothingChanged($flow);
        }
        // The refused posts did not use up the code.
        $this->assertDone($flow, $this->submit($flow, $this->code()));
    }

    // --- Enrolment ----------------------------------------------------------

    public function testTheEnrolmentCodeCannotBeUsedAgainToSignIn(): void
    {
        $this->prepare('enrol');
        $code = $this->code();
        $this->assertDone('enrol', $this->submit('enrol', $code));

        $this->session->destroy();
        $this->signInWithPassword();
        $this->assertRefused('login', $this->submit('login', $code), self::USED);
    }

    public function testSendingTheEnrolmentTwiceKeepsTheFirstCodes(): void
    {
        $this->prepare('enrol');
        $code = $this->code();
        $token = $this->csrf('/admin/totp/setup');
        $this->assertDone('enrol', $this->post('/admin/totp/setup', ['_csrf' => $token, 'code' => $code]));
        $stored = $this->admin()['recovery_codes'];

        $second = $this->post('/admin/totp/setup', ['_csrf' => $token, 'code' => $code]);
        self::assertSame('/admin/totp/setup', $second->getHeaderLine('Location'));
        self::assertSame($stored, $this->admin()['recovery_codes']);
        self::assertStringContainsString('Two-factor authentication is already on.', $this->page('/admin/totp/setup'));
    }

    // --- Regenerate and disable ---------------------------------------------

    /** @return array<string, array{string}> */
    public static function sensitiveFlows(): array
    {
        return ['regenerate' => ['regenerate'], 'disable' => ['disable']];
    }

    /** @dataProvider sensitiveFlows */
    public function testSensitiveActionsNeedThePasswordToo(string $flow): void
    {
        $this->prepare($flow);
        foreach ([null, '', 'wrong', ['x']] as $password) {
            $this->assertRefused(
                $flow,
                $this->submit($flow, $this->code(), ['current_password' => $password]),
                'That is not your current password.'
            );
        }
        // Mistyping the password does not use up the code.
        $this->assertDone($flow, $this->submit($flow, $this->code()));
    }

    public function testBothFormsHaveTheSameLabelledFields(): void
    {
        $this->prepare('regenerate');
        $html = $this->page('/admin/totp/setup');

        foreach (['regenerate_', 'disable_'] as $prefix) {
            self::assertStringContainsString('<label for="' . $prefix . 'current_password">Your current password</label>', $html);
            self::assertStringContainsString('<label for="' . $prefix . 'code">6-digit code from your authenticator app</label>', $html);
            self::assertStringContainsString('id="' . $prefix . 'current_password" name="current_password"', $html);
            self::assertStringContainsString('id="' . $prefix . 'code" name="code"', $html);
        }
    }

    public function testRegenerateEndToEnd(): void
    {
        $old = $this->prepare('regenerate');
        $response = $this->submit('regenerate', $this->code());
        $new = $this->shownCodes($response);

        self::assertCount(10, $new);
        self::assertSame([], array_intersect($old, $new));

        $this->session->destroy();
        $this->signInWithPassword();
        $this->assertRefused('login', $this->submit('login', $old[0]), self::INCORRECT);
        $this->assertDone('login', $this->submit('login', $new[0]));
    }

    public function testDisableEndToEnd(): void
    {
        $this->prepare('disable');
        $this->assertDone('disable', $this->submit('disable', $this->code()));
        self::assertNull($this->admin()['totp_last_timestep']);

        // The password alone is enough now, and enrolling again works at once.
        $this->session->destroy();
        self::assertSame('/admin', $this->signInWithPassword()->getHeaderLine('Location'));
        preg_match('/data-copy="([A-Z2-7]+)"/', $this->page('/admin/totp/setup'), $m);
        $this->secret = $m[1];
        $this->assertDone('enrol', $this->submit('enrol', $this->code()));
    }

    // --- Recovery codes -----------------------------------------------------

    public function testARecoveryCodeSignsInOnceAndIsCountedOff(): void
    {
        $codes = $this->prepare('login');
        $this->assertDone('login', $this->submit('login', strtolower($codes[3])));
        self::assertStringContainsString('You have <strong>9</strong> unused recovery codes left.', $this->page('/admin/totp/setup'));

        $this->session->destroy();
        $this->signInWithPassword();
        $this->assertRefused('login', $this->submit('login', $codes[3]), self::INCORRECT);
        $this->assertDone('login', $this->submit('login', $codes[4]));
        self::assertStringContainsString('You have <strong>8</strong> unused recovery codes left.', $this->page('/admin/totp/setup'));
    }

    public function testRecoveryCodesAreStoredHashedOnly(): void
    {
        foreach ($this->prepare('login') as $code) {
            self::assertStringNotContainsString($code, (string) $this->admin()['recovery_codes']);
        }
    }

    /** @return array<string, array{int, ?string}> */
    public static function remaining(): array
    {
        return [
            '3' => [3, null],
            '2' => [2, 'You have only 2 unused recovery codes left.'],
            '1' => [1, 'You have only 1 unused recovery code left.'],
            '0' => [0, 'You have no unused recovery codes left.'],
        ];
    }

    /** @dataProvider remaining */
    public function testTheWarningStartsAtTwo(int $left, ?string $warning): void
    {
        $this->prepare('regenerate');
        $this->admins->setRecoveryCodes($this->id, $this->recovery->generate($left)['hashes']);
        $html = $this->page('/admin/totp/setup');

        self::assertSame($warning !== null, str_contains($html, 'osf-flash--warning'));
        self::assertStringContainsString($warning ?? "You have <strong>{$left}</strong> unused recovery codes left.", $html);
        self::assertStringContainsString(
            'Recovery codes are shown only when created. If you have lost them, '
            . 'generate a new set; the old ones stop working.',
            (string) preg_replace('/\s+/', ' ', $html)
        );
    }

    /** @return array<string, array{string}> */
    public static function flowsThatShowCodes(): array
    {
        return ['enrol' => ['enrol'], 'regenerate' => ['regenerate']];
    }

    /** @dataProvider flowsThatShowCodes */
    public function testTheCodesPageSaysTheyAreShownOnce(string $flow): void
    {
        $this->prepare($flow);
        $html = (string) $this->submit($flow, $this->code())->getBody();

        self::assertStringContainsString('Save these now. They are shown only once and cannot be displayed again.', $html);
        self::assertMatchesRegularExpression('/<button[^>]*data-recovery-copy[^>]*>.*Copy all<\/button>/', $html);
        self::assertMatchesRegularExpression('/<button[^>]*data-recovery-download[^>]*>.*Download \(\.txt\)<\/button>/', $html);
        foreach ($this->shownCodes((string) $html) as $code) {
            self::assertStringNotContainsString($code, $this->page('/admin/totp/setup'));
        }
    }

    // --- The cause of the 0.5.1 report --------------------------------------

    /**
     * The code boxes send the form on the last digit; pressing the button as well
     * sent it again, and the page with the new codes was lost. The behaviour is
     * checked in real browsers by tests/browser/2fa-double-submit.mjs.
     */
    public function testFormsThatTakeACodeAreSentOnlyOnce(): void
    {
        $this->prepare('login');
        self::assertStringContainsString('action="/admin/totp" data-submit-once', $this->page('/admin/totp'));
        $this->submit('login', $this->code());

        $manage = $this->page('/admin/totp/setup');
        self::assertStringContainsString('action="/admin/totp/recovery-codes/regenerate" data-submit-once', $manage);
        self::assertStringContainsString('action="/admin/totp/disable" data-submit-once', $manage);
        self::assertStringNotContainsString('data-totp-code', $manage, 'Nothing here is sent before the button is pressed.');

        $this->admins->disableTotp($this->id);
        self::assertStringContainsString('action="/admin/totp/setup" data-submit-once', $this->page('/admin/totp/setup'));

        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/admin.js');
        self::assertStringContainsString("'form[data-submit-once]'", $js);
        self::assertStringNotContainsString('form.submit();', $js, 'That would skip the submit event.');
    }

    // --- Helpers ------------------------------------------------------------

    /**
     * Bring the session to where a flow starts.
     *
     * @return array<int, string> The admin's recovery codes, when enrolled.
     */
    private function prepare(string $flow): array
    {
        // Straight into the session: a password sign-in hashes, which is slow, and
        // the other tests here go through it for real.
        $now = $this->clock->now();
        if ($flow === 'login') {
            $this->session->set(AuthService::SESSION_PENDING_TOTP, $this->id);
            $this->session->set(AuthService::SESSION_PENDING_TOTP_AT, $now);
        } else {
            $this->session->set(AuthService::SESSION_ADMIN_ID, $this->id);
            $this->session->set(AuthService::SESSION_LOGIN_AT, $now);
            $this->session->set(AuthService::SESSION_LAST_SEEN, $now);
        }
        if ($flow === 'enrol') {
            preg_match('/data-copy="([A-Z2-7]+)"/', $this->page('/admin/totp/setup'), $m);
            $this->secret = $m[1];

            return [];
        }

        $this->secret = $this->totp->generateSecret();
        $batch = $this->recovery->generate();
        $this->admins->setTotp($this->id, $this->secret);
        $this->admins->enableTotp($this->id);
        $this->admins->setRecoveryCodes($this->id, $batch['hashes']);

        return $batch['plain'];
    }

    private function signInWithPassword(): ResponseInterface
    {
        return $this->post('/admin/login', [
            '_csrf'    => $this->csrf('/admin/login'),
            'email'    => 'boss@example.com',
            'password' => self::PASSWORD,
        ]);
    }

    /** @param array<string, mixed> $override */
    private function submit(string $flow, string $code, array $override = []): ResponseInterface
    {
        [$page, $action] = match ($flow) {
            'enrol'      => ['/admin/totp/setup', '/admin/totp/setup'],
            'login'      => ['/admin/totp', '/admin/totp'],
            'regenerate' => ['/admin/totp/setup', '/admin/totp/recovery-codes/regenerate'],
            'disable'    => ['/admin/totp/setup', '/admin/totp/disable'],
        };
        $fields = ['_csrf' => $this->csrf($page), 'code' => $code];
        if (isset(self::sensitiveFlows()[$flow])) {
            $fields['current_password'] = self::PASSWORD;
        }

        return $this->post($action, $override + $fields);
    }

    private function assertDone(string $flow, ResponseInterface $response): void
    {
        self::assertSame(in_array($flow, ['enrol', 'regenerate'], true) ? 200 : 302, $response->getStatusCode());
        if ($flow === 'login') {
            self::assertSame('/admin', $response->getHeaderLine('Location'));
            self::assertTrue($this->session->has('auth.admin_id'));
        } elseif ($flow === 'disable') {
            $admin = $this->admin();
            self::assertSame(0, $admin['totp_enabled']);
            self::assertNull($admin['totp_secret']);
            self::assertNull($admin['recovery_codes']);
        } else {
            self::assertSame(1, $this->admin()['totp_enabled']);
            self::assertCount(10, $this->shownCodes($response));
            self::assertSame(10, $this->admins->remainingRecoveryCodes($this->admin()));
        }
    }

    private function assertRefused(string $flow, ResponseInterface $response, string $message): void
    {
        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString($message, (string) $response->getBody());
        self::assertSame([], $this->shownCodes($response));
        $this->assertNothingChanged($flow);
    }

    private function assertNothingChanged(string $flow): void
    {
        self::assertSame($flow === 'enrol' ? 0 : 1, $this->admin()['totp_enabled']);
        self::assertSame($flow !== 'login', $this->session->has('auth.admin_id'));
    }

    /** @return array<int, string> */
    private function shownCodes(ResponseInterface|string $page): array
    {
        preg_match_all('/<code data-recovery-code>([^<]+)</', is_string($page) ? $page : (string) $page->getBody(), $m);

        return $m[1];
    }

    private function code(int $steps = 0): string
    {
        return $this->totp->codeAt($this->secret, $this->clock->now() + 30 * $steps);
    }

    /** A well-formed code that none of the accepted steps has. */
    private function wrongCode(): string
    {
        $valid = [$this->code(-1), $this->code(), $this->code(1)];
        for ($i = 0; in_array($code = sprintf('%06d', $i), $valid, true); $i++);

        return $code;
    }

    /** @return array<string, mixed> */
    private function admin(): array
    {
        return (array) $this->admins->findById($this->id);
    }

    private function csrf(string $page): string
    {
        self::assertSame(1, preg_match('/name="_csrf" value="([a-f0-9]+)"/', $this->page($page), $m));

        return $m[1];
    }

    private function page(string $path): string
    {
        return (string) $this->send('GET', $path)->getBody();
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): ResponseInterface
    {
        return $this->send('POST', $path, $body);
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $method, string $path, ?array $body = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '203.0.113.5']);

        return $this->app->handle($body === null ? $request : $request->withParsedBody($body));
    }
}
