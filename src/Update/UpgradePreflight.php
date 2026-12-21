<?php

declare(strict_types=1);

namespace OpenSendForm\Update;

use OpenSendForm\Install\EnvironmentProbe;
use OpenSendForm\Install\Paths;
use OpenSendForm\Install\Requirements;

/**
 * Whether this host can run an upgrade, in the installer's pass/warn/fail rows.
 *
 * Everything about the host comes in through the constructor so tests can
 * describe any host; forThisHost() reads the real one.
 */
final class UpgradePreflight
{
    /** Used until the update check has reported the real size of the latest zip. */
    public const DEFAULT_ZIP_BYTES = 1_000_000;

    /**
     * Room for the rest of the form. Together with the largest zip that
     * bin/verify-release.php allows, this is PHP's default 2M upload limit.
     */
    public const HEADROOM_BYTES = 512 * 1024;

    /** Unpacked files, the old version beside the new, and room to work. */
    private const DISK_PER_ZIP_BYTE = 15;

    /**
     * @param array<string, string> $ini       file_uploads, upload_max_filesize, post_max_size.
     * @param float|null            $freeBytes Free disk space; null when the host won't say.
     * @param int                   $dbBytes   Size of the database file to back up.
     * @param bool                  $sameDisk  Whether var/ and the code share a disk.
     */
    public function __construct(
        private EnvironmentProbe $probe,
        private string $codeRoot,
        private string $varDir,
        private array $ini,
        private ?float $freeBytes,
        private int $zipBytes,
        private int $dbBytes = 0,
        private bool $sameDisk = true
    ) {
    }

    public static function forThisHost(
        EnvironmentProbe $probe,
        string $codeRoot,
        Paths $paths,
        string $dsn,
        ?int $zipBytes
    ): self {
        $free = function_exists('disk_free_space') ? @disk_free_space($paths->varDir) : false;
        $code = @stat($codeRoot);
        $var = @stat($paths->varDir);
        $db = str_starts_with($dsn, 'sqlite:') ? @filesize(substr($dsn, strlen('sqlite:'))) : false;

        return new self(
            $probe,
            $codeRoot,
            $paths->varDir,
            [
                'file_uploads'        => (string) ini_get('file_uploads'),
                'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
                'post_max_size'       => (string) ini_get('post_max_size'),
            ],
            $free === false ? null : $free,
            $zipBytes ?? self::DEFAULT_ZIP_BYTES,
            $db === false ? 0 : $db,
            $code === false || $var === false || $code['dev'] === $var['dev']
        );
    }

    /**
     * @param bool $forUpload False on the command line, where nothing is uploaded.
     *
     * @return list<array{key:string, label:string, status:string, remedy:string}>
     */
    public function checks(bool $forUpload = true): array
    {
        $checks = [
            $this->extension('zip', 'Zip support (ZipArchive)', 'open the release file'),
            // Never a blocker: the app ships a fallback written in plain PHP.
            self::row(
                'sodium',
                'Signature checking (' . ($this->probe->hasExtension('sodium') ? 'sodium' : 'using built-in fallback') . ')',
                true,
                ''
            ),
        ];
        if ($forUpload) {
            $checks[] = $this->uploadLimit('upload_max_filesize', 'Largest file upload');
            $checks[] = $this->uploadLimit('post_max_size', 'Largest form upload');
        }
        $checks[] = $this->disk();
        $checks[] = $this->writable();
        if (!$this->sameDisk) {
            $checks[] = self::row(
                'same_disk',
                'App and var folders on the same disk',
                false,
                'Your var folder is on a different disk from the app, so files cannot be moved into place safely. '
                    . 'Upgrade by hand instead: see "Upgrading by hand" in README.md.'
            );
        }

        return $checks;
    }

    public function blocked(bool $forUpload = true): bool
    {
        return in_array(Requirements::FAIL, array_column($this->checks($forUpload), 'status'), true);
    }

    /**
     * A php.ini size such as "8M" in bytes.
     */
    public static function bytes(string $size): int
    {
        $size = strtolower(trim($size));
        $factor = match (substr($size, -1)) {
            'g'     => 1024 ** 3,
            'm'     => 1024 ** 2,
            'k'     => 1024,
            default => 1,
        };

        return (int) ((float) $size * $factor);
    }

    /**
     * @return array{key:string, label:string, status:string, remedy:string}
     */
    private function extension(string $name, string $label, string $purpose): array
    {
        return self::row(
            $name,
            $label,
            $this->probe->hasExtension($name),
            "The \"{$name}\" PHP extension is needed to {$purpose}. In cPanel open \"Select PHP Version\", "
                . "then \"Extensions\", tick \"{$name}\" and reload this page. If you cannot see that, ask your host to turn it on."
        );
    }

    /**
     * @return array{key:string, label:string, status:string, remedy:string}
     */
    private function uploadLimit(string $setting, string $label): array
    {
        $value = $this->ini[$setting] ?? '';
        $limit = self::bytes($value);
        $needed = $this->zipBytes + self::HEADROOM_BYTES;
        $suggested = max(8, 2 * (int) ceil($needed / 1024 ** 2));

        if ($setting === 'upload_max_filesize'
            && !in_array(strtolower($this->ini['file_uploads'] ?? ''), ['1', 'on', 'yes', 'true'], true)) {
            return self::row($setting, $label, false, 'File uploads are turned off on this site. In cPanel open '
                . '"MultiPHP INI Editor", choose this site, turn on "file_uploads", save and reload this page.');
        }

        // Zero means no limit.
        return self::row(
            $setting,
            $label . ' (' . ($limit > 0 ? $value : 'no limit') . ', need ' . self::megabytes($needed) . ')',
            $limit <= 0 || $limit >= $needed,
            "The release file is too big for this site's upload limit. In cPanel open \"MultiPHP INI Editor\", "
                . "choose this site, set \"{$setting}\" to {$suggested}M, save and reload this page. "
                . 'It can take a few minutes to apply.'
        );
    }

    /**
     * @return array{key:string, label:string, status:string, remedy:string}
     */
    private function disk(): array
    {
        $needed = $this->zipBytes * self::DISK_PER_ZIP_BYTE + 2 * $this->dbBytes;
        $label = 'Free disk space (need ' . self::megabytes($needed) . ')';

        if ($this->freeBytes === null) {
            return [
                'key'    => 'disk',
                'label'  => $label,
                'status' => Requirements::WARN,
                'remedy' => 'Your host does not say how much space is free. Check "Disk Usage" in cPanel before you go on.',
            ];
        }

        return self::row(
            'disk',
            $label,
            $this->freeBytes >= $needed,
            'There is not enough free disk space to keep a copy of the current version. '
                . 'Delete files you no longer need in cPanel\'s File Manager, then reload this page.'
        );
    }

    /**
     * @return array{key:string, label:string, status:string, remedy:string}
     */
    private function writable(): array
    {
        $blocked = [];
        // Moving a folder needs write access to the folder itself as well.
        foreach (['', '/bin', '/migrations', '/public', '/src', '/templates', '/vendor'] as $dir) {
            if (($dir === '' || is_dir($this->codeRoot . $dir)) && !$this->probe->isWritable($this->codeRoot . $dir)) {
                $blocked[] = $dir === '' ? 'the main app folder' : '"' . substr($dir, 1) . '"';
            }
        }
        if (!$this->probe->isWritable($this->varDir)) {
            $blocked[] = '"var"';
        }

        return self::row(
            'writable',
            'App folder can be updated',
            $blocked === [],
            'openSendForm is not allowed to change ' . implode(', ', $blocked) . '. In cPanel\'s File Manager open the '
                . 'folder that contains "bin" and "public", set the permissions of these folders to 0755, then reload this page.'
        );
    }

    private static function megabytes(int $bytes): string
    {
        return number_format(ceil($bytes / 1024 ** 2 * 10) / 10, 1) . ' MB';
    }

    /**
     * @return array{key:string, label:string, status:string, remedy:string}
     */
    private static function row(string $key, string $label, bool $ok, string $remedy): array
    {
        return [
            'key'    => $key,
            'label'  => $label,
            'status' => $ok ? Requirements::PASS : Requirements::FAIL,
            'remedy' => $ok ? '' : $remedy,
        ];
    }
}
