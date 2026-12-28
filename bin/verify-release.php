#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * bin/verify-release.php — prove a built release zip is well-formed.
 *
 * Runs in the DEV CONTAINER / CI. Given a zip (first argument, or the default
 * dist/osf-php-v{VERSION}.zip), it extracts to a temp dir and asserts:
 *   - no excluded path leaked into the artefact,
 *   - every required path is present (front controller, embed script, the
 *     .htaccess set, autoloader, migrations, bin/osf, LICENSE, INSTALL.txt),
 *   - composer's autoloader actually resolves an app class (a real PHP smoke
 *     test run against the extracted vendor/),
 *   - the version embedded in the artefact matches src/Version.php and the zip
 *     file name.
 *   - MANIFEST.json lists exactly the files in the zip, with the right SHA-256
 *     and version, and MANIFEST.json.sig is a valid signature over it. An
 *     unsigned manifest is a failure with --require-signature.
 *   - when a <zip>.sig exists, that it is a valid signature by a key in
 *     src/Update/ReleaseKeys.php. With --require-signature a missing .sig is a
 *     failure too.
 *   - the zip is small enough to upload on a host with PHP's default 2M limit.
 * Any failure prints "FAIL: …" and the script exits non-zero.
 *
 * The exclusion list here is verify's own authoritative copy; it must match the
 * one in bin/build-release.php. A PHPUnit test compares the two so they cannot
 * silently drift.
 */

require_once __DIR__ . '/release_lib.php';
// Loaded directly: a fresh CI checkout has no vendor/ autoloader.
require_once dirname(__DIR__) . '/src/Update/ReleaseKeys.php';
require_once dirname(__DIR__) . '/src/Update/SignatureVerifier.php';
require_once dirname(__DIR__) . '/src/Update/ReleaseManifest.php';
// Without the sodium extension signatures are checked by paragonie/sodium_compat,
// from this checkout's vendor/ and never from the zip being checked.
if (!extension_loaded('sodium') && is_file(dirname(__DIR__) . '/vendor/autoload.php')) {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
}

/**
 * Paths (relative to the osf-php/ root) that must NOT appear in a release.
 * Kept identical to osf_build_exclusions() in bin/build-release.php.
 *
 * @return array<int, string>
 */
function osf_verify_exclusions(): array
{
    return [
        'tests',
        '_to-delete',
        '.github',
        '.claude',
        '.git',
        '.gitignore',
        '.gitattributes',
        '.phpunit.cache',
        'phpunit.xml',
        'CLAUDE.md',
        'CONTEXT.md',
        'HISTORY.md',
        'QUESTIONS.md',
        'package.json',
        'package-lock.json',
        'node_modules',
        'docs',
        'docs-internal',
        'bin/build-release.php',
        'bin/verify-release.php',
        'bin/release_lib.php',
        'bin/release-keygen.php',
        'bin/sign-release.php',
    ];
}

/**
 * Node tooling anywhere in the release, not only at the top: production has none.
 *
 * @return array<int, string> Problems, empty when all is well.
 */
function osf_verify_no_node_tooling(string $root): array
{
    $problems = [];
    $tree = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($tree as $path => $entry) {
        if (in_array($entry->getFilename(), ['node_modules', 'package.json'], true)) {
            $problems[] = 'Node tooling present: ' . substr((string) $path, strlen($root) + 1);
        }
    }

    return $problems;
}

/**
 * Files (relative to the osf-php/ root) that MUST be present in a release.
 * Glob-free exact paths, except migrations, which are checked separately as a
 * "at least one *.sql" rule.
 *
 * @return array<int, string>
 */
function osf_verify_required(): array
{
    return [
        'public/index.php',
        'public/embed/osf.js',
        'public/embed/confetti.js',
        'templates/embed/starter.js',
        'templates/embed/osf-integration.md',
        'public/.htaccess',
        'vendor/autoload.php',
        // Checks signatures on hosts without the sodium extension.
        'vendor/paragonie/sodium_compat/autoload.php',
        'bin/osf',
        'LICENSE',
        'INSTALL.txt',
        'src/Version.php',
        'src/Update/ReleaseKeys.php',
        'MANIFEST.json',
        // The deny .htaccess set.
        'src/.htaccess',
        'templates/.htaccess',
        'migrations/.htaccess',
        'bin/.htaccess',
        'var/.htaccess',
        'vendor/.htaccess',
    ];
}

/**
 * The Upgrade page asks for an upload limit of the zip's size plus 0.5 MB, and
 * PHP's default limit is 2M. A bigger zip would block upgrades on such hosts.
 * Before 0.5.1 the page asked for 1 MB on top, so installs that old need a zip
 * under 1 MB or a raised limit.
 */
const OSF_MAX_ZIP_BYTES = 1536 * 1024;

function osf_verify_size(string $zipPath): ?string
{
    $size = (int) filesize($zipPath);

    return $size <= OSF_MAX_ZIP_BYTES
        ? null
        : "the zip is {$size} bytes; over " . OSF_MAX_ZIP_BYTES . ' it cannot be uploaded on hosts with a 2M limit';
}

/**
 * Assert the unix mode stored for every entry in the zip matches the shared
 * release policy (osf_release_mode): dirs 0755, files 0644, bin/osf 0755. Reads
 * the archive's central-directory external attributes directly, so a permissive
 * local umask on extraction cannot mask a wrong stored mode. Returns a list of
 * problem strings (empty when all modes are correct).
 *
 * @return array<int, string>
 */
function osf_verify_modes(string $zipPath, string $folder): array
{
    if (!class_exists('ZipArchive')) {
        // No ext-zip to read attributes; the extraction-based checks still ran.
        return [];
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return ['could not reopen zip to verify file modes'];
    }

    $problems = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if ($name === '' || strpos($name, $folder . '/') !== 0) {
            continue;
        }
        $isDir = substr($name, -1) === '/';
        $rel = rtrim(substr($name, strlen($folder) + 1), '/');

        $opsys = 0;
        $attr = 0;
        if (!$zip->getExternalAttributesIndex($i, $opsys, $attr)) {
            $problems[] = "no stored mode for {$name}";
            continue;
        }
        $mode = ($attr >> 16) & 0777;
        $expected = osf_release_mode($rel, $isDir);
        if ($mode !== $expected) {
            $problems[] = sprintf('%s has mode %04o, expected %04o', $name, $mode, $expected);
        }
    }
    $zip->close();

    return $problems;
}

/**
 * Check <zip>.sig, when present or required.
 *
 * @return string|null The problem, or null when all is well.
 */
function osf_verify_signature(
    string $zipPath,
    bool $required,
    \OpenSendForm\Update\SignatureVerifier $verifier
): ?string {
    $sigPath = $zipPath . '.sig';
    if (!is_file($sigPath)) {
        return $required ? 'signature required but not found: ' . basename($sigPath) : null;
    }

    return $verifier->verifyFile($zipPath, $sigPath)
        ? null
        : basename($sigPath) . ' is not a valid signature by any key in src/Update/ReleaseKeys.php';
}

/**
 * Check the manifest inside an extracted release, and its signature when present
 * or required.
 *
 * @return array<int, string> Problems, empty when all is well.
 */
function osf_verify_manifest(
    string $root,
    string $version,
    bool $required,
    \OpenSendForm\Update\SignatureVerifier $verifier
): array {
    $json = @file_get_contents($root . '/MANIFEST.json');
    if ($json === false) {
        return ['MANIFEST.json is missing'];
    }

    $problems = [];
    $signature = @file_get_contents($root . '/MANIFEST.json.sig');
    if ($signature === false) {
        if ($required) {
            $problems[] = 'signature required but not found: MANIFEST.json.sig inside the zip';
        }
    } elseif (!$verifier->verify($json, $signature)) {
        $problems[] = 'MANIFEST.json.sig is not a valid signature by any key in src/Update/ReleaseKeys.php';
    }

    try {
        $manifest = \OpenSendForm\Update\ReleaseManifest::parse($json);
    } catch (RuntimeException $e) {
        return array_merge($problems, [$e->getMessage()]);
    }
    if ($manifest->version !== $version) {
        $problems[] = "MANIFEST.json version {$manifest->version} != source version {$version}";
    }

    return array_merge($problems, $manifest->differences($root));
}

function osf_verify_main(array $argv): int
{
    $requireSignature = in_array('--require-signature', $argv, true);
    $argv = array_values(array_diff($argv, ['--require-signature']));
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--')) {
            fwrite(STDERR, "FAIL: unknown option: {$arg}\n");
            return 1;
        }
    }

    $projectRoot = dirname(__DIR__);
    $version = osf_release_version($projectRoot . '/src/Version.php');
    $folder = 'osf-php';

    $zipPath = $argv[1] ?? ($projectRoot . '/dist/osf-php-v' . $version . '.zip');
    if (!is_file($zipPath)) {
        fwrite(STDERR, "FAIL: zip not found: {$zipPath}\n");
        return 1;
    }

    $work = sys_get_temp_dir() . '/osf-verify-' . getmypid();
    osf_rrmdir($work);

    $failures = [];
    try {
        osf_unzip($zipPath, $work);
        $root = $work . '/' . $folder;

        if (!is_dir($root)) {
            fwrite(STDERR, "FAIL: zip does not extract to a single {$folder}/ folder\n");
            osf_rrmdir($work);
            return 1;
        }

        // 1. Exclusions absent.
        foreach (osf_verify_exclusions() as $rel) {
            if (file_exists($root . '/' . $rel)) {
                $failures[] = "excluded path present: {$rel}";
            }
        }

        foreach (osf_verify_no_node_tooling($root) as $problem) {
            $failures[] = $problem;
        }

        // 2. Required paths present.
        foreach (osf_verify_required() as $rel) {
            if (!file_exists($root . '/' . $rel)) {
                $failures[] = "required path missing: {$rel}";
            }
        }

        // 2b. At least one migration .sql.
        $migrations = glob($root . '/migrations/*.sql');
        if ($migrations === false || $migrations === []) {
            $failures[] = 'no migrations/*.sql present';
        }

        // 3. Autoloader smoke: resolve an app class from the shipped vendor/.
        $smoke = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . ' exit(class_exists("OpenSendForm\\\\Version") ? 0 : 3);';
        $code = 0;
        try {
            osf_run([PHP_BINARY, '-r', $smoke]);
        } catch (Throwable $e) {
            $code = 1;
        }
        if ($code !== 0) {
            $failures[] = 'autoloader smoke failed: OpenSendForm\\Version did not resolve';
        }

        // 4. Embedded version matches src/Version.php and the file name.
        $embedded = osf_release_version($root . '/src/Version.php');
        if ($embedded !== $version) {
            $failures[] = "embedded version {$embedded} != source version {$version}";
        }
        if (strpos(basename($zipPath), $version) === false) {
            $failures[] = "zip name " . basename($zipPath) . " does not contain version {$version}";
        }
        $installTxt = (string) @file_get_contents($root . '/INSTALL.txt');
        if (strpos($installTxt, $version) === false) {
            $failures[] = 'INSTALL.txt does not mention the version';
        }

        $problem = osf_verify_size($zipPath);
        if ($problem !== null) {
            $failures[] = $problem;
        }

        // 5. The signature over the zip itself.
        $signed = is_file($zipPath . '.sig');
        $verifier = new \OpenSendForm\Update\SignatureVerifier();
        $problem = osf_verify_signature($zipPath, $requireSignature, $verifier);
        if ($problem !== null) {
            $failures[] = $problem;
        }

        // 6. The manifest inside the zip, which the Upgrade page relies on.
        $manifestSigned = is_file($root . '/MANIFEST.json.sig');
        foreach (osf_verify_manifest($root, $version, $requireSignature, $verifier) as $problem) {
            $failures[] = $problem;
        }

        // 7. File modes stored inside the zip: dirs 755, files 644, bin/osf 755.
        //    Read from the archive's own external attributes (not the extracted
        //    tree), so the guarantee is about what shipped, not the local umask.
        foreach (osf_verify_modes($zipPath, $folder) as $problem) {
            $failures[] = $problem;
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
        osf_rrmdir($work);
        return 1;
    }

    osf_rrmdir($work);

    if ($failures !== []) {
        foreach ($failures as $f) {
            fwrite(STDERR, "FAIL: {$f}\n");
        }
        fwrite(STDERR, sprintf("Release verification FAILED (%d problem(s)).\n", count($failures)));
        return 1;
    }

    fwrite(STDOUT, "OK: " . basename($zipPath) . " passed all release checks (v{$version}, " . ($signed ? 'signature valid' : 'unsigned')
        . ', manifest ' . ($manifestSigned ? 'signature valid' : 'unsigned') . ").\n");

    return 0;
}

// Only run when invoked directly; require()-ing this file (e.g. from the
// manifest-sync test) just loads the functions above.
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0])
    && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    exit(osf_verify_main($_SERVER['argv']));
}
