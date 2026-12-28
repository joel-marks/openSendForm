<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\RateLimit;

use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Auth\Totp;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use PHPUnit\Framework\TestCase;

/**
 * Fifty requests at the same moment, to a real web server with fifty workers and a
 * database file: never more allowed than the limit, and none fails with an error.
 */
final class SimultaneousRequestsTest extends TestCase
{
    private const REQUESTS = 50;
    private const LIMIT = 5;
    private const ORIGIN = 'https://shop.example.net';

    private string $base;
    private Database $db;
    private string $url;
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        if (!function_exists('curl_multi_init')) {
            self::markTestSkipped('curl is needed to send requests side by side.');
        }
        $this->base = sys_get_temp_dir() . '/osf-parallel-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/var/data', 0700, true);
        file_put_contents($this->base . '/var/config.php', '<?php return [];');
        file_put_contents($this->base . '/var/install.lock', '');
        $dsn = 'sqlite:' . $this->base . '/var/data/test.sqlite';
        $this->db = Database::connect($dsn);
        $root = dirname(__DIR__, 2);
        (new MigrationRunner($this->db, $root . '/migrations'))->migrate();
        $this->startServer($root, $dsn);
        // A window that ends during the test would start a new count.
        $left = 900 - time() % 900;
        if ($left < 20) {
            sleep($left + 1);
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            $pid = proc_get_status($this->server)['pid'];
            // Its workers do not stop with it.
            $workers = array_filter(explode("\n", (string) shell_exec('pgrep -P ' . (int) $pid)));
            proc_terminate($this->server);
            foreach ($workers as $worker) {
                exec('kill ' . (int) $worker . ' 2>/dev/null');
            }
            proc_close($this->server);
        }
        if (isset($this->base)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($this->base);
        }
    }

    public function testSignIn(): void
    {
        $this->admin();
        $requests = [];
        foreach ($this->visitors() as [$cookie, $csrf]) {
            $requests[] = $this->post('/admin/login', $cookie, ['_csrf' => $csrf, 'email' => 'admin@example.com', 'password' => 'wrong']);
        }

        $this->assertLimited($requests, 401);
    }

    public function testTwoFactorCodes(): void
    {
        $this->admin(true);
        $signIns = [];
        foreach ($this->visitors() as [$cookie, $csrf]) {
            $signIns[] = [$cookie, $this->post('/admin/login', $cookie, ['_csrf' => $csrf, 'email' => 'admin@example.com', 'password' => 'right-password'])];
        }
        $cookies = [];
        // A few at a time, each batch with new counters: here only the codes are limited.
        foreach (array_chunk($signIns, self::LIMIT) as $batch) {
            $this->db->execute('DELETE FROM rate_counters');
            foreach ($this->send(array_column($batch, 1)) as $i => [$status, $body, $cookie]) {
                self::assertSame(302, $status, $body);
                $cookies[] = $cookie ?: $batch[$i][0];
            }
        }
        $this->db->execute('DELETE FROM rate_counters');

        $requests = [];
        foreach ($this->visitors('/admin/totp', $cookies) as [$cookie, $csrf]) {
            $requests[] = $this->post('/admin/totp', $cookie, ['_csrf' => $csrf, 'code' => '000']);
        }

        $this->assertLimited($requests, 401);
    }

    public function testFormSubmissions(): void
    {
        $form = (new FormRepository($this->db))->createForm('Contact', 'owner@example.com', [self::ORIGIN]);
        $path = '/v1/form/' . $form['form_key'];
        $token = json_decode($this->send([$this->request($path . '/token', [CURLOPT_HTTPHEADER => ['Origin: ' . self::ORIGIN]])])[0][1], true)['token'];
        $requests = [];
        for ($i = 0; $i < self::REQUESTS; $i++) {
            $requests[] = $this->request($path . '/submit', [
                CURLOPT_HTTPHEADER => ['Origin: ' . self::ORIGIN, 'Accept: application/json'],
                CURLOPT_POSTFIELDS => http_build_query(['email' => 'visitor@example.com', 'message' => 'Hello ' . $i, '_osf_token' => $token, '_osf_hp' => '']),
            ]);
        }

        $this->assertLimited($requests, 200);
        self::assertSame(self::LIMIT, (int) $this->db->fetchOne('SELECT COUNT(*) AS c FROM submissions')['c']);
    }

    /** @param array<int, \CurlHandle> $requests */
    private function assertLimited(array $requests, int $allowed): void
    {
        self::assertCount(self::REQUESTS, $requests);
        $answers = $this->send($requests);
        $counts = array_count_values(array_column($answers, 0));
        ksort($counts);
        $errors = array_filter($answers, static fn (array $a): bool => !in_array($a[0], [$allowed, 429], true));
        self::assertSame(
            [$allowed => self::LIMIT, 429 => self::REQUESTS - self::LIMIT],
            $counts,
            (string) json_encode(array_map(static fn (array $a): string => substr($a[1], 0, 300), array_slice($errors, 0, 3)))
        );
        // Every request was counted, also those that were refused.
        self::assertSame(self::REQUESTS, (int) $this->db->fetchOne('SELECT MAX(count) AS c FROM rate_counters')['c']);
    }

    private function admin(bool $twoFactor = false): void
    {
        $hasher = new PasswordHasher(PASSWORD_BCRYPT, ['cost' => 4]);
        $admins = new AdminRepository($this->db, $hasher, new RecoveryCodes($hasher));
        $admin = $admins->createAdmin('admin@example.com', 'Admin', 'right-password');
        if ($twoFactor) {
            $admins->setTotp($admin['id'], (new Totp())->generateSecret());
            $admins->enableTotp($admin['id']);
        }
    }

    /**
     * A session and its CSRF token for each request.
     *
     * @param array<int, string> $cookies
     * @return array<int, array{string, string}>
     */
    private function visitors(string $path = '/admin/login', array $cookies = []): array
    {
        $requests = [];
        for ($i = 0; $i < self::REQUESTS; $i++) {
            $requests[] = $this->request($path, isset($cookies[$i]) ? [CURLOPT_COOKIE => $cookies[$i]] : []);
        }
        $visitors = [];
        foreach ($this->send($requests) as $i => [$status, $body, $cookie]) {
            self::assertSame(200, $status, $body);
            self::assertSame(1, preg_match('/name="_csrf" value="([^"]+)"/', $body, $m), $body);
            $visitors[] = [$cookie ?: $cookies[$i], $m[1]];
        }

        return $visitors;
    }

    /** @param array<string, string> $fields */
    private function post(string $path, string $cookie, array $fields): \CurlHandle
    {
        return $this->request($path, [CURLOPT_COOKIE => $cookie, CURLOPT_POSTFIELDS => http_build_query($fields)]);
    }

    /** @param array<int, mixed> $options */
    private function request(string $path, array $options = []): \CurlHandle
    {
        $handle = curl_init($this->url . $path);
        curl_setopt_array($handle, $options + [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60]);

        return $handle;
    }

    /**
     * All at once.
     *
     * @param array<int, \CurlHandle> $handles
     * @return array<int, array{int, string, string}> Status, body and new cookie.
     */
    private function send(array $handles): array
    {
        $multi = curl_multi_init();
        foreach ($handles as $handle) {
            curl_multi_add_handle($multi, $handle);
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);

        return array_map(static function (\CurlHandle $handle): array {
            $answer = (string) curl_multi_getcontent($handle);
            $size = curl_getinfo($handle, CURLINFO_HEADER_SIZE);
            preg_match_all('/^set-cookie: ([^;\r\n]+)/mi', substr($answer, 0, $size), $cookies);

            return [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), substr($answer, $size) . curl_error($handle), implode('; ', $cookies[1])];
        }, $handles);
    }

    private function startServer(string $root, string $dsn): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $this->url = 'http://' . $address;
        $this->server = proc_open(
            [PHP_BINARY, '-S', $address, '-t', 'public', 'public/dev-router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            [
                'OSF_BASE_DIR' => $this->base, 'DB_DSN' => $dsn, 'APP_ENV' => 'dev', 'APP_SECRET' => 'test-secret',
                'MAIL_ENABLED' => '0', 'SMTP_HOST' => '', 'UPDATE_CHECK_ENABLED' => '0', 'MIN_SUBMIT_SECONDS' => '0',
                'RATE_IP_PER_MINUTE' => '9999', 'RATE_FORM_PER_HOUR' => (string) self::LIMIT,
                'RATE_LOGIN_PER_IP' => '9999', 'RATE_LOGIN_PER_EMAIL' => (string) self::LIMIT,
                'RATE_TOTP_PER_ADMIN' => (string) self::LIMIT, 'RATE_TOTP_PER_IP' => '9999',
                'PHP_CLI_SERVER_WORKERS' => (string) self::REQUESTS, 'XDEBUG_MODE' => 'off', 'PATH' => (string) getenv('PATH'),
            ]
        );
        for ($i = 0; $i < 100; $i++) {
            if (@file_get_contents($this->url . '/health') !== false) {
                return;
            }
            usleep(100000);
        }
        self::fail('The PHP server did not start.');
    }
}
