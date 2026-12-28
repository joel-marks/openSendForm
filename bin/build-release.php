#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * bin/build-release.php — assemble the distributable release zip.
 *
 * Runs in the DEV CONTAINER (or CI), never in production. It:
 *   1. Exports a clean copy of HEAD with `git archive` (only committed,
 *      tracked files — no working-tree cruft, no .git).
 *   2. Runs `composer install --no-dev --optimize-autoloader` in the copy so
 *      the production dependencies are vendored inside the artefact.
 *   3. Prunes the exclusion list (tests, CI/dev config, state files, …) and the
 *      parts of vendor/ that are not needed to run the app.
 *   4. Writes INSTALL.txt and vendor/.htaccess (vendor/ is not tracked, so its
 *      deny rule can't be committed and is written here instead).
 *   5. Writes MANIFEST.json (version + SHA-256 of every file) and, when the
 *      environment variable OSF_RELEASE_SIGNING_KEY is set, its signature
 *      MANIFEST.json.sig. The Upgrade page refuses a zip without a signature.
 *   6. Zips everything under a single top-level osf-php/ folder to
 *      dist/osf-php-v{VERSION}.zip, where VERSION is read from
 *      src/Version.php — the one place the version is defined.
 *
 * The exclusion list below is the authoritative build-side copy;
 * bin/verify-release.php keeps its own copy and a PHPUnit test asserts the two
 * never drift apart.
 */

require_once __DIR__ . '/release_lib.php';
// Loaded directly: a fresh CI checkout has no vendor/ autoloader.
require_once dirname(__DIR__) . '/src/Update/ReleaseManifest.php';

use OpenSendForm\Update\ReleaseManifest;

/**
 * Paths (relative to the export root) pruned from the release. git archive only
 * ever includes tracked files, so this is really about dropping the tracked-but-
 * dev-only files: the test suite, CI/dev-container/editor config, the project
 * state files the architect reads, and the PHPUnit config. dev-router.php is
 * deliberately NOT here — it ships (inert in production).
 *
 * @return array<int, string>
 */
function osf_build_exclusions(): array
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
        // Dev-only Node manifest for the tests/browser/ pixel checks. Production
        // has no Node/build step, so these have no place in the release zip.
        'package.json',
        'package-lock.json',
        'node_modules',
        // The website (opensendform.com), published from this repo by docs.yml.
        'docs',
        // Notes for the project: decisions and older history.
        'docs-internal',
        // The build tooling itself is dev-only (needs git + composer) and has
        // no purpose inside a shipped release, so it prunes itself out.
        'bin/build-release.php',
        'bin/verify-release.php',
        'bin/release_lib.php',
        'bin/release-keygen.php',
        'bin/sign-release.php',
    ];
}

/**
 * The human-facing install note dropped at the root of the zip. It prescribes
 * the friction-free order (upload + extract FIRST, then point the document root
 * at public/) and teaches how to DISCOVER paths rather than hard-coding any —
 * shared hosts put sites in different places. The fuller walk-through lives in
 * the README / the docs site.
 */
function osf_build_install_txt(string $version): string
{
    return <<<TXT
    openSendForm (osf-php) {$version}
    ==================================

    openSendForm - a free, self-hostable PHP form-to-email app for shared
    cPanel/PHP hosting.

    INSTALL (first time)
    --------------------
    1. UPLOAD & EXTRACT FIRST. Upload this zip to your hosting account and
       extract it there (cPanel: File Manager -> Upload, then Extract). You get
       one folder, "osf-php/", containing "bin", "public", "src", "var"
       and others. Do this before touching any domain settings.

    2. FIND WHERE IT LANDED. You do not need to know absolute paths - look in
       File Manager for the "osf-php" folder you just extracted (it is the
       folder that contains both "bin" and "public"). If you are unsure where
       your host keeps sites, cPanel's own Cron Jobs page shows an example path
       to your home directory.

    3. FIX PERMISSIONS. Some hosts extract zips with the wrong permissions,
       which can leave the app unable to run or, worse, expose files. From
       inside the "osf-php" folder (File Manager's Terminal, or SSH), run:

           find . -type d -exec chmod 755 {} \\;
           find . -type f -exec chmod 644 {} \\;
           chmod 755 bin/osf

       This sets directories to 755, files to 644 and the command-line tool
       bin/osf to 755 - the safe modes the app expects on shared hosting.

    4. POINT THE DOCUMENT ROOT AT public/. This is required. In cPanel ->
       Domains, give openSendForm its own subdomain, and set its Document Root
       to the "public" folder INSIDE the extracted folder (it must end in
       osf-php/public). Everything else then stays outside the website.

       openSendForm does not work in a subfolder of a website, or with its files
       moved into public_html. If you cannot set the document root, ask your
       host to. The install guide shows every step:
           https://opensendform.com/guides/install

    5. VERIFY HTTPS. Make sure the domain has a valid certificate before you
       finish setup (cPanel -> SSL/TLS Status, or "AutoSSL" - run it and wait
       for the padlock). openSendForm's sessions and tokens are safest over
       HTTPS.

    6. RUN THE WIZARD. Visit the site in a browser; every page redirects to
       /install until setup is done. Follow it (hosting check, database,
       administrator account, email sending, finish), then sign in at
       /admin/login. The wizard's Scheduled tasks step gives you the two cron
       commands to add (monitoring and email retry).

       Both commands end in "--quiet": cPanel emails whatever a cron job prints,
       so a quiet run that finds nothing wrong prints nothing and you get no
       mail - an email from one of these jobs then means something needs
       attention. Monitoring is zero-noise: when every form is healthy it sends
       no mail at all, and its hourly check never emails the people who submit
       your forms. A problem that lasts is reported once, when it starts, and
       once more when it is over. The check also works on forms that use
       Turnstile. Hourly is the recommended schedule; a lower-powered shared
       host can run the monitoring job less often (every few hours) by choosing
       a different schedule - each run does a single quick check.

    A note on testing email: a test message sent to a mailbox ON THE SAME
    SERVER can bypass the SPF/DKIM/DMARC checks that real recipients apply, so
    it can look fine even when delivery to the outside world is not. For a true
    test, send to an EXTERNAL mailbox (e.g. a Gmail/Outlook address).

    THE ADMIN PANEL
    ---------------
    Tabs: Dashboard, Forms, Submissions, Admins, System. System has a menu on the
    left:
        Health:  Environment, Database, Security, Monitoring, Scheduled tasks
        Email:   Email settings (/admin/email/settings), Deliverability
        Version: Updates, Upgrade (/admin/status/upgrade)
    Before 0.11.0, these pages were in two tabs, Status and Email.

    NOTIFICATION EMAIL
    ------------------
    Each submission arrives as a tidy HTML email with a plain-text version:
    the submitted fields, then the site and time, "Relayed by" with this
    installation's host name, and "Powered by openSendForm" with a link to
    https://opensendform.com. Turnstile tokens are never relayed.

    THE SERVICE MAILBOX
    -------------------
    The hourly self-check sends a small message to your From address, so that
    address must be a real mailbox that accepts mail. openSendForm checks this
    when you save the email settings, and when you press "Check" under
    System -> Email settings.

    To keep the mailbox empty, in cPanel:
    1. Email Accounts: create the address if it does not exist.
    2. Email Filters -> Manage Filters -> Create a New Filter, with the rule
       Body / contains / [openSendForm monitor] and the action Discard Message.

    Do not discard anything else. When a form email cannot be delivered, the
    notice about it (a bounce) comes to this address, and openSendForm has
    deleted its own copy by then. If you made a filter that discards everything,
    as earlier versions suggested, replace it with this one.

    WHAT IS STORED
    --------------
    openSendForm passes messages on. It does not keep them. A delivered message is
    deleted at once. One that cannot be delivered is kept for 1 to 5 days, as set
    for the form (3 by default): we keep trying to deliver for this long, then
    delete the message. The record of a delivery, without the message, is deleted
    after 30 days. IP addresses and browser details of visitors are not stored.

    NEW VERSIONS
    ------------
    Download releases only from:
        https://github.com/joel-marks/openSendForm/releases
    Get the file named osf-php-vX.Y.Z.zip. Do not use the "Source code" downloads.
    Each zip is signed: the .sig file beside it is the signature, and SHA256SUMS
    lists checksums. README.md explains how to check them.

    The admin dashboard tells you when a newer version is out, and a dot appears
    beside your name and beside Upgrade (red for a security update). To know that, the
    monitoring cron job asks GitHub every 6 hours, and so do the Updates and Upgrade
    pages when you open them. GitHub sees your server's IP address and your
    openSendForm version, nothing else, and nothing is installed automatically. To turn it off, add this line to the list in
    var/config.php:

        'UPDATE_CHECK_ENABLED' => 'false',

    UPGRADE (from version 0.4.0 or newer)
    -------------------------------------
    1. Sign in to the admin panel and open System -> Upgrade (it is also in the
       menu under your name; before 0.11.0 the tab is called Status). Fix anything marked "Action needed". The release zip
       is kept under 1.5 MB, so it fits hosts with PHP's usual 2 MB upload limit.
    2. Download the file with the page's download button. Do not unzip it.
    3. Choose the zip, enter your password
       and press "Upload and check". Then press "Upgrade now".

    The page checks the signature, pauses your forms for a moment, backs up the
    database to var/backups/, puts the new files in place, updates the database
    and checks the result. If a step fails, the old version is put back for you.
    Everything in var/ (settings, database) is kept. If your host has PHP's sodium
    extension turned off, a built-in fallback checks the signature instead.

    You can go back to the version before from the same page until you upgrade
    again. If the upgrade changed the database, going back also restores the
    backup made just before it, so submissions received since then are lost.

    These copies of the database can contain messages, so they are deleted after
    30 days, and only the 3 newest are kept. After that you can no longer go back
    from an upgrade that changed the database.

    MySQL: the database is NOT backed up for you. Make a backup in cPanel first.
    Rolling back restores the app but not the database.

    Command line, doing the same thing:
        php bin/osf upgrade osf-php-vX.Y.Z.zip
        php bin/osf upgrade:rollback
        php bin/osf upgrade:status

    While an upgrade runs, forms answer "Temporarily unavailable, please try
    again in a minute." (HTTP 503, error code "maintenance"). This switches
    itself off after 15 minutes even if an upgrade is interrupted; open the
    Upgrade page again to carry on where it stopped.

    UPGRADE BY HAND (from 0.3.0 or older, or if the page can't be used)
    -------------------------------------------------------------------
    1. Back up your site, then extract the new zip somewhere else.
    2. Replace ALL of your installation's files with the new ones EXCEPT the
       "var/" folder. (Re-apply the permission commands from step 3 if your host
       reset them on upload.)
    3. Run "php bin/osf migrate" to apply any new database migrations.

    Full documentation: see README.md, or https://github.com/joel-marks/OpenSendForm

    TXT;
}

/**
 * The deny-all .htaccess written into vendor/. vendor/ is created by composer
 * at build time and is not tracked in git, so unlike the other server-side
 * directories this rule cannot be committed — it is generated here.
 */
function osf_build_vendor_htaccess(): string
{
    return <<<TXT
    # Block all web access to this directory (extra protection).
    #
    # vendor/ holds third-party PHP libraries and must never be served over
    # HTTP. The document root must be public/, so it is no part of that website;
    # this file is for hosts where osf-php/ itself still lies inside another
    # site's web root, such as public_html.

    # Apache 2.4 and newer: deny every request.
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>

    # Apache 2.2 and older: same effect, older directive syntax.
    <IfModule !mod_authz_core.c>
        Order allow,deny
        Deny from all
    </IfModule>

    TXT;
}

/**
 * Drop what libraries ship but the app never loads: their documentation, tests,
 * PHPMailer's translations (the app uses its built-in English), and from
 * sodium_compat the post-quantum algorithms and the namespaced class aliases (the
 * app only verifies ed25519 signatures, through ParagonIE_Sodium_Compat). Licences
 * stay. This keeps the zip small enough for hosts with a 2M upload limit, which
 * bin/verify-release.php checks.
 */
function osf_prune_vendor(string $vendor): void
{
    $unused = array_merge(
        glob($vendor . '/*/*/{docs,tests}', GLOB_BRACE | GLOB_ONLYDIR) ?: [],
        [
            $vendor . '/phpmailer/phpmailer/language',
            $vendor . '/paragonie/sodium_compat/namespaced',
            $vendor . '/paragonie/sodium_compat/src/Core/MLDSA',
            $vendor . '/paragonie/sodium_compat/src/Core/MLDSA44.php',
            $vendor . '/paragonie/sodium_compat/src/Core/MLKem',
            $vendor . '/paragonie/sodium_compat/src/Core/MLKEM768.php',
            $vendor . '/paragonie/sodium_compat/src/Core/XWing.php',
        ]
    );
    foreach ($unused as $path) {
        osf_rrmdir($path);
    }

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($vendor, FilesystemIterator::SKIP_DOTS));
    foreach (iterator_to_array($files, false) as $file) {
        if (strtolower($file->getExtension()) === 'md' && stripos($file->getFilename(), 'licen') !== 0) {
            unlink((string) $file);
        }
    }
}

/**
 * Write MANIFEST.json into the finished tree and sign it when there is a key.
 *
 * @return bool Whether it was signed.
 */
function osf_build_manifest(string $root, string $version, string $secretBase64): bool
{
    $manifest = ReleaseManifest::describe($root, $version);
    if (file_put_contents($root . '/' . ReleaseManifest::FILE, $manifest) === false) {
        throw new RuntimeException('Cannot write ' . ReleaseManifest::FILE);
    }
    if ($secretBase64 === '') {
        return false;
    }
    $signature = osf_sign_bytes($manifest, $secretBase64);
    if (file_put_contents($root . '/' . ReleaseManifest::SIGNATURE_FILE, $signature . "\n") === false) {
        throw new RuntimeException('Cannot write ' . ReleaseManifest::SIGNATURE_FILE);
    }

    return true;
}

function osf_build_main(): int
{
    // Taken out of the environment so git and composer never see it.
    $secret = (string) getenv('OSF_RELEASE_SIGNING_KEY');
    putenv('OSF_RELEASE_SIGNING_KEY');

    $projectRoot = dirname(__DIR__);
    $version = osf_release_version($projectRoot . '/src/Version.php');
    $folder = 'osf-php';

    $distDir = $projectRoot . '/dist';
    $zipPath = $distDir . '/osf-php-v' . $version . '.zip';

    // A unique-enough temp workspace without Date/random (unavailable): the PID.
    $work = sys_get_temp_dir() . '/osf-build-' . getmypid();
    osf_rrmdir($work);
    if (!mkdir($work, 0775, true) && !is_dir($work)) {
        fwrite(STDERR, "Cannot create work dir: {$work}\n");
        return 1;
    }
    $exportRoot = $work . '/' . $folder;

    try {
        fwrite(STDOUT, "Building openSendForm v{$version}\n");

        // 1. Clean export of committed HEAD via git archive piped into tar.
        fwrite(STDOUT, "  - git archive HEAD -> {$exportRoot}\n");
        mkdir($exportRoot, 0775, true);
        // `git archive HEAD | tar -x -C export` — done as two steps so a
        // failure in either half is reported clearly.
        $tar = $work . '/export.tar';
        osf_run(['git', 'archive', '--format=tar', '-o', $tar, 'HEAD'], $projectRoot);
        osf_run(['tar', '-xf', $tar, '-C', $exportRoot]);
        unlink($tar);

        // 2. Production dependencies vendored into the export.
        fwrite(STDOUT, "  - composer install --no-dev --optimize-autoloader\n");
        osf_run([
            'composer', 'install', '--no-dev', '--optimize-autoloader',
            '--no-interaction', '--no-progress',
        ], $exportRoot);

        // 3. Prune the exclusion list.
        fwrite(STDOUT, "  - pruning dev-only paths\n");
        foreach (osf_build_exclusions() as $rel) {
            $target = $exportRoot . '/' . $rel;
            if (file_exists($target)) {
                osf_rrmdir($target);
            }
        }

        osf_prune_vendor($exportRoot . '/vendor');

        // 4. Generated files: INSTALL.txt and vendor/.htaccess.
        fwrite(STDOUT, "  - writing INSTALL.txt and vendor/.htaccess\n");
        file_put_contents($exportRoot . '/INSTALL.txt', osf_build_install_txt($version));
        file_put_contents($exportRoot . '/vendor/.htaccess', osf_build_vendor_htaccess());

        // 5. The manifest comes last: it must cover every file above.
        $signed = osf_build_manifest($exportRoot, $version, $secret);
        fwrite(STDOUT, '  - writing MANIFEST.json (' . ($signed ? 'signed' : 'UNSIGNED: OSF_RELEASE_SIGNING_KEY is not set') . ")\n");

        // 6. Zip it up under dist/.
        if (!is_dir($distDir) && !mkdir($distDir, 0775, true) && !is_dir($distDir)) {
            throw new RuntimeException("Cannot create dist dir: {$distDir}");
        }
        fwrite(STDOUT, "  - zipping -> {$zipPath}\n");
        // Stamp the shared mode policy into the archive: dirs 755, files 644,
        // bin/osf 755. verify-release asserts these exact modes.
        osf_zip_dir($work, $folder, $zipPath, 'osf_release_mode');
    } catch (Throwable $e) {
        fwrite(STDERR, 'Build failed: ' . $e->getMessage() . "\n");
        osf_rrmdir($work);
        return 1;
    }

    osf_rrmdir($work);

    $size = is_file($zipPath) ? filesize($zipPath) : 0;
    fwrite(STDOUT, sprintf("Built %s (%d bytes)\n", $zipPath, (int) $size));

    return 0;
}

// Only run the build when invoked directly (php bin/build-release.php). When
// this file is require()d — e.g. by the manifest-sync test — $argv[0] is the
// including script, so the guard is false and only the functions above load.
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0])
    && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    exit(osf_build_main());
}
