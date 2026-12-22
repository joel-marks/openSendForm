# openSendForm — current state

Last updated: 2026-12-22 (fix/config-writer-symlink, Claude Code)

## Status
openSendForm (osf-php) is a self-hostable form-to-email app for shared cPanel hosting; one
install serves many websites. End-to-end and release-ready as **v0.5.3**: a v1 API with an ordered validation/abuse
pipeline, storage and authenticated SMTP relay with retry, the admin panel, a browser
installer, the client embed with a no-JS fallback, signed releases, in-admin upgrades
with rollback, and zero-noise monitoring. **New in 0.5.3:** every password/code
re-entry for a sensitive admin action shares login's rate limit.
Suite: **1039 tests**. CI runs tests + a package
build/verify on every PR/push. **MySQL does not work, see Open items.**

## Dev environment (native macOS, since the devcontainer was retired)
- Intel Mac, MacPorts PHP 8.3, native Mailpit (SMTP localhost:1025, inbox localhost:8025),
  `composer serve` on 127.0.0.1:8080 (answers on http://localhost:8080). CI stays on 8.1/8.2.
- `composer test` needs no TMPDIR setting. `_to-delete/` is gitignored and excluded by
  build/verify-release.
- Browser checks in `tests/browser/` pass natively against a scratch DB.
  `2fa-double-submit.mjs` runs all three engines in one go if the server has raised sign-in
  limits (the command is in the script header); each engine uses a fresh TOTP window.

## Decisions locked
- PHP 8.1+ / Slim 4 / Composer / PHPMailer / SQLite default (MySQL optional via
  PDO). Server-rendered admin UI on a bespoke `--osf-*` token stylesheet; no JS
  framework, no build step, no daemon in production. All deps ship in the zip.
- All SQL portable across sqlite + mysql; timestamps stored UTC `Y-m-d H:i:s`.
  Form keys are PUBLIC identifiers, stored plain.
- Response contract (FROZEN): JSON only by default. Success `{"ok":true}`;
  failure `{"ok":false,"error":{"code","message"}}`. A text/html client gets HTML.
  Ratified addition (U2): `503 maintenance` during an upgrade.
- Bot-facing checks fail SILENTLY (fake success), except `400 token_expired` and `400 javascript_required`.
- Config precedence: defaults < var/config.php < environment (env always wins).
- No em dashes in user-facing copy (NoEmDashTest); comments are exempt.
- No sidebars, except the left sub-navigation on Status and Email (amended in 0.5.0).
- Branding: "openSendForm" in user-facing text, "osf-php" for the zip + package
  metadata, page titles `osf - {page}`. Code identifiers are never renamed.

## Submission pipeline order (enforced + tested)
method/body size -> field hygiene -> form lookup by URL key -> origin allowlist
-> per-IP then per-form rate limits -> honeypot -> token -> Turnstile (optional)
-> email (bounded MX/A) -> store -> delivery (terminal, always succeeds). Locked
by SubmitPipelineOrderTest. Synthetic marking rides on the store stage. One bypass
exists: a valid monitor stamp skips the Turnstile stage only (see Monitoring).

## Upgrades (U2)
- `Update\Upgrader` is the one engine behind `/admin/status/upgrade` (`UpgradeController`,
  `public/assets/upgrade.js`) and `bin/osf upgrade | upgrade:status |
  upgrade:rollback`. `ReleasePackage` refuses bad zips before extracting anything;
  `ReleaseManifest` is shared with the build and verify scripts; `UpgradePreflight`
  checks the host.
- Steps: maintenance_on, backup_db, swap_code, migrate, health_check,
  maintenance_off, cleanup. A failure at swap/migrate/health rolls back.
- **`var/upgrade/state.json` (schema_version 1) is a STABLE CONTRACT**: old code
  writes it, the NEXT version finishes from it. Documented in `UpgradeState`, frozen
  by a fixture in UpgraderTest. After the swap the new code must also be able to
  sign in an admin on the OLD schema.
- **The browser page outlives the code swap.** An upgrade from 0.4.x still posts to
  `/admin/upgrade/step`: `MaintenanceMiddleware` answers 303 to the new page (no route
  exists). After a rollback the old code answers, so `upgrade.js` and `UpgradeController`
  land on `/admin/upgrade/progress`, which every version knows. Keep both.
- Only openSendForm's own top-level entries move (a shared public_html may hold
  other sites). Foreign files in `public/` and cPanel's PHP block in
  `public/.htaccess` are carried over.
- The database backup is restored only when the upgrade changed the schema; the
  replaced database is kept as `var/backups/*-before-rollback.sqlite`.
- Cleanup keeps the 3 newest database copies.
- `Update\Maintenance`: `var/maintenance`, expires after 15 minutes. Sign-in and the
  upgrade pages stay open; cron jobs exit 0 quietly.

## Signed releases + update notice (U1, extended in U2)
- `Update\ReleaseKeys::TRUSTED`: trusted ed25519 public keys (several allowed for
  rotation). `Update\SignatureVerifier` fails closed; it uses the sodium extension,
  else `paragonie/sodium_compat` (needs 64-bit PHP). A release has a detached
  `.zip.sig` and, inside the zip, `MANIFEST.json` + `.sig` (what upgrades check).
- `Update\UpdateChecker`: GitHub `releases?per_page=100`, 5s timeout, state in
  `var/update-check.json`. `checkIfDue()` runs from `monitor:run` (one attempt per 6h,
  failures included; silent, never affects the exit code) and, with a 5-minute limit, when
  Status > Updates or Upgrade is opened. `check()` backs `bin/osf update:check` and "Check
  now". Other pages only read the cache. "Up to date" is shown only when `isCurrent()`.
- The request carries If-None-Match, but **GitHub still counts a 304 against the limit** (60 an
  hour per IP address) because it has no token.
- Dashboard banner when latest > installed, dismissible per version. Red and permanent if ANY newer release has "security" in its NAME.
  `UpdateChecker::tone()` drives the dot (account menu, Upgrade sub-nav item): same rule,
  not dismissible.
- Config: `UPDATE_CHECK_ENABLED` (true; off = no fetch, no banner), `UPDATE_REPO`.

## MAINTAINER: release flow
1. Done: key pair and `OSF_RELEASE_SIGNING_KEY` repository secret. Keep a backup.
2. Bump `src/Version.php` (+ VersionTest) and merge to main.
3. Tag that commit `vX.Y.Z` and push the tag. `release.yml` checks the secret and
   that the tag matches Version.php, then builds, signs, verifies, writes
   SHA256SUMS and publishes the GitHub Release. A tag containing `-` becomes a
   pre-release, which installs ignore.
4. Security release: the generated name is only the tag, so rename it at once:
   `gh release edit vX.Y.Z --title "vX.Y.Z - Security release"`.
5. Rotation: move the old secret away and run keygen (the old key stays trusted). Ship
   one release signed with the OLD key, then switch the GitHub secret.

## Notification email
- Multipart HTML + plain text. `Mail\MessageBuilder` prepares one view of the
  data for both parts; HTML comes from `templates/email/notification.php`
  (all escaping happens there). `MailerInterface::send` takes an optional
  `$htmlBody`; alert and test emails stay plain text.
- Turnstile widget fields are never stored or emailed.
- "Spam check: passed" needs a VALID verify (not fail-open).
- The footer names the host (from MONITOR_BASE_URL) and links openSendForm.

## Monitoring — zero-noise dark canary
**Doctrine: a HEALTHY system sends ZERO email, ever.** `bin/osf monitor:run`
(hourly cron) does two things, plus the update check:
- **Dark canary.** One active form is exercised end to end against the REAL public
  endpoints; `DeliveryService` addresses the synthetic row to the service's own
  `MAIL_FROM_ADDRESS`, so SMTP is genuinely proven and no human is mailed. The row
  is flagged + auto-purged. One alert per ok<->fail transition. A failed delivery is
  explained from `submissions.last_error` by `Mail\DeliveryError`.
- **The From address must be a real mailbox.** `Mail\MailboxChecker` (over `SmtpSession`)
  asks the server with MAIL FROM + RCPT TO and never sends: on saving Email settings,
  the installer's Email step and "Check" under Email > Settings. Advice only, never blocks.
- **Turnstile forms:** the probe carries `_osf_monitor_stamp`, `Security\MonitorStamp`:
  HMAC-SHA256(MONITOR_SECRET, form key + timestamp + nonce), 120 seconds, single use
  (nonces in `rate_counters`, so no migration). Stamped = always synthetic.
- **`--quiet`** prints only when `state_changed` (canary or passive transition), so a
  lasting failure prints once. Plain runs print every time. `MonitorService::headline()`
  words the first line from what really changed.
- **Passive per-form observation.** One alert each when real delivery first fails, dies, recovers.
- State: `monitor_checks` (`kind` = `canary` | `form`). The dashboard failure banner
  follows `form` state. Alerts go to `MONITOR_ALERT_EMAIL`, else the first admin.

## Admin UI, installer, delivery
- One `.osf-appbar` header component. Tabs: Dashboard, Forms, Submissions, Email, Admins,
  Status. `Admin\SubNav` lists the pages of Email (2) and Status (8) at
  `/admin/{section}/{slug}`; routes and menu are built from it (`_subnav.php`).
- `AdminRoutes::MOVED`: the 301s (GET only, no-store, query string kept).
- 8-step installer. A Status page runs only its own `StatusReport` method.
- Layout: Primer's values in tokens.css (sources in HISTORY, 0.5.1); one `.container` rule sizes
  header and body. The sub-nav stacks below 48rem.
- Colours only in `public/assets/tokens.css` (DesignSystemTest; email template exempt).
- One send in-request, then always success (skipped when MAIL_ENABLED is off or SMTP_HOST
  empty). `retryDue` re-attempts due rows, up to 'dead' at MAIL_MAX_ATTEMPTS.

## Two-factor authentication
- `Auth\TotpVerifier` is the only place a code is accepted (enrol, sign-in, regenerate, disable,
  upgrade upload and rollback): current step +/- 1, each code once across all flows.
  `TotpCheck::message()` has the wording for "incorrect" and "already used".
- `AuthService::reauthenticate()`: current password, then a code. Fields: `_reauth.php`.
- Recovery codes: 10, stored as hashes, removed when used, shown only when created.
- **Forms that take a code carry `data-submit-once`** (admin.js). Without it the auto-submitting
  code boxes plus a click send the form twice, and the page with the new codes is lost.
  Checked by `tests/browser/2fa-double-submit.mjs` (not in CI).

## Re-authentication rate limiting (0.5.3)
- `AuthService::reauthenticate()` (password + optional code) and the new
  `reauthenticatePassword()` (password only) hit the SAME rate-limit buckets as login:
  `adminlogin:ip:`/`adminlogin:email:` for the password, `admintotp:admin:`/`admintotp:ip:`
  for the code. A failure on any of these pages and at login add up together; the message
  (`AuthService::RATE_LIMITED_MESSAGE`) and the 15-minute window are identical to login's.
  A success resets nothing beyond what a successful login already resets (nothing - the
  counter just expires with its window).
- Six flows go through one of the two methods: regenerate recovery codes, disable 2FA,
  upgrade upload, upgrade rollback (all password+code, via `reauthenticate()`), and
  change account email, change account password, delete another admin (password only,
  via `reauthenticatePassword()`; none of these three ever collected a code, 2FA on or
  off, and that did not change).
- The four flows that already render a page with a status code answer 429 for the shared
  lockout (matching login/TOTP's own 429), 401 otherwise. The account email/password
  screen uses flash + redirect either way, as before, so it carries no status code.

## Atomic writes
`ConfigWriter` and `InstallerService` compare the temp file's folder with `realpath()` of the
target folder, so a symlinked path works and a temp file that fell back elsewhere is still
rejected and removed. `tests/Install/SymlinkedFolderTest.php` makes its own symlink.

## Packaging
`bin/build-release.php` / `verify-release.php`; `src/Version.php` (0.5.3). Zip's
single top-level folder is `osf-php/`; artefact `osf-php-vX.Y.Z.zip`. Modes
stamped (dirs 755, files 644, bin/osf 755) and verified. INSTALL.txt generated.
**The zip must stay under 1.5 MB** (verified; 0.5.1 is about 930,000 bytes): the preflight
wants zip + 0.5 MB and PHP's default limit is 2M. Installs older than 0.5.1 want zip + 1 MB,
so over 1 MB blocks them on such hosts. `osf_prune_vendor` drops library docs, tests,
PHPMailer translations and sodium_compat's post-quantum and namespaced code.

## Known gaps / not built (by design)
- No automatic updates; a by-hand upgrade still needs `bin/osf migrate` (+ banner).
- Password reset by email, roles, audit log, file uploads, redirect success URLs.
- Not unit-tested (behind seams): live MySQL, NativeSession, real SMTP/DNS/HTTP
  sockets, osf.js DOM behaviour. The Firefox browser checks are non-CI.
- Docs site links (opensendform.com/guides/...) are permanent; the site is not live.

## Open items
- **MySQL cannot be installed** (found in U2, older than it): migration 003 fails on
  MariaDB 11. The upgrade page's MySQL path is therefore only tested with a stand-in.
- QUESTIONS.md, U1 and U2: MySQL, what the swap moves, release names, tests before release.
- QUESTIONS.md, 0.5.2: double clicks without JavaScript (accepted as is).
- QUESTIONS.md, 0.5.1: update checks and GitHub's rate limit, zips over 1 MB.
- QUESTIONS.md, 0.5.3: two password-re-entry flows found beyond the task's named list
  (account email/password, admin delete) share only the password counters, no code; flag
  if they should also demand one.
