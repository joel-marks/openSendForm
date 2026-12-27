<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Support;

use OpenSendForm\Auth\AdminRepository;
use OpenSendForm\Auth\PasswordHasher;
use OpenSendForm\Auth\RecoveryCodes;
use OpenSendForm\Config;
use OpenSendForm\Install\Paths;
use OpenSendForm\Storage\Database;
use OpenSendForm\Storage\MigrationRunner;
use OpenSendForm\Update\ReleaseManifest;
use OpenSendForm\Update\Upgrader;
use ZipArchive;

/**
 * A throwaway installation (small stand-in code, a real SQLite database) and
 * signed release zips to upgrade it with. Signed with a key made for the test.
 */
final class ReleaseFixture
{
    public const PASSWORD = 'correct-horse-battery-staple';

    public readonly string $base;
    public readonly string $app;
    public readonly string $dbPath;
    public readonly string $publicKey;
    public readonly Paths $paths;
    public readonly FixedClock $clock;
    private string $secretKey;

    /**
     * @param array<string, string|null> $changes See releaseFiles().
     * @param string|null                $sql     The database, instead of a new one.
     */
    public function __construct(public readonly string $installed = '1.0.0', array $changes = [], ?string $sql = null)
    {
        $this->base = sys_get_temp_dir() . '/osf_upgrade_' . bin2hex(random_bytes(6));
        $this->app = $this->base . '/app';
        $this->dbPath = $this->app . '/var/data/osf.sqlite';
        $pair = sodium_crypto_sign_keypair();
        $this->publicKey = base64_encode(sodium_crypto_sign_publickey($pair));
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->clock = new FixedClock();

        self::write($this->app, self::releaseFiles($installed, $changes));
        mkdir($this->app . '/var/data', 0775, true);
        file_put_contents(
            $this->app . '/var/config.php',
            '<?php return ' . var_export($this->configValues(), true) . ';'
        );
        touch($this->app . '/var/install.lock');
        $this->paths = Paths::underBase($this->app);

        $db = $this->database();
        if ($sql !== null) {
            $db->pdo()->exec($sql);

            return;
        }
        (new MigrationRunner($db, $this->app . '/migrations'))->migrate();
        $hasher = new PasswordHasher(PASSWORD_BCRYPT);
        (new AdminRepository($db, $hasher, new RecoveryCodes($hasher)))
            ->createAdmin('boss@example.com', 'The Boss', self::PASSWORD);
    }

    /**
     * The files of a small release, keyed by path inside osf-php/.
     *
     * @param array<string, string|null> $changes Files to add, replace or (null) leave out.
     *
     * @return array<string, string>
     */
    public static function releaseFiles(string $version, array $changes = []): array
    {
        $files = [
            'bin/osf'              => "#!/usr/bin/env php\n",
            'public/index.php'     => "<?php // {$version}\n",
            'public/.htaccess'     => "# rules {$version}\n",
            'public/assets/a.css'  => "/* {$version} */\n",
            'src/Version.php'      => "<?php final class Version { public const STRING = '{$version}'; }\n",
            'src/Deep/Thing.php'   => "<?php // {$version}\n",
            'templates/page.php'   => "page {$version}\n",
            'vendor/autoload.php'  => "<?php // {$version}\n",
            'composer.json'        => '{"require": {"php": ">=8.1"}}',
            'INSTALL.txt'          => $version,
            'var/.htaccess'        => "deny\n",
        ];
        foreach (glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [] as $file) {
            $files['migrations/' . basename($file)] = (string) file_get_contents($file);
        }

        return array_filter($changes + $files, static fn (?string $c): bool => $c !== null);
    }

    /**
     * Build a zip.
     *
     * @param array<string, string|null> $changes See releaseFiles().
     * @param \Closure(ZipArchive): void|null $tamper Runs after signing.
     */
    public function zip(
        string $version,
        array $changes = [],
        ?\Closure $tamper = null,
        bool $signed = true,
        ?string $secretKey = null
    ): string {
        $tree = $this->base . '/build-' . bin2hex(random_bytes(4));
        $files = self::releaseFiles($version, $changes);
        self::write($tree, $files);
        $files[ReleaseManifest::FILE] = ReleaseManifest::describe($tree, $version);
        if ($signed) {
            $files[ReleaseManifest::SIGNATURE_FILE] = base64_encode(
                sodium_crypto_sign_detached($files[ReleaseManifest::FILE], $secretKey ?? $this->secretKey)
            ) . "\n";
        }

        $path = $tree . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addEmptyDir('osf-php');
        foreach ($files as $name => $contents) {
            $zip->addFromString('osf-php/' . $name, $contents);
        }
        if ($tamper !== null) {
            $tamper($zip);
        }
        $zip->close();

        return $path;
    }

    /**
     * @param string                $running The version of the code "in memory".
     * @param array<string, string> $config
     */
    public function upgrader(?string $running = null, array $config = [], ?Database $db = null): Upgrader
    {
        return new Upgrader(
            $this->paths,
            $this->config($config),
            $db ?? $this->database(),
            $this->clock,
            $this->app,
            [$this->publicKey],
            $running ?? $this->installed
        );
    }

    /**
     * Run steps, as whichever version is in place, until the upgrade stops or
     * the given step is next.
     *
     * @return array<string, mixed>
     */
    public function run(?string $until = null): array
    {
        for ($i = 0; $i < 20; $i++) {
            $upgrader = $this->upgrader($this->liveVersion());
            $state = (array) $upgrader->state();
            if (!$upgrader->inProgress() || ($until !== null && Upgrader::nextStep($state) === $until)) {
                return $state;
            }
            $upgrader->step();
        }

        throw new \LogicException('The upgrade never finished.');
    }

    /**
     * @param array<string, string> $overrides
     */
    public function config(array $overrides = []): Config
    {
        return Config::fromValues($overrides + $this->configValues());
    }

    public function database(): Database
    {
        return Database::connect('sqlite:' . $this->dbPath);
    }

    public function liveVersion(): ?string
    {
        return \OpenSendForm\Update\ReleasePackage::codeVersion($this->app);
    }

    /**
     * Every file outside var/ with its contents, to compare before and after.
     *
     * @return array<string, string>
     */
    public function code(): array
    {
        $files = [];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->app, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($items as $item) {
            $path = substr((string) $item, strlen($this->app) + 1);
            if (!str_starts_with($path, 'var/')) {
                $files[$path] = (string) file_get_contents((string) $item);
            }
        }
        ksort($files);

        return $files;
    }

    public function destroy(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($this->base);
    }

    /**
     * @param array<string, string> $files
     */
    public static function write(string $root, array $files): void
    {
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname($root . '/' . $path))) {
                mkdir(dirname($root . '/' . $path), 0775, true);
            }
            file_put_contents($root . '/' . $path, $contents);
        }
    }

    /**
     * @return array<string, string>
     */
    private function configValues(): array
    {
        return ['APP_ENV' => 'dev', 'APP_SECRET' => 'upgrade-test', 'DB_DSN' => 'sqlite:' . $this->dbPath];
    }
}
