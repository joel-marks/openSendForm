<?php

declare(strict_types=1);

namespace OpenSendForm\Update;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * MANIFEST.json: the version of a release and the SHA-256 of every file in it.
 *
 * {"version": "1.2.3", "files": {"bin/osf": "<sha256>", ...}}
 *
 * Paths are relative to the osf-php/ folder. The manifest does not list itself
 * or MANIFEST.json.sig, the base64 ed25519 signature over its exact bytes, so
 * one signature vouches for every file. The release build loads this class
 * directly, without an autoloader: keep it free of other app classes.
 */
final class ReleaseManifest
{
    public const FILE = 'MANIFEST.json';
    public const SIGNATURE_FILE = 'MANIFEST.json.sig';

    /**
     * @param array<string, string> $files Relative path => sha256.
     */
    private function __construct(
        public readonly string $version,
        public readonly array $files
    ) {
    }

    /**
     * Describe the files under a folder, as the JSON to write to MANIFEST.json.
     */
    public static function describe(string $root, string $version): string
    {
        $files = [];
        foreach (self::filesUnder($root) as $path) {
            $files[$path] = (string) hash_file('sha256', $root . '/' . $path);
        }

        return json_encode(
            ['version' => $version, 'files' => $files],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
    }

    /**
     * @throws RuntimeException when the JSON is not a usable manifest.
     */
    public static function parse(string $json): self
    {
        $data = json_decode($json, true);
        $version = is_array($data) ? ($data['version'] ?? null) : null;
        $files = is_array($data) ? ($data['files'] ?? null) : null;

        if (!is_string($version) || !self::isVersion($version) || !is_array($files) || $files === []) {
            throw new RuntimeException('MANIFEST.json is not a valid release manifest.');
        }
        foreach ($files as $path => $hash) {
            if (!is_string($path) || !self::isSafePath($path)
                || !is_string($hash) || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1) {
                throw new RuntimeException('MANIFEST.json has an invalid entry.');
            }
        }

        return new self($version, $files);
    }

    /**
     * Compare a folder with this manifest.
     *
     * @return list<string> One line per difference; empty when it matches.
     */
    public function differences(string $root): array
    {
        $problems = [];
        foreach ($this->files as $path => $hash) {
            $file = $root . '/' . $path;
            if (is_link($file) || !is_file($file)) {
                $problems[] = "missing file: {$path}";
            } elseif (!hash_equals($hash, (string) hash_file('sha256', $file))) {
                $problems[] = "changed file: {$path}";
            }
        }
        foreach (self::filesUnder($root) as $path) {
            if (!isset($this->files[$path])) {
                $problems[] = "extra file: {$path}";
            }
        }

        return $problems;
    }

    /**
     * The first path segments of every listed file, without var/, which holds
     * the installation's own data and is never replaced.
     *
     * @return list<string>
     */
    public function codeEntries(): array
    {
        $entries = [self::FILE => true, self::SIGNATURE_FILE => true];
        foreach (array_keys($this->files) as $path) {
            $entries[explode('/', $path, 2)[0]] = true;
        }
        unset($entries['var']);

        return array_map('strval', array_keys($entries));
    }

    public static function isVersion(string $version): bool
    {
        return preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/D', $version) === 1;
    }

    /**
     * Whether a path is plain and relative: no traversal, no absolute path, no
     * drive letter, stream wrapper, backslash or control character.
     */
    public static function isSafePath(string $path): bool
    {
        if ($path === '' || preg_match('/[\x00-\x1F\x7F\\\\:]/', $path) === 1) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string> Sorted relative paths, without the manifest itself.
     */
    private static function filesUnder(string $root): array
    {
        $paths = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            $path = substr((string) $file, strlen($root) + 1);
            if ($path !== self::FILE && $path !== self::SIGNATURE_FILE) {
                $paths[] = $path;
            }
        }
        sort($paths);

        return $paths;
    }
}
