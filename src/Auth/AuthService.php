<?php

declare(strict_types=1);

namespace OpenSendForm\Auth;

use OpenSendForm\Clock\Clock;
use OpenSendForm\RateLimit\RateLimiter;

/**
 * Orchestrates admin authentication: password login, the TOTP second-factor
 * gate, session privilege state and idle/absolute timeouts.
 *
 * Security invariants enforced here:
 * - Login is rate-limited per-IP and per-email via the shared RateLimiter.
 * - An unknown email still runs a password_verify against a dummy hash, so a
 *   missing account is indistinguishable by timing from a wrong password.
 * - Both failure modes return the SAME outcome (Invalid) — no enumeration.
 * - The session id is regenerated on every privilege change (login / TOTP
 *   pass) and the whole session is destroyed on logout.
 * - A successful login opportunistically re-hashes the password when the
 *   stored hash's algorithm/parameters are out of date.
 */
final class AuthService
{
    /** Session keys owned by the auth stack. */
    public const SESSION_ADMIN_ID = 'auth.admin_id';
    public const SESSION_PENDING_TOTP = 'auth.pending_totp_admin_id';
    public const SESSION_PENDING_TOTP_AT = 'auth.pending_totp_at';
    public const SESSION_LOGIN_AT = 'auth.login_at';
    public const SESSION_LAST_SEEN = 'auth.last_seen';

    /** The remembered device that this session belongs to, and when that ends. */
    private const SESSION_DEVICE = 'auth.device';
    private const SESSION_DEVICE_ENDS = 'auth.device_ends';

    /** A session ends after this long without use, and after this long in any case. */
    public const IDLE_SECONDS = 7200;
    public const ABSOLUTE_SECONDS = 43200;

    /** How long a password-verified-but-not-yet-2FA'd login stays parked. */
    private const PENDING_TOTP_TTL_SECONDS = 300;

    /** Verified against for unknown emails, purely to equalise timing. */
    private const DUMMY_PASSWORD = 'osf-timing-equalisation-dummy';

    /** Same wording as a login/TOTP lockout, for a shared-counter re-auth refusal. */
    public const RATE_LIMITED_MESSAGE = 'Too many attempts. Please try again later.';

    public const PASSWORD_NEEDED_MESSAGE = 'Enter your current password to save this change.';

    private AdminRepository $admins;
    private PasswordHasher $hasher;
    private TotpVerifier $totp;
    private SessionInterface $session;
    private RateLimiter $limiter;
    private Clock $clock;

    private int $maxPerIp;
    private int $maxPerEmail;
    private int $rateWindowSeconds;
    private int $idleTimeoutSeconds;
    private int $absoluteTimeoutSeconds;
    private int $maxTotpPerAdmin;
    private int $maxTotpPerIp;

    private ?string $dummyHash;

    public function __construct(
        AdminRepository $admins,
        PasswordHasher $hasher,
        TotpVerifier $totp,
        SessionInterface $session,
        RateLimiter $limiter,
        Clock $clock,
        int $maxPerIp = 10,
        int $maxPerEmail = 5,
        int $rateWindowSeconds = 900,
        int $idleTimeoutSeconds = self::IDLE_SECONDS,
        int $absoluteTimeoutSeconds = self::ABSOLUTE_SECONDS,
        ?string $dummyHash = null,
        int $maxTotpPerAdmin = 5,
        int $maxTotpPerIp = 10,
        private ?RememberedDevices $devices = null
    ) {
        $this->admins = $admins;
        $this->hasher = $hasher;
        $this->totp = $totp;
        $this->session = $session;
        $this->limiter = $limiter;
        $this->clock = $clock;
        $this->maxPerIp = $maxPerIp;
        $this->maxPerEmail = $maxPerEmail;
        $this->rateWindowSeconds = $rateWindowSeconds;
        $this->idleTimeoutSeconds = $idleTimeoutSeconds;
        $this->absoluteTimeoutSeconds = $absoluteTimeoutSeconds;
        $this->dummyHash = $dummyHash;
        $this->maxTotpPerAdmin = $maxTotpPerAdmin;
        $this->maxTotpPerIp = $maxTotpPerIp;
    }

    /**
     * Attempt a password login.
     *
     * On Success or NeedsTotp the session state is advanced accordingly; on
     * Invalid or RateLimited it is left untouched.
     */
    public function attemptLogin(string $email, string $password, string $ip): LoginOutcome
    {
        $email = strtolower(trim($email));

        // Rate limit before any expensive work. Both buckets are hit so a
        // spread-out attack on one email from many IPs and a burst from one
        // IP across many emails are each caught.
        $ipAllowed = $this->limiter->hit('adminlogin:ip:' . $ip, $this->maxPerIp, $this->rateWindowSeconds);
        $emailAllowed = $email === ''
            ? true
            : $this->limiter->hit('adminlogin:email:' . $email, $this->maxPerEmail, $this->rateWindowSeconds);
        if (!$ipAllowed || !$emailAllowed) {
            return LoginOutcome::RateLimited;
        }

        $admin = $this->admins->findByEmail($email);

        if ($admin === null) {
            // Equalise timing: still perform one verify against a valid hash.
            $this->hasher->verify($password, $this->dummyHash());

            return LoginOutcome::Invalid;
        }

        if (!$this->hasher->verify($password, $admin['password_hash'])) {
            return LoginOutcome::Invalid;
        }

        // A deactivated admin is refused with the SAME generic outcome as a
        // wrong password — deactivation status is never disclosed at login.
        if ((int) $admin['is_active'] !== 1) {
            return LoginOutcome::Invalid;
        }

        // Opportunistic rehash while we still hold the plaintext.
        if ($this->hasher->needsRehash($admin['password_hash'])) {
            $this->admins->updatePasswordHash($admin['id'], $this->hasher->hash($password));
        }

        if ((int) $admin['totp_enabled'] === 1) {
            // Password proven, but not yet authenticated: park the id for the
            // TOTP step and clear any prior full-login marker.
            $this->session->remove(self::SESSION_ADMIN_ID);
            $this->session->set(self::SESSION_PENDING_TOTP, $admin['id']);
            $this->session->set(self::SESSION_PENDING_TOTP_AT, $this->clock->now());

            return LoginOutcome::NeedsTotp;
        }

        $this->completeLogin($admin['id']);

        return LoginOutcome::Success;
    }

    /**
     * The admin id awaiting TOTP entry, or null. A pending login older than
     * PENDING_TOTP_TTL_SECONDS is treated as expired: it is cleared here and
     * null is returned, so a stale password-verified session cannot be used
     * to complete a TOTP challenge indefinitely.
     */
    public function pendingTotpAdminId(): ?int
    {
        $id = $this->session->get(self::SESSION_PENDING_TOTP);
        if (!is_int($id) || $id <= 0) {
            return null;
        }

        $parkedAt = $this->session->get(self::SESSION_PENDING_TOTP_AT);
        if (!is_int($parkedAt) || $this->clock->now() - $parkedAt > self::PENDING_TOTP_TTL_SECONDS) {
            $this->session->remove(self::SESSION_PENDING_TOTP);
            $this->session->remove(self::SESSION_PENDING_TOTP_AT);

            return null;
        }

        return $id;
    }

    /**
     * Verify the second factor for the pending admin: a current TOTP code or,
     * failing that, a single-use recovery code. On success the login is
     * completed (session regenerated, pending marker cleared).
     *
     * Rate-limited per-admin AND per-IP before any verification work, so a
     * brute force against one account from many IPs and a burst from one IP
     * across a guessed sequence of codes are each caught.
     */
    public function verifyTotp(string $code, string $ip): TotpOutcome
    {
        $id = $this->pendingTotpAdminId();
        if ($id === null) {
            return TotpOutcome::Invalid;
        }

        $adminAllowed = $this->limiter->hit('admintotp:admin:' . $id, $this->maxTotpPerAdmin, $this->rateWindowSeconds);
        $ipAllowed = $this->limiter->hit('admintotp:ip:' . $ip, $this->maxTotpPerIp, $this->rateWindowSeconds);
        if (!$adminAllowed || !$ipAllowed) {
            return TotpOutcome::RateLimited;
        }

        $admin = $this->admins->findById($id);
        if ($admin === null || (int) $admin['totp_enabled'] !== 1 || $admin['totp_secret'] === null) {
            return TotpOutcome::Invalid;
        }

        $check = $this->totp->verify($admin, $code);
        if ($check === TotpCheck::Accepted) {
            $this->completeLogin($id);

            return TotpOutcome::Success;
        }
        if ($check === TotpCheck::AlreadyUsed) {
            return TotpOutcome::AlreadyUsed;
        }

        // Recovery-code fallback (single-use, consumed on match).
        if ($this->admins->consumeRecoveryCode($id, $code)) {
            $this->completeLogin($id);

            return TotpOutcome::Success;
        }

        return TotpOutcome::Invalid;
    }

    /**
     * Ask an admin again for their current password before a sensitive
     * action that collects no code (changing the account email or password).
     * Returns the reason to refuse, or null when proven.
     *
     * Rate-limited through the SAME per-email/per-IP buckets as login, so
     * failures here and at login add up together against one shared lockout.
     *
     * @param array<string, mixed> $admin
     */
    public function reauthenticatePassword(array $admin, mixed $password, string $ip): ?string
    {
        $email = strtolower((string) $admin['email']);

        $ipAllowed = $this->limiter->hit('adminlogin:ip:' . $ip, $this->maxPerIp, $this->rateWindowSeconds);
        $emailAllowed = $this->limiter->hit('adminlogin:email:' . $email, $this->maxPerEmail, $this->rateWindowSeconds);
        if (!$ipAllowed || !$emailAllowed) {
            return self::RATE_LIMITED_MESSAGE;
        }

        return is_string($password) && $this->hasher->verify($password, (string) $admin['password_hash'])
            ? null
            : 'That is not your current password.';
    }

    /**
     * As reauthenticatePassword(), for a form that asks for the password only when
     * certain settings change. An empty field is a question not answered yet, not a
     * wrong password, so it does not count as an attempt.
     *
     * @param array<string, mixed> $admin
     */
    public function confirmPassword(array $admin, mixed $password, string $ip): ?string
    {
        return is_string($password) && $password !== ''
            ? $this->reauthenticatePassword($admin, $password, $ip)
            : self::PASSWORD_NEEDED_MESSAGE;
    }

    /**
     * Ask an admin again who they are before a sensitive action: the current
     * password, plus an authenticator code when two-factor authentication is on.
     * Returns the reason to refuse, or null when proven. The password goes first,
     * so mistyping it does not use up the code.
     *
     * Rate-limited through the SAME buckets as login and the login TOTP step
     * (per-admin-email/IP for the password, per-admin-id/IP for the code), so
     * failures here and at login add up together against one shared lockout.
     *
     * @param array<string, mixed> $admin
     */
    public function reauthenticate(array $admin, mixed $password, mixed $code, string $ip): ?string
    {
        $denied = $this->reauthenticatePassword($admin, $password, $ip);
        if ($denied !== null) {
            return $denied;
        }
        if ((int) $admin['totp_enabled'] !== 1) {
            return null;
        }

        $adminAllowed = $this->limiter->hit('admintotp:admin:' . $admin['id'], $this->maxTotpPerAdmin, $this->rateWindowSeconds);
        $totpIpAllowed = $this->limiter->hit('admintotp:ip:' . $ip, $this->maxTotpPerIp, $this->rateWindowSeconds);
        if (!$adminAllowed || !$totpIpAllowed) {
            return self::RATE_LIMITED_MESSAGE;
        }

        $check = $this->totp->verify($admin, is_string($code) ? $code : '');

        return $check === TotpCheck::Accepted ? null : $check->message();
    }

    /**
     * The currently authenticated admin, or null. Enforces the idle and
     * absolute timeouts (destroying the session when either has elapsed) and
     * refreshes the idle marker on each live access.
     *
     * @return array<string, mixed>|null
     */
    public function currentAdmin(): ?array
    {
        $id = $this->session->get(self::SESSION_ADMIN_ID);
        if (!is_int($id) || $id <= 0) {
            return null;
        }

        $now = $this->clock->now();
        $loginAt = (int) $this->session->get(self::SESSION_LOGIN_AT, 0);
        $lastSeen = (int) $this->session->get(self::SESSION_LAST_SEEN, 0);

        if ($now - $loginAt > $this->absoluteTimeoutSeconds
            || $now - $lastSeen > $this->idleTimeoutSeconds
        ) {
            $this->logout();

            return null;
        }

        // Removing a device also ends the session that it has open.
        $device = $this->deviceSelector();
        if ($device !== null && $now < (int) $this->session->get(self::SESSION_DEVICE_ENDS, 0)
            && $this->devices?->isRemoved($device, $id) === true) {
            $this->logout();

            return null;
        }

        $admin = $this->admins->findById($id);
        if ($admin === null || (int) $admin['is_active'] !== 1) {
            // Account removed or deactivated underneath the session: a live
            // session for a now-inactive admin is invalidated here, on its
            // very next request.
            $this->logout();

            return null;
        }

        $this->session->set(self::SESSION_LAST_SEEN, $now);

        return $admin;
    }

    /**
     * Destroy the session entirely (logout).
     */
    public function logout(): void
    {
        $this->session->destroy();
    }

    // --- Remembered devices (see DeviceSignIn) ----------------------------

    /** A new session for a device that has proven itself, without password or code. */
    public function startFromDevice(int $adminId, string $selector, int $ends): void
    {
        $this->completeLogin($adminId);
        $this->attachDevice($selector, $ends);
    }

    public function attachDevice(string $selector, int $ends): void
    {
        $this->session->set(self::SESSION_DEVICE, $selector);
        $this->session->set(self::SESSION_DEVICE_ENDS, $ends);
    }

    public function detachDevice(): void
    {
        $this->session->remove(self::SESSION_DEVICE);
        $this->session->remove(self::SESSION_DEVICE_ENDS);
    }

    public function deviceSelector(): ?string
    {
        $selector = $this->session->get(self::SESSION_DEVICE);

        return is_string($selector) ? $selector : null;
    }

    /**
     * Mark the session as fully authenticated for an admin: rotate the id,
     * clear the pending marker, set the login/idle anchors and stamp the DB.
     */
    private function completeLogin(int $adminId): void
    {
        $this->session->regenerate();
        $this->session->remove(self::SESSION_PENDING_TOTP);
        $this->session->remove(self::SESSION_PENDING_TOTP_AT);
        $this->detachDevice();

        $now = $this->clock->now();
        $this->session->set(self::SESSION_ADMIN_ID, $adminId);
        $this->session->set(self::SESSION_LOGIN_AT, $now);
        $this->session->set(self::SESSION_LAST_SEEN, $now);

        $this->admins->recordLogin($adminId);
    }

    /**
     * Lazily-computed dummy hash for the unknown-email timing path.
     */
    private function dummyHash(): string
    {
        return $this->dummyHash ??= $this->hasher->hash(self::DUMMY_PASSWORD);
    }
}
