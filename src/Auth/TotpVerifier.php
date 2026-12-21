<?php

declare(strict_types=1);

namespace OpenSendForm\Auth;

use OpenSendForm\Clock\Clock;

/**
 * The one place an authenticator code is accepted: enrolment, sign-in and every
 * sensitive action come through here, so they share the drift window (the
 * current step +/- 1) and the replay protection.
 *
 * An accepted code's timestep is recorded for the admin, and only a code from a
 * strictly later timestep is accepted after that, in any flow.
 */
final class TotpVerifier
{
    private const DRIFT_STEPS = 1;

    public function __construct(
        private Totp $totp,
        private AdminRepository $admins,
        private Clock $clock
    ) {
    }

    /**
     * Check a code and, when it is accepted, use it up.
     *
     * @param array<string, mixed> $admin  An admin row from AdminRepository.
     * @param string|null          $secret The secret to check against while enrolling,
     *                                     before it is stored; null uses the admin's own.
     */
    public function verify(array $admin, string $code, ?string $secret = null): TotpCheck
    {
        $secret ??= (string) ($admin['totp_secret'] ?? '');
        $step = $this->totp->matchedCounter($secret, $code, $this->clock->now(), self::DRIFT_STEPS);
        if ($step === null) {
            return TotpCheck::Incorrect;
        }

        return $this->admins->advanceTotpTimestep((int) $admin['id'], $step)
            ? TotpCheck::Accepted
            : TotpCheck::AlreadyUsed;
    }
}
