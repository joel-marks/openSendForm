<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Admin;

use OpenSendForm\AppFactory;
use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Config;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Install\Paths;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Tests\Support\FakeDnsResolver;
use OpenSendForm\Tests\Support\FakeMailer;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\FakeSmtpSession;
use OpenSendForm\Tests\Support\FastPasswordHasher;
use OpenSendForm\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * The changes that need the current password: the recipient of an existing form, the
 * SMTP and From settings, and adding an administrator.
 */
final class ConfirmPasswordHttpTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple';
    private const NEEDED = 'Enter your current password to save this change.';
    private const WRONG = 'That is not your current password.';
    private const LOCKED = 'Too many attempts. Please try again later.';

    private const MAIL = [
        'smtp_host' => 'mail.example.com', 'smtp_port' => '587', 'smtp_encryption' => 'starttls', 'smtp_user' => 'user',
        'smtp_pass' => '', 'mail_from_address' => 'forms@example.com', 'mail_from_name' => 'Forms',
    ];

    private string $base;
    private Database $db;
    private AdminRepository $admins;
    private FormRepository $forms;
    private App $app;
    private int $form;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/osf_confirm_' . bin2hex(random_bytes(6));
        mkdir($this->base . '/var', 0775, true);
        file_put_contents($this->base . '/var/install.lock', '{}');
        file_put_contents($this->base . '/var/config.php', '<?php return ' . var_export([
            'APP_SECRET' => 'confirm-secret', 'MAIL_ENABLED' => '0', 'SMTP_HOST' => 'mail.example.com', 'SMTP_PORT' => '587',
            'SMTP_ENCRYPTION' => 'starttls', 'SMTP_USER' => 'user', 'SMTP_PASS' => 'stored-smtp-secret',
            'MAIL_FROM_ADDRESS' => 'forms@example.com', 'MAIL_FROM_NAME' => 'Forms',
        ], true) . ';');
        $this->db = Database::connect('sqlite::memory:');
        (new MigrationRunner($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        $hasher = new FastPasswordHasher();
        $this->admins = new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher));
        $this->admins->createAdmin('boss@example.com', 'The Boss', self::PASSWORD);
        $this->forms = new FormRepository($this->db);
        $this->form = (int) $this->forms->createForm('Contact', 'owner@example.com', ['https://example.com'])['id'];
        $this->app = AppFactory::create(
            Config::load($this->base . '/var/config.php', []),
            $this->db,
            null,
            new FixedClock(),
            new FakeMailer(),
            null,
            new FakeSession(),
            Paths::underBase($this->base),
            new FakeDnsResolver(),
            null,
            null,
            null,
            new FakeSmtpSession()
        );
        $this->post('/admin/login', ['email' => 'boss@example.com', 'password' => self::PASSWORD], '/admin/login');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    // --- The recipient of a form --------------------------------------------

    public function testANewRecipientNeedsThePasswordAndNothingElseIsLost(): void
    {
        $input = ['recipient' => 'thief@example.com', 'name' => 'Renamed', 'contact_email' => 'hello@example.com', 'confetti' => '1'];
        foreach ([['', self::NEEDED], ['wrong', self::WRONG]] as [$password, $message]) {
            $response = $this->saveForm($input + ['current_password' => $password, 'turnstile_secret' => '0xTYPED']);
            self::assertSame(401, $response->getStatusCode());
            $body = (string) $response->getBody();
            self::assertStringContainsString($message, $body);
            foreach (['thief@example.com', 'Renamed', 'hello@example.com', '0xTYPED'] as $typed) {
                self::assertStringContainsString('value="' . $typed . '"', $body);
            }
            self::assertMatchesRegularExpression('~name="confetti"[^>]*checked~', $body);
            self::assertTrue($this->asks($body), 'the password field is shown');
            self::assertSame('owner@example.com', $this->recipient());
        }

        self::assertSame(302, $this->saveForm($input + ['current_password' => self::PASSWORD])->getStatusCode());
        self::assertSame('thief@example.com', $this->recipient());
    }

    public function testOtherChangesToAFormDoNotAsk(): void
    {
        self::assertFalse($this->asks((string) $this->get("/admin/forms/{$this->form}/edit")->getBody()));
        self::assertSame(302, $this->saveForm(['name' => 'Renamed', 'recipient' => ' owner@example.com '])->getStatusCode());
        self::assertSame('Renamed', $this->forms->findById($this->form)['name'] ?? null);
    }

    public function testANewFormDoesNotAsk(): void
    {
        $page = (string) $this->get('/admin/forms/new')->getBody();
        self::assertStringNotContainsString('current_password', $page);
        $response = $this->post('/admin/forms', [
            'name' => 'Second', 'recipient' => 'other@example.com', 'origins' => 'https://example.com', 'retention_days' => '3', 'is_active' => '1',
        ], '/admin/forms/new');
        self::assertSame(302, $response->getStatusCode());
    }

    // --- SMTP and From settings -----------------------------------------------

    /** @dataProvider mailChanges */
    public function testEachMailSettingNeedsThePassword(string $field, string $value, string $key): void
    {
        $before = $this->config();
        foreach ([['', self::NEEDED], ['wrong', self::WRONG]] as [$password, $message]) {
            $response = $this->saveMail([$field => $value, 'current_password' => $password]);
            self::assertSame(401, $response->getStatusCode());
            $body = (string) $response->getBody();
            self::assertStringContainsString($message, $body);
            self::assertStringContainsString($field === 'smtp_encryption' ? '<option value="smtps"' : 'value="' . $value . '"', $body);
            self::assertStringNotContainsString('stored-smtp-secret', $body);
            self::assertTrue($this->asks($body));
            self::assertSame($before, $this->config());
        }

        self::assertSame(302, $this->saveMail([$field => $value, 'current_password' => self::PASSWORD])->getStatusCode());
        self::assertSame($value, $this->config()[$key]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function mailChanges(): array
    {
        return [
            'host'       => ['smtp_host', 'evil.example.net', 'SMTP_HOST'],
            'port'       => ['smtp_port', '2525', 'SMTP_PORT'],
            'encryption' => ['smtp_encryption', 'smtps', 'SMTP_ENCRYPTION'],
            'user'       => ['smtp_user', 'someone', 'SMTP_USER'],
            'password'   => ['smtp_pass', 'typed-smtp-secret', 'SMTP_PASS'],
            'from'       => ['mail_from_address', 'other@example.com', 'MAIL_FROM_ADDRESS'],
            'from name'  => ['mail_from_name', 'Other', 'MAIL_FROM_NAME'],
        ];
    }

    public function testUnchangedMailSettingsAndTheSwitchDoNotAsk(): void
    {
        self::assertFalse($this->asks((string) $this->get('/admin/email/settings')->getBody()));
        self::assertSame(302, $this->saveMail([])->getStatusCode());
        self::assertSame(302, $this->saveMail(['mail_enabled' => '1', 'smtp_host' => ' mail.example.com '])->getStatusCode());
        self::assertSame('1', $this->config()['MAIL_ENABLED']);
        self::assertSame(302, $this->saveMail(['smtp_pass' => 'stored-smtp-secret'])->getStatusCode(), 'the same password again');
        self::assertSame('stored-smtp-secret', $this->config()['SMTP_PASS']);
    }

    // --- Adding an administrator ----------------------------------------------

    public function testAddingAnAdministratorNeedsThePassword(): void
    {
        $input = ['email' => 'new@example.com', 'name' => 'New Admin', 'password' => 'initial-password-1'];
        foreach ([['', self::NEEDED], ['wrong', self::WRONG]] as [$password, $message]) {
            $response = $this->post('/admin/admins', $input + ['current_password' => $password], '/admin/admins');
            self::assertSame(401, $response->getStatusCode());
            $body = (string) $response->getBody();
            self::assertStringContainsString($message, $body);
            foreach ($input as $typed) {
                self::assertStringContainsString('value="' . $typed . '"', $body);
            }
            self::assertNull($this->admins->findByEmail('new@example.com'));
        }

        $this->post('/admin/admins', $input + ['current_password' => self::PASSWORD], '/admin/admins');
        self::assertNotNull($this->admins->findByEmail('new@example.com'));
    }

    // --- The shared limit -----------------------------------------------------

    public function testWrongPasswordsCountTogetherOnAllThePagesAndEmptyOnesDoNot(): void
    {
        $attempts = [
            fn (string $p): ResponseInterface => $this->saveForm(['recipient' => 'x@example.com', 'current_password' => $p]),
            fn (string $p): ResponseInterface => $this->saveMail(['smtp_host' => 'x.example.com', 'current_password' => $p]),
            fn (string $p): ResponseInterface => $this->post('/admin/admins', [
                'email' => 'x@example.com', 'name' => 'X', 'password' => 'initial-password-1', 'current_password' => $p,
            ], '/admin/admins'),
        ];
        for ($i = 0; $i < 12; $i++) {
            self::assertSame(401, $attempts[$i % 3]('')->getStatusCode());
        }
        // The limit is 5 per email address, and the login itself was the first.
        for ($i = 0; $i < 4; $i++) {
            self::assertSame(401, $attempts[$i % 3]('wrong')->getStatusCode(), "attempt {$i}");
        }
        foreach ($attempts as $attempt) {
            $response = $attempt(self::PASSWORD);
            self::assertSame(429, $response->getStatusCode());
            self::assertStringContainsString(self::LOCKED, (string) $response->getBody());
        }
        self::assertSame('owner@example.com', $this->recipient());
    }

    // --- Harness ------------------------------------------------------------

    /** Whether the password field is shown and will be sent. */
    private function asks(string $body): bool
    {
        self::assertSame(1, preg_match('~<div class="osf-field" data-confirm-password="[^"]+"( hidden)?>.*?<input[^>]*?( disabled)?>~s', $body, $m));
        self::assertSame(isset($m[1]) && $m[1] !== '', isset($m[2]) && $m[2] !== '', 'hidden and disabled go together');

        return ($m[1] ?? '') === '';
    }

    private function recipient(): string
    {
        return (string) ($this->forms->findById($this->form)['recipient_email'] ?? '');
    }

    /** @return array<string, string> */
    private function config(): array
    {
        return require $this->base . '/var/config.php';
    }

    /** @param array<string, string> $fields */
    private function saveForm(array $fields): ResponseInterface
    {
        return $this->post("/admin/forms/{$this->form}", $fields + [
            'name' => 'Contact', 'recipient' => 'owner@example.com', 'origins' => 'https://example.com', 'retention_days' => '3', 'is_active' => '1',
        ], "/admin/forms/{$this->form}/edit");
    }

    /** @param array<string, string> $fields */
    private function saveMail(array $fields): ResponseInterface
    {
        return $this->post('/admin/email/settings', $fields + self::MAIL, '/admin/email/settings');
    }

    /** @param array<string, string> $fields */
    private function post(string $path, array $fields, string $from): ResponseInterface
    {
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', (string) $this->get($from)->getBody(), $m);

        return $this->request('POST', $path)($fields + ['_csrf' => $m[1] ?? '']);
    }

    private function get(string $path): ResponseInterface
    {
        return $this->request('GET', $path)([]);
    }

    private function request(string $method, string $path): \Closure
    {
        return fn (array $body): ResponseInterface => $this->app->handle(
            (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '203.0.113.5'])->withParsedBody($body)
        );
    }
}
