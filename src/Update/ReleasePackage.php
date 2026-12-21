<?php

declare(strict_types=1);

namespace OpenSendForm\Update;

use OpenSendForm\Version;
use RuntimeException;
use ZipArchive;

/**
 * Checks an uploaded release zip and unpacks it into a staging folder.
 *
 * Nothing in the zip is trusted until the signature over MANIFEST.json has been
 * verified, and nothing is written to disk before that. Every entry name is
 * checked, the zip must hold exactly the files the manifest lists, and each file
 * is hashed as it is written.
 */
final class ReleasePackage
{
    public const FOLDER = 'osf-php';

    /** Far above any real release; a guard against zip bombs. */
    private const MAX_ENTRIES = 20000;
    private const MAX_FILE_BYTES = 50 * 1024 * 1024;
    private const MAX_TOTAL_BYTES = 250 * 1024 * 1024;

    private const NOT_A_RELEASE = 'This file is not an openSendForm release. '
        . 'Download the zip again from the releases page and upload it without changing it.';

    /**
     * @param array<int, string> $trustedKeys
     */
    public function __construct(
        private array $trustedKeys = ReleaseKeys::TRUSTED,
        private string $installed = Version::STRING
    ) {
    }

    /**
     * Validate the zip and unpack it, giving $destination/osf-php/.
     *
     * @throws UpgradeException with a plain-language reason.
     */
    public function unpack(string $zipPath, string $destination): ReleaseManifest
    {
        if (!class_exists(ZipArchive::class)) {
            throw new UpgradeException('PHP cannot open zip files here. Turn on the "zip" PHP extension in cPanel first.');
        }

        $zip = new ZipArchive();
        if (!is_file($zipPath) || $zip->open($zipPath) !== true) {
            throw new UpgradeException('This file could not be opened as a zip. Download it again and upload the .zip file itself.');
        }

        try {
            $this->refuseSourceArchive($zip);
            $entries = $this->entries($zip);
            $manifest = $this->signedManifest($zip, $entries);
            $this->checkContents($entries, $manifest);
            $this->checkVersion($manifest->version);
            $this->extract($zip, $entries, $manifest, $destination . '/' . self::FOLDER);
        } finally {
            $zip->close();
        }

        $this->checkRelease($destination . '/' . self::FOLDER, $manifest);

        return $manifest;
    }

    /**
     * GitHub offers a "Source code (zip)" beside every release, and it is an easy
     * one to pick by mistake: the repository in a <repo>-<version>/ folder, with
     * no vendor/ and no manifest.
     */
    private function refuseSourceArchive(ZipArchive $zip): void
    {
        $folder = null;
        for ($i = 0; $i < min($zip->numFiles, self::MAX_ENTRIES); $i++) {
            $parts = explode('/', (string) $zip->getNameIndex($i), 3);
            $folder ??= $parts[0];
            if ($parts[0] !== $folder || $folder === self::FOLDER
                || in_array($parts[1] ?? '', ['vendor', ReleaseManifest::FILE], true)) {
                return;
            }
        }
        if ($folder === null || $zip->locateName($folder . '/src/Version.php') === false) {
            return;
        }

        // Name the file to get instead, unless that would be no upgrade either.
        $version = preg_match('/-v?(\d+\.\d+\.\d+)$/D', $folder, $m) === 1
            && version_compare($m[1], $this->installed, '>') ? $m[1] : 'X.Y.Z';

        throw new UpgradeException(
            "This is GitHub's 'Source code' download, not the release. Download osf-php-v{$version}.zip instead."
        );
    }

    /**
     * Every file in the zip, after checking each entry's name and type.
     *
     * @return array<string, int> Path inside osf-php/ => index in the zip.
     */
    private function entries(ZipArchive $zip): array
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new UpgradeException(self::NOT_A_RELEASE);
        }

        $files = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = $stat === false ? '' : (string) $stat['name'];
            $isDirectory = str_ends_with($name, '/');
            $path = $isDirectory ? substr($name, 0, -1) : $name;

            if (!ReleaseManifest::isSafePath($path)) {
                throw new UpgradeException('This zip contains an unsafe file path, so it was refused. ' . self::NOT_A_RELEASE);
            }

            $system = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($i, $system, $attributes) && $system === ZipArchive::OPSYS_UNIX) {
                // 0 means the zip tool recorded no type.
                $type = ($attributes >> 16) & 0170000;
                if ($type !== 0 && $type !== ($isDirectory ? 0040000 : 0100000)) {
                    throw new UpgradeException('This zip contains a link or special file, so it was refused. ' . self::NOT_A_RELEASE);
                }
            }

            if ($path !== self::FOLDER && !str_starts_with($path, self::FOLDER . '/')) {
                throw new UpgradeException(self::NOT_A_RELEASE);
            }
            if ($isDirectory) {
                continue;
            }

            $relative = substr($path, strlen(self::FOLDER) + 1);
            $size = (int) ($stat['size'] ?? 0);
            $total += $size;
            if ($relative === '' || isset($files[$relative])
                || $size > self::MAX_FILE_BYTES || $total > self::MAX_TOTAL_BYTES) {
                throw new UpgradeException(self::NOT_A_RELEASE);
            }
            $files[$relative] = $i;
        }

        if (!isset($files['src/Version.php'])) {
            throw new UpgradeException(self::NOT_A_RELEASE);
        }

        return $files;
    }

    /**
     * @param array<string, int> $entries
     */
    private function signedManifest(ZipArchive $zip, array $entries): ReleaseManifest
    {
        $manifest = isset($entries[ReleaseManifest::FILE])
            ? $zip->getFromIndex($entries[ReleaseManifest::FILE])
            : false;
        $signature = isset($entries[ReleaseManifest::SIGNATURE_FILE])
            ? $zip->getFromIndex($entries[ReleaseManifest::SIGNATURE_FILE])
            : false;

        if ($manifest === false || $signature === false) {
            throw new UpgradeException(
                'This zip is not signed, so it cannot be installed from here. '
                . 'Only releases from the official releases page can be used.'
            );
        }

        try {
            if (!(new SignatureVerifier($this->trustedKeys))->verify($manifest, $signature)) {
                throw new UpgradeException(
                    'The signature on this zip is not from openSendForm, so it was refused. '
                    . 'Download the zip again from the official releases page.'
                );
            }

            return ReleaseManifest::parse($manifest);
        } catch (UpgradeException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new UpgradeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * The zip must hold the manifest's files, no fewer and no more.
     *
     * @param array<string, int> $entries
     */
    private function checkContents(array $entries, ReleaseManifest $manifest): void
    {
        unset($entries[ReleaseManifest::FILE], $entries[ReleaseManifest::SIGNATURE_FILE]);

        if (array_diff_key($entries, $manifest->files) !== []) {
            throw new UpgradeException(
                'This zip contains files that are not part of the release, so it was refused. '
                . 'Download it again and upload it without changing it.'
            );
        }
        if (array_diff_key($manifest->files, $entries) !== []) {
            throw new UpgradeException('This zip is incomplete. Download it again and upload it without changing it.');
        }
    }

    private function checkVersion(string $version): void
    {
        if (version_compare($version, $this->installed, '==')) {
            throw new UpgradeException("Version {$version} is already installed.");
        }
        if (version_compare($version, $this->installed, '<')) {
            throw new UpgradeException(
                "This zip is version {$version}, which is older than the installed version {$this->installed}. "
                . 'Going back to an older version this way is not supported.'
            );
        }
    }

    /**
     * @param array<string, int> $entries
     */
    private function extract(ZipArchive $zip, array $entries, ReleaseManifest $manifest, string $root): void
    {
        foreach ($entries as $path => $index) {
            $target = $root . '/' . $path;
            $directory = dirname($target);
            if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new UpgradeException('Could not unpack the zip: the var folder is not writable, or the disk is full.');
            }

            $contents = $zip->getFromIndex($index);
            $expected = $manifest->files[$path] ?? null;
            if ($contents === false || ($expected !== null && !hash_equals($expected, hash('sha256', $contents)))) {
                throw new UpgradeException(
                    'A file in this zip is damaged or has been changed, so it was refused. Download the zip again.'
                );
            }
            if (@file_put_contents($target, $contents) !== strlen($contents)) {
                throw new UpgradeException('Could not unpack the zip: the var folder is not writable, or the disk is full.');
            }
            // The modes a release ships with, whatever this host's umask is.
            @chmod($target, $path === 'bin/osf' ? 0755 : 0644);
        }

        $directories = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($directories as $item) {
            if ($item->isDir()) {
                @chmod((string) $item, 0755);
            }
        }
        @chmod($root, 0755);
    }

    /**
     * The code must be the version it was signed as, and able to run here.
     */
    private function checkRelease(string $root, ReleaseManifest $manifest): void
    {
        if (self::codeVersion($root) !== $manifest->version) {
            throw new UpgradeException(self::NOT_A_RELEASE);
        }

        $composer = json_decode((string) @file_get_contents($root . '/composer.json'), true);
        $php = is_array($composer) ? ($composer['require']['php'] ?? null) : null;
        if (is_string($php) && preg_match('/^>=\s*(\d+(?:\.\d+)*)$/D', $php, $m) === 1
            && version_compare(PHP_VERSION, $m[1], '<')) {
            throw new UpgradeException(
                "Version {$manifest->version} needs PHP {$m[1]} or newer, and this site runs PHP " . PHP_VERSION . '. '
                . 'Change it in cPanel under "MultiPHP Manager" or "Select PHP Version", then try again.'
            );
        }
    }

    /**
     * The version of the code in a folder, read without running any of it.
     */
    public static function codeVersion(string $root): ?string
    {
        $source = @file_get_contents($root . '/src/Version.php');

        return $source !== false && preg_match("/const\s+STRING\s*=\s*'([^']+)'/", $source, $m) === 1 ? $m[1] : null;
    }
}
