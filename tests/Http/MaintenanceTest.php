<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Http;

use OpenSendForm\AppFactory;
use OpenSendForm\Tests\Support\FakeSession;
use OpenSendForm\Tests\Support\ReleaseFixture;
use OpenSendForm\Update\Maintenance;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * What visitors, sites and administrators get while an upgrade is running.
 */
final class MaintenanceTest extends TestCase
{
    private ReleaseFixture $fixture;
    private App $app;

    protected function setUp(): void
    {
        $this->fixture = new ReleaseFixture();
        $this->app = AppFactory::create(
            $this->fixture->config(),
            $this->fixture->database(),
            null,
            $this->fixture->clock,
            null,
            null,
            new FakeSession(),
            $this->fixture->paths
        );
        (new Maintenance($this->fixture->paths->maintenancePath(), $this->fixture->clock))->on();
    }

    protected function tearDown(): void
    {
        $this->fixture->destroy();
    }

    public function testFormEndpointsAnswer503WithTheContractShape(): void
    {
        foreach ([['GET', 'token'], ['POST', 'submit']] as [$method, $endpoint]) {
            $response = $this->send($method, '/v1/form/any/' . $endpoint);

            self::assertSame(503, $response->getStatusCode());
            self::assertSame(
                '{"ok":false,"error":{"code":"maintenance","message":"Temporarily unavailable, please try again in a minute."}}',
                (string) $response->getBody()
            );
            // Without this the embed script on another site cannot read the answer.
            self::assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
            self::assertSame('60', $response->getHeaderLine('Retry-After'));
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        }

        self::assertSame(204, $this->send('OPTIONS', '/v1/form/any/submit')->getStatusCode());
    }

    public function testAFormPostedWithoutJavascriptGetsAPage(): void
    {
        $response = $this->send('POST', '/v1/form/any/submit', 'text/html');

        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('Your message was not sent. Temporarily unavailable', (string) $response->getBody());
    }

    public function testAdminPagesShowANoticeWithTheAdminHeaders(): void
    {
        foreach (['/admin', '/admin/forms', '/admin/upgrades', '/admin/status', '/admin/status/updates'] as $path) {
            $response = $this->send('GET', $path);

            self::assertSame(503, $response->getStatusCode(), $path);
            self::assertStringContainsString('Upgrade in progress', (string) $response->getBody());
            self::assertStringContainsString("default-src 'self'", $response->getHeaderLine('Content-Security-Policy'));
        }
    }

    public function testSigningInAndTheUpgradeItselfStayReachable(): void
    {
        self::assertSame(200, $this->send('GET', '/admin/login')->getStatusCode());
        foreach (['/admin/upgrade', '/admin/status/upgrade', '/admin/status/upgrade/progress'] as $path) {
            self::assertSame('/admin/login', $this->send('GET', $path)->getHeaderLine('Location'));
        }
        self::assertSame('/admin/login', $this->send('POST', '/admin/status/upgrade/step')->getHeaderLine('Location'));
        self::assertSame(200, $this->send('GET', '/health')->getStatusCode());
    }

    /**
     * Upgrading from 0.4.x, the open page is the old version's: its upgrade.js
     * reloads when an answer was redirected, which leads it to the new page.
     */
    public function testTheOldUpgradePageIsSentToTheNewOne(): void
    {
        $response = $this->send('POST', '/admin/upgrade/step');
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/status/upgrade/progress', $response->getHeaderLine('Location'));

        foreach (['/admin/upgrade', '/admin/upgrade/start', '/admin/upgrade/rollback'] as $path) {
            self::assertContains($this->send('POST', $path)->getStatusCode(), [404, 405], $path);
        }

        (new Maintenance($this->fixture->paths->maintenancePath(), $this->fixture->clock))->off();
        self::assertSame(404, $this->send('POST', '/admin/upgrade/step')->getStatusCode());
    }

    public function testEverythingReturnsByItselfAfterFifteenMinutes(): void
    {
        $this->fixture->clock->advance(Maintenance::EXPIRES_AFTER_SECONDS);

        self::assertSame(403, $this->send('GET', '/v1/form/any/token')->getStatusCode());
        self::assertSame('/admin/login', $this->send('GET', '/admin')->getHeaderLine('Location'));
    }

    private function send(string $method, string $path, string $accept = 'application/json'): ResponseInterface
    {
        return $this->app->handle(
            (new ServerRequestFactory())
                ->createServerRequest($method, $path, ['REMOTE_ADDR' => '203.0.113.5'])
                ->withHeader('Accept', $accept)
        );
    }
}
