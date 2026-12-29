# Resolved questions

Moved from QUESTIONS.md, unchanged, under their original headings and numbers.

## Increment 7

1. **No-JS submissions vs the token stage — SECURITY/SCOPE. RESOLVED
   (2026-08-26, fix/nojs-policy).** Architect ruling: refine option (b) below
   into a per-form toggle. Migration 009 adds
   `forms.allow_nojs INTEGER NOT NULL DEFAULT 0`.
   - `allow_nojs = 0` (default): an HTML-negotiated (no-JS) POST with a
     missing, forged or too-young token gets an HONEST error page — *"This
     form requires JavaScript to submit. Your message was not sent."*
     (`400 javascript_required`) — never the fake-success page, and nothing
     is stored. This is a deliberate, documented exception to "bot checks
     fail silently": a full-page navigation that silently claimed success
     would actively mislead a genuine no-JS submitter, which is worse than
     an honest failure telling them what to do (enable JS, or ask the site
     owner to turn the flag on).
   - `allow_nojs = 1`: a *missing* token on the HTML-negotiated path skips
     the token check entirely (the min-time bot check is knowingly waived
     for this subset) so a genuine no-JS submission is stored and delivered.
     A *present but forged/too-young* token on this same path is still
     treated as a bot signature and falls through to the ordinary silent
     discard — the waiver is narrowly for "no token at all", not for a bad
     one. All other stages (origin, rate limits, honeypot, email MX,
     Turnstile) apply unchanged.
   - Honeypot hardening: the admin embed-code panel's snippet now ships the
     `_osf_hp` field as a static hidden `<input>` (inline `display:none` +
     `aria-hidden` + `tabindex="-1"`), so it protects no-JS posts too;
     `osf.js` reuses it instead of injecting a duplicate when already present.
     A filled honeypot on the HTML path still gets the generic success page
     (never the honest error) and is discarded either way — humans never
     fill it, so there is no honest signal to give back.
   - JSON/fetch path is completely unchanged regardless of `allow_nojs`
     (locked by regression tests): the embed always sends a token, so this
     toggle only ever affects a plain `<form>` POST with the script absent.
   - Admin form-edit gained an "Allow submissions without JavaScript"
     checkbox with an inline trade-off sentence (reduced bot protection;
     Turnstile-enabled forms cannot be submitted without JavaScript either
     way, since Turnstile itself needs the script); `bin/osf form:list` shows
     an `[allow_nojs]` tag. See `src/Submit/Stages/TokenStage.php`,
     `tests/Http/SubmitHtmlResponseTest.php`, HISTORY.md.

   Original question, for context: "Progressive enhancement is absolute": a
   plain form must POST to the endpoint with JS off and work. But a no-JS
   POST carries no `_osf_token` (the token is fetched and injected by JS),
   and the LOCKED `TokenStage` treated a *missing* token as a bot signature —
   it returned a silent fake success and stored/relayed nothing. Net effect:
   a genuine no-JS submitter saw the "Message sent" HTML page but no email
   was delivered. Options considered were (a) accept no-JS as
   best-effort/degraded (simplest, no code change); (b) distinguish a
   completely absent token from a forged/too-young one — missing → proceed,
   forged/too-young → keep the silent discard (chosen, gated per-form); (c) a
   server-issued token embeddable in the static snippet — not currently
   possible (the snippet is static HTML the site owner pastes).

2. **`osf.js` is 15.4 KB unminified, over the 12 KB brief target. RATIFIED
   (2026-08-26, architect ruling, fix/nojs-policy).** Keep the readable
   ~15 KB file with the 16 KB `EmbedAssetTest` regression guard — option (a)
   below, as proposed. No further action; the guard stays as the ongoing
   regression check.

   Original question, for context: the locked rich-UX feature set (submitting
   spinner, success overlay dialog with focus trap + Esc/OK, submitted panel
   with "Send another", inline field errors + form-level strip, invisible
   `token_expired` retry, Turnstile load/render/reset, aria-live
   announcements, themeable injected CSS, `prefers-reduced-motion`,
   `data-osf-ui="none"`, events) does not fit in 12 KB as *readable,
   unminified* source — even stripped of all indentation, blank lines and
   comments the code floor is ~12.5 KB, so 12 KB is unreachable without
   cutting a feature or shipping a build artefact. "No build step" and
   "unminified" rule out minification. Options were: (a) accept the readable
   ~15 KB (chosen/ratified); (b) drop/trim a feature to approach 12 KB;
   (c) permit a committed minified build despite the no-build-step rule.

## Increment 6b

1. **Branch base: 6b was built on `feature/increment-6a-installer`, not `main`.
   FLAG FOR MERGE ORDER (not blocking). RESOLVED (2026-08-26): 6a then 6b were
   merged to `main` via PRs #15 and #16; Increment 7 branches cleanly off main.**
   The 6b task prompt said to branch from `main`, but Increment 6a (the browser
   installer engine) has not been merged to `main` yet — its `src/Install/*`,
   the atomic config writer, `Config::load/fromFile`, `DB_USER/DB_PASS` and the
   installer done screen live only on the 6a branch. Task 4 (done-screen +
   dashboard handoff) and the "config write-back via the existing atomic writer"
   requirement both depend on 6a. Branching 6b from `main` would have dropped all
   of that. Decision: branch 6b off `feature/increment-6a-installer`. Merge 6a
   first, then 6b (or merge 6b, which contains 6a's commits, as one). No code
   question here — just merge-order awareness.

## Increment 2

1. **/v1/submit CORS preflight origin decision. RESOLVED (2026-08-24).**
   The any-active-form preflight match was rejected: it let a caller
   enumerate an installation's registered origins by probing preflights
   with different Origin headers. Fix: the form key moved into the URL
   (`POST /v1/form/{form_key}/submit`), so the preflight resolves the
   specific form and echoes the origin only when that form's own allowlist
   matches — exact, per-form, no enumeration surface. See
   fix/submit-route-form-key and the HISTORY.md entry for 2026-08-24.

## Increment 3

1. **Delivery content vs. the `store_content` toggle. RESOLVED (2026-08-24).**
   Decision: option (a) — content is always stored at submission time as the
   in-flight delivery payload; `store_content` now governs retention after a
   successful send (cleared on `sent` when off, kept when on; `failed`/`dead`
   always keep it for retry/recovery until the retention purge). See
   fix/mail-content-lifecycle and the HISTORY.md entry for 2026-08-24.

   Original question, for context:
   `DeliveryService::attemptDelivery()` loads the submission row and builds the
   email from its stored `content` (as the sprint prompt specifies). But
   `store_content` defaults OFF and, when off, the `content` column is NULL —
   so the relayed email lists no fields, and a retry has nothing to resend.
   For a form-to-email service this is the wrong default for the core use
   case. Options for the architect:
   (a) store submitted content unconditionally for pending delivery and let
       `store_content` govern *retention* (purge/redact after a successful
       send) rather than initial storage — cleanest, but changes the meaning
       of the existing toggle and the `testStoreContentOffKeepsMetadataOnly`
       assertion;
   (b) add a separate, always-populated delivery-payload column consumed and
       cleared by the mailer, leaving `store_content` about admin retention;
   (c) have the in-request first attempt use the live posted fields (always
       available) and accept that retries of `store_content=0` forms carry
       metadata only.
   Implemented as specified for now (reads `content`; empty when off). The
   local test recipe enables `store_content` so the email shows fields.

2. **Storage-only requires an empty `SMTP_HOST`, which `fromEnvironment()`
   cannot express. RESOLVED (2026-08-24).**
   Decision: added a dedicated `MAIL_ENABLED` config flag (env-overridable,
   default '1'). It is now the primary delivery switch — delivery is
   attempted only when `MAIL_ENABLED` is truthy AND `SMTP_HOST` is
   non-empty — with the host check kept only as a secondary guard. See
   fix/mail-content-lifecycle and the HISTORY.md entry for 2026-08-24.

   Original question, for context:
   The empty-value fallback in `Config::fromEnvironment()` keeps the
   `SMTP_HOST` default ('localhost') even when the env sets it to '' (locked
   by `testBlankAndFalseValuesFallBackToDefaults`). Storage-only operation
   therefore can't be selected by blanking `SMTP_HOST` through the
   environment. Handled by: the front controller passes a real mailer only
   when `SMTP_HOST !== ''`, and `Config::fromValues()` (explicit construction,
   empties honoured) exists for tests/programmatic callers. If operators are
   expected to disable mail via env, a dedicated `MAIL_ENABLED` flag (empty by
   default) would be clearer than overloading `SMTP_HOST` — flagging for the
   installer increment.

## Increment 8

1. **The zip PHP extension is not available in this dev container — DEVIATION,
   resolved without asking.** The task prompt stated the build tooling would use
   "PHP + zip extension". In this container `ZipArchive` is not compiled into
   PHP (`php -m` shows no `zip`; there is no `zip.so`), though the `zip` and
   `unzip` CLI binaries are present. Rather than add/build an extension (which
   is not a Composer dependency and would be a container change), the
   build/verify scripts use `ZipArchive` when it is loaded and fall back to the
   `zip`/`unzip` CLIs otherwise (`bin/release_lib.php`: `osf_zip_dir`,
   `osf_unzip`). The CI `package` job installs PHP with the `zip` extension, so
   CI exercises the `ZipArchive` path; local dev-container runs exercise the CLI
   fallback. Both produce/verify the same artefact. No architect input needed —
   flagged only so the extension gap in the base image is on record (worth
   adding `zip` to the devcontainer Dockerfile in a future housekeeping pass).

## Increment 5d

1. **Devcontainer zip extension — now added (follows up Inc 8 #1).** The
   housekeeping pass suggested in Increment 8 #1 is done: `.devcontainer/
   Dockerfile` now installs `libzip-dev` + `docker-php-ext-install zip`, so the
   `ZipArchive` path works locally after the next container REBUILD. The
   CLI fallback in `bin/release_lib.php` is retained as belt-and-braces. No
   architect input needed — noted for the record.

## Notification email sprint (fix/email-layout-turnstile-strip) - non-blocking

3. **Existing em dashes in INSTALL.txt.** `bin/build-release.php` already had
   em dashes in the generated INSTALL.txt (against the copy rule, and not
   covered by NoEmDashTest). Left untouched as out of scope.

## Sprint U1: signed releases + update notice (2026-12-21) - non-blocking

5. **Resolved from the email sprint, item 3:** the em dashes in INSTALL.txt are
   gone.

## Sprint U2: upgrade page (2026-12-21)

4. **Resolved in 0.4.1: backups are pruned.** A successful upgrade keeps the 3 most
   recent database copies in `var/backups/` (`-before-rollback` copies count).

5. **Resolved from U1, item 2:** the check now looks at every newer release.

## 0.4.2: upgrade visibility, mailbox check (2026-12-21) - non-blocking

1. **Resolved in 0.5.0: the advisories in shipped libraries.** PHPMailer, slim/slim and
   slim/psr7 were updated and `composer audit` is clean. PHPMailer went to a new major
   version (7), because the fixes exist only there.

2. **Resolved in 0.5.1 (cap raised to 1.5 MB, zip trimmed; see 0.5.1 below).** Little room
   left in the zip. Upgrades on hosts with a 2M upload limit need the zip
   to stay under 1 MB (1,048,576 bytes); 0.5.0 is about 997,000 bytes. `verify-release` now fails above that, which would
   also stop a release. Unused parts of sodium_compat (post-quantum code, about 46 KB)
   could go next, or the preflight's 1 MB margin could be lowered for later versions.

## 0.5.2: 2FA audit (2026-12-21) - non-blocking

1. **Resolved in 0.5.3: re-authentication now shares login's rate limit.** See below.

## Native dev environment (chore/native-dev-environment)

1. **Resolved (fix/config-writer-symlink): fixed in the app, in `ConfigWriter` and
   `InstallerService`; the TMPDIR workaround is gone.** **`ConfigWriter::atomicWrite` fails when the config folder path contains a symlink.**
   It calls `tempnam($dir)` and rejects the result unless `dirname($tmp) === $dir`. PHP's
   `tempnam` returns the symlink-resolved path, so the check fails whenever `$dir` is not
   already a real path. On macOS `sys_get_temp_dir()` is `/var/folders/...` and `/var` is a
   symlink to `/private/var`, which failed 24 tests (ConfigWriterTest, InstallerServiceTest,
   MailWizardHttpTest, CliMonitorTest, MonitorServiceTest and others). The same thing could
   hit a real shared host whose home directory is reached through a symlink (the installer or
   the mail wizard would answer "Could not create a temporary file next to the configuration").
   Not a PHP 8.3 issue. I did not change app code (out of scope). Workaround: `composer test`
   sets TMPDIR to `realpath(sys_get_temp_dir())`. Suggested fix: compare `realpath($dir)`
   with `dirname($tmp)`. Please rule.
2. **Resolved: the dev server stays on 127.0.0.1.** **`composer serve` bind address.** Changed from `0.0.0.0` to `127.0.0.1` (the dev server no
   longer listens on the LAN; `localhost` binds IPv6 only with PHP's built-in server, which
   breaks the 127.0.0.1 browser checks). Say if you want 0.0.0.0 back.
3. **Resolved (fix/config-writer-symlink): script fixed, app unchanged, TOTP codes stay
   single use.** The cause given here was incomplete: the main one was the shared login
   rate limit (5 per admin per 15 minutes, 3 used per browser). The script header now says
   to start the server with raised limits, and each browser waits for a fresh window.
   **`tests/browser/2fa-double-submit.mjs` is flaky when it runs all three engines in
   one go** (TOTP codes are single use and the engines share a 30 second window). Each engine
   passes alone. Left unchanged.

## Docs site foundation (feature/docs-site-foundation, 2026-12-22)

1. **A wrong Turnstile secret key silently turns the check off. RESOLVED (2026-12-22, 0.5.4).** Cloudflare answers an
   invalid secret with HTTP 400 and `{"success":false,"error-codes":["invalid-input-secret"]}`
   (seen on 2026-12-22). `CurlTurnstileVerifier` maps every non-2xx answer to UNAVAILABLE, so
   the submission is let through with no warning in the admin panel. The fail-open rule is meant
   for outages. The guide tells people to look for "Spam check: passed" in the email. Suggested:
   treat `invalid-input-secret` as a configuration error and show it on the form or Status page.
2. **Without PHP's `curl`, a Turnstile form crashes. RESOLVED (2026-12-22, 0.5.4).** The hosting check marks a
   missing `curl` as "Heads up" and says openSendForm still works, but the verifier calls
   `curl_init()` without checking that it exists. Confirmed: every submission gets a 500.
3. **`mbstring` is needed but not checked. RESOLVED (2026-12-22, 0.5.4).** The dashboard, submissions page and mail code call
   `mb_*` functions, and no polyfill ships. The installer's hosting check does not test for it.
   Confirmed: without it, submissions answer `{"ok":true}` but stay "received" and are never emailed,
   with no error shown (`DeliveryStage` swallows the exception).
   The landing page lists it as required.
5. **RESOLVED (2026-12-22, 0.5.4).** **"Use test settings" fills in host `mailpit`,** a container name that no longer resolves since
   development went native. The guide says to change it to `localhost`. Suggested: change admin.js
   and the hint in `mail_fields.php`.
6. **A default port in an allowed origin never matches. RESOLVED (2026-12-22, 0.5.4).** `https://example.com:443` is accepted and
   stored with the port, but browsers leave it out of the Origin header.
7. **README statements that differ from the code. RESOLVED (2026-12-22, 0.5.4).** (README left as it was then):
   - Installing: "Email comes after first login". The installer has an email step.
   - Installing: the steps listed leave out email, scheduled tasks and bot protection.
   - cPanel walk-through: "The final screen gives you the two cron commands". They are on the
     Scheduled tasks step, and later under Email > Settings.
   - Re-running the installer: does not say that settings are replaced, that the same admin
     email is refused, or that anyone can run the setup until it is finished.
   - Theming: names the docs site "osf-php.com"; it is opensendform.com.
   - Theming: "All colour pairs meet WCAG AA". In light mode the accent, warning and danger
     colours on their own `-subtle` backgrounds do not (4.2 to 4.4), nor does `--osf-text-subtle` on
     the dark background (about 4.1). The docs site avoids these pairs.

## Install guide (feature/docs-site-foundation, 2026-12-22)

1. **The "shared public_html" layout does not work. RESOLVED (2026-12-22, 0.5.4): not supported in v1.** INSTALL.txt (step 4b) and README describe moving
   the contents of `osf-php/` into `public_html`. With Apache and the real files, `/` then shows a list of
   files and `/install` is a 404, because the app's root has no index file or rewrite rule. A comment in
   `public/.htaccess` says such a request is sent on into `public/`, but that file is not read there. The
   guide leaves this layout out and tells people to ask their host. Fix it or remove it from the docs?
2. **The hosting check cannot show two of the problems it looks for. RESOLVED (2026-12-22, 0.5.4).** `AppFactory::create` opens the
   database before the installer runs, so a missing `pdo_sqlite` or an unwritable `var/data` gives an
   empty 500 page. The rows for them, and "choose MySQL instead", are never reached.
4. **RESOLVED (2026-12-22, 0.5.4).** **The cron commands use `PHP_BINARY`** as the web server sees it. Under PHP-FPM or LiteSpeed that is
   probably not the command line PHP. Not testable here. The page mentions a fallback; the guide too.
5. **The embed panel says the form "still works if JavaScript is off". RESOLVED (2026-12-22, 0.5.4).** By default it does not:
   "Allow submissions without JavaScript" is off, and the visitor gets an error page.
6. **RESOLVED (2026-12-22, 0.5.4).** **"Select PHP Version"** is named in the installer's advice. It is not in cPanel's own documentation,
   which has MultiPHP Manager, so some users will not have it.

## Embed resilience (feature/embed-resilience, 2026-12-26) - non-blocking

1. **RESOLVED (2026-12-26).** **A submission that times out may have been stored.** After 30 seconds without an answer the visitor reads "Your
   message has not been sent". If the server did store it and only the answer was lost, sending again makes a
   duplicate. Preventing that needs a unique id per message that the server recognises, a pipeline change. Wanted?
   *Ruling:* no message id will be added. The wording now says that sending could not be confirmed.
2. **RESOLVED (2026-12-26).** **`MIN_SUBMIT_SECONDS` above 4 silently drops messages again,** because the browser waits 4 seconds. The README
   says so. The token reply could tell the browser the real value.
   *Ruling:* the token reply has `min_seconds` and osf.js waits one second longer, at least 4.
5. **RESOLVED (2026-12-26).** **allow_nojs together with Turnstile:** the code keeps its action as ordered, but such a visitor is taken to an
   error page. Should the generated code leave the action out while Turnstile is on?
   *Ruling:* the default code is generated while Turnstile is on; the admin help says that this changes the code.
8. **RESOLVED (2026-12-26, 0.6.0).** **The guides are now behind** (docs pages were out of scope): install ("The website says 'Could not reach the
   server'"), turnstile (mentions the script line) and local-testing. Update them with the release.

## Embed polish (feature/embed-polish, 2026-12-26) - non-blocking

1. **APPROVED (2026-12-26).** **Saving a form now stays on its edit page** instead of going to the list, because the notices and the embed
   code are there.
   *Ruling:* saving a form stays on its edit page.

## AI integration (feature/ai-integration, 2026-12-27)

1. **RESOLVED (2026-12-27, 0.7.0).** **WordPress breaks the 0.6.0 embed code in page content.** Found while checking the examples. In a
   Custom HTML block, WordPress 7.2 (block theme and classic theme) reads `tries < 10 ... >` in the starter as a tag
   and turns `&&` into `&#038;&#038;`. The script then has a syntax error, and the form stays off with "This form needs
   JavaScript." Nothing is lost, but the form never works. The code was frozen for this sprint, so only the
   documentation changed: form in the block, script in the footer (tested in both themes). A later starter could avoid
   `<` before `&`, at the cost of new embed code: forms show the neutral "newer code" notice. Wanted?
   Client websites on WordPress that are being updated now should be checked.
   *Ruling:* fix it in 0.7.0. The starter has no `&` and no `<` any more. Pasted in one piece, it works in a Custom HTML
   block (block and classic theme) and in the classic editor.
3. **Online version check:** the file asks the AI to compare its version online. Until the site is
   deployed with this branch, that address gives 404, which the test sessions reported and handled. Live since 2026-12-27.
6. **RESOLVED (2026-12-27, 0.7.0). Firefox lost typed text while osf.js wrapped the form.** Also in 0.6.0. After Firefox's
   `moveBefore`, a single-line field in use loses the next text it gets: a typed letter, or a whole piece that is pasted or
   filled in. Sometimes the page crashed. *Ruling:* fix it in 0.7.0, osf.js up to 29 KB.
   *Done:* osf.js no longer uses `moveBefore` in Firefox, but the older way of moving that browsers without it use.
   The first proposal (`active.blur()`) also worked, but sent an early `change` event to the website's own scripts.
   **Not tested: the on-screen keyboard of a phone.** No simulator is installed; Joel tries it after the upgrade.
   Firefox for Android now also moves the older way, which may close the keyboard for a moment.
7. **RESOLVED (2026-12-27, 0.7.0). Random failures of the Firefox embed suite.** Causes, each with a trace:
   - *Product, item 6:* the test's text for the email field was lost, so the browser refused to send an empty required
     field. All failures on a quiet computer were this ("submit answered", "other JSON", "a starter from before", confetti).
   - *Product, server:* two first submissions in the same moment both made the rate counter's row, and one got a 500. The
     visitor saw an error and kept the text. Fixed in `RateLimiter`; see item 10.
   - *Tests, only on an overloaded computer:* `min_seconds` and the length of the confetti were timed by the test instead
     of the page; "several forms" typed behind a dialog; waits were too short.
   - *Tests:* each run left about 16 PHP processes behind, thousands in all. Both suites now stop them.
8. **RESOLVED (2026-12-27, 0.7.0). Two forms on one page.** Found in a trace of item 7. The "Message sent" dialog of one form
   took the focus from a visitor who had gone on to type in the other form or elsewhere on the page. The next letters were
   lost, and a space pressed OK. The dialog, and the message at a refused email address, now leave the focus with someone
   who is typing outside that form.
   Commit a962003.
10. **RESOLVED (2026-12-27, 0.7.0): released as it is. The fix for simultaneous messages** (commit 2affe2b, `RateLimiter::hit`).
   - *Cause:* the limiter looks for the counter row and then makes it. Two requests that are first in a window (one minute
     per address, one hour per form) can both find none; the second INSERT breaks the primary key and gives a 500.
   - *Before the fix, also in v0.6.0:* the refused message was not stored or sent. With JavaScript the visitor saw an error,
     never a success, and kept the text. Without JavaScript (allow_nojs) the browser shows an error reply instead.
   - *Fix:* when the INSERT fails, count on the existing row; if there is none, the error is passed on as before.
   - *To judge:* that request counts itself as the second, also if more came in between, so a limit can be passed by a few
     in the same moment. The limiter already allowed that by design. The admin login uses the same limiter.
   - *Not tested:* MySQL, which cannot be installed yet, and its handling of a failed INSERT.
   *Ruling:* approved. Open item for later: count a request before checking the limit, so that simultaneous admin sign-in
   attempts cannot pass it.

## Turnstile box (2026-12-27, feature/turnstile-box)

11. **Rounded corners:** a website needs `border-radius` and `overflow: hidden` on `.osf-cf`. That cuts the corners of the widget, which is
    close to the ruling on not hiding it. To be decided before it is documented.
12. **No longer true, not changed, because the prompt limits the texts to what the tests require:**
    - README: `data-osf-embed` "always `1` so far"; the Turnstile row (widget left, button right); "Connecting" (within one screen);
      which settings change the code. `data-osf-load="near"`, `data-osf-theme` and `data-osf-turnstile` are not described.
    - Guides: embed ("When the form connects", attributes, "When you need new code"), turnstile ("You do not need to change the code",
      the place of the box), data protection (when the form and Turnstile load, twice).
    - AI instructions ("Loading", attributes, Turnstile) and the checklist in `tests/embed-manual.html`.
    - Form page: "turning Turnstile on or off then changes the embed code" is true, but it is now so for every form.

## Privacy notice (2026-12-28, feature/privacy-notice)

9. **Turnstile box, 11 (rounded corners)** is decided by the prompt: `border-radius` and `overflow: hidden` on `.osf-cf`. Documented.
   Turnstile box, 12 (sentences no longer true) is done.

## Edit form page (2026-12-28, feature/edit-form-page)

**RESOLVED (2026-12-28).** Joel confirmed all points as they are, except 5, which was changed:

1. **The old contact address stays in one place until Mark as done.** The migration empties the setting, but `forms.embed_copied`, the record of
   the code on the website, still holds the address. What changed needs it to show the old line, and the address is public on that website
   anyway. Mark as done removes it. The release notes say so.
2. **`turnstile_enabled` can be NULL,** which means that having both keys decides. So keys that 0.10.0 saves after a rollback do not end up
   switched off after the next upgrade.
3. **Deleting the Turnstile keys:** clear the site key, then turn the switch off. The switch alone keeps them.
4. **"Your website will need new code after saving"** shows only for a form whose code was copied before. Without that there is no website yet.
   It also stays away when saving brings back the code that the website has.
5. **A website address typed without a scheme** gets `http://` for `localhost`, `127.0.0.1`, `[::1]` and names ending in `.localhost`, and
   `https://` for everything else. A typed scheme always stays. (Before the ruling, all of them got `https://`.)
6. **A privacy policy such as `other-site.com/privacy`, without https://, is refused** with an explanation. It could be a folder on the website, but
   that is unlikely, and the link would be broken.
7. **Saved with new code pending:** the bar shows the new code, and says "Saved." to screen readers only.
8. **Pause and Activate** are the words in the list of forms, next to Active and Paused. `form:enable` and `form:disable` in `bin/osf` keep their names.
9. **Forms from before 0.6.0** get the "newer code" text too. What changed then says to replace all of the code, as nobody knows what they have.
10. **CLAUDE.md:** one line was changed, because the sub-navigation is now on System only.
11. **CONTEXT.md is about twice its limit of 150 lines,** as it was before. Shortening it means deciding which rulings to drop.

## Success message and last row (2026-12-28, feature/success-message)

1. **RESOLVED, accepted.** **Code of format 1 on a form with Turnstile still moves once.** That is code from before 0.10.0, or without a starter. It keeps no place free for
   the box, so when it connects, the box needs room and the button goes to the right. "Must not jump" and "code without a starter box gets
   the new layout" cannot both hold there. The fields above do not move, and nothing moves again when the widget appears. Formats 2 and 3, and
   all code without Turnstile, move by 0 px. The new code is the cure.
2. **RESOLVED, accepted.** **The box is square on older code too,** also where a website rounded it as the guides said until now. Such a box changes its corners when
   the form connects, as osf.js then adds the rule. Nothing moves.
6. **RESOLVED, accepted.** **A form that is lower than the message** grows with it, so there the content below does move. An example is a form with one field.

## Overlay and labelled Turnstile box (2026-12-29, feature/overlay-and-placeholder)

1. **RESOLVED, confirmed by Joel.** **If Turnstile itself fails, the label goes but the empty room stays,** as nothing on the page may move.
2. **RESOLVED, confirmed by Joel.** **After Back to form the overlay stays away** until the visitor tries again, also when quiet retries fail.
3. **RESOLVED, confirmed by Joel.** **Back to form while it connects cancels the send,** so that no half-edited message goes out.
4. **RESOLVED, confirmed by Joel.** **Entering a field counts as typing,** so the overlay does not come at the moment of the click.
5. **RESOLVED, accepted by Joel.** **`starter.js` is almost full** (11,254 of 11,264 bytes). To get there most comments moved to DECISIONS.md.
6. **RESOLVED, accepted by Joel.** **The label uses the grey-free box only with the new starter.** Where inline scripts are blocked, `osf.js` makes the box, still grey and without a label.
7. **RESOLVED, accepted by Joel.** **Browsers without `color-mix` (before 2023)** show the dialog without a tint, and the label without an outline. The dialog has its own
   background, so it can be read.
8. **RESOLVED, accepted by Joel.** **An old browser that lacks CSS `mask`** without a prefix (Chrome before 120) shows the widget's border as Cloudflare draws it.
