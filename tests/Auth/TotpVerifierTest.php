<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Auth;

use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Auth\Totp;
use OpenSendForm\Auth\TotpCheck;
use OpenSendForm\Auth\TotpVerifier;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * The verifier every flow shares: drift window, replay protection, wording.
 */
final class TotpVerifierTest extends TestCase
{
    private AdminRepository $admins;
    private FixedClock $clock;
    private Totp $totp;
    private TotpVerifier $verifier;
    private int $id;
    private string $secret;

    protected function setUp(): void
    {
        $db = Database::connect('sqlite::memory:');
        (new MigrationRunner($db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $hasher = new PasswordHasher(PASSWORD_BCRYPT);
        $this->admins = new AdminRepository($db, $hasher, new RecoveryCodes($hasher));
        $this->clock = new FixedClock();
        $this->totp = new Totp();
        $this->verifier = new TotpVerifier($this->totp, $this->admins, $this->clock);
        $this->secret = $this->totp->generateSecret();
        $this->id = (int) $this->admins->createAdmin('boss@example.com', 'The Boss', 'a-strong-password')['id'];
        $this->admins->setTotp($this->id, $this->secret);
        $this->admins->enableTotp($this->id);
    }

    public function testACodeWorksOnceAndTheNextOneWorks(): void
    {
        self::assertSame(TotpCheck::Accepted, $this->check(0));
        self::assertSame(TotpCheck::AlreadyUsed, $this->check(0));

        $this->clock->advance(30);
        self::assertSame(TotpCheck::AlreadyUsed, $this->check(-1), 'Still in the window, still used.');
        self::assertSame(TotpCheck::Accepted, $this->check(0));
    }

    public function testAnEarlierCodeIsRefusedAfterALaterOne(): void
    {
        self::assertSame(TotpCheck::Accepted, $this->check(1));
        self::assertSame(TotpCheck::AlreadyUsed, $this->check(0));
    }

    /** Two requests that both read the row before either wrote to it. */
    public function testARowReadEarlierCannotUseACodeTwice(): void
    {
        $stale = $this->admins->findById($this->id);
        $code = $this->totp->codeAt($this->secret, $this->clock->now());

        self::assertSame(TotpCheck::Accepted, $this->verifier->verify($stale, $code));
        self::assertSame(TotpCheck::AlreadyUsed, $this->verifier->verify($stale, $code));
    }

    public function testAWrongCodeIsNeverCalledUsed(): void
    {
        self::assertSame(TotpCheck::Accepted, $this->check(0));
        foreach (['', 'abcdef', '12345', '1234567'] as $code) {
            self::assertSame(
                TotpCheck::Incorrect,
                $this->verifier->verify($this->admins->findById($this->id), $code)
            );
        }
        self::assertSame(TotpCheck::Incorrect, $this->check(2));
    }

    public function testAnAdminWithoutASecretIsRefused(): void
    {
        $this->admins->disableTotp($this->id);
        self::assertSame(TotpCheck::Incorrect, $this->check(0));
    }

    public function testTheWording(): void
    {
        self::assertSame('That code is incorrect.', TotpCheck::Incorrect->message());
        self::assertSame(
            'That code has already been used. Wait for the next code in your app and try again.',
            TotpCheck::AlreadyUsed->message()
        );
    }

    private function check(int $steps): TotpCheck
    {
        return $this->verifier->verify(
            $this->admins->findById($this->id),
            $this->totp->codeAt($this->secret, $this->clock->now() + 30 * $steps)
        );
    }
}
