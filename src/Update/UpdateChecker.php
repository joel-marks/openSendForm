<?php

declare(strict_types=1);

namespace OpenSendForm\Update;

use OpenSendForm\Clock\Clock;
use OpenSendForm\Config;
use OpenSendForm\Monitor\HttpClient;
use OpenSendForm\Text;
use OpenSendForm\Version;
use RuntimeException;
use Throwable;

/**
 * Asks GitHub whether a newer openSendForm release exists and remembers the
 * answer in var/update-check.json.
 *
 * It only ever tells an administrator about a release; it downloads and
 * installs nothing. The request carries no data about this installation beyond
 * the User-Agent (name and version) and, inevitably, the server's IP address.
 *
 * Failures never surface as errors: they are recorded as last_error, shown on
 * the Updates page only, and leave the last known release in place.
 */
final class UpdateChecker
{
    /** How often the cron job checks. */
    public const INTERVAL_SECONDS = 6 * 3600;

    /** How old a result the Updates and Upgrade pages accept. */
    public const PAGE_MAX_AGE_SECONDS = 300;

    public const TIMEOUT_SECONDS = 5;

    private const EMPTY_STATE = [
        'latest_version'    => null,
        'release_url'       => null,
        'zip_url'           => null,
        'zip_size'          => null,
        'security_versions' => [],
        'security'          => false,
        'checked_at'        => null,
        'last_error'        => null,
        'dismissed_version' => null,
        'etag'              => null,
        'etag_for'          => null,
    ];

    public function __construct(
        private HttpClient $http,
        private Config $config,
        private Clock $clock,
        private string $cachePath,
        private string $installed = Version::STRING
    ) {
    }

    public function enabled(): bool
    {
        return $this->config->updateCheckEnabled();
    }

    /**
     * Check unless one was attempted in the last $maxAge seconds, failures
     * included: by default the cron job's interval. Never throws. Returns
     * whether a check was attempted.
     */
    public function checkIfDue(int $maxAge = self::INTERVAL_SECONDS): bool
    {
        return !$this->attemptedWithin($maxAge) && $this->check();
    }

    /**
     * Whether state() is GitHub's answer from the last few minutes. Without
     * that, a page must not say that nothing newer exists.
     */
    public function isCurrent(): bool
    {
        return $this->enabled()
            && $this->state()['last_error'] === null
            && $this->attemptedWithin(self::PAGE_MAX_AGE_SECONDS);
    }

    private function attemptedWithin(int $seconds): bool
    {
        $checkedAt = $this->state()['checked_at'];
        $last = $checkedAt === null ? false : strtotime($checkedAt . ' UTC');
        $elapsed = $this->clock->now() - (int) $last;

        // Negative means the clock was changed; do not wait for it.
        return $last !== false && $elapsed >= 0 && $elapsed < $seconds;
    }

    /**
     * Check now, whatever the last attempt's age. Never throws; the outcome is
     * in state(). Returns false when nothing was fetched because checks are off
     * or the result could not be stored.
     */
    public function check(): bool
    {
        if (!$this->enabled()) {
            return false;
        }

        $attempt = ['checked_at' => gmdate('Y-m-d H:i:s', $this->clock->now())];

        // Record the attempt BEFORE fetching: if the cache cannot be written the
        // interval could not be honoured, so do not contact GitHub at all.
        if (!$this->save($attempt)) {
            return false;
        }

        try {
            $result = $this->fetch() + ['last_error' => null];
        } catch (Throwable $e) {
            $result = ['last_error' => $this->oneLine($e->getMessage())];
        }

        $this->save($attempt + $result);

        return true;
    }

    /**
     * Everything known so far. "security" means that at least one release newer
     * than the installed one, not necessarily the latest, is a security release.
     *
     * @return array{latest_version:?string, release_url:?string, zip_url:?string, zip_size:?int,
     *               security_versions:list<string>, security:bool, checked_at:?string, last_error:?string, dismissed_version:?string,
     *               etag:?string, etag_for:?string}
     */
    public function state(): array
    {
        $raw = is_file($this->cachePath) ? @file_get_contents($this->cachePath) : false;
        $data = $raw === false ? null : json_decode($raw, true);

        $state = self::EMPTY_STATE;
        foreach (is_array($data) ? $data : [] as $key => $value) {
            if ($key === 'security_versions') {
                $state[$key] = array_values(array_filter(is_array($value) ? $value : [], 'is_string'));
            } elseif ($key === 'zip_size') {
                $state[$key] = is_int($value) && $value > 0 ? $value : null;
            } elseif (array_key_exists($key, $state) && is_string($value)) {
                $state[$key] = $value;
            }
        }
        foreach ($state['security_versions'] as $version) {
            $state['security'] = $state['security'] || version_compare($version, $this->installed, '>');
        }

        return $state;
    }

    public function updateAvailable(): bool
    {
        $latest = $this->state()['latest_version'];

        return $latest !== null && version_compare($latest, $this->installed, '>');
    }

    /**
     * What the last check found, as "bin/osf update:check" prints it.
     */
    public function report(): string
    {
        $state = $this->state();
        $lines = [
            'Installed: ' . $this->installed,
            'Latest:    ' . ($state['latest_version'] ?? 'not known'),
        ];
        if ($this->updateAvailable()) {
            $lines[] = ($state['security'] ? 'A SECURITY update' : 'An update') . ' is available.';
            if ($state['zip_url'] !== null) {
                $lines[] = 'Download:  ' . $state['zip_url'];
            }
            if ($state['release_url'] !== null) {
                $lines[] = 'Notes:     ' . $state['release_url'];
            }
        } else {
            $lines[] = 'No newer release found.';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * The colour of the dot in the account menu: 'danger' when any newer release
     * is a security release, 'warning' for other updates, null for no dot. Unlike
     * the banner it cannot be dismissed.
     */
    public function tone(): ?string
    {
        if (!$this->enabled() || !$this->updateAvailable()) {
            return null;
        }

        return $this->state()['security'] ? 'danger' : 'warning';
    }

    /**
     * What the dashboard banner shows, or null for no banner: nothing newer,
     * checks turned off, or this version dismissed. A security release is
     * always shown.
     *
     * @return array{version:string, installed:string, zip_url:?string, release_url:?string, security:bool}|null
     */
    public function notice(): ?array
    {
        $state = $this->state();
        if (!$this->enabled() || !$this->updateAvailable()) {
            return null;
        }
        if (!$state['security'] && $state['dismissed_version'] === $state['latest_version']) {
            return null;
        }

        return [
            'version'     => (string) $state['latest_version'],
            'installed'   => $this->installed,
            'zip_url'     => $state['zip_url'],
            'release_url' => $state['release_url'],
            'security'    => $state['security'],
        ];
    }

    /**
     * Hide the banner for one version. Ignored unless that is the release
     * currently on offer (a stale page must not dismiss a newer one) and it is
     * not a security release.
     */
    public function dismiss(string $version): void
    {
        $state = $this->state();
        if (!$state['security'] && $state['latest_version'] === $version) {
            $this->save(['dismissed_version' => $version]);
        }
    }

    /**
     * @throws Throwable on any transport or format problem.
     *
     * @return array<string, mixed> State changes; empty when nothing changed.
     */
    private function fetch(): array
    {
        $repo = $this->config->updateRepo();
        if (preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D', $repo) !== 1) {
            throw new RuntimeException('UPDATE_REPO must look like owner/name.');
        }

        // The whole list, not just the latest: an ordinary release must not hide
        // a security release published before it.
        $url = 'https://api.github.com/repos/' . $repo . '/releases?per_page=100';
        $headers = [
            'User-Agent' => 'openSendForm/' . $this->installed,
            'Accept'     => 'application/vnd.github+json',
        ];

        // "Not modified" is only useful when this version stored the answer, for
        // this repository: another version may have kept different details of it.
        $etagFor = $this->installed . ' ' . $url;
        $state = $this->state();
        $conditional = $state['etag'] !== null && $state['etag_for'] === $etagFor;
        if ($conditional) {
            $headers['If-None-Match'] = $state['etag'];
        }

        $response = $this->http->get($url, $headers);
        if ($conditional && $response->status === 304) {
            return [];
        }
        if (!$response->isOk()) {
            throw new RuntimeException('GitHub answered with HTTP status ' . $response->status . '.');
        }

        $releases = $response->json();
        if ($releases === null || !array_is_list($releases)) {
            throw new RuntimeException('GitHub sent an answer that is not a list of releases.');
        }

        $etag = $response->headers['etag'] ?? null;
        $validator = [
            // It is sent back as a header, so accept only what an ETag may contain.
            'etag'     => $etag !== null && preg_match('~^(W/)?"[\x21\x23-\x7E]*"$~D', $etag) === 1 ? $etag : null,
            'etag_for' => $etagFor,
        ];

        $latest = null;
        $latestVersion = null;
        $security = [];
        foreach ($releases as $release) {
            // Pre-releases, drafts and tags that are not a version do not count.
            if (!is_array($release) || ($release['prerelease'] ?? false) === true || ($release['draft'] ?? false) === true
                || !is_string($release['tag_name'] ?? null)
                || preg_match('/^v?(\d+\.\d+\.\d+)$/D', $release['tag_name'], $m) !== 1) {
                continue;
            }
            if ($latestVersion === null || version_compare($m[1], $latestVersion, '>')) {
                [$latest, $latestVersion] = [$release, $m[1]];
            }
            if (is_string($release['name'] ?? null) && stripos($release['name'], 'security') !== false) {
                $security[] = $m[1];
            }
        }
        if ($latest === null) {
            return $validator;
        }

        $zipUrl = null;
        $zipSize = null;
        foreach (is_array($latest['assets'] ?? null) ? $latest['assets'] : [] as $asset) {
            if (is_array($asset) && ($asset['name'] ?? null) === 'osf-php-v' . $latestVersion . '.zip') {
                $zipUrl = $this->githubUrl($asset['browser_download_url'] ?? null);
                $zipSize = $asset['size'] ?? null;
            }
        }

        return [
            'latest_version'    => $latestVersion,
            'release_url'       => $this->githubUrl($latest['html_url'] ?? null),
            'zip_url'           => $zipUrl,
            'zip_size'          => $zipSize,
            'security_versions' => $security,
        ] + $validator;
    }

    /**
     * These URLs become links in the admin panel, so accept only GitHub's own.
     */
    private function githubUrl(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://github.com/') ? $url : null;
    }

    private function oneLine(string $message): string
    {
        return Text::limit(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message)), 300);
    }

    /**
     * Merge changes over the file as it is now (someone may have dismissed the
     * banner during a fetch) and replace it atomically.
     *
     * @param array<string, mixed> $changes
     */
    private function save(array $changes): bool
    {
        $json = json_encode(
            array_merge($this->state(), $changes),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        $tmp = $this->cachePath . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if ($json === false || @file_put_contents($tmp, $json . "\n") === false) {
            @unlink($tmp);

            return false;
        }
        if (!@rename($tmp, $this->cachePath)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }
}
