<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Turnstile;

use OpenSendForm\Tests\Support\WithoutExtension;
use OpenSendForm\Turnstile\CurlTurnstileVerifier;
use OpenSendForm\Turnstile\TurnstileResult;
use PHPUnit\Framework\TestCase;

/**
 * How Cloudflare's answers are read. The bodies are real answers of the
 * siteverify API, recorded on 2026-12-22; nothing here uses the network.
 */
final class CurlTurnstileVerifierTest extends TestCase
{
    /**
     * @dataProvider answers
     */
    public function testAnswers(int $status, string $body, TurnstileResult $expected): void
    {
        self::assertSame($expected, CurlTurnstileVerifier::interpret($status, $body));
    }

    /**
     * @return array<string, array{int, string, TurnstileResult}>
     */
    public static function answers(): array
    {
        $refused = static fn (string $code): string => '{"error-codes":["' . $code . '"],"success":false,"messages":[]}';

        return [
            'passed'            => [200, '{"error-codes":[],"success":true}', TurnstileResult::VALID],
            'failed challenge'  => [200, $refused('invalid-input-response'), TurnstileResult::INVALID],
            'used challenge'    => [200, $refused('timeout-or-duplicate'), TurnstileResult::INVALID],
            'wrong secret'      => [400, $refused('invalid-input-secret'), TurnstileResult::SECRET_REJECTED],
            'missing secret'    => [400, $refused('missing-input-secret'), TurnstileResult::SECRET_REJECTED],
            'secret with a 200' => [200, $refused('invalid-input-secret'), TurnstileResult::SECRET_REJECTED],
            'other 400'         => [400, $refused('bad-request'), TurnstileResult::UNAVAILABLE],
            'their fault'       => [200, $refused('internal-error'), TurnstileResult::INVALID],
            'server error'      => [503, 'upstream', TurnstileResult::UNAVAILABLE],
            'no connection'     => [0, '', TurnstileResult::UNAVAILABLE],
            'malformed'         => [200, '<html>', TurnstileResult::UNAVAILABLE],
            'odd error codes'   => [400, '{"success":false,"error-codes":"invalid-input-secret"}', TurnstileResult::UNAVAILABLE],
        ];
    }

    public function testWithoutCurlItSaysSoInsteadOfCrashing(): void
    {
        $result = WithoutExtension::code(
            'curl',
            'echo (new OpenSendForm\Turnstile\CurlTurnstileVerifier())->verify("s", "t", "")->name;'
        );

        self::assertSame(['CURL_MISSING', ''], [$result['stdout'], $result['stderr']]);
    }

    public function testMonitoringAndUpdateChecksFailCleanlyWithoutCurl(): void
    {
        $result = WithoutExtension::code('curl', <<<'PHP'
            try {
                (new OpenSendForm\Monitor\CurlHttpClient())->get('https://example.com');
            } catch (OpenSendForm\Monitor\HttpTransportException $e) {
                echo $e->getMessage();
            }
            PHP);

        self::assertStringContainsString('"curl" extension is missing', $result['stdout']);
        self::assertSame('', $result['stderr']);
    }
}
