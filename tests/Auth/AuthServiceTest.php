<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Auth;

use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\AuthService;
use OpenSendForm\Auth\LoginOutcome;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Auth\Totp;
use OpenSendForm\Auth\TotpCheck;
use OpenSendForm\Auth\TotpOutcome;
use OpenSendForm\Auth\TotpVerifier;
use OpenSendForm\RateLimit\RateLimiter;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\CountingPasswordHasher;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * The full AuthService outcome matrix, driven against an in-memory database
 * with an array-backed session and a fixed clock. No wall-clock or globals.
 */
final class AuthServiceTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple';
    private const IP = '203.0.113.5';
    private const T0 = 1_700_000_000;

    private Database $db;
    private FixedClock $clock;
    private FakeSession $session;
    private CountingPasswordHasher $hasher;
    private AdminRepository $admins;
    private Totp $totp;
    private RateLimiter $limiter;

    protected function setUp(): void
    {
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();

        $this->clock = new FixedClock(self::T0);
        $this->session = new FakeSession();
        $this->hasher = new CountingPasswordHasher();
        $this->admins = new AdminRepository($this->db, $this->hasher, new RecoveryCodes($this->hasher));
        $this->totp = new Totp();
        $this->limiter = new RateLimiter($this->db, $this->clock, 'test-secret');
    }

    private function service(
        int $maxPerIp = 10,
        int $maxPerEmail = 5,
        int $maxTotpPerAdmin = 5,
        int $maxTotpPerIp = 10,
        int $rateWindowSeconds = 900
    ): AuthService {
        return new AuthService(
            $this->admins,
            $this->hasher,
            new TotpVerifier($this->totp, $this->admins, $this->clock),
            $this->session,
            $this->limiter,
            $this->clock,
            $maxPerIp,
            $maxPerEmail,
            $rateWindowSeconds,
            AuthService::IDLE_SECONDS,
            AuthService::ABSOLUTE_SECONDS,
            null,
            $maxTotpPerAdmin,
            $maxTotpPerIp
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function makeAdmin(bool $withTotp = false): array
    {
        $admin = $this->admins->createAdmin('boss@example.com', 'The Boss', self::PASSWORD);

        if ($withTotp) {
            $this->admins->setTotp($admin['id'], $this->totp->generateSecret());
            $this->admins->enableTotp($admin['id']);
            $admin = $this->admins->findById($admin['id']);
        }

        return $admin;
    }

    // --- Outcome matrix ---------------------------------------------------

    public function testSuccessWhenTotpDisabled(): void
    {
        $admin = $this->makeAdmin();

        $outcome = $this->service()->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        self::assertSame(LoginOutcome::Success, $outcome);
        self::assertSame($admin['id'], $this->session->get(AuthService::SESSION_ADMIN_ID));
        // last_login_at was stamped.
        self::assertNotNull($this->admins->findById($admin['id'])['last_login_at']);
    }

    public function testSessionRegeneratedOnLogin(): void
    {
        $this->makeAdmin();

        self::assertSame(0, $this->session->regenerateCount());
        $this->service()->attemptLogin('boss@example.com', self::PASSWORD, self::IP);
        self::assertSame(1, $this->session->regenerateCount());
    }

    public function testWrongPasswordIsInvalid(): void
    {
        $this->makeAdmin();

        $outcome = $this->service()->attemptLogin('boss@example.com', 'nope', self::IP);

        self::assertSame(LoginOutcome::Invalid, $outcome);
        self::assertFalse($this->session->has(AuthService::SESSION_ADMIN_ID));
    }

    public function testUnknownEmailIsInvalidAndStillHashes(): void
    {
        // No admin created. The dummy-hash timing path must run a verify().
        $before = $this->hasher->verifyCalls();

        $outcome = $this->service()->attemptLogin('nobody@example.com', 'whatever', self::IP);

        self::assertSame(LoginOutcome::Invalid, $outcome);
        self::assertGreaterThan($before, $this->hasher->verifyCalls());
        self::assertFalse($this->session->has(AuthService::SESSION_ADMIN_ID));
    }

    public function testNeedsTotpWhenEnabled(): void
    {
        $admin = $this->makeAdmin(true);

        $outcome = $this->service()->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        self::assertSame(LoginOutcome::NeedsTotp, $outcome);
        self::assertFalse($this->session->has(AuthService::SESSION_ADMIN_ID));
        self::assertSame($admin['id'], $this->service()->pendingTotpAdminId());
    }

    public function testRateLimitedAfterTooManyFailures(): void
    {
        $this->makeAdmin();
        $service = $this->service(3); // 3 attempts per IP window

        for ($i = 0; $i < 3; $i++) {
            self::assertSame(
                LoginOutcome::Invalid,
                $service->attemptLogin('boss@example.com', 'wrong', self::IP)
            );
        }

        self::assertSame(
            LoginOutcome::RateLimited,
            $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP)
        );
    }

    // --- TOTP gate --------------------------------------------------------

    public function testVerifyTotpCompletesLoginWithValidCode(): void
    {
        $admin = $this->makeAdmin(true);
        $service = $this->service();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        $secret = $this->admins->findById($admin['id'])['totp_secret'];
        $code = $this->totp->codeAt($secret, self::T0);

        self::assertSame(TotpOutcome::Success, $service->verifyTotp($code, self::IP));
        self::assertSame($admin['id'], $this->session->get(AuthService::SESSION_ADMIN_ID));
        self::assertNull($this->session->get(AuthService::SESSION_PENDING_TOTP));
    }

    public function testVerifyTotpRejectsWrongCode(): void
    {
        $this->makeAdmin(true);
        $service = $this->service();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        self::assertSame(TotpOutcome::Invalid, $service->verifyTotp('000000', self::IP));
        self::assertFalse($this->session->has(AuthService::SESSION_ADMIN_ID));
    }

    public function testVerifyTotpAcceptsRecoveryCodeOnce(): void
    {
        $admin = $this->makeAdmin(true);
        $recovery = new RecoveryCodes($this->hasher);
        $batch = $recovery->generate();
        $this->admins->setRecoveryCodes($admin['id'], $batch['hashes']);

        $service = $this->service();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);
        self::assertSame(TotpOutcome::Success, $service->verifyTotp($batch['plain'][0], self::IP));

        // The same recovery code cannot be reused on a subsequent login.
        $service->logout();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);
        self::assertSame(TotpOutcome::Invalid, $service->verifyTotp($batch['plain'][0], self::IP));
    }

    public function testVerifyTotpRejectsAReplayedCodeWithinItsWindow(): void
    {
        $admin = $this->makeAdmin(true);
        $secret = $this->admins->findById($admin['id'])['totp_secret'];
        $service = $this->service();

        // First login: the code is accepted and its timestep recorded.
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);
        $code = $this->totp->codeAt($secret, self::T0);
        self::assertSame(TotpOutcome::Success, $service->verifyTotp($code, self::IP));

        // A second login attempt in the SAME timestep must refuse the same code
        // (replay), even though it is still cryptographically current.
        $service->logout();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);
        self::assertSame(TotpOutcome::AlreadyUsed, $service->verifyTotp($code, self::IP));
        self::assertFalse($this->session->has(AuthService::SESSION_ADMIN_ID));

        // Once the clock crosses into the next period, a fresh code is accepted.
        $this->clock->advance(30);
        $next = $this->totp->codeAt($secret, $this->clock->now());
        self::assertSame(TotpOutcome::Success, $service->verifyTotp($next, self::IP));
    }

    public function testVerifyTotpFailsWithoutPendingStep(): void
    {
        $this->makeAdmin(true);

        self::assertSame(TotpOutcome::Invalid, $this->service()->verifyTotp('123456', self::IP));
    }

    // --- TOTP rate limiting -------------------------------------------------

    public function testVerifyTotpRateLimitedAfterTooManyAttemptsPerAdmin(): void
    {
        $this->makeAdmin(true);
        $service = $this->service(10, 5, 3, 10); // 3 attempts per admin window
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        for ($i = 0; $i < 3; $i++) {
            self::assertSame(TotpOutcome::Invalid, $service->verifyTotp('000000', self::IP));
        }

        self::assertSame(TotpOutcome::RateLimited, $service->verifyTotp('000000', self::IP));
    }

    public function testVerifyTotpRateLimitedAfterTooManyAttemptsPerIp(): void
    {
        $this->makeAdmin(true);
        $service = $this->service(10, 5, 100, 2); // 2 attempts per IP window
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        for ($i = 0; $i < 2; $i++) {
            self::assertSame(TotpOutcome::Invalid, $service->verifyTotp('000000', self::IP));
        }

        self::assertSame(TotpOutcome::RateLimited, $service->verifyTotp('000000', self::IP));
    }

    public function testVerifyTotpRateLimitResetsAfterWindowRollover(): void
    {
        // A 60s rate-limit window (well inside the 300s pending-TOTP TTL) so
        // the rollover under test isn't confounded by the pending step
        // expiring.
        $admin = $this->makeAdmin(true);
        $service = $this->service(10, 5, 2, 10, 60); // 2 attempts per admin window
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        self::assertSame(TotpOutcome::Invalid, $service->verifyTotp('000000', self::IP));
        self::assertSame(TotpOutcome::Invalid, $service->verifyTotp('000000', self::IP));
        self::assertSame(TotpOutcome::RateLimited, $service->verifyTotp('000000', self::IP));

        // Cross into the next 60s rate-limit window: the admin bucket resets,
        // and the pending TOTP step is still fresh (well under 300s).
        $this->clock->advance(60);

        $secret = $this->admins->findById($admin['id'])['totp_secret'];
        $code = $this->totp->codeAt($secret, $this->clock->now());
        self::assertSame(TotpOutcome::Success, $service->verifyTotp($code, self::IP));
    }

    // --- Pending TOTP expiry ------------------------------------------------

    public function testPendingTotpExpiresAfter300Seconds(): void
    {
        $admin = $this->makeAdmin(true);
        $service = $this->service();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        self::assertSame($admin['id'], $service->pendingTotpAdminId());

        $this->clock->advance(300 + 1);

        self::assertNull($service->pendingTotpAdminId());
        self::assertFalse($this->session->has(AuthService::SESSION_PENDING_TOTP));
    }

    public function testVerifyTotpTreatsExpiredPendingAsNoPendingLogin(): void
    {
        $admin = $this->makeAdmin(true);
        $service = $this->service();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        $secret = $this->admins->findById($admin['id'])['totp_secret'];
        $this->clock->advance(300 + 1);
        $code = $this->totp->codeAt($secret, $this->clock->now());

        self::assertSame(TotpOutcome::Invalid, $service->verifyTotp($code, self::IP));
        self::assertFalse($this->session->has(AuthService::SESSION_ADMIN_ID));
    }

    public function testPendingTotpStaysAliveJustUnder300Seconds(): void
    {
        $admin = $this->makeAdmin(true);
        $service = $this->service();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        $this->clock->advance(300);

        self::assertSame($admin['id'], $service->pendingTotpAdminId());
    }

    // --- Session lifetime -------------------------------------------------

    public function testCurrentAdminReturnsLoggedInAdmin(): void
    {
        $admin = $this->makeAdmin();
        $service = $this->service();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        self::assertSame($admin['id'], $service->currentAdmin()['id']);
    }

    public function testIdleTimeoutLogsOut(): void
    {
        $this->makeAdmin();
        $service = $this->service();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        self::assertSame(2 * 3600, AuthService::IDLE_SECONDS);
        $this->clock->advance(2 * 3600);
        self::assertNotNull($service->currentAdmin());
        $this->clock->advance(2 * 3600 + 1);

        self::assertNull($service->currentAdmin());
        self::assertSame(1, $this->session->destroyCount());
    }

    public function testAbsoluteTimeoutLogsOut(): void
    {
        $this->makeAdmin();
        $service = $this->service();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        // Touch the session every 15 minutes so the idle timeout (2 hours)
        // never trips; only the 12-hour absolute cap should end the session.
        // 48 steps of 900s reach exactly T0+43200 (still valid).
        for ($step = 1; $step <= 48; $step++) {
            $this->clock->advance(900);
            self::assertNotNull($service->currentAdmin(), "step {$step}");
        }

        // One more step crosses the 12-hour cap.
        $this->clock->advance(900);
        self::assertNull($service->currentAdmin());
    }

    public function testLogoutDestroysSession(): void
    {
        $this->makeAdmin();
        $service = $this->service();
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        $service->logout();

        self::assertSame(1, $this->session->destroyCount());
        self::assertNull($service->currentAdmin());
    }

    // --- Password-only re-authentication (account email/password, admin delete) ---

    public function testReauthenticatePasswordAcceptsCorrectPasswordRegardlessOfTotp(): void
    {
        $admin = $this->makeAdmin(true); // TOTP on; this path never asks for a code.

        self::assertNull($this->service()->reauthenticatePassword($admin, self::PASSWORD, self::IP));
    }

    public function testReauthenticatePasswordRejectsWrongPassword(): void
    {
        $admin = $this->makeAdmin();

        self::assertSame(
            'That is not your current password.',
            $this->service()->reauthenticatePassword($admin, 'wrong', self::IP)
        );
    }

    public function testReauthenticatePasswordSharesRateLimitWithLogin(): void
    {
        $admin = $this->makeAdmin();
        $service = $this->service(10, 2); // 2 attempts per email window, shared with login

        self::assertSame(LoginOutcome::Invalid, $service->attemptLogin('boss@example.com', 'wrong', self::IP));
        self::assertSame(
            'That is not your current password.',
            $service->reauthenticatePassword($admin, 'wrong', self::IP)
        );

        self::assertSame(AuthService::RATE_LIMITED_MESSAGE, $service->reauthenticatePassword($admin, self::PASSWORD, self::IP));
        self::assertSame(LoginOutcome::RateLimited, $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP));
    }

    // --- Re-authentication (sensitive actions) -----------------------------

    public function testReauthenticateAcceptsCorrectPasswordWhenTotpIsOff(): void
    {
        $admin = $this->makeAdmin();

        self::assertNull($this->service()->reauthenticate($admin, self::PASSWORD, null, self::IP));
    }

    public function testReauthenticateRejectsWrongPassword(): void
    {
        $admin = $this->makeAdmin();

        self::assertSame(
            'That is not your current password.',
            $this->service()->reauthenticate($admin, 'wrong', null, self::IP)
        );
    }

    public function testReauthenticateAcceptsCorrectPasswordAndCode(): void
    {
        $admin = $this->makeAdmin(true);
        $code = $this->totp->codeAt($admin['totp_secret'], self::T0);

        self::assertNull($this->service()->reauthenticate($admin, self::PASSWORD, $code, self::IP));
    }

    public function testReauthenticateRejectsWrongCode(): void
    {
        $admin = $this->makeAdmin(true);

        self::assertSame(
            TotpCheck::Incorrect->message(),
            $this->service()->reauthenticate($admin, self::PASSWORD, '000000', self::IP)
        );
    }

    public function testReauthenticateRateLimitedAfterTooManyWrongPasswords(): void
    {
        $admin = $this->makeAdmin();
        $service = $this->service(10, 2); // 2 attempts per email window

        for ($i = 0; $i < 2; $i++) {
            self::assertSame('That is not your current password.', $service->reauthenticate($admin, 'wrong', null, self::IP));
        }

        self::assertSame(AuthService::RATE_LIMITED_MESSAGE, $service->reauthenticate($admin, self::PASSWORD, null, self::IP));
    }

    public function testReauthenticateRateLimitedAfterTooManyWrongCodes(): void
    {
        $admin = $this->makeAdmin(true);
        $service = $this->service(10, 5, 2, 10); // 2 attempts per admin window

        for ($i = 0; $i < 2; $i++) {
            self::assertSame(TotpCheck::Incorrect->message(), $service->reauthenticate($admin, self::PASSWORD, '000000', self::IP));
        }

        self::assertSame(AuthService::RATE_LIMITED_MESSAGE, $service->reauthenticate($admin, self::PASSWORD, '000000', self::IP));
    }

    public function testReauthenticatePasswordFailuresCountTowardLoginLockoutAndBack(): void
    {
        $admin = $this->makeAdmin();
        $service = $this->service(10, 2); // 2 attempts per email window, shared with login

        // One failed LOGIN attempt spends the first of two shared slots.
        self::assertSame(LoginOutcome::Invalid, $service->attemptLogin('boss@example.com', 'wrong', self::IP));

        // A wrong-password REAUTHENTICATE attempt spends the second.
        self::assertSame(
            'That is not your current password.',
            $service->reauthenticate($admin, 'wrong', null, self::IP)
        );

        // The shared lockout now refuses either path, even with the right password.
        self::assertSame(AuthService::RATE_LIMITED_MESSAGE, $service->reauthenticate($admin, self::PASSWORD, null, self::IP));
        self::assertSame(LoginOutcome::RateLimited, $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP));
    }

    public function testReauthenticatePasswordRateLimitIsSharedPerIpAcrossAdmins(): void
    {
        $admin = $this->makeAdmin();
        $this->admins->createAdmin('other@example.com', 'Other', self::PASSWORD);
        $service = $this->service(2, 10); // 2 attempts per IP window, shared with login

        // A failed login for a DIFFERENT admin from the same IP spends a slot.
        self::assertSame(LoginOutcome::Invalid, $service->attemptLogin('other@example.com', 'wrong', self::IP));

        // Reauthenticating the first admin from the SAME IP spends the last slot.
        self::assertSame(
            'That is not your current password.',
            $service->reauthenticate($admin, 'wrong', null, self::IP)
        );

        self::assertSame(AuthService::RATE_LIMITED_MESSAGE, $service->reauthenticate($admin, self::PASSWORD, null, self::IP));
    }

    public function testReauthenticateCodeFailuresCountTowardLoginTotpLockoutAndBack(): void
    {
        $admin = $this->makeAdmin(true);
        $service = $this->service(10, 5, 2, 10); // 2 attempts per admin window, shared with login's TOTP step

        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        // One wrong code at the LOGIN TOTP step spends the first of two shared slots.
        self::assertSame(TotpOutcome::Invalid, $service->verifyTotp('000000', self::IP));

        // A wrong code via REAUTHENTICATE spends the second.
        self::assertSame(
            TotpCheck::Incorrect->message(),
            $service->reauthenticate($admin, self::PASSWORD, '000000', self::IP)
        );

        // The shared lockout now refuses either path, even with a correct code.
        $code = $this->totp->codeAt($admin['totp_secret'], self::T0);
        self::assertSame(AuthService::RATE_LIMITED_MESSAGE, $service->reauthenticate($admin, self::PASSWORD, $code, self::IP));
    }

    public function testReauthenticateCodeRateLimitIsSharedPerIp(): void
    {
        $admin = $this->makeAdmin(true);
        $service = $this->service(10, 5, 100, 2); // 2 attempts per IP window
        $service->attemptLogin('boss@example.com', self::PASSWORD, self::IP);

        self::assertSame(TotpOutcome::Invalid, $service->verifyTotp('000000', self::IP));
        self::assertSame(
            TotpCheck::Incorrect->message(),
            $service->reauthenticate($admin, self::PASSWORD, '000000', self::IP)
        );

        $code = $this->totp->codeAt($admin['totp_secret'], self::T0);
        self::assertSame(AuthService::RATE_LIMITED_MESSAGE, $service->reauthenticate($admin, self::PASSWORD, $code, self::IP));
    }

    public function testReauthenticateRateLimitMessageMatchesLogins(): void
    {
        self::assertSame('Too many attempts. Please try again later.', AuthService::RATE_LIMITED_MESSAGE);
    }

    public function testReauthenticateSuccessResetsNothingBeyondWhatLoginAlreadyResets(): void
    {
        $admin = $this->makeAdmin();
        $service = $this->service(10, 2); // 2 attempts per email window

        self::assertSame('That is not your current password.', $service->reauthenticate($admin, 'wrong', null, self::IP));
        // A successful reauthenticate does not clear the counter the earlier
        // failure already incurred (login's success does not reset it either).
        self::assertNull($service->reauthenticate($admin, self::PASSWORD, null, self::IP));

        // No slots remain; even a third correct attempt trips the shared lockout.
        self::assertSame(AuthService::RATE_LIMITED_MESSAGE, $service->reauthenticate($admin, self::PASSWORD, null, self::IP));
    }
}
