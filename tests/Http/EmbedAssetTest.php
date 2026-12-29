<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Http;

use OpenSendForm\AppFactory;
use OpenSendForm\Config;
use OpenSendForm\Storage\Database;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * The embed client artefact (public/embed/osf.js): served by the
 * front-controller fallback route with long-cache headers, parses cleanly, and
 * stays within the size budget.
 *
 * In production Apache serves the static file directly; this route is the seam
 * the header test drives and the fallback when no rewrite rule short-circuits.
 */
final class EmbedAssetTest extends TestCase
{
    /**
     * The embed artefact's size ceiling. The Increment 7 brief set a 12 KB
     * target for an UNMINIFIED file; the locked rich-UX feature set (overlay
     * dialog, focus trap, submitted panel, spinner, inline + form errors,
     * invisible token retry, Turnstile, aria-live, themeable injected CSS) does
     * not fit in 12 KB as readable source — even stripped of all whitespace it
     * exceeds it. Raised from 16 KB to 24 KB on 2026-12-26 (architect's ruling) for
     * the connection probe and recovery, to 26 KB for the visible recovery lines, to 28 KB
     * for the Turnstile row, to 29 KB for typing safely,
     * to 30 KB for the reserved Turnstile box, and by 512 bytes for the softer border of the widget (0.13.0). This guard therefore prevents regression/bloat rather than
     * asserting the (infeasible) 12 KB. See QUESTIONS.md / HISTORY.md.
     */
    private const SIZE_CEILING = 31232;
    private const CONFETTI_CEILING = 4096;

    private function embedPath(): string
    {
        return dirname(__DIR__, 2) . '/public/embed/osf.js';
    }

    public function testEmbedFileExists(): void
    {
        self::assertFileExists($this->embedPath());
    }

    /** @dataProvider scripts */
    public function testThePlainAddressIsCheckedAgainAfterAnHour(string $path): void
    {
        $first = $this->handle($path);
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('public, max-age=3600', $first->getHeaderLine('Cache-Control'));
        $etag = $first->getHeaderLine('ETag');
        self::assertMatchesRegularExpression('/^"[a-f0-9]{32}"$/', $etag);

        // Also with the suffix that a compressing server adds.
        foreach ([$etag, 'W/' . $etag, substr($etag, 0, -1) . '-gzip"', '"x", ' . $etag] as $known) {
            $again = $this->handle($path, 'testing', ['If-None-Match' => $known]);
            self::assertSame(304, $again->getStatusCode(), $known);
            self::assertSame('', (string) $again->getBody());
            self::assertSame($etag, $again->getHeaderLine('ETag'));
            self::assertSame('public, max-age=3600', $again->getHeaderLine('Cache-Control'));
        }
        self::assertSame(200, $this->handle($path, 'testing', ['If-None-Match' => '"other"'])->getStatusCode());
        // A retry has a new address, but nothing long-lived about it.
        self::assertSame('public, max-age=3600', $this->handle($path . '?retry=1')->getHeaderLine('Cache-Control'));
    }

    /** @return array<string, array{string}> */
    public static function scripts(): array
    {
        return ['osf.js' => ['/embed/osf.js'], 'confetti.js' => ['/embed/confetti.js']];
    }

    /** The web server serves the files itself, so the same rules must be there. */
    public function testApacheGetsTheSameCachingRules(): void
    {
        $rules = (string) file_get_contents(dirname(__DIR__, 2) . '/public/.htaccess');

        self::assertStringContainsString('<FilesMatch "^(osf|confetti)\\.js$">', $rules);
        self::assertStringContainsString('FileETag MTime Size', $rules);
        self::assertStringContainsString('Header set Cache-Control "public, max-age=3600"', $rules);
        self::assertStringContainsString('Header set Cache-Control "public, max-age=31536000, immutable" env=OSF_VERSIONED', $rules);
    }

    /** Embed code from before 0.6.0. */
    public function testEmbedScriptWithAVersionKeepsItsLongCache(): void
    {
        $response = $this->handle('/embed/osf.js?v=0.5.3');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('application/javascript', $response->getHeaderLine('Content-Type'));

        $cache = $response->getHeaderLine('Cache-Control');
        self::assertStringContainsString('max-age=31536000', $cache);
        self::assertStringContainsString('immutable', $cache);

        $body = (string) $response->getBody();
        self::assertStringContainsString('OpenSendForm', $body);
        self::assertStringContainsString('data-osf-key', $body);
    }

    public function testEmbedScriptWithinSizeBudget(): void
    {
        $bytes = (int) filesize($this->embedPath());
        self::assertLessThan(
            self::SIZE_CEILING,
            $bytes,
            "public/embed/osf.js grew to {$bytes} bytes (ceiling " . self::SIZE_CEILING . ')'
        );
        self::assertLessThanOrEqual(
            self::CONFETTI_CEILING,
            (int) filesize(dirname($this->embedPath()) . '/confetti.js')
        );
    }

    public function testEmbedScriptParsesUnderNode(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node is not available to run the --check parse gate.');
        }

        foreach (['osf.js', 'confetti.js'] as $script) {
            $path = escapeshellarg(dirname($this->embedPath()) . '/' . $script);
            exec($node . ' --check ' . $path . ' 2>&1', $output, $exit);
            self::assertSame(0, $exit, "node --check reported a parse error:\n" . implode("\n", $output));
        }
    }

    public function testManualTestPageServedOnlyInDev(): void
    {
        // Non-dev (default APP_ENV in the test config) hides the manual page.
        $prod = $this->handle('/embed/manual.html', 'testing');
        self::assertSame(404, $prod->getStatusCode());

        // Dev serves it (the file lives under tests/, so this exercises the route).
        $dev = $this->handle('/embed/manual.html', 'dev');
        self::assertSame(200, $dev->getStatusCode());
        self::assertStringContainsString('text/html', $dev->getHeaderLine('Content-Type'));
        self::assertStringContainsString('embed manual test', (string) $dev->getBody());
    }

    /** @param array<string, string> $headers */
    private function handle(string $path, string $appEnv = 'testing', array $headers = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $path);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app($appEnv)->handle($request);
    }

    private function app(string $appEnv): App
    {
        $config = Config::fromValues(['APP_ENV' => $appEnv, 'APP_SECRET' => 'embed-test']);

        // In-memory DB so building the container never touches the on-disk store;
        // the embed and manual-page routes use no database anyway.
        return AppFactory::create($config, Database::connect('sqlite::memory:'));
    }
}
