# openSendForm — current state

Last updated: 2026-12-21 (feature/u1-release-pipeline-update-check, Claude Code)

## Status
The service is end-to-end and release-ready as **v0.3.0**. A versioned v1 API
drives an ordered validation/abuse pipeline; passing submissions are stored and
relayed by authenticated SMTP (in-request send + operator retry sweep). Full
admin panel (auth, 2FA, forms/submissions CRUD, Email + Deliverability + Status
tabs, an 8-step browser installer), a client-site embed with a no-JS fallback,
dev tooling, migrations, guarded deletion, **signed releases + an update
notice (this sprint, U1)**, zero-noise monitoring, and a defence-in-depth hardening layer are all built
and green. Suite: **760 tests**. CI runs tests + a package build/verify on
every PR/push; a version tag publishes a signed release. Next, U2: an admin
upload-and-apply upgrade page.

## Product definition
Free, open-source, self-hostable **PHP form-to-email app for shared cPanel/PHP
hosting** - display name **openSendForm**, short form **osf-php**. One install
serves many websites via an embedded snippet + JS posting to a central endpoint.
Validated, abuse-filtered, relayed by authenticated SMTP to the site owner.

## Copy rule (standing)
No em dashes in user-facing copy, INSTALL.txt included; comments are exempt.
`tests/NoEmDashTest.php` locks it.

## Decisions locked
- PHP 8.1+ / Slim 4 / Composer / PHPMailer / SQLite default (MySQL optional via
  PDO). Server-rendered admin UI on a bespoke `--osf-*` token stylesheet; no JS
  framework, no build step, no daemon in production. All deps ship in the zip.
- All SQL portable across sqlite + mysql; timestamps stored UTC `Y-m-d H:i:s`.
  Form keys are PUBLIC identifiers, stored plain.
- Response contract (FROZEN): JSON only by default. Success `{"ok":true}`;
  failure `{"ok":false,"error":{"code","message"}}`. A text/html client gets HTML.
- Bot-facing checks fail SILENTLY (fake success). Expired token -> `400
  token_expired`; no-JS with `allow_nojs=0` -> `400 javascript_required`.
- Config precedence: defaults < var/config.php < environment (env always wins).
- Branding: "openSendForm" in user-facing text, "osf-php" for the zip + package
  metadata, page titles `osf - {page}`. Code identifiers are never renamed.

## Submission pipeline order (enforced + tested)
method/body size -> field hygiene -> form lookup by URL key -> origin allowlist
-> per-IP then per-form rate limits -> honeypot -> token -> Turnstile (optional)
-> email (bounded MX/A) -> store -> delivery (terminal, always succeeds). Locked
by SubmitPipelineOrderTest. Synthetic marking rides on the store stage only.

## Signed releases + update notice (this sprint, U1)
- `Update\ReleaseKeys::TRUSTED`: trusted ed25519 public keys (several allowed for
  rotation). `Update\SignatureVerifier` checks a zip against its `.sig` and fails
  closed. For U2: it proves origin only, so ALSO check the version inside the zip
  (an old signed zip still verifies), and handle hosts without ext-sodium (the
  constructor throws).
- `Update\UpdateChecker`: GitHub `releases/latest`, 5s timeout, state in
  `var/update-check.json`. `checkIfDue()` runs from `monitor:run` (one attempt per
  24h, failures included; silent, never affects the exit code); `check()` backs
  `bin/osf update:check` and the Status tab's "Check now". Pages only read the cache.
- Dashboard banner when latest > installed, dismissible per version (stored in the
  cache file). A release whose NAME contains "security" is red and stays.
- Config: `UPDATE_CHECK_ENABLED` (true; off = no fetch, no banner), `UPDATE_REPO`.

## MAINTAINER: release flow
1. Once: `bin/release-keygen.php` (already run) put the secret key in
   `~/osf-release-signing.key` on the maintainer's machine. Store its contents as
   the GitHub repository secret `OSF_RELEASE_SIGNING_KEY`; keep a backup.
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
`Http\SubmitHtmlPage` links "Back to form" to the Referer only when
`OriginMatcher::urlWithin` puts it on one of THAT form's allowed origins; other
error pages say to use the back button. A GET on the submit URL names the likely
markup mistakes. JSON contract untouched.

## Notification email
- Multipart HTML + plain text. `Mail\MessageBuilder` prepares one view of the
  data for both parts; HTML comes from `templates/email/notification.php`
  (all escaping happens there). `MailerInterface::send` takes an optional
  `$htmlBody`; alert and test emails stay plain text.
- That template is the ONE approved hex-colour exception to tokens.css
  (exempted by path in DesignSystemTest).
- Turnstile widget fields (`cf-turnstile-response`, `g-recaptcha-response`)
  are never stored or emailed; either also serves as the token if `_osf_cf`
  is absent. Older stored rows are filtered at render time.
- "Spam check: passed" needs a VALID verify (not fail-open). It is carried to
  retries by a server-set `_osf_turnstile_verified` key in the stored content
  JSON (no migration).
- Subject unchanged: `New form submission: {form name}`.

## Monitoring — zero-noise dark canary
**Doctrine: a HEALTHY system sends ZERO email, ever.** `bin/osf monitor:run`
(hourly cron) does two things, plus the daily update check:
- **Dark canary.** One active form is exercised end to end against the REAL public
  endpoints; `DeliveryService` addresses the synthetic row to the service's own
  `MAIL_FROM_ADDRESS`, so SMTP is genuinely proven and no human is mailed. The row
  is flagged + auto-purged. One alert per ok<->fail transition.
- **Passive per-form observation.** Alerts once when a form's last REAL delivery
  outcome first becomes `failed`, once on `dead`, and once on recovery.
- State: `monitor_checks` (`kind` = `canary` | `form`). The dashboard failure banner
  follows `form` state. Alerts go to `MONITOR_ALERT_EMAIL`, else the first admin.
- Config: `MONITOR_SECRET` (auto-generated), `MONITOR_CANARY_FORM_ID`,
  `MONITOR_RETENTION_DAYS`, `MONITOR_SEND_TIMEOUT_SECONDS`, `MONITOR_ALERT_EMAIL`,
  `MONITOR_BASE_URL`.

## Deliverability
`DeliverabilityChecker` checks SPF/DKIM/DMARC via the injected `DnsResolver`, with
the RFC 7489 organizational-domain fallback for DMARC (heuristic org domain, no
vendored PSL; limits in a comment on `organizationalDomain()`).

## Status tab
`Admin\StatusController` -> testable `Admin\StatusReport`: Environment re-probe,
Security (2FA + world-writable probe), Mail (state + shared deliverability partial),
Operations (versions, migrations, updates, canary + stale-cron detection, per-form
last real delivery outcome, cron setup).

## Installer / admin UI
8-step browser installer; one `.osf-appbar` header component. The top-right "Skip"
on the Email-sending and Scheduled-tasks steps is a secondary button wired via the
HTML `form=` attribute; Bot-protection keeps its bottom-row "Skip and complete".

## Mail delivery + retry
In-request DeliveryStage makes at most one send, then always returns success
(skipped when MAIL_ENABLED is falsy or SMTP_HOST empty). `retryDue` re-attempts due
failed + never-attempted rows, escalating to 'dead' at MAIL_MAX_ATTEMPTS.

## Design system
Single colour source `public/assets/tokens.css` (`--osf-*`), enforced by
DesignSystemTest (named colours too, even in comments; email template exempt).

## Packaging
`bin/build-release.php` / `verify-release.php`; `src/Version.php` (0.3.0). Zip's
single top-level folder is `osf-php/`; artefact `osf-php-vX.Y.Z.zip`. Modes
stamped (dirs 755, files 644, bin/osf 755) and verified. INSTALL.txt generated.

## Known gaps / not built (by design)
- No AUTOMATIC migration trigger on upgrade (manual `bin/osf migrate` + banner).
- Password reset by email, roles/permissions, audit log; file uploads / redirect
  success URLs (out of embed scope).
- DMARC fallback uses a heuristic org-domain, not a vendored PSL (limits noted).
- Not unit-tested (behind seams): live MySQL, NativeSession, real SMTP/DNS/HTTP
  sockets, osf.js DOM behaviour. The Firefox browser checks are non-CI.
- Docs site (opensendform.com/guides/...) links are agreed permanent URLs but
  the site is not yet live.

## Open items
- Maintainer: add the `OSF_RELEASE_SIGNING_KEY` repository secret before tagging
  v0.3.0. The release workflow has not run on GitHub yet.
- QUESTIONS.md carries four non-blocking U1 questions (security flag, skipped
  security releases, back link target, tests before release) plus earlier notes.
