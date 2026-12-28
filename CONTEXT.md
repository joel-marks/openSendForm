# openSendForm — current state

Last updated: 2026-12-28 (form page and period buttons, branch `feature/retention-buttons` for `release/forms`, not released, Claude Code)

## Status
openSendForm (osf-php) is a self-hostable form-to-email app for shared cPanel hosting; one
install serves many websites. End-to-end, **v0.9.0** (released): a v1 API with an ordered validation/abuse
pipeline, storage and authenticated SMTP relay with retry, the admin panel, a browser
installer, the client embed, signed releases, in-admin upgrades
with rollback, and zero-noise monitoring. Websites need the 0.6.0 embed code once; 0.7.0
changed the starter so that it works in WordPress, and only WordPress websites need that.
0.8.0 brought the data protection rules below (migration 015) and the guide about them. 0.9.0: longer sessions, remembered
devices (migration 016), the current password for more changes.
**Next release: the forms sprints collect on `release/forms`,** not on main, because main publishes the website.
Done there: the reserved Turnstile box, themes and loading on first use (embed format 2); the notice about personal details,
the privacy policy link, the consent tick box (migration 017) and version 3 of the AI instructions;
the new form page. `src/Version.php` is 0.10.0 and its release notes are written.
Suite: **1489 tests**, plus 157 embed and 21 admin browser checks each in Firefox and Chromium. CI runs the tests + a package build/verify on every PR/push.
**MySQL does not work, see Open items.**

## Data protection (rules: top of CLAUDE.md; table for users: README)
**openSendForm passes messages on. It does not keep them.**
- **Messages:** `submissions.content` is emptied on delivery. Undelivered ones have `expires_at`, 1 to 5 days per form
  (`forms.retention_days`, default 3); changing the period moves it. At expiry: content deleted, row `dead`.
- **`Privacy\Sweep` does every timed deletion:** expired content, records 30 days after delivery or expiry, the monitor's own
  rows (`MONITOR_RETENTION_DAYS`, 2, at most 30), rate limit rows after their window, remembered devices after 30 days,
  session files 2 hours after their last use, database copies after 30 days. One part
  that fails does not stop the others. Runs from `monitor:run` and `mail:retry`; without cron after a submission's reply
  (`Http\AfterResponse`) and on the dashboard, once an hour (`app_state.last_sweep`).
- **`Update\DatabaseCopies`** touches only names that openSendForm gives (`Ymd-His[-before-rollback].sqlite`), no links.
  When the copy that a rollback needs is gone, page, CLI and `Upgrader::rollBack()` refuse.
- **Retries (`Mail\RetrySchedule`):** 1, 5, 30, 120 minutes, then every 6 hours, last one 2 hours before expiry.
- **`Submission\DeliveryStates` / `forms.last_delivery`:** the last delivery state per form outlives the records.
- **No visitor data:** `remote_ip` and `user_agent` are no longer written (columns kept, emptied). Rate limit rows are
  `<window>:<HMAC of the bucket>` with APP_SECRET and a purpose label. `Privacy\Redact` cleans `last_error` and log lines.
- **Alerts:** first failure, 24 hours before deletion (part of the first with 1 day), deleted, recovered. The dashboard warns too.
- SQLite `secure_delete` is on; compacted once after the upgrade (`app_state.compact`), never in a visitor's request.
- **The guide `/guides/data-protection/`** (for controllers) is linked from the README opening, landing page, guides index, form page
  and llms.txt. `tests/Docs/DataProtectionGuideTest` builds every period in it from the constants, and fails on any other period:
  changing a constant means changing the guide. Its diagram is `docs/src/components/DataFlow.astro` and has no periods.
  Statements about Cloudflare are from its own pages on the date in the text; check them again when the guide changes.
- **Migration 015** gives old undelivered messages a full period from the first sweep. Tested on `tests/fixtures/0.7.0.sql`,
  made by the published 0.7.0 code.

## Dev environment (native macOS, since the devcontainer was retired)
- Intel Mac, MacPorts PHP 8.3, native Mailpit (SMTP localhost:1025, inbox localhost:8025),
  `composer serve` on 127.0.0.1:8080 (answers on http://localhost:8080). CI stays on 8.1/8.2.
- `_to-delete/` is gitignored and excluded by build/verify-release.
- Browser checks in `tests/browser/` pass natively against a scratch DB (commands in the headers).
  `embed-resilience.mjs` (`BROWSER=firefox` runs one browser, `TRACE=<folder>` saves traces of failures, `PART=1/2` splits it, `STARTER=v0.6.0` runs it with that starter) and `embed-admin.mjs`, `remember-device.mjs` start their own server and database; run
  them after any change to the embed or its notices.
- `turnstile-real.mjs` measures the real widget with Cloudflare's test keys: size, colours, theme, fade. The only check that
  uses the internet. Run it after any change to the box, and by itself: on a busy computer the fade is not seen.

## Website and docs (docs/)
- https://opensendform.com: landing page + guides (`/guides/`, install, embed, build-with-ai, turnstile,
  data-protection, local-testing, reinstall), `/osf-integration.md` and `/llms.txt` (endpoints in `docs/src/pages/`). Astro Starlight, static, own `package.json`; Node 26 in CI and locally.
- Landing hero illustration: `components/HeroForm.astro` through the `Hero.astro` override, driven by scrolling
  (`RANGE` 0.22, `MAX_LAG` 64, `EASE` 60ms). Approved design. Favicon: `pages/favicon.svg.ts`.
- `.github/workflows/docs.yml`: build + check on PRs; deploys from main to GitHub Pages.
- `bridge.css` maps Starlight's variables to `--osf-*`; `tokens.css` is imported, never copied.
- `docs/scripts/check-dist.mjs`: links, anchors, third-party requests, the files for AI tools. `tests/Docs/DocsSiteTest`:
  every docs URL in the app has a page, no hardcoded colours, no em dashes (no Node needed).
- Release: `docs` is on both exclusion lists; the verifier also refuses `node_modules` and
  `package.json` at any depth.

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

## The embed
Rulings, approved by Joel on 2026-12-26. They amend the older no-JS and native-POST decisions:
- **A form never takes the visitor to the openSendForm address, unless allow_nojs is on.**
- **Assume nothing about the host, domain, IP or security software;** never hardcode an installation address.
- `MIN_SUBMIT_SECONDS` and the server pipeline do not change. No message id will be added.
- **Visible recovery:** a form that reconnects by itself after a failure the visitor saw swaps the panel for a
  line by the button ("Connected again. ..." after a send, else "This form is working again."), announced once,
  gone on the next submit or failure. No line when the visitor's own action reconnects and sends.
- **Honest wording:** a submit request without a valid openSendForm reply reads "We could not confirm that your
  message was sent". It stays so until a success. No request started, and maintenance: "has not been sent".
- **Minimum age:** the token reply has `min_seconds`; osf.js waits max(4, min_seconds + 1) s, 4 if invalid.
- **allow_nojs with Turnstile** generates the default code.
- **Never customise the Cloudflare Turnstile widget** (Joel, 2026-12-27). Use only its documented options. Do not hide, scale,
  filter, cover or imitate it. Styling applies only to our own wrapper.

- **Notice:** every form has `<p data-osf-notice>` above the button: plain HTML, so it needs no JavaScript and a website can style and
  translate it. It must never claim more than the code does. `Form\PrivacySettings` checks and tidies website owner, privacy policy
  address (https only), consent and its text for the panel and `bin/osf form:privacy`. The link opens in a new tab.
- **Consent tick box:** off by default; `name="consent" value="yes" required`, never ticked. The email says "Consent: yes". **The server
  never requires it:** older code has none. Braces and square brackets in these texts become entities (Astro, Vue, Hugo, WordPress).
- `Embed\EmbedCode` builds the embed code: a form without `action`, its button `disabled`, plus the inline
  starter `templates/embed/starter.js` (limit 9.5 KB, now 9,715 bytes of 9,728; no `&`, no `<`). The README and `tests/embed-manual.html`
  hold copies; EmbedCodeTest fails if they differ. With allow_nojs: `action`, enabled button, `data-osf-nojs`.
- **Loading:** generated code has `data-osf-load="focus"`: no request to openSendForm or Cloudflare until a click, a tap, Tab or
  Send (`focusin`, `click`, `submit`), but not a link in the form, such as the privacy policy. `near`, or no attribute (older code), connects within one screen height.
- The starter loads `osf.js` and owns connecting, both failure panels, retries, copy and email. Limit for `osf.js`: 30 KB (now 30,715 of 30,720 bytes).
- **`openSendForm.attach(form, {say, connect, fail}) -> {connect, send}` is a STABLE CONTRACT:** starters stay on
  customers' websites for years, so a new `osf.js` must work with every old one. `fail(code, sent)`: older
  starters ignore `sent`; one is kept in `tests/browser/fixtures/` and tested.
- The token request is the probe: 8 s for `osf.js`, 8 s for token + Turnstile widget. Submit: 30 s.
- Only `{"ok":true}` is success. Automatic retries only reconnect;
  a message is sent only after a visitor's action.
- Codes: `script_failed`, `token_failed`, `turnstile_failed_to_load`, `maintenance`, `network_error`,
  `turnstile_incomplete`. `osf:ready` when connected. `openSendForm.init()` for later forms.
- Forms without a starter (old code, or blocked inline scripts) get a message in the form instead of panels.
- `forms.contact_email` (migration 013): optional and public, `data-osf-contact`. Never the recipient address.
- `/` shows a neutral page without a link to the login.
- **The embed code has no app version.** `data-osf-embed="2"` is the format (`EmbedCode::FORMAT`); raise it only when
  the format changes. `/embed/*.js`: one hour and an ETag, one year with `?v=` (old code). The rules are in
  `public/.htaccess` and, for the fallback and dev, `Routes::embedScript`.
- osf.js never moves the form or the button while the button is pressed (`released()`): the click would be lost.
- An answer to one form never takes the focus from someone typing outside it (`elsewhere()`).
- **`wrap()` must not use `moveBefore` in Firefox:** a field in use then loses the next text, and the page can crash. The
  "typing while it connects" checks cover this for the current, the 0.6.0 and the old embed code, 60 tries per case.
- **Turnstile box:** a form with Turnstile has `data-osf-turnstile` (format 2). The starter then makes `.osf-row` with the empty
  `.osf-cf` and the button at once, and osf.js puts the widget in that box. For older code osf.js makes the same row at the token
  reply. The CSS is in both files; EmbedCodeTest keeps it equal. `api.box` tells the starter that osf.js knows the box; with
  an older osf.js from a cache it takes its row away first. Not made for `data-osf-ui="none"`.
- **Layout:** button left, widget right, centred; below 480px of form width (more for a long button, `--_osf`) the widget is above a
  full-width button. Box 300 x 65, or 150 x 140 below 300px (a container query, fixed when the widget is made). The box comes
  first in the page in both layouts, so Tab reaches the check before Send. `data-osf-layout="none"`: box above, button untouched.
- **Theme:** `data-osf-theme` light, dark or system (default, Turnstile's `auto`). Measured on 2026-12-27: #f8f8f8 and #313131.
  `color-scheme:normal` on the wrapper, or Firefox lets `auto` follow the website instead of the visitor.
- **Fade:** `.osf-in` on our wrapper, 300 ms, started by a ResizeObserver when the widget gets its size. Without it, just visible.
- **Failure:** starter and osf.js take an empty box away; it returns with the widget. Token without Turnstile: box and row go.
- **Confetti:** `forms.confetti`, sent as `confetti: true` in the token reply. `/embed/confetti.js` (limit 4 KB, now
  3,539 bytes) is loaded when a message is sent, and fires only on `{"ok":true}`.

## Instructions for AI coding tools (0.7.0)
- **One master: `templates/embed/osf-integration.md`** (limit 18 KB, now 18,336 bytes, ASCII, version 3, needs 0.10.0). Ships in the zip; the
  website publishes it at build time. Raise its version and date when it changes; that alone redeploys the site.
- `Embed\AiInstructions::forForm` puts the form's public details and exact embed code above it, from named values
  only: never the recipient, the Turnstile keys or other settings. Copying it counts as copying the embed code.
- `AiInstructionsTest`: every attribute, event, code and variable in the file exists in the code, and the reverse
  for events and variables. The framework examples were run in real projects, which are not kept.
- **WordPress alters scripts in page content** (`wptexturize` escapes `&` between `<` and `>`, `wpautop` adds tags), so
  the starter has neither `&` nor `<` (EmbedCodeTest). Tested by hand in a real 7.2 (Custom HTML block in a block and
  a classic theme, classic editor). Code from 0.6.0 does not work there.

## The form page (0.10.0)
- `form_edit.php`: five sections (The form, Delivery, Spam protection, Privacy, Extras), one column. Help texts are one short sentence, with a
  link to a guide where more is needed. EmbedPanelTest fixes the groups and the exact text of the embed panel.
- **"Allowed origins" is "Website addresses" wherever people read it.** Internal names, the API code `origin_not_allowed` and its message, and
  `--origin` stay. The old name is in the embed guide once and in old starters for good.
- **Code box** (`data-code-box`): admin.js shortens it to ten lines and shows the hidden buttons. Without JavaScript all code shows and there are no
  buttons. While short it is no stop for Tab. The copy button always copies `data-copy`, all of the code.
- **Copied by hand** counts when the selection holds all of the code (`initCopyByHand`), so also after Select all.
- **Sending without JavaScript** is greyed out while Turnstile is on. A greyed out box is not sent, so the hidden `allow_nojs_kept` sends its value.
- **`.osf-segmented`** (admin.css): joined radio buttons, reusable, no script. Used for `retention_days`; the credit above it must stay.
- **"My website is up to date"** is in each notice about new code and records the current code. It replaced "I have copied it".

## Embed code notices (admin)
- `Embed\EmbedStatus` compares the current code with the last copied code (`forms.embed_copied`, JSON: fingerprint,
  address, settings, script hash; migration 014). States: changed (amber, badge in the list), newer (starter only,
  neutral), legacy (`embed_notice`, set by the migration for existing forms, dismissible), none.
- It compares at the address in the copied code; another admin address gives a separate note.
- Only `EmbedCode::settings()` affects the code: contact email, sending without JavaScript, Turnstile, website owner, privacy policy
  address, consent text. Each changed line is offered by itself. Codes copied before the notice existed count as having none, so they
  are "newer" until one of these settings is used. Codes copied before format 2 have no Turnstile record and are never called out of date for it. admin.js repeats that rule for the live warning: keep them equal.
- `POST /admin/forms/{id}/embed/copied` records only if the posted fingerprint is the current code's.
- Saving a form now stays on its edit page.

## Submission pipeline order (enforced + tested)
method/body size -> field hygiene -> form lookup by URL key -> origin allowlist
-> per-IP then per-form rate limits -> honeypot -> token -> Turnstile (optional)
-> email (bounded MX/A) -> store -> delivery (terminal, always succeeds). Locked
by SubmitPipelineOrderTest. Synthetic marking rides on the store stage. One bypass
exists: a valid monitor stamp skips the Turnstile stage only (see Monitoring).

## When the host is broken (0.5.4)
- **Database:** connects on first use (`Database::lazy`), so the hosting check works without a driver or a
  writable `var/`. Once installed, a database or settings problem gives the plain error page and
  `ErrorHandler` writes the cause (never a trace) to PHP's error log. `public/index.php` catches the rest.
- **mbstring** is required. If it goes away, `DeliveryService` attempts nothing and uses up no retries, the
  dashboard says why, and the sweep sends the rest later. Such pages use `Text::limit`, never `mb_*`.
- **curl** is a "Heads up"; without it Turnstile can't be turned on and web requests fail normally.
- **Turnstile faults** (`TurnstileResult::SECRET_REJECTED`, `CURL_MISSING`) are not outages, but fail open too.
  `TurnstileFaults` keeps them per form in `monitor_checks` (own kinds, no migration): warnings in the admin
  panel, one email from `monitor:run` at the start and one at the end. `TurnstileKeys` checks new secrets.
- **Document root** must be `public/`; no shared public_html layout. The deny files stay as extra protection.
- **Origins:** a default port is dropped on save and read. **Cron commands** never name a web-server PHP.

## Upgrades (U2)
- `Update\Upgrader` is the one engine behind `/admin/status/upgrade` (`UpgradeController`,
  `upgrade.js`) and `bin/osf upgrade | upgrade:status | upgrade:rollback`. `ReleasePackage` refuses
  bad zips before extracting; `UpgradePreflight` checks the host.
- Steps: maintenance_on, backup_db, swap_code, migrate, health_check, maintenance_off, cleanup.
  A failure at swap/migrate/health rolls back.
- **`var/upgrade/state.json` (schema_version 1) is a STABLE CONTRACT**: old code writes it, the NEXT
  version finishes from it (`UpgradeState`, frozen by a fixture). After the swap the new code must
  also be able to sign in an admin on the OLD schema.
- **The browser page outlives the code swap.** Keep the 303 for `/admin/upgrade/step`
  (`MaintenanceMiddleware`) and the landing on `/admin/upgrade/progress`, known to every version.
- Foreign files in `public/` and cPanel's PHP block in `public/.htaccess` are carried over.
- The database backup is restored only when the upgrade changed the schema. The 3 newest copies are kept.
- `Update\Maintenance`: `var/maintenance`, expires after 15 minutes; cron jobs exit 0 quietly.

## Signed releases + update notice (U1, extended in U2)
- `Update\ReleaseKeys::TRUSTED`: ed25519 public keys. `SignatureVerifier` fails closed; sodium, else
  `paragonie/sodium_compat`. A detached `.zip.sig`, and `MANIFEST.json` + `.sig` inside the zip.
- `Update\UpdateChecker`: GitHub releases, cached in `var/update-check.json`; runs from `monitor:run` (every
  6h) and when Status > Updates or Upgrade opens (5-minute limit).
- Dashboard banner and account-menu dot; red and permanent if ANY newer release has "security" in
  its NAME. Config: `UPDATE_CHECK_ENABLED`, `UPDATE_REPO`.

## MAINTAINER: release flow
1. Done: key pair and `OSF_RELEASE_SIGNING_KEY` repository secret. Keep a backup.
2. Bump `src/Version.php` (+ VersionTest) and merge to main.
   Notes for site owners: `.github/release-notes/vX.Y.Z.md`, put above the generated list.
3. Tag that commit `vX.Y.Z` and push the tag. `release.yml` checks the secret and
   that the tag matches Version.php, then builds, signs, verifies, writes
   SHA256SUMS and publishes the GitHub Release. A tag containing `-` becomes a
   pre-release, which installs ignore.
4. Security release: the generated name is only the tag, so rename it at once:
   `gh release edit vX.Y.Z --title "vX.Y.Z - Security release"`.
5. Rotation: move the old secret away and run keygen (the old key stays trusted). Ship
   one release signed with the OLD key, then switch the GitHub secret.

## Notification email
- `Mail\MessageBuilder` prepares HTML + plain text; escaping happens in
  `templates/email/notification.php`. Alert and test emails are plain text.
- Turnstile fields are never stored or emailed.

## Monitoring — zero-noise dark canary
**Doctrine: a HEALTHY system sends ZERO email, ever.** `bin/osf monitor:run` (hourly cron):
- **Dark canary.** One active form is exercised end to end against the REAL public endpoints; the
  synthetic row is addressed to the service's own `MAIL_FROM_ADDRESS`, flagged, tried once and swept. One
  alert per ok<->fail transition, explained by `Mail\DeliveryError`.
- **The From address must be a real mailbox.** `Mail\MailboxChecker` asks the server (MAIL FROM +
  RCPT TO) and never sends. Advice only, never blocks.
- **Turnstile forms:** `Security\MonitorStamp`, an HMAC with MONITOR_SECRET, 120 seconds, single use.
- **`--quiet`** prints only when the state changed.
- **Passive per-form observation.** See Data protection for the alerts.
- State: `monitor_checks`. Alerts go to `MONITOR_ALERT_EMAIL`, else the first admin.

## Admin UI, installer, delivery
- One `.osf-appbar` header component. Tabs: Dashboard, Forms, Submissions, Email, Admins,
  Status. `Admin\SubNav` lists the pages of Email (2) and Status (8) at
  `/admin/{section}/{slug}`; routes and menu are built from it (`_subnav.php`).
- `AdminRoutes::MOVED`: the 301s (GET only, no-store, query string kept).
- 8-step installer. A Status page runs only its own `StatusReport` method.
- Colours only in `public/assets/tokens.css` (DesignSystemTest; email template exempt).
- One send in-request, then always success (skipped when MAIL_ENABLED is off or SMTP_HOST
  empty). `retryDue` re-attempts due rows until they expire. MAIL_MAX_ATTEMPTS is ignored.

## Two-factor authentication
- `Auth\TotpVerifier` is the only place a code is accepted: current step +/- 1, each code once
  across all flows. Recovery codes: 10, stored as hashes, shown only when created.
- **Forms that take a code carry `data-submit-once`** (admin.js), or new recovery codes can be lost.
- Re-entering a password or code (`AuthService::reauthenticate()`, `reauthenticatePassword()`) shares
  login's rate-limit buckets, message and 15-minute window.

- **The current password is also needed for** a form's recipient, the SMTP and From settings (`AuthService::confirmPassword()`),
  but only when the value really changes, and always for adding an admin. An empty field is not counted as an attempt.
  `templates/admin/_confirm_password.php` is hidden until admin.js or the server needs it. A secret typed in the same form
  is shown again only when that password was the one thing wrong.

## Sessions and remembered devices
- 2 hours idle, 12 hours at most (`AuthService::IDLE_SECONDS`, `ABSOLUTE_SECONDS`). Files in `var/sessions/` (0700, files 0600,
  named after a hash of the id) through `Auth\SessionFiles`, our own save handler, so that no host setting or clean-up applies.
  If the folder cannot be made (installer's hosting check), PHP's own way is used.
- `NativeSession::adoptOlder()` copies a session that 0.8.0 left in PHP's folder, once, for 12 hours after `var/sessions` was
  made. The original stays, so a rollback also keeps the admin signed in. Can go in a later version.
- `Auth\RememberedDevices` (table, tokens), `Auth\DeviceSignIn` (cookie, session), `Admin\DeviceCookieMiddleware` (sends the
  cookie). Cookie `osf_device`, `__Host-osf_device` over HTTPS. The validator is replaced by one conditional UPDATE; the
  previous one works for 60 seconds and gets no new cookie; any older one removes the device.
- **`AdminRepository` removes the devices** on a change of password or email, 2FA on/off/reset, deactivation and deletion, so that
  the panel and bin/osf agree. Removing a device ends the sessions it started; the session making the change goes on.
- The new code runs on the old database during an upgrade and after a rollback: everything here works without migration 016.

## Packaging
`bin/build-release.php` / `verify-release.php`; `src/Version.php` (0.10.0). Top-level folder `osf-php/`,
file `osf-php-vX.Y.Z.zip`, modes stamped and verified, INSTALL.txt generated. **The zip must stay under
1.5 MB** (verified; now about 1,022,000 bytes): PHP's default upload limit is 2M. **Over 1 MB (1,048,576) blocks
installs older than 0.5.1 on such hosts.** `osf_prune_vendor` drops what the app never loads.

## Known gaps / not built (by design)
- No automatic updates; a by-hand upgrade still needs `bin/osf migrate` (+ banner).
- Password reset by email, roles, audit log, file uploads, redirect success URLs.
- Not unit-tested (behind seams): live MySQL, real SMTP/DNS/HTTP
  sockets. The browser checks (admin UI, embed) are non-CI.
- Docs URLs (opensendform.com/guides/...) are permanent.

## Open items
- QUESTIONS.md, form page: decisions to confirm.
- QUESTIONS.md, privacy notice and Turnstile box: decisions to confirm. The sentences listed there as no longer true are corrected.
- `starter.js`, `osf.js` and the AI instructions are at their limits: the next change needs room first.
- QUESTIONS.md, remembered devices: decisions to confirm.
- QUESTIONS.md, data protection core and data protection guide: decisions to confirm. Among them: `monitor_checks` has no deletion time.
- Embed: old embed code still posts natively if `osf.js` itself is blocked; websites need the new code.
- **Rate limiter:** it should count a request before it checks the limit, so that simultaneous admin sign-in attempts
  cannot pass the limit. Not built. QUESTIONS.md, AI integration 10.
- QUESTIONS.md, AI integration 6 (on-screen keyboard of a phone not tested), 9 (dead keys not tested); embed polish.
- Hero illustration: under 50rem, and on very tall screens, its top passes under the header before the
  movement ends. QUESTIONS.md, hero illustration.
- QUESTIONS.md, docs site and 0.5.4: npm audit, favicon, document roots forced into `public_html`, alert timing.
- **MySQL cannot be installed** (found in U2, older than it): migration 003 fails on
  MariaDB 11. The upgrade page's MySQL path is therefore only tested with a stand-in.
- QUESTIONS.md also has: U1 and U2 (what the swap moves, release names, tests before release), 0.5.1
  (GitHub's rate limit, zips over 1 MB), 0.5.3 (two password-only re-entry flows without a code).
