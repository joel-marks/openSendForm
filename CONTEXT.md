# openSendForm — current state

Last updated: 2026-12-21 (fix/canary-turnstile-backup-prune, Claude Code)

## Status
The service is end-to-end and release-ready as **v0.4.1**. A versioned v1 API
drives an ordered validation/abuse pipeline; passing submissions are stored and
relayed by authenticated SMTP (in-request send + operator retry sweep). Full
admin panel (auth, 2FA, forms/submissions CRUD, Email + Deliverability + Status
tabs, an 8-step browser installer), a client-site embed with a no-JS fallback,
dev tooling, migrations, guarded deletion, signed releases + update notice,
an in-admin upgrade page with rollback, zero-noise monitoring
(**0.4.1: canary through Turnstile, quiet cron, backup pruning**), and a defence-in-depth hardening layer are all built and green.
Suite: **868 tests**. CI runs tests + a package build/verify on every PR/push; a
version tag publishes a signed release. **MySQL does not work, see Open items.**

## Product definition
Free, open-source, self-hostable **PHP form-to-email app for shared cPanel/PHP
hosting** - display name **openSendForm**, short form **osf-php**. One install
serves many websites via an embedded snippet + JS posting to a central endpoint.
Validated, abuse-filtered, relayed by authenticated SMTP to the site owner.

## Decisions locked
- PHP 8.1+ / Slim 4 / Composer / PHPMailer / SQLite default (MySQL optional via
  PDO). Server-rendered admin UI on a bespoke `--osf-*` token stylesheet; no JS
  framework, no build step, no daemon in production. All deps ship in the zip.
- All SQL portable across sqlite + mysql; timestamps stored UTC `Y-m-d H:i:s`.
  Form keys are PUBLIC identifiers, stored plain.
- Response contract (FROZEN): JSON only by default. Success `{"ok":true}`;
  failure `{"ok":false,"error":{"code","message"}}`. A text/html client gets HTML.
  Ratified addition (U2): `503 maintenance` during an upgrade.
- Bot-facing checks fail SILENTLY (fake success). Expired token -> `400
  token_expired`; no-JS with `allow_nojs=0` -> `400 javascript_required`.
- Config precedence: defaults < var/config.php < environment (env always wins).
- No em dashes in user-facing copy (NoEmDashTest); comments are exempt.
- Branding: "openSendForm" in user-facing text, "osf-php" for the zip + package
  metadata, page titles `osf - {page}`. Code identifiers are never renamed.

## Submission pipeline order (enforced + tested)
method/body size -> field hygiene -> form lookup by URL key -> origin allowlist
-> per-IP then per-form rate limits -> honeypot -> token -> Turnstile (optional)
-> email (bounded MX/A) -> store -> delivery (terminal, always succeeds). Locked
by SubmitPipelineOrderTest. Synthetic marking rides on the store stage. One bypass
exists: a valid monitor stamp skips the Turnstile stage only (see Monitoring).

## Upgrades (U2)
- `Update\Upgrader` is the one engine behind `/admin/upgrade` (`UpgradeController`,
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
- Only openSendForm's own top-level entries move (a shared public_html may hold
  other sites). Foreign files in `public/` and cPanel's PHP block in
  `public/.htaccess` are carried over.
- The database backup is restored only when the upgrade changed the schema; the
  replaced database is kept as `var/backups/*-before-rollback.sqlite`.
- The cleanup step keeps the 3 newest database copies in `var/backups/`.
- `Update\Maintenance`: `var/maintenance`, expires after 15 minutes. Sign-in and the
  upgrade pages stay open; cron jobs exit 0 quietly.
- The upgrade's migrate step is the one exception to "web requests never migrate".

## Signed releases + update notice (U1, extended in U2)
- `Update\ReleaseKeys::TRUSTED`: trusted ed25519 public keys (several allowed for
  rotation). `Update\SignatureVerifier` fails closed. A release has a detached
  `.zip.sig` and, inside the zip, `MANIFEST.json` + `.sig` (what upgrades check).
- `Update\UpdateChecker`: GitHub `releases?per_page=100`, 5s timeout, state in
  `var/update-check.json`. `checkIfDue()` runs from `monitor:run` (one attempt per
  24h, failures included; silent, never affects the exit code); `check()` backs
  `bin/osf update:check` and the Status tab's "Check now". Pages only read the cache.
- Dashboard banner when latest > installed, dismissible per version (stored in the
  cache file). Red and permanent if ANY newer release has "security" in its NAME.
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
5. Rotation: move the old secret file away and run keygen (the old key stays
   trusted). Ship one release signed with the OLD key so installs learn the new
   one, then switch the GitHub secret; drop the old key later.

## No-JS result pages
`Http\SubmitHtmlPage` links "Back to form" only to a Referer on one of THAT form's
allowed origins (`OriginMatcher::urlWithin`); a GET on the submit URL names the
likely markup mistakes.

## Notification email
- Multipart HTML + plain text. `Mail\MessageBuilder` prepares one view of the
  data for both parts; HTML comes from `templates/email/notification.php`
  (all escaping happens there). `MailerInterface::send` takes an optional
  `$htmlBody`; alert and test emails stay plain text.
- That template is the ONE approved hex-colour exception to tokens.css.
- Turnstile widget fields (`cf-turnstile-response`, `g-recaptcha-response`)
  are never stored or emailed; either also serves as the token if `_osf_cf`
  is absent. Older stored rows are filtered at render time.
- "Spam check: passed" needs a VALID verify (not fail-open), kept for retries in a
  server-set `_osf_turnstile_verified` content key.
- Subject unchanged: `New form submission: {form name}`.

## Monitoring — zero-noise dark canary
**Doctrine: a HEALTHY system sends ZERO email, ever.** `bin/osf monitor:run`
(hourly cron) does two things, plus the daily update check:
- **Dark canary.** One active form is exercised end to end against the REAL public
  endpoints; `DeliveryService` addresses the synthetic row to the service's own
  `MAIL_FROM_ADDRESS`, so SMTP is genuinely proven and no human is mailed. The row
  is flagged + auto-purged. One alert per ok<->fail transition.
- **Turnstile forms:** the probe carries `_osf_monitor_stamp`, `Security\MonitorStamp`:
  HMAC-SHA256(MONITOR_SECRET, form key + timestamp + nonce), 120 seconds, single use
  (nonces in `rate_counters`, so no migration). Stamped = always synthetic.
- **`--quiet`** prints only when `state_changed` (canary or passive transition), so a
  lasting failure prints once. Plain runs print every time.
- **Passive per-form observation.** Alerts once when a form's last REAL delivery
  outcome first becomes `failed`, once on `dead`, and once on recovery.
- State: `monitor_checks` (`kind` = `canary` | `form`). The dashboard failure banner
  follows `form` state. Alerts go to `MONITOR_ALERT_EMAIL`, else the first admin.
- Config: the `MONITOR_*` keys in `Config`.

## Installer / admin UI
`Admin\StatusController` -> testable `Admin\StatusReport`.
8-step browser installer (skippable email, scheduled-tasks and bot-protection steps);
one `.osf-appbar` header component.

## Mail delivery + retry
In-request DeliveryStage makes at most one send, then always returns success
(skipped when MAIL_ENABLED is falsy or SMTP_HOST empty). `retryDue` re-attempts due
failed + never-attempted rows, escalating to 'dead' at MAIL_MAX_ATTEMPTS.

## Design system
Single colour source `public/assets/tokens.css` (`--osf-*`), enforced by
DesignSystemTest (named colours too, even in comments; email template exempt).

## Packaging
`bin/build-release.php` / `verify-release.php`; `src/Version.php` (0.4.1). Zip's
single top-level folder is `osf-php/`; artefact `osf-php-vX.Y.Z.zip`. Modes
stamped (dirs 755, files 644, bin/osf 755) and verified. INSTALL.txt generated.

## Known gaps / not built (by design)
- No automatic updates: an admin uploads the zip. A by-hand
  upgrade still needs `bin/osf migrate` (+ banner).
- Password reset by email, roles/permissions, audit log; file uploads / redirect
  success URLs (out of embed scope).
- DMARC fallback uses a heuristic org-domain (`DeliverabilityChecker`), no vendored PSL.
- Not unit-tested (behind seams): live MySQL, NativeSession, real SMTP/DNS/HTTP
  sockets, osf.js DOM behaviour. The Firefox browser checks are non-CI.
- Docs site links (opensendform.com/guides/...) are permanent; the site is not live.

## Open items
- **MySQL cannot be installed** (found in U2, older than it): migration 003 fails on
  MariaDB 11. The upgrade page's MySQL path is therefore only tested with a stand-in.
- QUESTIONS.md: U2 items (MySQL, what the swap moves, when the database is restored)
  and three open U1 items (security release names, back link, tests before release).
