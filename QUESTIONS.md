# Open questions for the architect

## Installer polish r2 (2026-10-18, fix/installer-polish-r2)

All ten tasks were prescriptive and implemented as ruled; no blockers. Three
interpretive decisions recorded for transparency, none blocking:

1. **Help-circle glyph (task 4b) implemented as a CSS circle around the
   existing "?" character, not a new glyph/entity or an SVG.** The ruling
   offered "a suitable glyph/entity... otherwise a tiny inline SVG"; a
   CSS-drawn circle (`.osf-help-link`: fixed size, `border-radius: 50%`,
   centred "?") sidesteps cross-platform glyph-rendering risk entirely and
   needed no new icon. Flag if a literal Unicode glyph or SVG badge was
   intended instead.

2. **Top-of-step "Skip" control (task 3) is styled with the existing
   `.osf-link-button` (text, underlined, no border), not a secondary/outline
   button.** Reasoning: it is deliberately the quieter of the page's two
   calls to action, in contrast with the bottom row's heavier primary/
   secondary buttons. It submits the real step `<form>` via the HTML `form=`
   attribute (no JS) so it works with JavaScript off, matching the project's
   no-JS-first convention. Flag if a bordered button was intended for visual
   parity with the Bot-protection step's bottom-row skip.

3. **Content-width fix (task 6) verified by assertion, not by reproducing
   the pixel drift, in THIS dev container.** `scrollbar-gutter: stable` is
   the textbook structural fix and is locked by both a PHPUnit rule-presence
   test and a new `tests/browser/content-width-check.mjs` Playwright script
   (same non-CI pattern as the existing header/rhythm checks) that asserts
   identical `main.container` width across Dashboard/Email/Admins/Status in
   both themes — it passes. However, this container's headless Firefox does
   not reserve any layout width for the scrollbar even on a genuinely
   overflowing page (`document.documentElement.clientWidth ===
   window.innerWidth` regardless of `scrollHeight`), so the specific
   before/after pixel difference the operator saw could not be reproduced
   here to confirm root cause by elimination. The fix is standard practice
   for exactly this failure mode and is the one the task prompt itself named
   as the prime suspect; flag if independent confirmation on a real desktop
   browser is wanted before considering this fully closed.

## Onboarding v2 (2026-09-20, feature/onboarding-v2)

All tasks were prescriptive and implemented as ruled; no blockers. Four
interpretive decisions recorded for review:

1. **MAIL_ENABLED switch (task 3e) is a `:checked` checkbox, not the button
   `.osf-switch`.** The existing `.osf-switch` is a standalone CSRF-POST button
   (immediate toggle, driven by `aria-pressed`). The mail toggle must submit
   WITH the settings form, so it is an `input[type=checkbox].osf-switch` styled
   with the same track+thumb (added `appearance:none` + `:checked` rules beside
   the button variant). Same visual language; degrades to a plain checkbox with
   no CSS. Flag if a literal shared control was intended.

2. **"Fresh install" SSL/TLS default (task 3a) is detected by config-file key
   absence.** The admin Email page preselects SSL/TLS + 465 only when neither
   `SMTP_HOST` nor `SMTP_ENCRYPTION` exists in var/config.php (never configured);
   once saved, the stored choice wins. The installer step always leads with the
   friendly default. No blocker.

3. **Cron `php` path uses `PHP_BINARY` (task 2d).** Under a web SAPI `PHP_BINARY`
   can be a non-CLI binary (php-fpm), so the done screen bakes it in AND states
   the common `/usr/local/bin/php` fallback verbatim, exactly as the ruling
   allows. If a host's web/CLI PHP differ, the operator swaps the leading path.

4. **"Step Continue button" spacing (task 1a).** Interpreted as the installer's
   forward buttons (admin "Continue" + database "Test and continue"); both now
   sit in `.osf-actions.osf-step-actions` with a `--osf-space-5` top margin.

## Hardening sweep (2026-09-16, feature/hardening-sweep)

All tasks were prescriptive and implemented as ruled; no blockers. Two
decisions are recorded here for transparency, both non-blocking:

1. **TOTP replay counter is shared across login step-up AND sensitive-action
   re-auth — UX note, non-blocking.** Migration 011 adds a single
   `admins.totp_last_timestep`, advanced whenever a code is accepted for either
   purpose. The consequence: an admin who has just completed the login second
   factor with the current code, and immediately opens *Disable 2FA* / *regenerate
   recovery codes*, must wait for the authenticator to roll to the next code —
   re-entering the just-used code is (correctly) refused as a replay. This is the
   intended security behaviour; flagged only because it is a small, deliberate
   friction. A separate counter per purpose would remove it at the cost of a
   weaker guarantee; not done.

2. **`admin:reset-2fa` takes a raw admin ID with no `admin:list` companion —
   ergonomics note, non-blocking.** Recovering a locked-out admin needs the
   numeric ID, but there is no CLI command that lists admins (the web Admins page
   does, which a locked-out operator cannot reach). The README runbook notes the
   first admin created is `#1`, which covers the common single-admin install.
   Flag if a `bin/osf admin:list` is wanted; out of scope for this sweep.

3. **Doctrine verification (Task 5) found reality already correct — no change.**
   The "web never migrates, CLI auto-migrates at boot, installer migrates"
   doctrine held everywhere; `AutoMigrationDoctrineTest` now locks both
   directions. No deviation to record.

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

2. **Shared token contract with the docs site — ASSUMPTION, non-blocking.** The
   task frames `tokens.css` as "shared with the docs site" and the README now
   says the docs site loads the same `tokens.css`. The docs site
   (opensendform.com) is out of this repo's scope, so this sprint only produces
   the app-side contract; keeping the two in sync is a cross-repo convention,
   not something enforced here. If the docs site should instead vendor a copy or
   consume a published artefact, say so and we'll adjust the README wording.

3. **No-hardcoded-colours grep scope — DESIGN NOTE, non-blocking.** The
   enforcement test (`DesignSystemTest::testNoHardcodedColoursOutsideTokens`)
   forbids hex and `rgb()/hsl()` everywhere it scans (templates/ +
   `public/assets/*.css|js`), and additionally forbids CSS *named* colours in
   `.css/.js` files only — named-colour matching is skipped for templates to
   avoid false positives on English prose. Exemptions: `tokens.css` (the
   contract) and `vendor/qrcode.js`; `public/embed/osf.js` is out of scope by
   the sprint's scope fence. Flagged so the chosen enforcement boundary is on
   record.

## fix/delivery-sweep-dns-timeout-field-errors (2026-09-08)

1. **Task 4 field-scoped errors — reported bug did NOT reproduce, non-blocking.**
   The sprint prompt described `invalid_email` rendering "under EVERY field".
   A headless (Firefox) DOM check of both the committed HEAD `osf.js` and the
   updated version showed each email error already attaching to ONLY the email
   field, with unmapped codes (e.g. `rate_limited`) rendering solely in the
   form-level strip — i.e. current `main` was already field-scoped. The change
   shipped anyway converts the inline `if` to an explicit self-documenting
   `FIELD_FOR_CODE` map (as the ruling asked) and hardens/future-proofs it,
   but it is not a behavioural fix. Flagged only so the record is accurate; no
   architect input needed. If the operator can still reproduce per-field
   duplication, it is almost certainly a STALE CACHED `osf.js` (the embed asset
   is served `immutable` with a `?v=` bust) rather than a code defect.

2. **Bounded DNS mechanism — decision recorded, non-blocking.** Task 3 was
   implemented as a raw-UDP bounded DNS client (`BoundedDnsChecker` +
   `UdpDnsTransport`) rather than a bounded subprocess, because a `php -r`
   subprocess is unreliable on shared hosting under mod_php/FPM (`PHP_BINARY`
   is the SAPI binary, not a CLI). The UDP client fails open on anything
   inconclusive (incl. no readable `/etc/resolv.conf`), so a firewalled or
   misconfigured host degrades to accept-all + SMTP-arbitration rather than
   blocking. Noted in case the architect prefers a different bounded
   technique; no blocker.

## feature/form-submission-deletion (2026-09-08)

1. **`submissions:purge --status` + `--form` combination — decision recorded,
   non-blocking.** The architect prescribed exactly three deletion repository
   methods: `deleteById`, `deleteAllForForm(formId)` (form-scoped) and
   `deleteAll(?status)` (status-scoped). Neither expresses the *intersection*
   of a status AND a form, and the admin panel offers no status+form bulk
   delete either (its "Delete all" is status-scoped only; form deletion
   cascades a whole form). So `bin/osf submissions:purge` accepts `--status`
   OR `--form` (or neither) but refuses the two together with a clear message
   and nonzero exit, rather than silently ignoring one filter or adding an
   off-contract repository method. Flag if a combined-filter purge is wanted;
   it would need a new `deleteFiltered(status, formId)` method. No blocker.

## feature/synthetic-monitoring (2026-09-09)

1. **monitor:run exit-code for an unreachable endpoint vs a failed check —
   decision recorded, non-blocking.** The rulings list "cannot reach the local
   HTTP endpoint" under the nonzero "monitor cannot operate" exit, but ALSO
   list "token fetch [error]" / "POST non-ok" under a normal *check failure*
   (exit 0, recorded + alerted). These overlap: a connection-refused during a
   check is both. Resolved in favour of treating any per-check transport error
   (token fetch or POST) as a FAILED CHECK — recorded, and an alert email
   attempted — because an unreachable public endpoint IS the breakage the
   operator must hear about, and the alert email is the primary channel.
   `monitor:run` therefore exits 0 whenever checks ran (failures included) and
   nonzero ONLY when a needed alert email itself could not be sent (the ruling's
   explicit "cannot alert" case), so cron output becomes the backstop. A fatal
   pre-check error (e.g. the database is unreachable) still surfaces as a
   nonzero exit via the CLI's top-level try/catch. Flag if a bare unreachable
   endpoint should instead exit nonzero without alerting; no blocker.

2. **Synthetic requests share one source IP against the per-IP rate limit —
   operational note, non-blocking.** Synthetic checks are REAL submissions and
   (by ruling) bypass no stage, so they count toward `RATE_IP_PER_MINUTE` /
   `RATE_FORM_PER_HOUR`, all originating from the server's own address. The
   staggered schedule (canary + due rechecks + at most one newly-introduced
   form per run) keeps a normal hourly run well under the defaults, and each
   check spends the min-submit wait between its token fetch and POST. A
   pathological config (many forms all due in the same run) could still trip
   the per-IP minute limit and self-report a false failure. Documented rather
   than special-cased, since exempting the monitor from a stage would violate
   the "never bypasses any stage" ruling. Flag if an operator hits it; the fix
   would be a trusted-source allowance in the rate-limit stage, out of scope here.

3. **Marker lives in the email BODY, not the Subject — decision recorded,
   non-blocking.** The ruling asks for an "unmistakable subject/body marker
   (e.g. `[OpenSendForm monitor]` + timestamp)". The delivered submission's
   Subject is derived by `MessageBuilder` from the form name (frozen-ish mail
   path; changing it risks the "no submitter content in a header" rule), so the
   marker is injected as a normal `message` field and appears prominently in the
   body with a UTC timestamp. Recipients can filter on it. (The separate ALERT
   emails the monitor sends DO carry the marker in their subject.) Flag if a
   subject-line marker on the delivered probe is required; it would need a
   small, careful `MessageBuilder` change. No blocker.

4. **Chrome-only appbar keeps Docs + theme toggle on no-session pages —
   decision recorded, non-blocking.** The ruling for the chrome-only variant
   says "brand row as appropriate for no-session". Read for consistency ("ONE
   header component everywhere; variants via parameters, not separate markup"),
   the chrome-only row 1 keeps the same furniture as the full variant MINUS the
   session-specific account menu — so login, the installer, the HTML submit page
   and error pages all show the product name, the external Docs link and the
   theme toggle. This means the public no-JS submit fallback (served on a form
   visitor's navigation) now advertises OSF branding + a Docs link. Flag if the
   truly public submit/error pages should instead show brand-only (no Docs, no
   toggle); it is a one-line change in `appbar()`. No blocker.

5. **"Step N of 7" — Finish is terminal, outside the count — decision
   recorded, non-blocking.** The ruling said to count the steps the flow has
   after the rework and decide whether Finish sits in or out, "be consistent,
   note it." The flow has seven CONFIGURABLE steps (Welcome, Requirements,
   Database, Admin account, Email sending, Scheduled tasks, Bot protection) plus
   a terminal Finish checklist that is reached only after commit and carries no
   forward action of its own. Finish is therefore OUTSIDE the count: every
   configurable step reads "Step N of 7" and Finish shows no indicator. Flag if
   Finish should read "Step 8 of 8"; trivial to change. No blocker.

6. **Skipped-cron reminder self-clears on monitor_checks evidence only —
   decision recorded, non-blocking.** The ruling allows clearing the dashboard
   banner "when a monitor/retry run is observed to have executed
   (monitor_checks/last-run evidence — use what exists, keep it simple)." A
   monitor run leaves a row in `monitor_checks` (queried via the new
   `MonitorRepository::hasAnyCheck()`), so the banner auto-clears once monitoring
   has run at least once. A `mail:retry` run leaves NO durable table trace, so it
   does not auto-clear the banner; the operator can still clear it explicitly via
   "mark set up" in the Email tab. Flag if `mail:retry` execution should also
   auto-clear it (would need a new last-run marker); no blocker.

## fix/cron-noise-and-monitor-cost (2026-10-15)

All tasks were prescriptive and implemented as ruled; no blockers. Three
non-blocking interpretive decisions recorded for review:

1. **First-run MONITOR_SECRET generation is SILENT under `--quiet`.** The
   ruling's noteworthy list for monitor:run is explicit — print under --quiet
   only when "any check failed, any alert was sent, or an alert could not be
   sent." Secret generation is a one-time first-run event not on that list, so
   a quiet first run writes the secret back to the config file but prints
   nothing (so cPanel sends no mail). The secret is still persisted; the
   operator simply isn't emailed about it. Non-quiet output still announces it.
   Flag if the first-run secret write should force output even under --quiet.

2. **Delivery poll interval = `timeout / DELIVERY_POLL_ATTEMPTS` (5), min 1s.**
   The ruling asked for "an immediate check, then at most a few short-interval
   re-checks; the poll interval tightens accordingly" as the timeout dropped
   30→10. Implemented as a fixed small number of re-checks (5) with the interval
   derived from the timeout (so at the new 10s default the interval is 2s and
   the five re-checks span the window; it tightens automatically if the timeout
   is lowered further). The Sleeper seam is whole-second, so sub-second polling
   was not pursued. Flag if a different cadence (e.g. a fixed 1s interval capped
   at N attempts) is preferred.

3. **`monitor:status` is unchanged; deferral surfaces only in the run output.**
   "Status/output reflect deferral" was read as the monitor:run summary (new
   `deferred` count, a "Deferred N form(s)…" line, and the `runtime:` summary).
   `monitor:status` already renders a not-yet-checked form as "due now", which
   naturally reflects a deferred form still awaiting its next run, so no change
   was made there. Flag if monitor:status should explicitly label forms deferred
   by the most recent run (would need to persist per-run deferral state).

## Status tab + rebrand (2026-10-18, feature/status-tab-and-rebrand)

All tasks were prescriptive and implemented as ruled; no blockers. Interpretive
decisions recorded for review:

1. **package.json `name` mismatch.** Task 2c said "package.json name already
   osf-scoped — align description". It is not: the name is
   `opensendform-dev-tools`. Following the literal instruction, the description
   was aligned to "openSendForm (osf-php)" and the **name was left unchanged**.
   If the intent was to also rename it (e.g. `osf-php-dev-tools`), say so and it
   is a one-line change. The field is a private dev-only manifest, never shipped.

2. **composer `name` chosen as `opensendform/osf-php`.** Task 2c said to update
   the name; the short form is `osf-php`, so vendor `opensendform` + package
   `osf-php`. Flag if a different vendor/package was intended. (The PSR-4
   namespace `OpenSendForm\` is untouched — exempt.)

3. **Rebrand scope — what was deliberately NOT changed.** Per the exemptions,
   the PHP namespace `OpenSendForm` and all code identifiers were kept. The
   embed `public/embed/osf.js` (explicitly out of scope) and non-user-facing
   source/asset file-header comments (e.g. `tokens.css`, `admin.js`,
   `public/.htaccess` brand headers, PHP doc-comments) retain their existing
   casing. User-facing UI/email/CLI/doc text, the generated config-file header,
   and the three deny-all `.htaccess` folder references were aligned. Flag if a
   full literal sweep (including comments) was wanted.

4. **Monitor staleness threshold.** "~2× the expected hourly cadence" was
   implemented as `EXPECTED_CADENCE_SECONDS = 3600`, `STALE_FACTOR = 2` (newest
   check older than 7200s ⇒ red "has not run recently"). The hourly cadence is
   the recommended cron; a host deliberately running `monitor:run` less often
   than every two hours will read as stale on the Status page. Constants are in
   `Admin\StatusReport` if a different window is wanted.

5. **World-writable probe scope.** `StatusController` checks the shipped code
   trees (root, src, public, templates, bin) plus `var/` and `var/data/` for the
   other-write (0002) bit. Flag if a different directory set is intended.

---

## Sprint: dark-canary monitoring redesign + DMARC fallback (fix/dark-canary-dmarc-skip, 2026-10-18)

Non-blocking decisions taken where the task prompt left a choice; flag any you
would have called differently.

1. **Dark-canary mechanism = self-addressed delivery.** Per the ruling's first
   listed option: a synthetic probe's delivery is addressed to the service's own
   `MAIL_FROM_ADDRESS` (routed in `DeliveryService` by the `is_synthetic` flag),
   so a genuine SMTP transaction completes to the local server and the accepted
   message lands in the service mailbox, reaching no human. The mail layer is
   not faked. The probe's submitted `email` field is left as the form recipient
   (it only becomes Reply-To on a self-delivered message, so it harms no one and
   keeps the probe passing the email-validation stage exactly as before). Flag
   if a dedicated reserved sink address (rather than the From address) was
   wanted.

2. **Retired two config keys + deleted MonitorSchedule.** `MONITOR_FORM_INTERVAL_HOURS`
   and `MONITOR_TIME_BUDGET_SECONDS` (and the stagger/defer logic + `MonitorSchedule`)
   are gone, since the redesign abolishes per-form scheduling and the single
   canary needs no time budget. Migration history is intact (monitor_checks
   stays; migration 012 only ADDs a `kind` column). Flag if the keys should have
   been kept as inert no-ops for config-file compatibility.

3. **Passive per-form signal = most-recent real delivery outcome by id.** A
   form's state is derived from its newest non-synthetic submission whose status
   is sent/failed/dead (ordered by id, so a later successful submission
   supersedes an older failure and drives recovery; an older row escalating to
   dead does not re-alert once a newer row has recovered). `received`/
   never-attempted rows carry no verdict and are ignored.

4. **Dashboard banner now tracks passive per-form delivery, not the canary.** A
   failing canary is surfaced by email (MONITOR_ALERT_EMAIL) and on the Status
   tab; the red dashboard banner ("Form delivery is failing") reflects real
   submissions that failed/dead and have not recovered (monitor_checks kind
   'form'). Flag if the banner should also raise on a canary failure.

5. **DMARC organizational-domain heuristic (no PSL vendored).** Per the ruling,
   a conservative two-label rule, extended to three labels under a known
   second-level suffix (co/com/org/net/gov/edu/ac/... under a 2-letter ccTLD:
   co.uk, com.au, ...). This is not a full Public Suffix List; an unlisted
   multi-level public suffix will yield too-short an org domain and the fallback
   lookup may miss. Limits are documented in a comment on
   `DeliverabilityChecker::organizationalDomain()`. Flag if a vendored PSL is
   later wanted for completeness.

## Notification email sprint (fix/email-layout-turnstile-strip) - non-blocking

1. **Spam-check verdict storage.** Retried emails need to know Turnstile
   verified the submission. It is kept as a server-set
   `_osf_turnstile_verified` key inside the stored content JSON (unforgeable:
   all `_osf_*` input is stripped; cleared with the content). The alternative,
   a new column, would break storing on upgraded installs until
   `bin/osf migrate` was run. Flag if a column is preferred.

2. **Widget fields as token.** "Consumed by the verification stage" was read as:
   `cf-turnstile-response` / `g-recaptcha-response` are accepted as the token
   when `_osf_cf` is absent (still verified with Cloudflare). Flag if they
   should be discarded only.

3. **Existing em dashes in INSTALL.txt.** `bin/build-release.php` already had
   em dashes in the generated INSTALL.txt (against the copy rule, and not
   covered by NoEmDashTest). Left untouched as out of scope.

## Sprint U1: signed releases + update notice (2026-12-21) - non-blocking

1. **Security flag needs a manual rename.** `--generate-notes` names a release
   after its tag, so no release is ever flagged as security until the maintainer
   renames it. An install that checks before the rename shows the ordinary banner
   until its next daily check. Should the workflow set the name itself, for
   example from an annotated tag message?

2. **A later ordinary release hides an earlier security one.** The check only sees
   the latest release. If 0.3.1 is a security release and 0.3.2 is not, an install
   still on 0.3.0 sees a normal, dismissible banner. Should U2 look at every
   release newer than the installed one?

3. **"Back to form" often leads to the site's front page.** Browsers' default
   referrer policy sends only the origin across sites, so the link usually points
   at `https://site/`, not the page with the form. Safe, and as specified. Flag if
   the back-button text would be better when the Referer has no path.

4. **Tests do not gate a release.** The tag workflow builds, signs, verifies and
   publishes as specified, but does not run PHPUnit; it relies on CI having passed
   on main. Flag if the release job should run the suite first.

5. **Resolved from the email sprint, item 3:** the em dashes in INSTALL.txt are
   gone.

## Sprint U2: upgrade page (2026-12-21)

1. **MySQL does not work at all (needs a decision).** Tested on MariaDB 11 with PHP
   8.1. Migration 003 is refused (`1071 Specified key was too long`) because it
   indexes a TEXT column. Before that, every migration throws "There is no active
   transaction", because MySQL commits by itself at CREATE/ALTER and
   `MigrationRunner` then commits again. `INTEGER PRIMARY KEY` also does not number
   rows by itself on MySQL. All of this is older than U2, so it was left alone.
   Options: a MySQL set of migrations, or stop offering MySQL in the installer and
   docs. The upgrade page has its MySQL path as specified, tested with a stand-in.

2. **What the swap moves.** The task said everything except `var/`. Built: only
   openSendForm's own entries (a known list plus both manifests), because the
   supported shared public_html layout can hold other sites. Flag if unwanted.

3. **When the database is restored.** Built: only when the upgrade changed the
   schema, both for automatic and manual rollback. Otherwise a rollback would throw
   away submissions for no gain. Flag if it should always be restored.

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

3. **An OK from the mailbox check is not always proof.** A server that relays mail
   elsewhere often accepts any recipient. Telling those apart needs a second RCPT TO
   with a made-up address, which was not specified and can trip a host's
   dictionary-attack protection, so it was not built. Flag if wanted.

## 0.5.1: layout, update checks, zip cap (2026-12-21) - non-blocking

1. **Conditional requests do not save rate limit here.** The task expected unchanged
   answers not to count. GitHub grants that only to requests with a token; ours have none.
   Measured on 2026-12-21: three 304 answers in a row took `x-ratelimit-remaining` from 57
   to 54. ETags are built anyway and save the download. The limit is 60 requests an hour per IP
   address, shared with other sites on the same server, and one install uses 4 a day plus
   at most 12 an hour while someone keeps opening the update pages. A refusal shows as
   "Last error" and is retried. Flag if that is not enough.

2. **A zip over 1 MB blocks older installs on 2M hosts.** The Upgrade page asked for the zip
   size plus 1 MB, so a 1.5 MB cap alone would not have fitted 2M. The margin is now 0.5 MB,
   but the installed version does the asking: 0.5.0 and older still want 1 MB on top. At
   930,000 bytes nothing is affected today. Before a release passes 1 MB, decide whether
   those installs should go through a smaller version first.

## 0.5.2: 2FA audit (2026-12-21) - non-blocking

1. **Resolved in 0.5.3: re-authentication now shares login's rate limit.** See below.

2. **Without JavaScript a double click can still lose the new codes.** The guard against
   sending a form twice is JavaScript. Without it there are no auto-submitting boxes either, so
   it takes a real double click. The admin then sees "already used" and can regenerate
   with the next code. Avoiding it completely means keeping the codes readable in
   the session for a moment, which was not done because they are only stored as hashes.
   Accepted as is; not changed in 0.5.3 either, per that task's ruling.

## 0.5.3: rate limit on re-authentication (2026-12-21) - non-blocking

1. **Two more password re-entry points found beyond the task's named list.**
   The task named regenerating recovery codes, disabling 2FA, and the upgrade upload and
   rollback. Auditing every `current_password` field in `src/Admin/` turned up two more:
   changing the account email or password (`AccountController::updateEmail` /
   `updatePassword`) and deleting another admin (`AdminsController::delete`). Neither
   collects a TOTP code even when the acting admin has 2FA on, so they now share only the
   password-side counters (per-admin-email, per-IP), through a new
   `AuthService::reauthenticatePassword()` that `reauthenticate()` itself now calls for
   its own password step. No code-collection behaviour was added to these two flows,
   since that would be a bigger change than "share the limit." Flag if they should also
   demand a code.

2. **Rate-limited HTTP status.** Login and the login TOTP step already answer 429 for a
   lockout. The four flows that render a page with a status code
   (`regenerateRecoveryCodes`, `disableTotp`, upgrade upload, upgrade rollback, admin
   delete) now also answer 429 for the shared-lockout message, 401 otherwise. The two
   account flows (email, password) use flash + redirect like the rest of that screen, so
   they carry no status code either way, same as before.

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

App behaviour found while checking the guides. Nothing in the app was changed.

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
4. **MySQL** (known, U2 item 1). The installer and README offer it; the install guide says that it
   does not work in the current version. Change that line when it is ruled on.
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
8. **npm audit** reports 6 moderate findings in docs/, all from `svgo`, a dependency of Astro. npm
   offers only a forced downgrade. It runs at build time only and ships nowhere.
9. **Favicon.** The app has none, so the site builds one from the app's envelope icon and
   `--osf-accent`. Replace it if a real logo exists.

## Install guide (feature/docs-site-foundation, 2026-12-22)

Found by installing the release zip and causing each failure. The app was not changed.

1. **The "shared public_html" layout does not work. RESOLVED (2026-12-22, 0.5.4): not supported in v1.** INSTALL.txt (step 4b) and README describe moving
   the contents of `osf-php/` into `public_html`. With Apache and the real files, `/` then shows a list of
   files and `/install` is a 404, because the app's root has no index file or rewrite rule. A comment in
   `public/.htaccess` says such a request is sent on into `public/`, but that file is not read there. The
   guide leaves this layout out and tells people to ask their host. Fix it or remove it from the docs?
2. **The hosting check cannot show two of the problems it looks for. RESOLVED (2026-12-22, 0.5.4).** `AppFactory::create` opens the
   database before the installer runs, so a missing `pdo_sqlite` or an unwritable `var/data` gives an
   empty 500 page. The rows for them, and "choose MySQL instead", are never reached.
3. **cPanel can force document roots into `public_html`.** Its current documentation says that a new
   domain's document root cannot be outside it. `osf-php/` then sits inside the main site's web root and
   only the deny `.htaccess` files protect `var/`. Checked with Apache: the private folders are
   refused; `README.md`, `INSTALL.txt`, `composer.json` and `MANIFEST.json` can be read, which shows the version.
   The guide has a check for this. A deny rule at the top of `osf-php/` that excepts `public/` would help.
4. **RESOLVED (2026-12-22, 0.5.4).** **The cron commands use `PHP_BINARY`** as the web server sees it. Under PHP-FPM or LiteSpeed that is
   probably not the command line PHP. Not testable here. The page mentions a fallback; the guide too.
5. **The embed panel says the form "still works if JavaScript is off". RESOLVED (2026-12-22, 0.5.4).** By default it does not:
   "Allow submissions without JavaScript" is off, and the visitor gets an error page.
6. **RESOLVED (2026-12-22, 0.5.4).** **"Select PHP Version"** is named in the installer's advice. It is not in cPanel's own documentation,
   which has MultiPHP Manager, so some users will not have it.

## 0.5.4: hosting and Turnstile reliability (2026-12-22) - non-blocking

1. **The installer has no Turnstile keys to check.** The sprint asked for the check on saving "in the admin
   panel, installer or CLI". The installer's Bot protection step only explains Turnstile, so the check is in
   the admin panel and the CLI, which share `Turnstile\TurnstileKeys`.
2. **The Turnstile alert email waits for the hourly monitor.** The dashboard and form warnings appear with the
   first affected submission; the email follows within the hour, and only if the cron job is set up. Sending it
   during a visitor's request would slow that request and repeat the alert logic. Is that right?
3. **A wrong secret saved by an older version is noticed at the next submission,** not at the upgrade: the
   upgrade contacts nobody but GitHub.
4. **Docs and release order.** main deploys the guides at once, so they describe 0.5.4 for the few minutes
   between the merge and the published release. Accept, or deploy docs from release tags?


## Hero illustration (feature/hero-form, 2026-12-23) - non-blocking

1. **Narrow screens cannot reach the end state fully on screen.** Below 50rem the illustration is at the top
   of the page, about 25px under the header, and `MAX_LAG` does not apply there. It would need `RANGE` of
   about 0.03, a jump rather than a movement. With `RANGE` 0.18, at 375x812 the top 122px of the drawing has
   gone under the header when the movement ends; at 768x1024 more. A portrait tablet at 1024x1366 loses 22px.
   Fixing it means changing the script or the layout (for example a shorter range on narrow screens measured
   from the illustration's own position, or keeping it in view while it moves). Wanted?
2. **Size raised 1.6 times (feature/hero-size-favicon).** At 1280x800 the headline column is 366px (was
   about 616px), so the headline wraps to eight lines and the buttons start below the first screen; the
   drawing itself is cut off at the bottom until scrolled. Item 1 is also worse on narrow screens. One
   option is to let the hero be wider than the page's content column. Wanted?
3. **Items 1 and 2 after fix/hero-smooth-wide.** Item 2 is resolved: the hero now runs to the window edge
   and the headline is four lines. Item 1 stands. `RANGE` could only go to 0.22, not the 0.3 planned, because
   the taller drawing reaches the header sooner; at 1920x1080 about 22px of its top is under the header at
   the end.


## Embed resilience (feature/embed-resilience, 2026-12-26) - non-blocking

1. **RESOLVED (2026-12-26).** **A submission that times out may have been stored.** After 30 seconds without an answer the visitor reads "Your
   message has not been sent". If the server did store it and only the answer was lost, sending again makes a
   duplicate. Preventing that needs a unique id per message that the server recognises, a pipeline change. Wanted?
   *Ruling:* no message id will be added. The wording now says that sending could not be confirmed.
2. **RESOLVED (2026-12-26).** **`MIN_SUBMIT_SECONDS` above 4 silently drops messages again,** because the browser waits 4 seconds. The README
   says so. The token reply could tell the browser the real value.
   *Ruling:* the token reply has `min_seconds` and osf.js waits one second longer, at least 4.
3. **A refused origin cannot be told apart from a blocked request:** the 403 has no CORS header, so the browser hides
   it. On local names the hint about Allowed origins therefore appears for every failed token request. It does not
   appear when osf.js or Turnstile did not load, where the advice would be wrong.
4. **allow_nojs with JavaScript on:** a failed connection shows the panels, as for other forms, rather than posting
   natively into a possible check page. The native form is only for visitors without JavaScript.
5. **RESOLVED (2026-12-26).** **allow_nojs together with Turnstile:** the code keeps its action as ordered, but such a visitor is taken to an
   error page. Should the generated code leave the action out while Turnstile is on?
   *Ruling:* the default code is generated while Turnstile is on; the admin help says that this changes the code.
6. **"At most 10 times"** is read as the timed retries. Coming online and returning to the tab still try once each,
   and "Try again" starts the count again.
7. **Old embed code** cannot be protected when osf.js itself is blocked, because the form has an action and nothing
   of ours runs. Every website needs the new code copied in.
8. **RESOLVED (2026-12-26, 0.6.0).** **The guides are now behind** (docs pages were out of scope): install ("The website says 'Could not reach the
   server'"), turnstile (mentions the script line) and local-testing. Update them with the release.
9. **The hourly canary cannot see this fault,** because it tests from the server's own connection.
10. **"Could not confirm" stays until a success.** After an unanswered send, a later retry or press of Send that
    cannot connect keeps that wording, although that attempt started no request: "has not been sent" could be
    false about the first one. A maintenance reply shows the old wording, as ruled. Agreed?


## Embed polish (feature/embed-polish, 2026-12-26) - non-blocking

1. **APPROVED (2026-12-26).** **Saving a form now stays on its edit page** instead of going to the list, because the notices and the embed
   code are there.
   *Ruling:* saving a form stays on its edit page.
2. **Warnings follow the real effect.** With Turnstile on, changing *Allow submissions without JavaScript* does not
   change the code, so no warning appears although the setting is marked. Going back to the settings of the last
   copied code reads "has not changed".
3. **A short movement remains when the token reply arrives,** because only then does the page know that the form
   uses Turnstile. The embed code cannot say so: turning Turnstile on would then change it. It normally happens
   before the form is on screen. Nothing moves when the widget itself appears.
4. **The button is moved into a new element,** so a site rule like `form > button` stops matching. README and the
   Turnstile guide name `data-osf-layout="none"` for that.
5. **Below 300px the compact Turnstile widget is used** (150x140), as the normal one is wider than such a form.
6. **Copying separate parts** is recorded once all parts were copied, or with "I have copied it".
7. **A form from before 0.6.0 whose notice was dismissed** has no record, so a later change shows only the
   message after saving, not the lasting notice.
8. **Old embed code (without a starter) on a slow connection:** osf.js now waits until a pressed button is released
   before it wraps the form, for both kinds of code.
9. **Release notes** come from `.github/release-notes/<tag>.md`, a small addition to release.yml that first runs
   with the v0.6.0 tag.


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
2. **Classic editor:** WordPress adds `<p>` and `<br>` between the fields there, but leaves the script alone. It works.
3. **Online version check:** the file asks the AI to compare its version online. Until the site is
   deployed with this branch, that address gives 404, which the test sessions reported and handled. Live since 2026-12-27.
4. **Other languages:** the built-in messages are English only. The file says to use `data-osf-ui="none"` for others.
5. **"Copy AI instructions" sends the form's name and allowed origins** to whatever tool the user pastes them into,
   as ordered. The guide says so.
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
9. **Accents typed with a dead key, and Asian input methods,** are not tested at the moment of wrapping: the test tools cannot
   type that way in Firefox.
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

## Data protection core (2026-12-27, feature/data-protection-core)

Nothing blocks. Decisions taken where the prompt left room; please confirm or correct:

1. **Old `dead` messages that still have content are tried again** for a full new period after the upgrade. They are
   undelivered messages, and the prompt gives those a new period. A site can thus deliver a message that is months old.
2. **"Shortly before expiry" is 2 hours.** Cron is hourly, so a later attempt could miss its turn.
3. **Records:** the 30 days count from delivery or expiry, not from the submission.
4. **The monitor's own message** is tried once and never retried; the next run sends a new one.
5. **`MAIL_RETRY_BACKOFF_MINUTES`** still sets the first waits, as before. Only `MAIL_MAX_ATTEMPTS` is ignored.
6. **`monitor_checks`** (the monitor's own results, one row per check, no visitor data) has no deletion time.
7. **The website address (`origin`)** stays in the delivery record for 30 days. It is the form's website, not the visitor.
8. **A keyed hash of an address is still personal data** under the GDPR while the row exists. The README therefore names it,
   with its time. On a site without cron and visits, a row stays until the next sweep.
9. **After a rollback to 0.7.0** the old version stores addresses again, and nobody deletes the copies until the next upgrade.
   The copy left by the rollback contains whatever had waited.
10. **Upgrading by hand:** between copying the files and `bin/osf migrate`, submissions fail, because the new columns are
    missing. The README already says to run it straight away; the Upgrade page is not affected.
11. **MySQL:** nothing is overwritten or compacted there, and copies are the site owner's. Not testable (see Open items).
12. **The guides go online with the merge, before the release.** They are written to be true for 0.7.0 too where possible
    (both sets of status names). Merge shortly before the release if that matters.
13. **Release notes must say:** stored content of delivered messages is deleted by the upgrade; the setting that kept it is
    gone; undelivered messages now have a period; the filter that discards everything should be replaced.
14. **The version of the AI instructions** went from 1 to 2, so copies of version 1 tell the AI to use the online one.

## Data protection guide (2026-12-27, feature/data-protection-docs)

Nothing blocks. Please confirm or correct:

1. **`monitor_checks` is never cleaned up.** Our own rule asks for a deletion time for everything. The rows hold no visitor data. The
   guide says openly that they are not deleted automatically. A time in `Privacy\Sweep` would be a change in the app, so not done.
2. **The README table is shorter than the guide.** It leaves out administrator accounts, sessions, settings, test messages and monitor
   results. The guide lists them. Extend the README table, or let it point to the guide?
3. **Nothing is encrypted on the server** (database, settings, copies). The guide says so, because an adviser will ask.
4. **Failure notices from later mail servers** can contain the message and arrive in the mailbox of the From address. The guide says
   so and tells the controller to treat that mailbox accordingly.
5. **Cloudflare:** its Turnstile notice gives no retention period and does not say whether local storage is used. Its cookie page lists
   `cf_chl_*` cookies for its challenge platform, without saying whether Turnstile sets them on other websites. The guide states only
   what the pages say. Not verified with a real widget.
6. **Roles** (controller, processor) are described as "usual", with the advice to check them. The page gives no legal conclusion.
7. **MySQL** is not mentioned in the guide, because it cannot be installed. The page describes SQLite.
8. **The sample texts** were not read by a lawyer.
9. **Wide tables scroll sideways on a phone,** as in the other guides.

## Remembered devices (2026-12-27, feature/remember-device)

Nothing blocks. Please confirm or correct:

1. **Removing a device also ends the sessions it started.** The prompt only says that the device is removed. Otherwise a stolen device
   could go on for up to 12 hours. The session in which you press Remove, or change your password, goes on.
2. **Sessions without a remembered device are not ended by a password change,** as before. Ending them too would be a new rule.
3. **Rollback to 0.8.0** restores the old database, so remembered devices are gone. Rolling back a later version restores its copy of
   the database, and with it devices that were removed after that upgrade, if their 30 days are not over. The same is true of an old
   password.
4. **If the answer with the new validator is lost** (connection drops) and the browser comes back after more than 60 seconds, it looks
   like a stolen validator: the device is removed and a full login is needed. This follows from the rule in the prompt.
5. **Typed secrets come back in the page** (new SMTP password, Turnstile secret, the new admin's password) when only the current password
   was wrong, because the prompt says to keep all other input. In all other refusals they are still cleared. Stored ones are never shown.
6. **An empty password field does not count as an attempt.** Without JavaScript the first press of Save is how the page asks.
7. **Turning email sending on or off does not ask,** nor does creating a form or changing its Turnstile keys or websites.
8. **Behind a proxy that ends HTTPS** and does not set `HTTPS` for PHP, the cookie has no `Secure`, like the session cookie so far.
9. **The README table now has sessions and devices.** Administrator accounts and settings are still only in the guide.

## Turnstile box (2026-12-27, feature/turnstile-box)

Nothing blocks. Please confirm or correct:

1. **Keyboard order.** The check comes before Send in both layouts, although Send is on the left in the wide one: the check has to be
   passed first, and the order cannot change with the width without reloading the widget.
2. **"Narrow" starts below 480px of form width,** or wider for a long button (its width + 340px). A short button would fit beside the
   widget from about 400px, but then "Connecting" could push it to another line.
3. **Below 300px the widget is above the button.** Before, a short button stood beside the compact widget.
4. **"Taps":** touching the form to scroll the page no longer connects it (`click` instead of `pointerdown`). A field with
   `autofocus` still connects at once, as the visitor can type without a click or Tab.
5. **`data-osf-layout="none"`** also gets the reserved box, above the button, so that the button does not move. **`data-osf-ui="none"`** gets no box.
6. **"system" means the visitor's system** in both browsers. In Firefox, Turnstile's `auto` followed the website's own `color-scheme`;
   our wrapper sets `color-scheme: normal`. A website that is always dark should use `data-osf-theme="dark"`.
7. **After a failure the button moves,** because the empty box goes away and later returns with the widget. Keeping the empty space would
   keep the button in place, but is an unexplained gap.
8. **An invisible widget** (a Cloudflare setting) shows the empty box until the form is used; then the box goes and the button moves.
   openSendForm cannot know the widget's mode beforehand. The guide recommends Managed.
9. **Codes copied before this change** do not say whether Turnstile was on. They get "Newer embed code is available", never the amber
   warning for Turnstile, as they work either way.
10. **The fade was tested with the test keys only.** They always pass, or ask for a click. A real check on a live website was not possible here.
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

Nothing blocks. Please confirm or correct:

1. **Version 0.10.0.** The AI instructions must name the version they need, and there was no version bump. The instructions, the README and
   the guides say 0.10.0. If the release gets another number, they must change with it.
2. **The standard consent text without an owner** was not given. It is "I agree that you may use my details to respond to my message."
3. **Opening a link in the form no longer connects it.** Otherwise reading the privacy policy would have contacted openSendForm and
   Cloudflare. This is a small change in the starter. A link in the form is no use of the form; everything else is as before.
4. **The privacy policy opens in a new tab** (`target="_blank" rel="noopener"`), so that nobody loses what they typed.
5. **The address:** https only, no sign-in details, 500 characters at most. Accented letters in the path are converted. A domain with such
   letters must be entered in its `xn--` form.
6. **The email shows "Consent: yes", not the text beside the box.** The guide advises the owner to keep a note of the text. Putting the
   text in the email would need it from the visitor's browser, where it can be changed, or from the settings, which may be newer than
   the website.
7. **A message without the tick** looks like one from a form without a tick box. The email could say "not ticked" while the setting is on,
   but that would be wrong for websites with older code.
8. **The notice says "will use your details to respond to your message".** That is a promise by the owner, which openSendForm cannot check.
   The guide says so. The notice does not mention Cloudflare; the guide says that the privacy policy must.
9. **Turnstile box, 11 (rounded corners)** is decided by the prompt: `border-radius` and `overflow: hidden` on `.osf-cf`. Documented.
   Turnstile box, 12 (sentences no longer true) is done.
10. **The AI instructions are 97 bytes under the limit of 18 KB.** The next addition needs room first.

## Form page (2026-12-28, feature/form-page)

Nothing blocks. Please confirm or correct:

1. **Where the settings went.** Contact email and confetti are in Extras, the days for undelivered messages in Delivery, Active in The form.
2. **Without JavaScript in the admin's browser, a copy cannot be recorded** now that "I have copied it" is gone. Such a person gets no notice
   about later changes, unless a notice was there once and they pressed "My website is up to date". The embed guide says so.
3. **Copy AI instructions still counts as copying the code,** as it contains the code. The prompt only names the copy button and copying by hand.
4. **Select all on the whole page, then copy, counts too:** the selection holds all of the code.
5. **"My website is up to date" is in all three notices:** changed, newer, and from before 0.6.0. The last one keeps its small dismiss button.
6. **Error texts for website addresses** no longer say "origin", also in `bin/osf`, which shares them. The API message "Origin is not allowed for
   this form." is unchanged, as part of the API.
7. **The AI instructions stay version 3.** Version 3 has not been published yet, so the new name is simply part of it.
8. **The text under Website addresses says "starting with https://".** `http://` still works, and local testing needs it.
9. **A failed copy** in the code box selects the code, so that "Press Ctrl+C" works.
10. **Little room left:** `osf.js` has 5 bytes, `starter.js` 13, the AI instructions 96, and the zip about 26 KB before installs older than
    0.5.1 on hosts with small limits cannot upload it.
11. **Buttons for the days:** the selected text is the accent colour with 20% of the text colour mixed in, because the accent alone has too little
    contrast on the light theme (4.18, needed is 4.5). The "changes embed code" badges have the same low contrast; not changed, out of scope.
12. **At 280px the number stands above the word "days"** in each button, so that all five fit on one row.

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

Nothing blocks. **Points 1, 2 and 6 are RESOLVED (2026-12-28):** Joel accepted them as they are. Please confirm or correct the others:

1. **RESOLVED, accepted.** **Code of format 1 on a form with Turnstile still moves once.** That is code from before 0.10.0, or without a starter. It keeps no place free for
   the box, so when it connects, the box needs room and the button goes to the right. "Must not jump" and "code without a starter box gets
   the new layout" cannot both hold there. The fields above do not move, and nothing moves again when the widget appears. Formats 2 and 3, and
   all code without Turnstile, move by 0 px. The new code is the cure.
2. **RESOLVED, accepted.** **The box is square on older code too,** also where a website rounded it as the guides said until now. Such a box changes its corners when
   the form connects, as osf.js then adds the rule. Nothing moves.
3. **"It" gets the focus: the message, not the button.** A screen reader then reads the heading and the text once, Tab goes to Send another, and Enter
   pressed twice does not bring back the form by accident.
4. **When the visitor is typing elsewhere, the page does not scroll to the message either.**
5. **Without `--osf-accent`, Send another looks like the text around it.** Before, it was blue, which is not a colour of the website.
6. **RESOLVED, accepted.** **A form that is lower than the message** grows with it, so there the content below does move. An example is a form with one field.
7. **A button at full width in the website's CSS** stays at full width in a form without Turnstile. Beside the box it gets its own width.
8. **Confetti waits until the page has stopped scrolling** to the message, two seconds at most. After that there is none.
9. **The spinner made the send button 2 to 5 px higher while sending,** so the page below moved. Fixed here, as the message must not move it.
10. **`turnstile-real.mjs` did not work since 0.11.0:** it still passed the contact email to `EmbedCode::build()`. Fixed.
11. **Firefox could show the widget for one frame before the fade,** also in 0.11.0. The wrapper is now transparent from the start.
