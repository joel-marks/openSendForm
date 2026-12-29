# OpenSendForm — sprint history (append-only)

Entries before 2026-12-20: docs-internal/HISTORY-ARCHIVE.md.

## 2026-12-21 — Clean client email layout; strip Turnstile token (0.2.2)
- Branch: fix/email-layout-turnstile-strip (off main).
- **Tasks:** Turnstile widget fields are never stored or emailed; notification
  email is now multipart HTML + plain text from
  `templates/email/notification.php` (retries use the same renderer); version
  0.2.2; README and INSTALL.txt describe the email.
- **Test results:** full PHPUnit suite green - 700 tests, 4327 assertions.
  Sample sent through Mailpit and checked visually in Firefox. Not checked in
  real mail clients (Outlook, Gmail, Apple Mail, dark mode).
- **Deviations / notes:** the widget fields are also accepted as the Turnstile
  token when `_osf_cf` is absent; a server-set `_osf_turnstile_verified` key is
  kept in stored content so retries can show the spam-check line (both in
  QUESTIONS.md). No composer dependencies.

## 2026-12-21 - U1: signed releases + update notice (0.3.0)
- Branch: feature/u1-release-pipeline-update-check (off main).
- **Task 0a (email layout):** not on main; its remote branch was unmerged. Merged
  in; suite green after the merge (700 tests).
- **Task 0b (error-page back link):** not on main and no branch existed, locally or
  on origin. Implemented here. The success page now uses the same origin check,
  because it echoed any http(s) Referer too.
- **Task 1:** `bin/release-keygen.php`, `bin/sign-release.php`, signature checks in
  `bin/verify-release.php` (`--require-signature`), `Update\SignatureVerifier`,
  `Update\ReleaseKeys`. Keygen run once; the public key is committed and the secret
  is outside the repo.
- **Task 2:** `.github/workflows/release.yml`, a separate file from ci.yml. Also
  fails when the tag differs from src/Version.php (that happened with v0.2.1).
- **Task 3:** `Update\UpdateChecker`, the monitor:run hook, `bin/osf update:check`,
  the dashboard banner and the Status tab's Updates block.
- **Task 4:** version 0.3.0; README, INSTALL.txt and the CONTEXT maintainer section.
- **Test results:** full PHPUnit suite green - 760 tests, 4528 assertions. Release
  proven locally: build, sign via the env var and verify with
  `--require-signature` pass; an unsigned zip, a tampered zip and a missing key are
  refused. One live `update:check` got the expected 404 (no releases yet) and one
  against another public repository parsed correctly. Screens checked in Chromium.
- **Not tested:** release.yml on GitHub (it needs a tag and the secret).
- **Deviations / notes:** a check is recorded before fetching, so an unwritable
  var/ means no request at all; turning checks off also hides the banner; em
  dashes in the generated INSTALL.txt replaced and covered by NoEmDashTest;
  `*.key` git-ignored. No composer dependencies.

## 2026-12-21 - U2: upgrade page (0.4.0)
- Branch: feature/u2-upgrade-page (off main).
- **Task 1:** the build writes `MANIFEST.json` (+ `.sig` when the key is in the
  environment); `verify-release` checks it and `--require-signature` demands the
  signature; release.yml passes the key to the build step.
- **Task 2:** `Update\Upgrader`, `ReleasePackage`, `ReleaseManifest`, `UpgradeState`,
  `Maintenance`, `Http\MaintenanceMiddleware`; `osf.js` handles `maintenance`.
- **Task 3:** `/admin/upgrade` with preflight, upload, confirm, progress, result and
  rollback pages; the banner's Upgrade button; the security masking fix.
- **Task 4:** `bin/osf upgrade`, `upgrade:status`, `upgrade:rollback`.
- **Task 6:** version 0.4.0; README, INSTALL.txt, CONTEXT; actions/checkout v4 to v7.
- **Test results:** full PHPUnit suite green - 855 tests, 5181 assertions. Also run
  for real on a copy: releases built and signed with a throwaway key, upgraded,
  rolled back and failed on purpose under Apache with opcache, in Firefox and with
  the CLI. Forms answered 503 during the upgrade and recovered. With the document
  root one level too high, `.osf-previous/`, `var/upgrade/` and `var/backups/` gave 403.
  osf.js checked in Firefox: maintenance message, sending again, expired token.
- **Not tested:** a real cPanel host; MySQL (see below).
- **Deviations / notes:**
  - The swap moves openSendForm's own top-level entries, not "everything except
    var/": in the shared public_html layout that would have moved other sites.
  - The database backup is restored only if the upgrade changed the schema, so a
    rollback doesn't lose submissions for nothing.
  - Sign-in and sign-out stay open during maintenance, or an admin who was signed out
    could not finish the upgrade.
  - `osf.js`: a token used the moment it arrives is silently dropped by the server, so
    the existing `token_expired` retry lost messages. It now waits 4 seconds.
  - Found, not fixed: MySQL installs have never worked (QUESTIONS.md).
  - No composer dependencies.

## 2026-12-21 - Canary through Turnstile (0.4.1, PARTIAL: Task 1 of 4)
- Branch: fix/canary-turnstile-backup-prune (off main). Session cut short by a
  usage limit; not merged, not released.
- **Root cause:** not a missing or late secret. `MONITOR_SECRET` was only ever read
  by the store stage, to mark the row synthetic; `TurnstileStage` had no knowledge of
  the canary, so on a Turnstile form every probe got `turnstile_required`. No test
  ran the canary against a Turnstile form.
- **Task 1:** `Security\MonitorStamp`, a one-time HMAC stamp sent as
  `_osf_monitor_stamp`. A valid one skips only the Turnstile stage and marks the
  submission synthetic. Used nonces are kept in `rate_counters`, so no migration.
- **Test results:** full PHPUnit suite green - 863 tests, 5206 assertions.
- **Not done:** Task 2 (quiet cron), Task 3 (backup pruning), Task 4 (version, README,
  INSTALL.txt), PR, merge, tag and release.

## 2026-12-21 - Quiet cron, backup pruning, 0.4.1 (Tasks 2 to 4, completes the entry above)
- Branch: fix/canary-turnstile-backup-prune (off main).
- **Task 2:** `monitor:run --quiet` prints only when `state_changed` is set (canary
  ok<->fail, or a passive transition). Output without `--quiet` is unchanged.
- **Task 3:** the upgrade's cleanup step keeps the 3 newest database copies in
  `var/backups/`. `-before-rollback` copies count, as they hold submissions too. The
  current upgrade's backup is always kept, files with other names are left alone, and
  a file that cannot be deleted never fails the upgrade.
- **Task 4:** version 0.4.1; README, INSTALL.txt, CLI help, CONTEXT, QUESTIONS (backup
  pruning closed).
- **Test results:** full PHPUnit suite green - 868 tests.
- **Not tested:** the canary against live Cloudflare or the production host.
- **Deviations / notes:** no composer dependencies, no migration.

## 2026-12-21 - Upgrade visibility, sodium fallback, mailbox check (0.4.2)
- Branch: feature/upgrade-visibility-monitor-polish (off main).
- **Task 1:** "Upgrade" in the account menu, with a dot there and on the user name
  when an update is known (warning, or danger for any newer security release).
- **Task 2:** `SignatureVerifier` and `verify-release` fall back to
  paragonie/sodium_compat (authorised; ^2.6, no further packages). The preflight row
  is informational. Tests run both paths.
- **Task 3:** the Upgrade page names the exact zip with a download button, warns about
  the "Source code" downloads, and recognises one when it is uploaded.
- **Task 4:** `MailboxChecker` + `SmtpSession`: on saving Email settings, in the
  installer's Email step and with "Check" on the Email tab.
- **Task 5:** canary failures name their cause in monitor:run, monitor:status, the
  Status tab and the alert email. A recorded error also ends the wait at once.
- **Task 6:** `MonitorService::headline()` words the heading from what changed.
- **Task 7:** the notification footer links to https://opensendform.com.
- **Task 8:** version 0.4.2, README, INSTALL.txt. The discard-filter recipe closes the
  "service mailbox retention" housekeeping item.
- **Test results:** full PHPUnit suite green - 916 tests, 5398 assertions. Also run
  for real: the mailbox check against Mailpit (no message arrived) and a scripted SMTP
  server (550, 252, 451, dropped, closed port); signature checks with PHP started
  without sodium; the account menu and Upgrade page in Firefox, dark and light.
- **Not tested:** the mailbox check against a real cPanel mail server.
- **Deviations / notes:**
  - **Zip size (added):** sodium_compat took the zip from 888 KB to 1,135 KB. The
    installed version's preflight wants an upload limit of zip + 1 MB, so hosts on PHP's
    default 2M would have been blocked from this upgrade. The build now leaves out
    library docs, tests and PHPMailer translations (979 KB), and `verify-release` fails
    above 1 MB.
  - The discard filter deletes all mail to the address, which would hurt an owner who
    reads mail there. The guidance says so and gives a filter for only the canary's mail.
  - A GitHub zip is recognised by its contents too (src/Version.php, no vendor/ or
    manifest), so an unrelated zip is not mislabelled. The file it names carries the
    version from the zip's folder, or X.Y.Z when that would not be an upgrade.
  - When the latest known release is the installed one, step 2 still names the file but
    says there is nothing to upgrade. An older result counts as no result.
  - The SMTP error text has no reply code, so a temporary refusal such as greylisting
    is told from a rejected address by its wording.
  - The "Healthy" heading no longer claims that there are no delivery problems, only
    that nothing changed: a form that keeps failing is not a transition.

## 2026-12-21 - Sub-navigation for Status and Email, dependency security updates (0.5.0)
- Branch: feature/subnav-layout-deps-security (off main).
- **Task 1:** `Admin\SubNav`, `_subnav.php`, `.osf-subnav*` in admin.css (stacks below
  56rem). CLAUDE.md records the amended "no sidebars" rule.
- **Task 2:** Status split into environment, security, mail, database, updates, upgrade,
  monitoring and scheduled-tasks. Its former "Operations" section was four subjects, so
  it became four pages. `POST /admin/status/update-check` is now
  `/admin/status/updates/check`.
- **Task 3:** Deliverability moved under Email. `/admin/mail*` is now
  `/admin/email/settings*`.
- **Redirects (301):** `/admin/status`, `/admin/email`, `/admin/mail`,
  `/admin/deliverability`, `/admin/upgrade` and its `/confirm`, `/progress`, `/rollback`.
- **Task 4:** the download step is always a secondary button with an icon.
- **Task 5:** phpmailer/phpmailer 6.12.0 to 7.5.0, slim/slim 4.15.2 to 4.16.2, slim/psr7
  1.8.0 to 1.9.0. Nothing else changed. PHPMailer needed a **major version jump**: its
  advisories are fixed only in 7.4.0 and later. It still runs on PHP 8.1, and no app code
  had to change.
- **`composer audit` before:** "Found 16 security vulnerability advisories affecting 3
  packages":
  - phpmailer/phpmailer `<7.4.0` (medium, PKSA-b33s-bn63-h4tb): The Priority property is not validated, permitting header injection
  - phpmailer/phpmailer `<7.4.0` (low, PKSA-21th-zvqq-b2bv): PHPMailer will read any additional data in the input buffer after a TLS session is started with STARTTLS, which can result in the excess data appearing inside the TLS tunnel
  - phpmailer/phpmailer `>=6.10.0,<7.4.0` (unrated, PKSA-51px-gtvc-vk5w): Possible address injection when using SMTPUTF8 with non-SMTP mailers (e.g. mail())
  - phpmailer/phpmailer `<7.4.0` (medium, PKSA-myn3-jcvj-22v7): Punycoded IDN addresses malformed due to using a mismatched CharSet could allow additional attacker-provided addresses to be used for sending
  - phpmailer/phpmailer `<7.4.0` (medium, PKSA-2r9k-94qj-6kdr): Backslashes in attachment filenames are not escaped
  - phpmailer/phpmailer `<7.4.0` (unrated, PKSA-6c61-wy13-fpmh): The html2text() method is vulnerable to ReDoS due to possible catastrophic backtracking in the pattern used to strip HTML tags.
  - phpmailer/phpmailer `<7.4.0` (unrated, PKSA-bh9d-34gq-tsdz): The type property is not sufficiently validated, permitting header injection in MIME sub-parts
  - phpmailer/phpmailer `<7.4.0` (medium, PKSA-56fq-xq4n-gc7r): The DKIM_selector, DKIM_domain, and DKIM_identity properties are not validated, permitting header injection
  - slim/psr7 `<=1.8.2` (low, PKSA-r9yd-gbhj-srfh): Cookie domain and path values can add attributes to the Set-Cookie header
  - slim/psr7 `<=1.8.2` (low, PKSA-w85c-m7df-q6d7): withAddedHeader() changes the headers of the original request or response
  - slim/psr7 `<=1.8.2` (medium, PKSA-7d6m-g4rf-88yj): Header name normalization lets clients set headers that a reverse proxy removes
  - slim/psr7 `<=1.8.1` (medium, PKSA-65yb-c145-gcjj): Host confusion in `Slim\Psr7\Uri`: `getHost()` can disagree with the URI authority
  - slim/psr7 `<=1.8.0` (medium, PKSA-zykt-xms8-bbtz): Exponential CPU usage when parsing nested uploaded files
  - slim/slim `>=4.2.0,<4.16.2|>=3.0.0,<3.13.3` (high, PKSA-p55t-1313-qvrh): XML entity expansion denial of service in XML request body parsing
  - slim/slim `>=4.0.0,<=4.16.0|>=3.0.0,<=3.13.1` (low, PKSA-r7qg-hw1f-x6dx): _METHOD override to safe HTTP methods allows CSRF bypass
  - slim/slim `>=4.0.0,<=4.15.2` (medium, PKSA-xwmv-mqct-4cwz): Route Constraint Bypass via Double Percent-Decoding (>= 4.0.0, <=4.15.2)
- **`composer audit` after** (also with `--no-dev`): "No security vulnerability advisories
  found."
- **Task 7:** version 0.5.0, README, INSTALL.txt; the dependency question is closed.
- **Test results:** full PHPUnit suite green - 954 tests, 5762 assertions. Also run for
  real in Firefox with releases signed by a throwaway key: 0.4.2 upgraded to 0.5.0 from
  0.4.2's own page and rolled back, every sub-nav page at four widths without horizontal
  scroll. Through Mailpit on 0.5.0: a test email, a form submission, the mailbox check
  and the canary.
- **Not tested:** a TLS or authenticated SMTP server with PHPMailer 7; a real cPanel host.
- **Deviations / notes:**
  - **One old POST address is still answered, during an upgrade only.** The page open in
    the browser during an upgrade from 0.4.x belongs to 0.4.x and goes on posting to
    `/admin/upgrade/step` after the swap. With nothing there, the upgrade would stall with
    the forms paused until the admin reloaded. While maintenance mode is on, that POST gets
    a 303 to the new page and does nothing else. The route itself is removed.
  - After an upgrade or rollback the browser goes to `/admin/upgrade/progress`, because
    after a rollback to 0.4.x the new address does not exist.
  - The redirects are sent with `no-store`, so a browser does not keep them after such a
    rollback.
  - When the newest release is known but has no zip attached, the button opens that
    release's page. The brief covered only "no check result".
  - The "Back to Status" link on the Upgrade page is gone: the sub-navigation replaces it.
  - A Lucide `database` icon was added to the vendored set.

## 2026-12-21 - GitHub layout widths, sub-nav marker, email footer, update checks (0.5.1)
- Branch: feature/github-layout-polish (off main).
- **Task 1, Primer values.** Read from the published npm packages @primer/react 38.50.0,
  @primer/css 22.3.5 and @primer/primitives 11.10.1. The React and CSS versions of
  PageLayout agree on every value used:

  | Value | Below 768px | From 768px | From 1012px | Source |
  | --- | --- | --- | --- | --- |
  | Breakpoints | - | 48rem | 63.25rem | primitives `dist/css/functional/size/breakpoints.css` (medium, large); css `support/variables/layout.scss` (`$width-md`, `$width-lg`) |
  | Max content width | 1280px | 1280px | 1280px | react `src/PageLayout/PageLayout.module.css` (`data-width='xlarge'`), the default in `dist/PageLayout/PageLayout.js`; css `layout/container.scss` (`.container-xl`) |
  | Gutter left and right | 16px | 16px | 24px | react `PageLayout.module.css` (`--spacing-normal`, the default padding); css `layout/page-layout.scss` (`.PageLayout--outerSpacing-normal`) |
  | Sub-nav width | full, stacked | 256px | 296px | react `PageLayout.module.css` (`--pane-width-medium`), the default width; css `support/variables/layout.scss` (`$sidebar-width` md, lg) |
  | Sub-nav to content | 16px (rows) | 16px | 24px | react `PageLayout.module.css` (`--spacing-normal`, default columnGap and rowGap); css `page-layout.scss` (`.PageLayout--columnGap-normal`, `--rowGap-normal`) |

  The React source was read from the source map shipped in the package
  (`dist/PageLayout/PageLayout-12d37225.css.map`). In rem: 80, 1 / 1.5, 16 / 18.5, 1 / 1.5.
  As in Primer's PageLayout the gutters come on top of the 1280px. Nothing in Primer changes at
  1280px or 1400px for these values. `.container` is still the one rule for both header
  rows and the body of every page.
- **Task 2:** the active sub-nav marker uses `--osf-accent-emphasis`; the tab stays orange.
- **Task 3:** "Relayed by {host}" and "Powered by openSendForm" in both parts of the email.
- **Task 4:** checks every 6 hours with If-None-Match, and on opening Updates or Upgrade
  when the last attempt is 5 minutes old. "Up to date" and "nothing to upgrade" now
  need a successful answer from the last 5 minutes.
- **Task 5:** zip 997 KB to 930,268 bytes, by leaving out sodium_compat's post-quantum
  algorithms (ML-DSA, ML-KEM, X-Wing) and its namespaced aliases. Cap 1.5 MB.
- **Task 6:** version 0.5.1, README, INSTALL.txt.
- **Test results:** full PHPUnit suite green - 962 tests, 5822 assertions. Also run on the
  unpacked zip: 22 pages in Firefox at 14 widths from 320 to 1920px (alignment, widths,
  gaps, no horizontal scroll); a form submission and the canary through Mailpit;
  `update:check` against GitHub; and a real release signature checked with PHP's sodium
  extension off.
- **Not tested:** a real cPanel host; GitHub's signed-in settings page (it needs an account, so
  the published packages are the only source).
- **Deviations / notes:**
  - **The missing newline in `update:check` could not be reproduced.** Every release since
    the command was added (0.3.0) writes each line with its own newline, and the live output
    has them. The likely cause is the terminal or the copy. The text now comes from
    `UpdateChecker::report()`, with a test for the exact lines.
  - **GitHub counts 304 answers** for requests without a token (QUESTIONS.md).
  - The preflight's margin went from 1 MB to 0.5 MB, or the new cap would not have fitted a
    2M limit (QUESTIONS.md).
  - The two-factor setup page scrolled sideways on phones, from before this sprint. Fixed
    under 1e: long inline code now wraps and the six code boxes can shrink.
  - The sub-nav now stands beside the content from 768px, as on GitHub; before, from 896px.

## 2026-12-21 - 2FA audit and recovery code UX (0.5.2)
- Branch: fix/2fa-audit (off main).
- **Root cause of the regenerate failure: the form was sent twice.** On that form admin.js
  replaced the code field with six boxes that send the form by themselves on the last digit.
  Pressing "Regenerate recovery codes" as well sent it again while the server was still busy
  (it computes ten argon2id hashes, slow on shared hosting). The first request was
  accepted and replaced the codes, but the browser dropped that answer. The second carried
  the same code, so replay protection refused it, worded as "That code did not match".
  A fresh code went the same way each time. Disable had a plain field without auto-submit,
  so it worked.
  - **The same fault explains the missing recovery codes.** At enrolment the first request
    turned 2FA on and answered with the codes; the second was redirected to the 2FA page.
    The codes were never on screen.
  - Reproduced on 0.5.1 with a CPU-limited server and a click 150 ms after the last digit:
    Chromium and WebKit sent both forms twice and ended without codes; Firefox ignored the
    second submit. That this is what happened on production is inferred: the access log would
    show two POSTs to `/admin/totp/recovery-codes/regenerate` within a second or so, 200 then 401.
  - The architect's hypothesis was half right: the replay check refused the code and the
    message was misleading. But the code had been used by the same click, not by the sign-in.
    Field names, form wiring, the verifier and the drift window were not at fault.
- **Task 1, audit.** As found in 0.5.1; every web flow checked CSRF correctly (400,
  nothing used up) and the drift window was the current step +/- 1 everywhere.

  | Flow | Verifier in 0.5.1 | Replay | Fields | Message for a refused code | Finding |
  | --- | --- | --- | --- | --- | --- |
  | Enrol | `Totp::matchedCounter` directly | recorded, not checked (new secret) | `code` | "That code did not match. Try again." | own code path; double send loses the codes |
  | Sign-in, code | `AuthService::acceptTotpCode` | checked | `code` | "Invalid code." | a used code looked wrong; double send harmless |
  | Sign-in, recovery code | `AdminRepository::consumeRecoveryCode` | hash removed | `code` | "Invalid code." | two sign-ins at once could share one code |
  | Regenerate | `acceptTotpCode` | checked | `code` | "That code did not match. Try again." | **the reported fault**; no password asked |
  | Disable | `acceptTotpCode` | checked | `current_password`, `code` | "That authentication code did not match." | worked; a used code looked wrong |
  | Upgrade upload, rollback | `acceptTotpCode` | checked | `current_password`, `code` | "did not match, or was already used" | own copy of the password check |
  | `admin:reset-2fa` | none (shell access) | marker cleared | - | - | correct |

  Also found: the replay check read and then wrote in two statements, so two requests from
  different sessions could both use one code. Email, password and admin-delete changes ask for
  the password only; they are not 2FA actions and were left as they are.
- **Task 2:** `TotpVerifier` and `TotpCheck` are used by every flow. Checking and recording a code
  is one SQL statement; so is using up a recovery code. `AuthService::reauthenticate()` asks for
  password and code for regenerate, disable, upgrade upload and rollback, from one partial.
- **The fix for the double send:** forms that take a code carry `data-submit-once`, and
  admin.js ignores a second submit while the first is under way. Regenerate now has the plain
  code field, since a password goes with it.
- **Task 3:** the codes page, remaining count, explanation and warning at 2 or fewer. A
  warning-toned flash was added to admin.css. Copy all and Download already existed.
- **Task 4:** `TwoFactorFlowsTest` runs every flow over HTTP with real codes and a fixed clock;
  `TotpVerifierTest` covers the verifier. `tests/browser/2fa-double-submit.mjs` checks the double
  send in Firefox, Chromium and WebKit; it fails on 0.5.1 and with the guard removed.
- **Task 5:** version 0.5.2, README sections on 2FA and recovery codes.
- **Test results:** full PHPUnit suite green - 1013 tests. Browser check green in all three.
- **Not tested:** the operator's own server and browser; password managers that fill in codes.
- **Deviations / notes:**
  - A recovery code is "marked used" by deleting its hash, as before; the count is what is left.
  - Posting an enrolment again when 2FA is on says "Two-factor authentication is already on."
  - `data-submit-once` is also on the upgrade upload and rollback forms, which use the same
    re-authentication.
  - Two open points in QUESTIONS.md (rate limit, double click without JavaScript).

## 2026-12-21 - Rate limit on re-authentication (0.5.3)
- Branch: fix/reauth-rate-limit (off main). Crash recovery: a prior session's stash/branch
  for this task was looked for first; none existed (clean `main`, no stashes, no other local
  branches), so there was nothing to recover or discard.
- **Task 1, audit.** `AuthService::reauthenticate()` (password + code) is called from four
  places: `AdminController::regenerateRecoveryCodes`, `disableTotp`, and
  `UpgradeController::upload`, `rollback`. Auditing every `current_password` field beyond
  that list turned up two more, confirmed by the 0.5.2 audit's own table ("Email, password
  and admin-delete changes ask for the password only; they are not 2FA actions"):
  `AccountController::updateEmail`, `updatePassword`, and `AdminsController::delete`. All
  six now share login's rate limit.
- **Task 1, implementation.** `AuthService::reauthenticate()` now hits the SAME buckets as
  login before verifying anything: `adminlogin:ip:`/`adminlogin:email:` for the password
  (shared with `attemptLogin()`), then, only if 2FA is on, `admintotp:admin:`/`admintotp:ip:`
  for the code (shared with `verifyTotp()`). A new `reauthenticatePassword()` factors out
  just the password half for the three flows that never collected a code; `reauthenticate()`
  now calls it for its own password step rather than duplicating the buckets. Both return
  `AuthService::RATE_LIMITED_MESSAGE` ("Too many attempts. Please try again later."), word
  for word what login and the login TOTP step already say. The four controllers that render
  a page with a status code map that message to 429 (401 otherwise); the account email/
  password screen is flash + redirect either way, unchanged. Every caller now threads the
  resolved client IP (the same `ClientIpResolver` login uses) so the bucket key matches
  regardless of which page a client hits. No reset was added anywhere a success did not
  already clear something pre-0.5.3 - the fixed-window counter simply expires with its
  window, matching login's own behaviour exactly.
- **Task 1d.** The JS-off double-click edge case on regenerate was left exactly as it was.
- **Task 2:** `AuthServiceTest` gained 18 tests covering `reauthenticate()` and
  `reauthenticatePassword()` directly: wrong password/code triggers the shared lockout,
  failures on login and on re-auth add up together in both directions, both per-admin-
  email and per-IP buckets are enforced independently, the message matches login's
  verbatim, and a success resets nothing a login success would not already have left
  alone. HTTP-level coverage (`UpgradeHttpTest`, `AccountAdminsHttpTest`) adds 7 more,
  proving each real route is wired to the shared buckets end to end, including upload/
  rollback when no upgrade has even started yet (the message is swallowed by a redirect,
  but the hit still counts).
- **Task 3:** version 0.5.3 (+ `VersionTest`), README rate-limit table gained a note that
  these six actions share login's counters, QUESTIONS.md 0.5.2 item 1 closed.
- **Test results:** full PHPUnit suite green - 1035 tests (was 1013; +22 for this sprint).
- **Deviations / notes:**
  - The two password-only flows (account email/password, admin delete) were NOT changed
    to also demand a TOTP code - the task asked to share the rate limit, not to add a new
    authentication factor where none existed. Recorded in QUESTIONS.md for the architect.

## 2026-12-22 - Retire the devcontainer, develop natively on macOS
- Branch: chore/native-dev-environment
- Tasks: checked extensions (all present on MacPorts PHP 8.3.38); `composer install` and
  `npm ci` from the lock files; var/config.php (gitignored, backed up to _to-delete/)
  pointed from the container path and host `mailpit` to the native path and `localhost`;
  native Mailpit verified with a real submission (message arrived on :8025); `composer serve`
  verified on PHP 8.3; browser checks run natively (Firefox, Chromium, WebKit installed);
  `.devcontainer` deleted and its references removed (release exclusion lists now name
  `_to-delete`); `_to-delete/` gitignored; CLAUDE.md and README development section rewritten.
- Test results: first native run 1035 tests, 9 errors + 15 failures, all from one cause
  (below); with TMPDIR set to the real path, OK (1035 tests, 6386 assertions).
- Deviations: `composer test` now sets TMPDIR (dev script only, no test changed); `composer serve`
  binds 127.0.0.1 instead of 0.0.0.0 ('localhost' bound IPv6 only, and the browser checks
  use 127.0.0.1). Historical HISTORY/QUESTIONS entries mentioning the devcontainer are
  left as written.
- Defect found (not fixed, out of scope): see QUESTIONS.md.


## 2026-12-22 - Config writes through symlinked folders, 2FA browser check
- Branch: fix/config-writer-symlink
- Tasks: `ConfigWriter::atomicWrite` and the same code in `InstallerService::atomicWrite` now
  compare against `realpath()` of the target folder, with a clear error if it cannot be
  resolved; `tests/Install/SymlinkedFolderTest.php` added; TMPDIR removed from `composer test`;
  `2fa-double-submit.mjs` waits for an unused TOTP window; three QUESTIONS.md items resolved.
  Searched the other tempnam, realpath and path-prefix code: no other instance of the defect.
- Test results: full suite OK on macOS without TMPDIR (1039 tests, 6402 assertions).
  Browser check: all three engines passed, two runs back to back.
- Deviations: waiting for a fresh window alone could not make the browser check pass. The
  shared login and re-authentication limit (0.5.3) stops the second browser, so the script
  header now tells you to start the test server with raised RATE_LOGIN_*/RATE_TOTP_* limits.
  The README line about running one browser at a time was updated to match.


## 2026-12-22 - Docs site foundation and go-live
- Branch: feature/docs-site-foundation
- Tasks: Astro Starlight site in docs/ (astro 7.5.3, @astrojs/starlight 0.43.4, sharp 0.35.6);
  `bridge.css` maps Starlight's variables to the app's tokens; landing page; guides overview,
  reinstall, turnstile and local-testing; `check-dist.mjs` with its own tests; `DocsSiteTest`
  (docs URLs in the app, colours, em dashes) and `ReleaseContentsTest`; `docs` on both release
  exclusion lists, and the verifier refuses `node_modules` and `package.json` at any depth;
  `docs.yml` builds on PRs and deploys from main; CLAUDE.md and README sections.
- How the guides were checked: labels and paths read from the code; the "keep your forms"
  reinstall was carried out on a scratch installation (form key and old admin kept, same email
  refused, config replaced); Cloudflare's current documentation read, and its verify API called
  with test and invalid secrets.
- Test results: full PHPUnit suite OK (1052 tests, was 1039). Docs build and check OK, 17 checker
  tests OK. Release zip built and verified (934,799 bytes, nothing from docs/). Playwright at 375px
  and 1280px, dark and light: no overflow, all text at least 4.5:1, no third-party requests.
- Deviations:
  - The landing page lists SQLite only and says that MySQL does not work (QUESTIONS.md, U2).
  - Local testing also covers Mailpit, because the app's link sits beside "Use test settings".
  - The app has no favicon; the site builds one from the app's icon and `--osf-accent`.
  - In light mode, aside titles use the text colour: the status colours fail AA on their tints.
- Findings about the app are in QUESTIONS.md; no app behaviour was changed.


## 2026-12-22 - Install guide and landing page changes (same branch and PR)
- Branch: feature/docs-site-foundation
- Tasks: `/guides/install`, first in the sidebar and on `/guides/`; landing page headline, intro,
  button and meta description; new section "Designed for cPanel shared hosting"; repetition removed.
- How it was checked: release zip built, extracted to a scratch folder and installed in a real browser
  through all seven steps, with Mailpit as the mail server; both cron commands run; a form created,
  embedded on a page at another origin and submitted; the email arrived. Failures caused on purpose:
  wrong document root, missing `.htaccess`, `vendor/`, `pdo_sqlite`, `openssl`, `curl`, `mbstring`,
  read-only `var` and `var/data`, interrupted setup, wrong mail port. Access rules tested with Apache.
  cPanel steps read in cPanel's current documentation.
- Test results: full PHPUnit suite 1052 tests OK, docs build, link
  check and browser checks OK.
- Deviations: recovery codes are not shown during setup, so the guide covers two-factor sign-in after
  it. The landing page no longer mentions MySQL; the install guide does.
- Not tested, needs a real cPanel: see QUESTIONS.md and the sprint summary.


## 2026-12-22 - 0.5.4: hosting and Turnstile reliability
- Branch: fix/hosting-and-turnstile-reliability (PR #54 was merged first, with Joel's approval, because this
  sprint builds on its guides and findings)
- Tasks: Turnstile secrets checked on saving; set-up faults told apart from outages, recorded, shown and
  mailed once each way; missing curl and mbstring handled; hosting check reachable without a database; plain
  error page and a log entry instead of empty 500 pages; default ports in origins; test settings, embed panel,
  PHP version and cron wording; shared public_html layout removed from INSTALL.txt and README; README
  mismatches corrected; guides updated; version 0.5.4.
- Every defect was reproduced by a failing test first. Missing extensions are simulated in child processes
  with `disable_functions`; broken hosts by running public/index.php under PHP's own web server.
- Test results: full suite OK (1116 tests, was 1052). Docs build, link check and 17 checker tests OK. Release
  zip built and verified (943,311 bytes). Upgrade on a scratch installation, from the published 0.5.3 zip
  installed through its own installer: upgrade, rollback and second upgrade OK, forms and settings kept. The
  new zip was signed with a throwaway key that only the scratch copies trusted.
- Cloudflare's verify API was called with its test secrets and with invalid ones to record real answers.
- Deviations: the installer has no Turnstile fields, so there was nothing to check there. The contrast claim
  in QUESTIONS.md was measured again; more pairs than listed fall short, and the README names them.


## 2026-12-23 - Landing page hero illustration (docs/ only)
- Branch: feature/hero-form
- Tasks: `HeroForm.astro` from the approved code; a Starlight Hero override that shows it on the landing
  page only (beside the text from 50rem, at most 26rem; above the headline below that, 16rem). Headline,
  intro, buttons and the single h1 unchanged. No new dependencies.
- How it was checked: Chromium, Firefox and WebKit at 375, 768, 800, 1280px, dark and light, with and
  without reduced motion: top, halfway, end, back at the top; no overlap, horizontal scroll or idle
  movement, and reduced motion shows the still end state. Without JavaScript at 1280px the flat form
  shows. Layout shift 0 (Chromium). End-state headroom measured at 12 screen sizes.
- Test results: full PHPUnit suite 1116 tests OK, docs build, link check and 17 checker tests OK.
- Deviations: `RANGE` 0.35 -> 0.18 (`MAX_LAG` stays 64), so that the whole drawing is on screen at the
  end state on the landscape sizes measured. No value of the two achieves that on narrow screens.


## 2026-12-23 - Larger hero illustration and paper plane favicon (docs/ only)
- Branch: feature/hero-size-favicon
- Tasks (requested by Joel after seeing the live page): illustration 1.6 times the size (26rem -> 41.6rem,
  16rem -> 25.6rem, limited by the screen width on phones: 1.34 times at 375px); website favicon changed
  from an envelope to a paper plane (Lucide "send"). The app itself is unchanged.
- Test results: full PHPUnit suite 1116 tests OK, docs build, link check and three-browser checks OK.
- Note: the larger size narrows the headline column and no longer fits laptop screens; see QUESTIONS.md.
  CONTEXT.md's certificate open item was removed: https://opensendform.com now verifies.


## 2026-12-23 - Smoother hero movement and a wider hero (docs/ only)
- Branch: fix/hero-smooth-wide
- Tasks: the illustration eases towards the scroll position (frames stop once it arrives); its transform is
  set from page load; the 2px shift on load removed; `RANGE` 0.18 -> 0.22. From 50rem the hero keeps the
  page's left edge and runs to 1.5rem from the window's right edge; headline column up to 32rem (at most
  54%), illustration in the rest, up to 41.6rem.
- Test results: full PHPUnit suite, docs build, link check and three-browser checks. After one 100px wheel
  step the drift is spread over 21-22 frames, never backwards. How smooth it feels is for Joel to judge.
- Deviations from the plan: `RANGE` 0.22 rather than about 0.3 (header); headline column about 400px at
  800px wide, so that the illustration keeps its earlier size there. Merged and published without a
  further stop, as Joel asked.


## 2026-12-26 - Forms survive a blocked or broken connection
- Branch: feature/embed-resilience
- Why: security software on a host answered osf.js, token and submit requests with an HTML check page, sometimes
  with status 200. Forms then posted natively and the message was lost (host check report of the same day).
- Tasks: embed code without action and with a disabled button; inline starter (`templates/embed/starter.js`,
  7,155 bytes) that loads osf.js, probes with the token request and owns the connecting and failed states, quiet
  recovery, copy and email; `data-osf-load=focus`; `openSendForm.init()` and `astro:page-load`; token at least 4 s old
  and up to 10 s for Turnstile before each submit; distinct `osf:error` codes and `osf:ready`; one console warning
  per fault and a hint on local names; contact email per form (migration 013); neutral page at `/`; a new likely
  cause on the GET submit page; osf.js limit 16 -> 24 KB (24,068 bytes); README and manual test page.
- No code came from a fix/embed-reliability branch or pull request: neither exists.
- Bugs found on the way and fixed: after a refused email address, the next try with Turnstile failed once because
  its response was used up; Firefox's `moveBefore` takes the focus from a textarea; the 'Sent' dialog had an em dash.
- Test results: PHPUnit 1132 tests OK (was 1116). New `tests/browser/embed-resilience.mjs`: 47 checks in Firefox
  153 and Chromium 151, all passing (scratch database, faults by interception, Turnstile stubbed).
- Deviations: osf.js never submits natively, not even for allow_nojs (its code works natively when no script runs).
  Turnstile's own answer was stubbed at the token and submit endpoints, so nothing contacted Cloudflare.


## 2026-12-26 - Embed resilience: visible recovery, honest wording, minimum age
- Branch: feature/embed-resilience (pull request 59)
- Tasks: a visible line when a form reconnects by itself (starter and osf.js host); "could not confirm" wording
  when a submit request got no valid reply; `min_seconds` in the token reply; default embed code for allow_nojs
  with Turnstile; `updateForm` requires `contactEmail`; limits starter 8 KB (8,018 bytes), osf.js 26 KB
  (25,573); README, manual test page, rulings in CONTEXT.md, QUESTIONS.md 1, 2 and 5 resolved.
- Test results: PHPUnit 1135 tests OK. `tests/browser/embed-resilience.mjs`: 65 checks in Firefox 153 and
  Chromium 151, all passing. Screenshots in `_to-delete/embed-states/` (D-F are the reconnected states).
- Deviations: `updateForm` also requires `allowNojs`, as PHP allows no default before a required argument. The
  unconfirmed wording outlasts later failed retries (QUESTIONS.md, embed resilience 10). `attach` passes a second
  argument, `fail(code, sent)`, which older starters ignore. No new dependencies; no version bump.


## 2026-12-26 - 0.6.0: embed polish
- Branch: feature/embed-polish
- Tasks: embed code with a format number instead of the app version, plain osf.js address with a one hour cache and an
  ETag; Turnstile row; confetti per form (`public/embed/confetti.js`); code-change notices on the form page and in
  the list (`Embed\EmbedStatus`, migration 014 for both); install, turnstile and local-testing guides; README and
  manual test page; version 0.6.0 and release notes for site owners.
- Sizes: starter 8,006 bytes, osf.js 28,596, confetti.js 3,539.
- Test results: PHPUnit 1157 tests OK (was 1135). In Firefox 153 and Chromium 151: `embed-resilience.mjs` 94 checks
  (was 65) and the new `embed-admin.mjs` 10 checks, all passing. Docs build, link check and 17 checker tests OK.
  Caching checked with a local Apache 2.4.67, also compressed. The reserved space was measured with Cloudflare's
  real widget and its public test keys (visible and invisible): no movement. Screenshots in `_to-delete/embed-polish/`.
- Deviations: saving a form stays on its edit page. Small fixes outside the list, needed for the widths tested: the
  form key wraps, and the cards of the forms list use their full width on phones. `text/javascript`, the type newer
  Apache versions use, is now compressed too. An old event fallback was removed from osf.js to stay under its limit.
  Bug found and fixed: when osf.js arrived while a visitor was pressing Send, wrapping the form lost the click, so
  nothing was sent (in main since the embed resilience sprint, or earlier; it showed as random test failures).
  Three tests of the embed suite depended on the order of events and were made deterministic; each Firefox page now
  has its own browser, because pages that shared one timed out at random.
  No new dependencies.


## 2026-12-26 - Release v0.6.0
- Branches: feature/embed-polish (pull request 60, merged), chore/state-files-0.6.0
- Tasks: repository check (pull request 59 merged, nothing misplaced, no code from another project); release notes
  wording; QUESTIONS.md, embed polish 1 approved; merged, tagged v0.6.0 on the merge commit 29ab245; CONTEXT.md corrected.
- Test results: PHPUnit 1157 tests OK; CI passed on the pull request and on main. The release workflow passed, and put
  the notes file above the generated list as intended. The downloaded zip (969,941 bytes), signature and SHA256SUMS
  verify with `--require-signature`. The docs site deployed; the install and Turnstile guides describe 0.6.0.
- Deviations: none.


## 2026-12-27 - 0.7.0: instructions for AI coding tools
- Branch: feature/ai-integration
- Tasks: master file `templates/embed/osf-integration.md` (14,739 bytes); *Copy AI instructions* on the form page
  (`Embed\AiInstructions`), also selectable without JavaScript; `/osf-integration.md` and `/llms.txt` on the website,
  covered by check-dist; guides *Embed a form* and *Build with AI*, linked from the index, install guide, landing page
  and README; version 0.7.0 and release notes. The embed code is unchanged from v0.6.0 (starter.js, osf.js, EmbedCode).
- Examples checked in real projects outside the repository, sending a stored message in Firefox and Chromium: plain
  HTML, dialog, form added later, CSP, Astro 7 with ClientRouter, Hugo 0.173, React with Vite, Next.js 16, WordPress 7.2.
- Found: WordPress breaks the embed code in page content (QUESTIONS.md, AI integration 1).
- Acceptance test (new Claude Code session each time, a minimal Astro site, scratch installation, Turnstile stubbed):
  1. Passed every check, but not counted: the test setup had left the embed code as a file beside the site, and the
     session used it. The master's blocked-script test was unclear and was rewritten.
  2. Passed, in an isolated folder with only the instructions. The session retyped the script, without a mistake.
     Added: say so when it was retyped; the guide recommends saving the text as a file.
  3. Passed with the final file. One check first failed because it did not allow for the attribute that Astro's scoped
     styles add to every tag; the check was corrected, not the result.
- Test results: PHPUnit 1168 tests OK (was 1157). `embed-admin.mjs` 12 checks (was 10) and `embed-resilience.mjs` 94, in
  Firefox 153 and Chromium 151. Docs build, link check and 19 checker tests OK.
- Deviations: none in scope. No new dependencies.


## 2026-12-27 - 0.7.0: embed code that works in WordPress
- Branch: feature/ai-integration (pull request 62, not merged)
- Tasks: starter.js has no `&` and no `<` (8,292 bytes, limit now 8.5 KB), with a PHPUnit test for it; master file,
  both guides, README, manual test page and release notes: paste the whole code into one Custom HTML block; footer only
  as a fallback. `STARTER=v0.6.0` runs the embed suite with that release's starter. QUESTIONS.md, AI integration 1 resolved.
- WordPress 7.2, code entered through the real editors, Firefox and Chromium: Custom HTML block in Twenty Twenty-Five
  and Twenty Twenty-One (also after reopening and saving), classic editor on the Code tab (also after a visit to the
  Visual tab). In each: published script identical, connected, message stored, blocked osf.js explained with the text
  kept, recovered, second message stored. The 0.6.0 code failed in the block theme and the classic editor, as expected.
- Acceptance test repeated once with the new starter: passed. The session retyped the script, identical byte for byte.
  Firefox and Chromium at 375 and 1280 px: connected, message stored, blocked script empty and with typed text.
- Test results: PHPUnit 1169 tests OK. `embed-admin.mjs` 12 of 12 in both browsers. `embed-resilience.mjs`: Chromium 94
  of 94 in every run, with the new and the 0.6.0 starter. Firefox: all 94 passed with the 0.6.0 starter in the second
  full run; with the new starter each full run had one or two failures in the first half, different each time, and that
  half passed in later runs. Docs build, link check and 19 checker tests OK.
- Found: Firefox can lose a typed letter while osf.js wraps the form, also in 0.6.0 (QUESTIONS.md, AI integration 6).
- Deviations: not merged and not released, because the Firefox suite does not pass reliably and the fix is in osf.js,
  which was not to be changed.


## 2026-12-27 - 0.7.0: typing in Firefox, simultaneous messages, focus
- Branch: feature/ai-integration (pull request 62, not merged)
- Product faults fixed, all also in v0.6.0:
  1. ecf492b: Firefox lost typed or pasted text, or crashed the page, when osf.js wrapped a form in use. No `moveBefore`
     in Firefox any more. 12 of 12 single-line cases failed before; all 18 pass now, 60 tries each.
  2. 2affe2b: two first submissions in the same moment made the same rate counter row; one got a 500 and was not stored.
     Groups of 12 at once: v0.6.0 refused 7 of 1,200, this version 0 of 1,200, all stored.
  3. a962003: the dialog of one form took the focus from someone typing outside it.
- Tests: "typing while it connects" (current, 0.6.0 and old embed code; email, text, textarea; caret at the end and in the
  middle; three speeds and pasting), keys on the button while it moves into the Turnstile row, focus with two forms, two
  RateLimiter tests. `BROWSER=` and `TRACE=` options. Random failures classed in QUESTIONS.md, AI integration 7.
- Test results: `embed-resilience.mjs` five times in a row in each browser, one at a time: 114 of 114 every time. An earlier
  set of five also passed (113 checks), and was repeated because fix 3 changed osf.js. PHPUnit 1171 tests OK.
  `embed-admin.mjs` 12 of 12 in both browsers. osf.js 29,036 bytes (limit 29 KB).
- Not tested: the on-screen keyboard of a phone; simultaneous messages with MySQL.
- Deviations: not merged and not released, by Joel's instruction: the architect reviews fix 2 first.


## 2026-12-27 - Release v0.7.0
- Branches: feature/ai-integration (pull request 62, merged), chore/state-files-0.7.0
- Tasks: the architect approved 7e3d8ea, including the fix for simultaneous messages; pull request 62 merged; tagged
  v0.7.0 on the merge commit 81fc419; CONTEXT.md and QUESTIONS.md corrected.
- Test results: CI passed on the pull request and on main. The release workflow passed. The downloaded zip (979,046 bytes),
  signature and SHA256SUMS verify with `--require-signature`. The docs site deployed with the merge.
- Deviations: the docs for 0.7.0 were online for a short time before the release, because the merge came first.


## 2026-12-27 - Data protection core
- Branch: feature/data-protection-core (pull request open, not merged, not released)
- Tasks: all 14. Period of 1 to 5 days per form with an expiry per message; retries until then; content deleted on
  delivery; one sweep for every deletion, with and without cron; delivery state kept per form; no visitor addresses or
  browser details stored; redacted errors and logs; warnings by email and on the dashboard; migration 015; secure_delete
  and one compaction; submissions page; mailbox advice; Data protection rules; README, INSTALL.txt, guides, AI instructions.
- The four background claims were checked first and were true.
- Test results: PHPUnit 1219 tests OK. Docs build, link check and checker tests OK. Release zip builds and verifies.
  `embed-admin.mjs` 12 of 12 and `embed-resilience.mjs` 114 of 114 in Firefox 153 and Chromium 151. A first run with four
  suites at once on a loaded computer had 7 timeouts; the parts with failures passed when run again with less at once, and
  the same half passed on main.
- By hand: the published 0.7.0 code, on a database it made itself, upgraded with `bin/osf upgrade` to this branch and
  rolled back; the submissions afterwards were identical to before.
- Deviations: a local build of `dist/osf-php-v0.7.0.zip` (unsigned, not the published one) was overwritten by accident and
  put back with the same contents. Decisions beyond the prompt are in QUESTIONS.md, data protection core.
  CONTEXT.md stays over its 150 lines, as before.


## 2026-12-27 - Data protection guide, version 0.8.0
- Branch: feature/data-protection-docs (pull request open, not merged, not released)
- Tasks: all 8. Guide "Data protection and GDPR" with an inline SVG diagram, tables, checklist and sample texts; links from the README
  opening, landing page, guides index, sidebar, form page and llms.txt (which lists every guide by itself); version 0.8.0 and release
  notes; `DataProtectionGuideTest`, which builds every period in the guide from the constants and refuses any other.
- Each statement was traced to the code; the list is in the pull request. Statements about Cloudflare, the ICO, the EDPB and GitHub were
  read on their own pages on this date.
- Test results: PHPUnit 1224 tests OK, run in 6 parallel parts. Docs build, link check and 19 checker tests OK. `embed-admin.mjs` 12 of 12 in both browsers.
  Guide, landing page and guides index at 375 and 1280 px in both themes: no overflow, no console errors, no third-party requests.
- Deviations: none in scope. Open points in QUESTIONS.md, data protection guide.


## 2026-12-27 - Remembered devices, version 0.9.0
- Branch: feature/remember-device (pull request open, not merged, not released)
- Tasks: all 9. Sessions of 2 hours idle in var/sessions/; "Keep me signed in on this device for 30 days"; device list on the account
  page; every removal trigger; current password for a form's recipient, SMTP and From settings and adding an admin; guide, README and
  release notes; migration 016.
- Test results: PHPUnit 1309 tests OK, run file by file, 8 at a time. Docs build, link check and 19 checker tests OK.
  New `remember-device.mjs` and `embed-admin.mjs` (12 of 12) OK in Firefox 153 and Chromium 151. Release zip builds and verifies.
- By hand: the real 0.8.0 code signed in, this branch took over the same folder and cookie, then 0.8.0 again: signed in each time.
  The full upgrade is tested with the stand-in release of `ReleaseFixture` on a database that the 0.8.0 code made.
- Found by the tests: after a rollback a session started by a device was ended. Fixed.
- Deviations: none in scope. Decisions beyond the prompt are in QUESTIONS.md, remembered devices.


## 2026-12-27 - Turnstile box
- Branch: feature/turnstile-box, from the new release/forms (pull request to release/forms open, not merged, not released)
- Tasks: all 10. Embed format 2 with `data-osf-turnstile` and `data-osf-load="focus"`; turning Turnstile on or off always changes the
  code (EmbedStatus, form page, admin.js); the starter reserves the row and a box of the widget's exact size before any request; button
  left, widget right, stacked on narrow forms, also for old code; `data-osf-theme`; fade; no empty box after a failure.
- Measured on the real widget with Cloudflare's test keys, in Chromium 151 and Firefox 153: #f8f8f8, #313131, 300 x 65, 150 x 140.
- Fade test: kept. It starts when our wrapper gets the widget's size, only ever gets more visible, ends at full opacity, and the test check
  passes as before. A fade from the start of loading was over before anything was visible.
- Test results: PHPUnit 1314 tests OK. `embed-resilience.mjs` 150 of 150 and `embed-admin.mjs` 12 of 12 in both browsers; the Turnstile
  and connection checks again with the 0.6.0 and 0.9.0 starters OK. New `turnstile-real.mjs` OK in both browsers.
- Found by the tests: after an older osf.js from a cache, the next failure crashed the starter instead of showing the panel. Fixed.
- Sizes: starter.js 9,722 bytes, osf.js 30,713 bytes, just under the new limits.
- Deviations: a touch that only scrolls no longer connects the form (`click` instead of `pointerdown`). README prose, guides and AI
  instructions were not updated, as the prompt says; the sentences that are no longer true are listed in QUESTIONS.md, Turnstile box, 12.


## 2026-12-28 - Privacy notice, consent tick box, AI instructions 3
- Branch: feature/privacy-notice, from release/forms (pull request to release/forms open, not merged, not released)
- Tasks: all 9. Website owner and privacy policy address per form, in the panel and in `bin/osf form:create` and `form:privacy`; the notice
  in every embed code; the optional consent tick box with its own text; each changed line offered by itself; migration 017; AI instructions
  version 3 (18,335 bytes, limit 18 KB); data protection, embed, Build with AI and Turnstile guides, README, manual test page.
- Acceptance: the AI instructions were followed in a scratch Astro site with its own light and dark switch, on Cloudflare's test keys, with
  real sends to Mailpit in both browsers. Unclear, and fixed: the rule for rounded corners had no effect in Astro's scoped styles; no
  example of how a script sets the theme; the website's CSS stretched the tick box; it was not said that the owner, the policy and the tick
  box must be settled before building, as they change the code; the Astro example read as if only the fields belong in the form. The
  project was removed.
- Test results: PHPUnit 1487 tests OK, run file by file, 6 at a time. Docs build, link check and 19 checker tests OK. `embed-admin.mjs` 13 of 13 in
  both browsers. `embed-resilience.mjs` 157 of 157 in Firefox 153 and 156 of 157 in Chromium 151: one check
  ("submit answered with HTML 403") timed out while a build ran beside it, and passed 4 of 4 times when repeated.
- Deviations: a link in the form no longer connects it (starter). Decisions beyond the prompt are in QUESTIONS.md, privacy notice.


## 2026-12-28 - Form page, version 0.10.0
- Branch: feature/form-page, from release/forms (pull request to release/forms open, not merged, not released)
- Tasks: all 10. New embed panel with a short code box and the copy button inside it; a copy by hand is recorded; "My website is up to date"
  in each notice; the old panel's explanations in the embed guide (two parts, visitors without JavaScript, events; the variables were there);
  short help texts; "Website addresses"; sending without JavaScript greyed out with Turnstile; five groups; version and release notes.
- Upgrade test: the published 0.7.0 zip, installed with its web installer, with two forms and one sent, one failed and one dead message, all
  made by 0.7.0 itself. Upgraded in the admin panel with the built 0.10.0 zip, then rolled back there. Forms, messages and tables were as before
  the upgrade, and a new message was delivered after each step. The zip was signed with a throwaway key that only the scratch copy trusted,
  as the real key is only on GitHub.
- Test results: PHPUnit 1488 tests OK. `embed-admin.mjs` 20 of 20 and `embed-resilience.mjs` 157 of 157, each in Firefox 153 and Chromium 151.
  `remember-device.mjs` OK. Docs build, link check and 19 checker tests OK. Release zip builds and verifies.
- Deviations: none in scope. Decisions beyond the prompt are in QUESTIONS.md, form page.


## 2026-12-28 - Buttons for the days that undelivered messages are kept
- Branch: feature/retention-buttons, from release/forms after the form page was merged (pull request to release/forms open, not merged)
- Task: the number box for `retention_days` is five joined radio buttons, `.osf-segmented` in admin.css; release note and screenshots.
  Server checks and saving are unchanged.
- Test results: PHPUnit 1489 tests OK. `embed-admin.mjs` 21 of 21 in Firefox 153 and Chromium 151, with keyboard, focus ring, contrast, 280 to
  1280 px, both themes and no JavaScript. Computed styles of other fields are the same with and without the new rules.
- Before this, on release/forms with the form page: every script in tests/browser passed. `2fa-double-submit.mjs` first failed because it was
  run without the raised limits that its header asks for, and then while the computer was overloaded; alone and as documented it passes.
- Deviations: README and guides do not describe the number box, so nothing changed there. The selected text is the accent colour mixed with 20% of
  the text colour: the accent alone has a contrast of 4.18 on the light theme, under 4.5.


## 2026-12-28 - Edit form page, version 0.11.0
- Branch: feature/edit-form-page, from main (0.10.0 released). Pull request to main open, not merged, not released.
- Tasks: A bar, B switch, C settings, D code section, E contact email removed, F System tab, each in its own commit; then guides, README,
  release notes. Migration 018. AI instructions version 4.
- Upgrade test: a scratch installation made by the published 0.10.0 zip and its own code (command line setup, not the web installer), with a
  form with Turnstile, one with a contact email, a plain one and one never copied. Upgraded and rolled back in the admin panel. After the
  upgrade every form had the right state and Turnstile stayed on; after the rollback forms and tables were as before. The plain form
  delivered to Mailpit at each step, and the form with Turnstile asked for the check each time. The zip was signed with a throwaway key that
  only the scratch copy trusted.
- Test results: PHPUnit 1506 tests OK. `form-page.mjs` (was `embed-admin.mjs`) 27 of 27 in Firefox 153 and Chromium 151.
  `embed-resilience.mjs` with the current starter 163 of 163 in Chromium, 162 of 163 in Firefox: "autofilled and sent at once" timed out while other
  checks ran beside it, and passed 3 of 3 times alone. With the 0.6.0 and 0.7.0 starters 138 of 138 and with 0.10.0 163 of 163, both browsers.
  `remember-device`, `2fa-double-submit`, `rhythm-check`, `content-width-check` and `header-surface-check` OK. `turnstile-real` not run: the box did
  not change. Docs build, link check and 19 checker tests OK. The zip is about 1,029,400 bytes.
- Deviations: none in scope. Decisions beyond the prompt are in QUESTIONS.md, edit form page.
- After Joel's review: all decisions confirmed, and local addresses without a scheme now get http://.

## 2026-12-28 - Success message, last row, fade and rate limiter, version 0.12.0
- Branch: feature/success-message, from main (0.11.0 released). Pull request to main open, not merged, not released.
- Tasks: all 6, and the addition that Joel approved during the sprint (A to F): starter.js and the embed code may change, embed format 3, version
  0.12.0 instead of 0.11.1.
- One success message over the hidden form; confetti from Send another; the last row with the box left and the button right; `<small>` in the
  notice; square box; older starters keep their row; AI instructions version 5 (18,773 bytes, limit 19 KB); guides, README, manual test page.
- Fade with the real widget and Cloudflare's test keys, frame by frame: clearly visible (three or more steps between 10% and 90%) in 10 of 10 in
  Chromium and 10 of 10 in Firefox, twice in a row. Kept.
- Rate limiter: 50 simultaneous requests to a server with 50 workers: exactly 5 of 50 allowed with a limit of 5 for sign-in, two-factor codes
  and submissions, no errors. The same test with the old limiter let 6 sign-ins through in one of two runs.
- Test results: PHPUnit 1512 tests OK, run file by file, 6 at a time. `embed-resilience.mjs` with the final code: 195 of 195 in Firefox 153 and in
  Chromium 151, which includes the checks of old code without a starter; with the 0.10.0 starter 184 of 184 in Chromium.
  `form-page.mjs`: 26 of 27 in Chromium and 25 of 27 in Firefox; the two that failed (a test that did not know `<small>`, and one that timed out
  beside other work) passed when repeated. `turnstile-real.mjs` OK, before two last small changes in `osf.js` that do not touch the fade.
  Docs build, link check and 19 checker tests OK.
- Joel reduced the testing at the end: no full run of the final code with the 0.6.0, 0.7.0 and 0.11.0 starters, no recordings, four screenshots. A
  full run with those starters just before the last fix showed one fault, an invisible widget with older code moved the button to the right.
  It was fixed and that check passed with all four old starters in both browsers. The other failures there were checks of the new
  layout, which do not apply to older code and are now left out, and one timeout that passed when repeated.
- Deviations: `osf.js` was at its limit, so some code for very old browsers and some comments were shortened; behaviour is the same.
  Decisions beyond the prompt are in QUESTIONS.md, success message and last row.
- After Joel's review: three points accepted (older code that moves once, the square box on older code, a form lower than the message).

## 2026-12-28 - Leaner workflow: testing levels, preview, browser tests on GitHub, shorter notes

Branch: chore/lean-workflow. No change in src/, public/, templates/ or migrations/, no version bump, no release.

- CLAUDE.md: testing by the risk of a change, preview before tests for design changes, what a sprint reads.
- `composer preview` (tests/preview/preview.mjs): scratch installation on :8080, sample website on :8081.
- `.github/workflows/browser.yml`: form page and embed suites, Firefox and Chromium, embed in four parts; the full
  run adds the starters of older releases. `release.yml` refuses a tag without a passing full run.
- Notes: CONTEXT.md shortened; rulings, older history and resolved questions moved to docs-internal/, which is
  excluded from the zip.
- Browser scripts share tests/browser/server.mjs, which stops their servers and deletes their data on failure and
  interrupt. form-page.mjs takes BROWSER. _to-delete/ emptied; no leftover test servers were found.

Tests: PHPUnit 1514 passed. Preview tried once (both forms sent to Mailpit, sign-in, Ctrl+C left nothing).
remember-device.mjs passed in both browsers. Form page and embed suites run on GitHub.

Deviation: the preview is in Node, not PHP (no pcntl for Ctrl+C).

## 2026-12-28 - Form page check: wait for the saved page (follow-up to the sprint above)

Branch: fix/form-page-load-wait. The first full run on GitHub (run 52322516314 on main, 14 minutes) passed 20 of 21
jobs, every old starter among them. "new code: stays until Mark as done" failed in Chromium: it read the bar's buttons
before admin.js had run. `bar()` and `barButtons()` now wait for the page to load. Test change only.
Form page suite in Chromium: 27 of 27.

## 2026-12-29 - Failed connection as an overlay, labelled Turnstile box, softer widget border, version 0.13.0

Branch: feature/overlay-and-placeholder. Level: risky (form script).

- Starter: a failed connection is an overlay over the form, which stays in place and inert, with Try again and Back to
  form. Never while someone types. Copy message and its code are gone.
- Starter: the empty Turnstile box has a dashed outline, an icon and a label, which fade out when the widget is there. The
  widget then fades in over 1.2 s.
- osf.js: a CSS mask on `.osf-in` shows the widget's 1px border at 40 percent. Approved by Joel after a live trial, as the
  one exception to the rule about the widget. Room was made by dropping a helper that NodeList has built in.
- `composer preview`: buttons that make the connection fail, fail while sending, and come back.
- AI instructions version 6, embed and Turnstile guides, README, release notes, manual test page.
- New fixture `starter-v0.12.0.js`; the full run on GitHub takes it up by itself.

Tests: PHPUnit 1516 passed. Embed suite in Firefox 153 and Chromium 151: 217 checks each; 6 failed in Chromium and 5 in
Firefox, and passed when repeated alone after the fixes. Two of the causes were faults in the new starter with an `osf.js` of
0.9 to 0.11 from a browser's cache: it did not connect, or the label stayed. The others were checks that clicked an overlay
that was fading out, or typed under it. `turnstile-real.mjs` passed: border at 40 percent in both themes, fade clearly
visible in 10 of 10 in both browsers. Docs build, link check and 19 checker tests passed. With the
0.11.0 starter: 190 of 190 in Firefox, 189 of 190 in Chromium; the one that failed (the page had not scrolled when it
looked) passed alone. The full suites run on GitHub. The first
full run there passed 20 of 23 jobs; three checks (one of them of the form page) depended on the speed of the computer. Their
timing was fixed, no app change, and they passed alone.

Deviations: the box keeps its room when Turnstile fails (the label goes), as nothing may move. Limits: `starter.js` 11 KB,
`osf.js` 31,232 bytes, both as allowed by the task.

## 2026-12-29 - Notes after the release of 0.13.0

Branch: chore/notes-0.13.0. Notes only. Joel accepted points 5 to 8 of the overlay and labelled box, so all eight are resolved.
New open item: `starter.js` and `osf.js` need room before any further change, to be done in the code review. No tests, as no code changed.
