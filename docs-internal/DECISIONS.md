# Decisions that still apply

Rulings and how things work, by subject. Moved word for word from CONTEXT.md on 2026-12-28.
Read only the subjects for the part you change. Where a testing instruction here differs from
the testing rules in CLAUDE.md, CLAUDE.md applies.

Subjects: Admin panel and installer, AI instructions, Broken hosts, Data protection, Embed and form script, Monitoring and notification email, Project-wide, Releases, packaging and updates, Sign-in, sessions and two-factor, Submission pipeline and rate limiter, Testing and development environment, Upgrades, Website and docs.

## Admin panel and installer

### The admin panel (rulings by Joel, 2026-12-28)
- **One bar on the form page** (`_form_bar.php`, `initFormBar`), one state at a time, in this order: unsaved, needs the new code
  (`EmbedStatus::CHANGED`), newer code (`NEWER`, and `LEGACY` from before 0.6.0), Saved, which goes by itself. No marks, warnings or notices.
- **Only Mark as done (`/embed/done`) ends the code states.** A copy changes the text and records nothing; only the first copy of a form
  records (`/embed/copied`). The code that was copied last is the one that is marked.
- **What changed** compares with the settings in `forms.embed_copied`. A changed script is "Replace the script".
- **Sticky, offset by radius plus border.** admin.js measures the bar for `scroll-padding-top` and keeps the page in place when it
  comes and goes. New forms have no bar. Without JavaScript the Save button at the bottom stays and all fields show.
- **One `.osf-switch`** for buttons and tick boxes: square, green or grey, never red. Active applies at once; pausing asks on
  `/forms/{id}/disable`, from the page and the list. Turnstile is saved with the settings.
- **`Turnstile\TurnstileKeys::on()` is the one place** that decides whether Turnstile is on: switch and both keys. `turnstile_enabled` NULL
  (never set) means that both keys decide. Off keeps the keys; clearing the site key deletes them.
- **Settings:** left The form and Delivery, right Spam protection and Privacy. The page title is the form's name.
- **Addresses:** without a scheme, `localhost`, `127.0.0.1`, `[::1]` and `*.localhost` get http://, the rest https://; a typed one
  stays (`FormRepository::withScheme()`, repeated in admin.js). The privacy policy is a path from the root, or a full https address
  elsewhere. Saved values stay until they are changed.
- **`Embed\CodeColours`** colours the code in PHP; its text is exactly the plain code. `--osf-syntax-*` are Primer's colours.
- **System tab:** Health, Email, Version (`SubNav::GROUPS`). **No address under `/admin/status/` or `/admin/email/` may change:** a running
  upgrade depends on them. `/admin/status/mail` redirects to Email settings.

### The embed code in the admin panel
- "Allowed origins" is "Website addresses" wherever people read it; the API code `origin_not_allowed`, its message and `--origin` stay.
- Code box (`data-code-box`): ten lines with admin.js, all of it without. A copy by hand counts when the selection holds all of the code.
- `Embed\EmbedStatus` compares the current code with `forms.embed_copied` (JSON: fingerprint, address, settings, script hash), at the
  address in that record; another admin address gives a note in the code section. Only `EmbedCode::settings()` affects the code; admin.js
  repeats that rule in `changesCode()`: keep them equal. Older records without Turnstile or a notice are "newer", never out of date for it.
- Sending without JavaScript is greyed out while Turnstile is on; the hidden `allow_nojs_kept` sends its value.
- `.osf-segmented` (joined radio buttons) and `.osf-switch`: the credits above them must stay.

### Admin UI, installer, delivery
- One `.osf-appbar` header component. Tabs: Dashboard, Forms, Submissions, Admins, System. `Admin\SubNav` lists the pages of
  System; routes and menu are built from it (`_subnav.php`).
- `AdminRoutes::MOVED`: the 301s (GET only, no-store, query string kept).
- 8-step installer. A Status page runs only its own `StatusReport` method.
- Colours only in `public/assets/tokens.css` (DesignSystemTest; email template exempt).
- One send in-request, then always success (skipped when MAIL_ENABLED is off or SMTP_HOST
  empty). `retryDue` re-attempts due rows until they expire. MAIL_MAX_ATTEMPTS is ignored.

## AI instructions

### Instructions for AI coding tools (0.7.0)
- **One master: `templates/embed/osf-integration.md`** (limit 19 KB, now 18,837 bytes, ASCII, version 6, needs 0.13.0). Ships in the zip; the
  website publishes it at build time. Raise its version and date when it changes; that alone redeploys the site.
- `Embed\AiInstructions::forForm` puts the form's public details and exact embed code above it, from named values
  only: never the recipient, the Turnstile keys or other settings. Copying it counts as copying the embed code.
- `AiInstructionsTest`: every attribute, event, code and variable in the file exists in the code, and the reverse
  for events and variables. The framework examples were run in real projects, which are not kept.
- **WordPress alters scripts in page content** (`wptexturize` escapes `&` between `<` and `>`, `wpautop` adds tags), so
  the starter has neither `&` nor `<` (EmbedCodeTest). Tested by hand in a real 7.2 (Custom HTML block in a block and
  a classic theme, classic editor). Code from 0.6.0 does not work there.

## Broken hosts

### When the host is broken (0.5.4)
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

## Data protection

### Data protection (rules: top of CLAUDE.md; table for users: README)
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

## Embed and form script

### The embed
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
- **The one exception, approved by Joel on 2026-12-29 after a live trial on joelbmarks.com with the real widget:** a CSS mask on `.osf-in`,
  our wrapper, shows the widget's 1px border at 40 percent. Nothing lies on the widget, nothing changes size, the iframe is not touched. It is in
  `osf.js`, so it reaches older code too. **If Cloudflare changes the widget, or checks start to fail, remove it.**

- **Notice:** every form has `<p data-osf-notice>` above the button: plain HTML, so it needs no JavaScript and a website can style and
  translate it. It must never claim more than the code does. `Form\PrivacySettings` checks and tidies website owner, privacy
  policy, consent and its text for the panel and `bin/osf form:privacy`. The link opens in a new tab.
- **Consent tick box:** off by default; `name="consent" value="yes" required`, never ticked. The email says "Consent: yes". **The server
  never requires it:** older code has none. Braces and square brackets in these texts become entities (Astro, Vue, Hugo, WordPress).
- `Embed\EmbedCode` builds the embed code: a form without `action`, its button `disabled`, plus the inline
  starter `templates/embed/starter.js` (limit 11 KB, now 11,254 bytes of 11,264; no `&`, no `<`). The README and `tests/embed-manual.html`
  hold copies; EmbedCodeTest fails if they differ. With allow_nojs: `action`, enabled button, `data-osf-nojs`.
- **Loading:** generated code has `data-osf-load="focus"`: no request to openSendForm or Cloudflare until a click, a tap, Tab or
  Send (`focusin`, `click`, `submit`), but not a link in the form, such as the privacy policy. `near`, or no attribute (older code), connects within one screen height.
- The starter loads `osf.js` and owns connecting, the overlay and retries. Limit for `osf.js`: 31,232 bytes (now 30,828).
- **A failed connection (0.13.0, Joel): the overlay.** `.osf-over` is a child of the form, before its last child, so it follows the form without
  measuring; it needs nothing from `osf.js`. The form's other children are `inert`. The dialog is `position:sticky`, so it is in view in a long form.
  - Not while someone types: it waits for 2 s without a key, leaving the field, or Send. Entering a field counts as typing. It also waits until
    nothing in the form is pressed (`released()`), or that click is lost. If the connection returns first, nothing is shown or said.
  - Back to form and Escape cancel a send that is still connecting. After that the overlay stays away until the visitor tries again.
  - Focus moves to it only if it was in the form, and then reads it; otherwise the live region says it. Never both.
  - `ground()` finds the colour behind the form. On a picture it takes dark or white, whichever suits the text.
  - The `:where([data-osf-embed])` rule makes the form the containing block; any rule of the website wins over it.
  - The line beside Send only comes after Send was pressed. Copy message is gone.
- **The labelled box (0.13.0, Joel):** `.osf-wait` lies on the empty box; the box has no border or padding. The starter's box has an inline
  `background:none`, because the grey in `osf.js` stays for older code. The label fades when the widget has a size; then `.osf-in` runs (1.2 s with the
  new starter, 0.4 s with older code). A failure keeps the box's room, as nothing may move; if Turnstile itself fails, the label goes.
- **`openSendForm.attach(form, {say, connect, fail}) -> {connect, send}` is a STABLE CONTRACT:** starters stay on
  customers' websites for years, so a new `osf.js` must work with every old one. `fail(code, sent)`: older
  starters ignore `sent`; one is kept in `tests/browser/fixtures/` and tested.
- The token request is the probe: 8 s for `osf.js`, 8 s for token + Turnstile widget. Submit: 30 s.
- Only `{"ok":true}` is success. Automatic retries only reconnect;
  a message is sent only after a visitor's action.
- Codes: `script_failed`, `token_failed`, `turnstile_failed_to_load`, `maintenance`, `network_error`,
  `turnstile_incomplete`. `osf:ready` when connected. `openSendForm.init()` for later forms.
- Forms without a starter (old code, or blocked inline scripts) get a message in the form instead of panels.
- **No contact email since 0.11.0.** `forms.contact_email` is empty and unused; older code keeps its button and works.
- `/` shows a neutral page without a link to the login.
- **The embed code has no app version.** `data-osf-embed="3"` is the format (`EmbedCode::FORMAT`); raise it only when
  the format changes. `/embed/*.js`: one hour and an ETag, one year with `?v=` (old code). The rules are in
  `public/.htaccess` and, for the fallback and dev, `Routes::embedScript`.
- osf.js never moves the form or the button while the button is pressed (`released()`): the click would be lost.
- An answer to one form never takes the focus from someone typing outside it (`elsewhere()`).
- **`wrap()` must not use `moveBefore` in Firefox:** a field in use then loses the next text, and the page can crash. The
  "typing while it connects" checks cover this for the current, the 0.6.0 and the old embed code, 60 tries per case.
- **The last row (format 3, Joel, 2026-12-28), for every form:** consent, notice (`<small>` in the paragraph), then `.osf-bar`: the Turnstile
  box at the left edge, Send at the right edge, bottom edges in line. Below 480px of form width (more for a long button, `--_osf`) Send is
  below the box, at full width. The box is first in the page, so Tab reaches the check before Send. The starter makes the row and the
  empty box at once; nothing moves on connecting. The CSS is in both files; EmbedCodeTest keeps it equal.
- **Older code keeps its own row.** Starters of format 2 (0.10, 0.11) made `.osf-row` with its own CSS inside it: button left, box right.
  osf.js has no rule for `.osf-row`, and must never get one. Code without a box from its starter (format 1, no starter, or Turnstile
  turned on later) gets `.osf-bar` from osf.js, and only when Turnstile is on. Without Turnstile, older code is not touched.
  `api.box` tells the starter that osf.js knows the box; with an older osf.js from a cache it takes its box away first.
- **Box:** 300 x 65, or 150 x 140 below 300px (a container query, fixed when the widget is made). Always square (`!important`).
  `data-osf-layout="none"`: box above, button untouched. `data-osf-ui="none"`: no row and no box.
- **Theme:** `data-osf-theme` light, dark or system (default, Turnstile's `auto`). Measured on 2026-12-27: #f8f8f8 and #313131.
  `color-scheme:normal` on the wrapper, or Firefox lets `auto` follow the website instead of the visitor.
- **Fade:** `.osf-in` on our wrapper from the start, paused; a ResizeObserver runs it when the widget gets its size: 250 ms wait, 400 ms
  fade. Measured with the real widget on 2026-12-28: clearly visible in 10 of 10 in both browsers. Paused before that, because Firefox
  could show the widget for one frame first.
- **Success message (`showSuccess`):** `.osf-sent` lies over the form, which stays in the page with `visibility:hidden` on everything in it,
  so nothing below moves. Font, colour and `--osf-*` values are copied from the form. It gets the focus, which reads it out through
  `aria-labelledby` and `aria-describedby`; only when the visitor types elsewhere, the live region says it and nothing scrolls.
- **Failure in code from before 0.13.0:** starter and osf.js take an empty box away; it returns with the widget. Token without Turnstile: box and row go.
- **Confetti:** `forms.confetti`, sent as `confetti: true` in the token reply. `/embed/confetti.js` (limit 4 KB, now
  3,539 bytes) is loaded when a message is sent, and fires only on `{"ok":true}`, from Send another, once the page has stopped scrolling.

## Monitoring and notification email

### Monitoring — zero-noise dark canary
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

### Notification email
- `Mail\MessageBuilder` prepares HTML + plain text; escaping happens in
  `templates/email/notification.php`. Alert and test emails are plain text.
- Turnstile fields are never stored or emailed.

## Project-wide

### Decisions locked
- All SQL portable across sqlite + mysql; timestamps stored UTC `Y-m-d H:i:s`.
  Form keys are PUBLIC identifiers, stored plain.
- Response contract (FROZEN): JSON only by default. Success `{"ok":true}`;
  failure `{"ok":false,"error":{"code","message"}}`. A text/html client gets HTML.
  Ratified addition (U2): `503 maintenance` during an upgrade.
- Bot-facing checks fail SILENTLY (fake success), except `400 token_expired` and `400 javascript_required`.
- Config precedence: defaults < var/config.php < environment (env always wins).
- No sidebars, except the left sub-navigation on System.
- Branding: "openSendForm" in user-facing text, "osf-php" for the zip + package
  metadata, page titles `osf - {page}`. Code identifiers are never renamed.

## Releases, packaging and updates

### MAINTAINER: release flow
1. Done: key pair and `OSF_RELEASE_SIGNING_KEY` repository secret. Keep a backup.
2. Bump `src/Version.php` (+ VersionTest) and merge to main.
   Notes for site owners: `.github/release-notes/vX.Y.Z.md`, put above the generated list.
3. Run the full browser tests on that commit (`gh workflow run browser.yml --ref main`) and wait
   until they pass (ruled 2026-12-28; `release.yml` refuses the tag without it).
   Then tag that commit `vX.Y.Z` and push the tag. `release.yml` checks the secret and
   that the tag matches Version.php, then builds, signs, verifies, writes
   SHA256SUMS and publishes the GitHub Release. A tag containing `-` becomes a
   pre-release, which installs ignore.
4. Security release: the generated name is only the tag, so rename it at once:
   `gh release edit vX.Y.Z --title "vX.Y.Z - Security release"`.
5. Rotation: move the old secret away and run keygen (the old key stays trusted). Ship
   one release signed with the OLD key, then switch the GitHub secret.

### Signed releases + update notice (U1, extended in U2)
- `Update\ReleaseKeys::TRUSTED`: ed25519 public keys. `SignatureVerifier` fails closed; sodium, else
  `paragonie/sodium_compat`. A detached `.zip.sig`, and `MANIFEST.json` + `.sig` inside the zip.
- `Update\UpdateChecker`: GitHub releases, cached in `var/update-check.json`; runs from `monitor:run` (every
  6h) and when Status > Updates or Upgrade opens (5-minute limit).
- Dashboard banner and account-menu dot; red and permanent if ANY newer release has "security" in
  its NAME. Config: `UPDATE_CHECK_ENABLED`, `UPDATE_REPO`.

### Packaging
`bin/build-release.php` / `verify-release.php`; `src/Version.php` (0.13.0). Top-level folder `osf-php/`,
file `osf-php-vX.Y.Z.zip`, modes stamped and verified, INSTALL.txt generated. **The zip must stay under
1.5 MB** (verified; now about 1,030,800 bytes): PHP's default upload limit is 2M. **Over 1 MB (1,048,576) blocks
installs older than 0.5.1 on such hosts.** `osf_prune_vendor` drops what the app never loads.

## Sign-in, sessions and two-factor

### Two-factor authentication
- `Auth\TotpVerifier` is the only place a code is accepted: current step +/- 1, each code once
  across all flows. Recovery codes: 10, stored as hashes, shown only when created.
- **Forms that take a code carry `data-submit-once`** (admin.js), or new recovery codes can be lost.
- Re-entering a password or code (`AuthService::reauthenticate()`, `reauthenticatePassword()`) shares
  login's rate-limit buckets, message and 15-minute window.

- **The current password is also needed for** a form's recipient, the SMTP and From settings (`AuthService::confirmPassword()`),
  but only when the value really changes, and always for adding an admin. An empty field is not counted as an attempt.
  `templates/admin/_confirm_password.php` is hidden until admin.js or the server needs it. A secret typed in the same form
  is shown again only when that password was the one thing wrong.

### Sessions and remembered devices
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

## Submission pipeline and rate limiter

### Submission pipeline order (enforced + tested)
method/body size -> field hygiene -> form lookup by URL key -> origin allowlist
-> per-IP then per-form rate limits -> honeypot -> token -> Turnstile (optional)
-> email (bounded MX/A) -> store -> delivery (terminal, always succeeds). Locked
by SubmitPipelineOrderTest. Synthetic marking rides on the store stage. One bypass
exists: a valid monitor stamp skips the Turnstile stage only (see Monitoring).

**`RateLimiter::hit()`** counts first and then reads its own number, in one transaction that starts with a write: simultaneous
requests wait for each other. `SimultaneousRequestsTest` sends 50 at once to a real server for sign-in, codes and submissions.

## Testing and development environment

### Dev environment (native macOS, since the devcontainer was retired)
- See CLAUDE.md. CI stays on PHP 8.1/8.2.
- Browser checks in `tests/browser/` pass natively against a scratch DB (commands in the headers).
  `embed-resilience.mjs` (`BROWSER=firefox` runs one browser, `TRACE=<folder>` saves traces of failures, `PART=1/2` splits it, `STARTER=v0.6.0` runs it with that starter) and `form-page.mjs`, `remember-device.mjs` start their own server and database; run
  them after any change to the embed or its notices.
- `turnstile-real.mjs` measures the real widget with Cloudflare's test keys: size, colours, theme, border, and the fade ten times per browser. The only check that
  uses the internet. PHPUnit runs file by file, 6 at a time, in about two minutes. **Run the embed suite alone,** one process at a time: four at once put the load over 200 and tests time out.
  Run it after any change to the box, and by itself: on a busy computer the fade is not seen.

## Upgrades

### Upgrades (U2)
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

## Website and docs

### Website and docs (docs/)
- https://opensendform.com: landing page + guides (`/guides/`, install, embed, build-with-ai, turnstile,
  data-protection, local-testing, reinstall), `/osf-integration.md` and `/llms.txt` (endpoints in `docs/src/pages/`). Astro Starlight, static, own `package.json`; Node 26 in CI and locally.
- `.github/workflows/docs.yml`: build + check on PRs; deploys from main to GitHub Pages.
- `bridge.css` maps Starlight's variables to `--osf-*`; `tokens.css` is imported, never copied.
- `docs/scripts/check-dist.mjs`: links, anchors, third-party requests, the files for AI tools. `tests/Docs/DocsSiteTest`:
  every docs URL in the app has a page, no hardcoded colours, no em dashes (no Node needed).
- Release: `docs` is on both exclusion lists; the verifier also refuses `node_modules` and
  `package.json` at any depth.
