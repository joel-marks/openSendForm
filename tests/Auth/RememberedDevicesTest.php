<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Auth;

use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\DeviceLabel;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Auth\RememberedDevices;
use OpenSendForm\Config;
use OpenSendForm\Privacy\Sweep;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\FastPasswordHasher;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;

final class RememberedDevicesTest extends TestCase
{
    private const DAY = 86400;

    private string $path;
    private Database $db;
    private FixedClock $clock;
    private AdminRepository $admins;
    private RememberedDevices $devices;
    private int $admin;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'osf_devices_');
        $this->db = Database::connect('sqlite:' . $this->path);
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $this->clock = new FixedClock();
        $hasher = new FastPasswordHasher();
        $this->admins = new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher));
        $this->devices = new RememberedDevices($this->db, $this->clock);
        $this->admin = (int) $this->admins->createAdmin('boss@example.com', 'Boss', 'correct-horse-battery')['id'];
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testOnlyAHashOfTheValidatorIsInTheDatabaseFile(): void
    {
        $token = $this->create();
        $next = $this->devices->resume($token['selector'], $token['validator']);
        self::assertNotNull($next);

        $file = (string) file_get_contents($this->path);
        self::assertStringContainsString($token['selector'], $file);
        foreach ([$token['validator'], $next['validator']] as $validator) {
            self::assertSame(64, strlen((string) $validator));
            self::assertStringNotContainsString((string) $validator, $file);
            self::assertStringNotContainsString((string) hex2bin((string) $validator), $file);
            self::assertStringContainsString(hash('sha256', (string) $validator), $file);
        }
    }

    public function testEachUseReplacesTheValidatorAndLeavesTheEndDate(): void
    {
        $token = $this->create();
        self::assertSame($this->clock->now() + 30 * self::DAY, $token['expires']);
        $end = gmdate('Y-m-d H:i:s', $token['expires']);

        $validator = $token['validator'];
        for ($i = 0; $i < 5; $i++) {
            $this->clock->advance(5 * self::DAY);
            $next = $this->devices->resume($token['selector'], $validator);
            self::assertSame([$this->admin, $token['expires']], [$next['admin_id'] ?? null, $next['expires'] ?? null]);
            self::assertNotSame($validator, $next['validator']);
            $validator = (string) $next['validator'];
            self::assertSame($end, $this->devices->listFor($this->admin)[0]['expires_at']);
        }
    }

    public function testThePreviousValidatorWorksFor60Seconds(): void
    {
        $token = $this->create();
        $first = $this->devices->resume($token['selector'], $token['validator']);
        foreach ([0, 30, 30] as $seconds) {
            $this->clock->advance($seconds);
            $second = $this->devices->resume($token['selector'], $token['validator']);
            self::assertNotNull($second);
            self::assertNull($second['validator'], 'only one request replaces it');
        }
        // The replacement still works after all that.
        self::assertNotNull($this->devices->resume($token['selector'], (string) $first['validator'])['validator']);
    }

    public function testAStolenOldValidatorRemovesTheDevice(): void
    {
        $token = $this->create();
        $other = $this->create();
        $next = $this->devices->resume($token['selector'], $token['validator']);
        $this->clock->advance(61);

        self::assertNull($this->devices->resume($token['selector'], $token['validator']));
        self::assertSame([$other['selector']], $this->selectors(), 'the device is gone, others stay');
        self::assertNull($this->devices->resume($token['selector'], (string) $next['validator']));
    }

    public function testAValidatorFromBeforeThePreviousOneRemovesTheDeviceAtOnce(): void
    {
        $token = $this->create();
        $next = $this->devices->resume($token['selector'], $token['validator']);
        $this->devices->resume($token['selector'], (string) $next['validator']);

        self::assertNull($this->devices->resume($token['selector'], $token['validator']));
        self::assertSame([], $this->selectors());
    }

    /** Eight processes present the same validator at the same moment. */
    public function testParallelRequestsAllSignInAndOneReplacesTheValidator(): void
    {
        $devices = new RememberedDevices($this->db); // the real clock, as in the processes
        $token = (array) $devices->create($this->admin, 'Firefox on macOS');
        $code = 'require $argv[1];'
            . '$d = new OpenSendForm\Auth\RememberedDevices(OpenSendForm\Storage\Database::connect("sqlite:" . $argv[2]));'
            . 'while (microtime(true) < (float) $argv[5]) { usleep(200); }'
            . 'echo json_encode($d->resume($argv[3], $argv[4]));';
        $start = (string) (microtime(true) + 1.0);
        $processes = [];
        for ($i = 0; $i < 8; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 2) . '/vendor/autoload.php', $this->path,
                    $token['selector'], $token['validator'], $start],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $processes[] = [$process, $pipes];
        }
        $new = [];
        foreach ($processes as [$process, $pipes]) {
            $answer = json_decode((string) stream_get_contents($pipes[1]), true);
            self::assertSame($this->admin, $answer['admin_id'] ?? null, (string) stream_get_contents($pipes[2]));
            $new[] = $answer['validator'];
            proc_close($process);
        }

        $new = array_values(array_filter($new));
        self::assertCount(1, $new);
        self::assertNotNull($devices->resume($token['selector'], $new[0]), 'the replacement is the one that counts');
    }

    public function testAnExpiredDeviceIsRefusedAndTheSweepDeletesIt(): void
    {
        $token = $this->create();
        $this->clock->advance(30 * self::DAY - 1);
        self::assertNotNull($this->devices->resume($token['selector'], $token['validator']));
        $validator = hash('sha256', $token['validator']);

        $this->clock->advance(1);
        $kept = $this->create();
        self::assertNull($this->devices->resume($token['selector'], $token['validator']));
        self::assertSame([$kept['selector']], array_column($this->devices->listFor($this->admin), 'selector'));

        self::assertSame([], (new Sweep($this->db, $this->clock, Config::fromValues([]), null))->run()['errors']);
        self::assertSame([$kept['selector']], $this->selectors());
        $file = (string) file_get_contents($this->path);
        self::assertStringNotContainsString($token['selector'], $file);
        self::assertStringNotContainsString($validator, $file);
    }

    public function testAnInactiveOrDeletedAdminNeverGetsASession(): void
    {
        foreach (['UPDATE admins SET is_active = 0', 'DELETE FROM admins'] as $sql) {
            $token = $this->create();
            $this->db->execute($sql); // not through the repository, which also removes the devices
            self::assertNull($this->devices->resume($token['selector'], $token['validator']), $sql);
        }
    }

    /**
     * @dataProvider triggers
     * @param callable(AdminRepository, int): mixed $change
     */
    public function testAChangeToSigningInRemovesTheAdminsDevices(callable $change, bool $removes): void
    {
        $second = (int) $this->admins->createAdmin('second@example.com', 'Second', 'correct-horse-battery')['id'];
        $this->create();
        $this->create();
        $theirs = $this->devices->create($second, 'Chrome on Windows');

        $change($this->admins, $this->admin);

        self::assertCount($removes ? 1 : 3, $this->selectors());
        self::assertContains($theirs['selector'] ?? '', $this->selectors(), 'another admin keeps theirs');
    }

    /** @return array<string, array{callable, bool}> */
    public static function triggers(): array
    {
        return [
            'password'       => [static fn (AdminRepository $a, int $id) => $a->updatePassword($id, 'another-long-password'), true],
            'email'          => [static fn (AdminRepository $a, int $id) => $a->updateEmail($id, 'new@example.com'), true],
            'two-factor on'  => [static fn (AdminRepository $a, int $id) => $a->enableTotp($id), true],
            'two-factor off' => [static fn (AdminRepository $a, int $id) => $a->disableTotp($id), true],
            'deactivated'    => [static fn (AdminRepository $a, int $id) => $a->setActive($id, false), true],
            'deleted'        => [static fn (AdminRepository $a, int $id) => $a->deleteAdmin($id), true],
            'same email'     => [static fn (AdminRepository $a, int $id) => $a->updateEmail($id, ' Boss@Example.com'), false],
            'rehash'         => [static fn (AdminRepository $a, int $id) => $a->updatePasswordHash($id, 'x'), false],
            'name'           => [static fn (AdminRepository $a, int $id) => $a->updateDisplayName($id, 'New'), false],
            'signed in'      => [static fn (AdminRepository $a, int $id) => $a->recordLogin($id), false],
        ];
    }

    /** @dataProvider browsers */
    public function testTheNameOfADevice(string $browser, string $expected): void
    {
        self::assertSame($expected, DeviceLabel::from($browser));
    }

    /** @return list<array{string, string}> */
    public static function browsers(): array
    {
        $webkit = 'AppleWebKit/537.36 (KHTML, like Gecko)';

        return [
            ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:133.0) Gecko/20100101 Firefox/133.0', 'Firefox on macOS'],
            ["Mozilla/5.0 (Windows NT 10.0; Win64; x64) {$webkit} Chrome/131.0.0.0 Safari/537.36", 'Chrome on Windows'],
            ["Mozilla/5.0 (Windows NT 10.0; Win64; x64) {$webkit} Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0", 'Edge on Windows'],
            ["Mozilla/5.0 (X11; Linux x86_64) {$webkit} Chrome/131.0.0.0 Safari/537.36 OPR/116.0.0.0", 'Opera on Linux'],
            ["Mozilla/5.0 (Linux; Android 14; SM-S921B) {$webkit} SamsungBrowser/27.0 Chrome/125.0.0.0 Mobile Safari/537.36", 'Samsung Internet on Android'],
            ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0 Mobile/15E148 Safari/604.1', 'Chrome on iPhone'],
            ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'Safari on macOS'],
            ['', 'Unknown browser on an unknown system'],
            ['<script>alert(1)</script> 203.0.113.9 Firefox/1 secret', 'Firefox on an unknown system'],
        ];
    }

    /** @return array{selector: string, validator: string, expires: int} */
    private function create(): array
    {
        $token = $this->devices->create($this->admin, 'Firefox on macOS');
        self::assertNotNull($token);

        return $token;
    }

    /** @return list<string> */
    private function selectors(): array
    {
        return array_column($this->db->fetchAll('SELECT selector FROM remembered_devices ORDER BY id'), 'selector');
    }
}
