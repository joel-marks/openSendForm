<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Update;

use OpenSendForm\Config;
use OpenSendForm\Monitor\HttpResponse;
use OpenSendForm\Monitor\HttpTransportException;
use OpenSendForm\Tests\Support\FakeHttpClient;
use OpenSendForm\Tests\Support\FixedClock;
use OpenSendForm\Update\UpdateChecker;
use PHPUnit\Framework\TestCase;

final class UpdateCheckerTest extends TestCase
{
    private const INSTALLED = '1.9.0';

    private string $dir;
    private FixedClock $clock;
    private FakeHttpClient $http;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/osf_update_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->clock = new FixedClock();
        $this->http = new FakeHttpClient(FakeHttpClient::release('1.10.0'));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testANewerReleaseIsRecordedAndAnnounced(): void
    {
        $checker = $this->checker();

        self::assertNull($checker->notice());
        self::assertTrue($checker->checkIfDue());

        $base = 'https://github.com/joel-marks/openSendForm/releases';
        // 1.10.0 > 1.9.0 only when compared as versions, not as text.
        self::assertSame([
            'version'     => '1.10.0',
            'installed'   => self::INSTALLED,
            'zip_url'     => $base . '/download/v1.10.0/osf-php-v1.10.0.zip',
            'release_url' => $base . '/tag/v1.10.0',
            'security'    => false,
        ], $checker->notice());
        self::assertSame('2023-11-14 22:13:20', $checker->state()['checked_at']);
        self::assertNull($checker->state()['last_error']);
        self::assertSame([$this->dir . '/update-check.json'], glob($this->dir . '/*'));
    }

    public function testTheRequestIsWhatTheDocsSay(): void
    {
        $this->checker()->check();
        $this->checker(['UPDATE_REPO' => 'someone/fork'])->check();

        self::assertSame(
            'https://api.github.com/repos/joel-marks/openSendForm/releases?per_page=100',
            $this->http->requests[0]['url']
        );
        self::assertSame('openSendForm/' . self::INSTALLED, $this->http->requests[0]['headers']['User-Agent']);
        self::assertStringContainsString('/repos/someone/fork/', $this->http->requests[1]['url']);
    }

    public function testTheSameOrAnOlderReleaseIsNotAnnounced(): void
    {
        foreach (['1.9.0', '1.8.9'] as $version) {
            $this->http->answer = FakeHttpClient::release($version);
            $checker = $this->checker();
            $checker->check();

            self::assertSame($version, $checker->state()['latest_version']);
            self::assertNull($checker->notice());
        }
    }

    public function testPreReleasesAreIgnored(): void
    {
        $this->http->answer = FakeHttpClient::release('2.0.0', ['prerelease' => true]);
        $checker = $this->checker();
        $checker->check();
        self::assertNull($checker->state()['latest_version']);

        $this->http->answer = FakeHttpClient::release('2.0.0-rc1');
        $checker->check();
        self::assertNull($checker->state()['latest_version']);
        self::assertNull($checker->state()['last_error']);
    }

    public function testDismissalHidesOneVersionOnly(): void
    {
        $checker = $this->checker();
        $checker->check();

        $checker->dismiss('1.9.5');
        self::assertNotNull($checker->notice(), 'A stale page cannot dismiss another version.');

        $checker->dismiss('1.10.0');
        self::assertNull($checker->notice());
        $checker->check();
        self::assertNull($checker->notice(), 'The dismissal survives later checks.');

        $this->http->answer = FakeHttpClient::release('1.11.0');
        $checker->check();
        self::assertSame('1.11.0', $checker->notice()['version'] ?? null);
    }

    public function testADismissalDuringACheckIsKept(): void
    {
        $checker = $this->checker();
        $checker->check();
        $this->http->during = static fn () => $checker->dismiss('1.10.0');
        $checker->check();

        self::assertNull($checker->notice());
    }

    public function testASecurityReleaseCannotBeDismissed(): void
    {
        $checker = $this->checker();
        $checker->check();
        $checker->dismiss('1.10.0');

        // Flagged after the fact: the earlier dismissal no longer counts.
        $this->http->answer = FakeHttpClient::release('1.10.0', ['name' => '1.10.0 - SECURITY release']);
        $checker->check();
        self::assertTrue($checker->notice()['security'] ?? null);

        $checker->dismiss('1.10.0');
        self::assertNotNull($checker->notice());
    }

    public function testWhenDisabledNothingIsFetchedOrShown(): void
    {
        $this->checker()->check();
        $disabled = $this->checker(['UPDATE_CHECK_ENABLED' => 'false']);
        $this->clock->advance(200_000);

        self::assertFalse($disabled->checkIfDue());
        self::assertFalse($disabled->check());
        self::assertNull($disabled->notice());
        self::assertCount(1, $this->http->requests);
    }

    public function testTheCronPathChecksEverySixHours(): void
    {
        $checker = $this->checker();
        self::assertTrue($checker->checkIfDue());
        $this->clock->advance(21_599);
        self::assertFalse($checker->checkIfDue());
        $this->clock->advance(1);
        self::assertTrue($checker->checkIfDue());
        self::assertCount(2, $this->http->requests);

        self::assertTrue($checker->check(), 'Check now ignores the limit.');
        self::assertCount(3, $this->http->requests);
    }

    public function testFailuresAreRecordedThrottledAndKeepTheLastKnownRelease(): void
    {
        $checker = $this->checker();
        $checker->check();

        $this->http->answer = new HttpTransportException("timed\nout");
        $this->clock->advance(21_600);
        self::assertTrue($checker->checkIfDue());
        self::assertSame('timed out', $checker->state()['last_error']);
        self::assertSame('1.10.0', $checker->notice()['version'] ?? null);

        $this->clock->advance(3_600);
        self::assertFalse($checker->checkIfDue(), 'A failure is not retried every hour.');

        $this->http->answer = FakeHttpClient::release('1.10.0');
        $checker->check();
        self::assertNull($checker->state()['last_error']);
    }

    public function testAnUnchangedListIsAskedForConditionally(): void
    {
        $checker = $this->checker();
        $list = FakeHttpClient::release('1.10.0');
        $this->http->answer = new HttpResponse(200, $list->body, ['etag' => 'W/"abc"']);
        $checker->check();
        self::assertArrayNotHasKey('If-None-Match', $this->http->requests[0]['headers']);

        $this->http->answer = new HttpResponse(304, '');
        $this->clock->advance(60);
        $checker->check();
        self::assertSame('W/"abc"', $this->http->requests[1]['headers']['If-None-Match']);
        self::assertSame('1.10.0', $checker->notice()['version'] ?? null);
        self::assertSame(900_000, $checker->state()['zip_size']);
        self::assertNull($checker->state()['last_error']);
        self::assertSame('2023-11-14 22:14:20', $checker->state()['checked_at']);
        self::assertTrue($checker->isCurrent());

        // The next full answer replaces the validator, or drops it.
        $this->http->answer = FakeHttpClient::release('1.11.0');
        $checker->check();
        self::assertSame('1.11.0', $checker->notice()['version'] ?? null);
        self::assertNull($checker->state()['etag']);
    }

    public function testAnETagIsNotUsedForAnotherRepositoryOrVersion(): void
    {
        $this->http->answer = new HttpResponse(200, '[]', ['etag' => '"abc"']);
        $this->checker()->check();

        $this->checker(['UPDATE_REPO' => 'someone/fork'])->check();
        self::assertArrayNotHasKey('If-None-Match', $this->http->requests[1]['headers']);

        $this->checker([], '1.9.1')->check();
        self::assertArrayNotHasKey('If-None-Match', $this->http->requests[2]['headers']);
        $this->checker([], '1.9.1')->check();
        self::assertSame('"abc"', $this->http->requests[3]['headers']['If-None-Match'] ?? null);
    }

    public function testABadAnswerOrAStrangeETagIsNotRemembered(): void
    {
        $checker = $this->checker();
        $this->http->answer = new HttpResponse(200, '<html>', ['etag' => '"broken"']);
        $checker->check();
        self::assertNull($checker->state()['etag']);

        $this->http->answer = new HttpResponse(200, '[]', ['etag' => "\"a\"\r\nX-Evil: 1"]);
        $checker->check();
        self::assertNull($checker->state()['etag']);

        // "Not modified" without having asked for it means nothing.
        $this->http->answer = new HttpResponse(304, '');
        $checker->check();
        self::assertNotNull($checker->state()['last_error']);
        self::assertFalse($checker->isCurrent());
    }

    public function testTheReportHasOneItemPerLine(): void
    {
        $checker = $this->checker();
        $checker->check();

        $base = 'https://github.com/joel-marks/openSendForm/releases';
        self::assertSame(
            "Installed: 1.9.0\n"
            . "Latest:    1.10.0\n"
            . "An update is available.\n"
            . "Download:  {$base}/download/v1.10.0/osf-php-v1.10.0.zip\n"
            . "Notes:     {$base}/tag/v1.10.0\n",
            $checker->report()
        );

        $this->http->answer = FakeHttpClient::release('1.9.0');
        $checker->check();
        self::assertSame("Installed: 1.9.0\nLatest:    1.9.0\nNo newer release found.\n", $checker->report());
    }

    /**
     * @dataProvider badAnswers
     */
    public function testAnUnusableAnswerIsAnErrorNotARelease(HttpResponse $answer): void
    {
        $this->http->answer = $answer;
        $checker = $this->checker();
        $checker->check();

        self::assertNotNull($checker->state()['last_error']);
        self::assertNull($checker->notice());
    }

    /**
     * @return array<string, array{HttpResponse}>
     */
    public static function badAnswers(): array
    {
        return [
            'no such repo'    => [new HttpResponse(404, '{"message":"Not Found"}')],
            'rate limited'    => [new HttpResponse(403, '{}')],
            'not json'        => [new HttpResponse(200, '<html>')],
            'not a list'      => [new HttpResponse(200, '{"tag_name":"v2.0.0"}')],
        ];
    }

    public function testUnusableEntriesAreSkippedAndTheHighestVersionWins(): void
    {
        $this->http->answer = FakeHttpClient::releases([
            ['tag_name' => ['x']],
            ['tag_name' => 'nightly'],
            FakeHttpClient::entry('1.9.1'),
            FakeHttpClient::entry('1.10.0'),
            FakeHttpClient::entry('3.0.0', ['draft' => true]),
        ]);
        $checker = $this->checker();
        $checker->check();

        self::assertNull($checker->state()['last_error']);
        self::assertSame('1.10.0', $checker->state()['latest_version']);
        self::assertSame(900_000, $checker->state()['zip_size']);
    }

    public function testNothingReleasedYetIsNotAnError(): void
    {
        $this->http->answer = FakeHttpClient::releases([]);
        $checker = $this->checker();
        $checker->check();

        self::assertNull($checker->state()['last_error']);
        self::assertNull($checker->notice());
    }

    public function testAnOrdinaryReleaseDoesNotHideAnEarlierSecurityRelease(): void
    {
        $this->http->answer = FakeHttpClient::releases([
            FakeHttpClient::entry('1.11.0'),
            FakeHttpClient::entry('1.10.0', ['name' => 'v1.10.0 - Security release']),
        ]);
        $checker = $this->checker();
        $checker->check();

        self::assertSame('1.11.0', $checker->notice()['version'] ?? null);
        self::assertTrue($checker->notice()['security'] ?? null);
        $checker->dismiss('1.11.0');
        self::assertNotNull($checker->notice());
    }

    public function testASecurityReleaseThatIsAlreadyInstalledDoesNotCount(): void
    {
        $this->http->answer = FakeHttpClient::releases([
            FakeHttpClient::entry('1.10.0'),
            FakeHttpClient::entry('1.9.0', ['name' => 'Security release']),
            FakeHttpClient::entry('2.0.0-rc1', ['name' => 'Security preview', 'prerelease' => true]),
        ]);
        $checker = $this->checker();
        $checker->check();

        self::assertFalse($checker->notice()['security'] ?? null);
        $checker->dismiss('1.10.0');
        self::assertNull($checker->notice());
    }

    public function testLinksThatAreNotGithubsAreDropped(): void
    {
        $this->http->answer = FakeHttpClient::release('1.10.0', [
            'html_url' => 'javascript:alert(1)',
            'assets'   => [[
                'name'                 => 'osf-php-v1.10.0.zip',
                'browser_download_url' => 'https://github.com.evil.test/x.zip',
            ]],
        ]);
        $checker = $this->checker();
        $checker->check();

        self::assertNull($checker->notice()['release_url'] ?? null);
        self::assertNull($checker->notice()['zip_url'] ?? null);
        self::assertSame('1.10.0', $checker->notice()['version'] ?? null);
    }

    public function testACorruptCacheCountsAsNeverChecked(): void
    {
        file_put_contents($this->dir . '/update-check.json', '{"latest_version":');

        self::assertNull($this->checker()->notice());
        self::assertTrue($this->checker()->checkIfDue());
        self::assertNotNull($this->checker()->notice());
    }

    public function testNothingIsFetchedWhenTheResultCannotBeStored(): void
    {
        $checker = new UpdateChecker(
            $this->http,
            Config::fromValues([]),
            $this->clock,
            $this->dir . '/missing/update-check.json',
            self::INSTALLED
        );

        self::assertFalse($checker->checkIfDue());
        self::assertSame([], $this->http->requests);
    }

    /**
     * @param array<string, string> $config
     */
    private function checker(array $config = [], string $installed = self::INSTALLED): UpdateChecker
    {
        return new UpdateChecker(
            $this->http,
            Config::fromValues($config),
            $this->clock,
            $this->dir . '/update-check.json',
            $installed
        );
    }
}
