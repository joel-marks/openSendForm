<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Support;

use OpenSendForm\Monitor\HttpClient;
use OpenSendForm\Monitor\HttpResponse;
use Throwable;

/**
 * Answers every request with one scripted response (or failure) and records
 * what was asked.
 */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{url:string, headers:array<string,string>}> */
    public array $requests = [];

    /** Runs during a request, to simulate something happening meanwhile. */
    public ?\Closure $during = null;

    public function __construct(public HttpResponse|Throwable $answer)
    {
    }

    public function get(string $url, array $headers = []): HttpResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers];
        if ($this->during !== null) {
            ($this->during)();
        }
        if ($this->answer instanceof Throwable) {
            throw $this->answer;
        }

        return $this->answer;
    }

    public function post(string $url, string $body, array $headers = []): HttpResponse
    {
        throw new \LogicException('The update check never posts.');
    }

    /**
     * A GitHub release list with one release in it.
     *
     * @param array<string, mixed> $overrides
     */
    public static function release(string $version, array $overrides = []): HttpResponse
    {
        return self::releases([self::entry($version, $overrides)]);
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    public static function releases(array $entries): HttpResponse
    {
        return new HttpResponse(200, (string) json_encode($entries));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function entry(string $version, array $overrides = []): array
    {
        $base = 'https://github.com/joel-marks/openSendForm/releases';

        return $overrides + [
            'tag_name'   => 'v' . $version,
            'name'       => 'v' . $version,
            'html_url'   => $base . '/tag/v' . $version,
            'draft'      => false,
            'prerelease' => false,
            'assets'     => [
                ['name' => 'SHA256SUMS', 'browser_download_url' => $base . '/download/SHA256SUMS'],
                [
                    'name'                 => 'osf-php-v' . $version . '.zip',
                    'browser_download_url' => $base . '/download/v' . $version . '/osf-php-v' . $version . '.zip',
                    'size'                 => 900_000,
                ],
            ],
        ];
    }
}
