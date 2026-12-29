# openSendForm - current state

Last updated: 2026-12-29 (0.13.0: failed connection as an overlay, labelled Turnstile box, softer border of the widget)

## Status
openSendForm (osf-php) is a self-hostable form-to-email app for shared cPanel hosting; one install serves
many websites. **v0.12.0** is released, 0.13.0 waits in a pull request: a v1 API with an ordered validation and abuse pipeline, storage and
authenticated SMTP relay with retry, the admin panel, a browser installer, the client embed, signed
releases, in-admin upgrades with rollback, and zero-noise monitoring.
**MySQL does not work, see Open items.**

## What to read
This file, CLAUDE.md, and in `docs-internal/DECISIONS.md` only the subjects for the part you change:
admin panel and installer; AI instructions; broken hosts; data protection; embed and form script;
monitoring and notification email; project-wide; releases, packaging and updates (release flow);
sign-in, sessions and two-factor; submission pipeline and rate limiter; testing and development
environment; upgrades; website and docs.
Older history: `docs-internal/HISTORY-ARCHIVE.md`, `docs-internal/QUESTIONS-RESOLVED.md`.
`docs-internal/` is in neither the release zip nor the website.

## Testing and preview (levels: CLAUDE.md)
- `composer test` (PHPUnit). `composer preview`: http://localhost:8080 with scratch data and a sample
  website on :8081, one form with Turnstile (test keys) and one without, and buttons that make the connection
  fail and come back; Ctrl+C deletes the data.
- Browser suites in `tests/browser/`: `form-page.mjs`, `embed-resilience.mjs` (`BROWSER`, `PART`,
  `STARTER`, `TRACE`), `remember-device.mjs`, `turnstile-real.mjs` (real widget, uses the internet).
  `server.mjs` stops their servers and deletes their data, also on failure and Ctrl+C.
- GitHub `browser.yml` (form page and embed, Firefox and Chromium): quick on pull requests that touch
  risky files, full (old starters too) by hand: `gh workflow run browser.yml --ref main`.
  `release.yml` refuses a tag whose commit has no passing full run.
- `ci.yml`: PHPUnit on PHP 8.1 and 8.2 plus package build and verify. `docs.yml` deploys docs from main.

## Rules in force (details in DECISIONS.md)
- **Data protection** (top of CLAUDE.md, table in README): messages are deleted on delivery, at most 5 days
  otherwise; every timed deletion is in `Privacy\Sweep`; no visitor IP, browser or email address is kept.
- **Frozen or stable contracts:** the JSON response of the submit API; `openSendForm.attach` (old starters
  stay on websites for years); `var/upgrade/state.json` (schema 1); no address under `/admin/status/` or
  `/admin/email/` changes.
- A form never takes the visitor to the openSendForm address, unless allow_nojs is on.
- **Never customise the Cloudflare Turnstile widget.** One approved exception, the mask that softens its border. `.osf-row` of older code gets no rule in `osf.js`.
- Bot checks fail silently, except `token_expired` and `javascript_required`.
- SQL portable across sqlite and mysql; UTC `Y-m-d H:i:s`. Form keys are public identifiers.
- Colours only in `public/assets/tokens.css`. No sidebars except the left sub-navigation on System.
- "openSendForm" in user-facing text, "osf-php" for the zip and package. No em dashes in user-facing copy.
- Monitoring: a healthy system sends no email.
- Size limits: zip under 1.5 MB (about 1,030,800 bytes now), `osf.js` 31,232 bytes, `starter.js` 11 KB, AI
  instructions 19 KB.
- `docs/` (https://opensendform.com) deploys on merge to main; its guide URLs are permanent.

## Known gaps / not built (by design)
- No automatic updates; a by-hand upgrade still needs `bin/osf migrate` (+ banner).
- Password reset by email, roles, audit log, file uploads, redirect success URLs.
- Not unit-tested (behind seams): live MySQL, real SMTP/DNS/HTTP sockets.
- Docs URLs (opensendform.com/guides/...) are permanent.

## Open items
- **The zip is about 17 KB under 1 MB.** Above that, installations older than 0.5.1 cannot upgrade on hosts with a 2 MB limit.
- QUESTIONS.md, form page: decisions to confirm.
- QUESTIONS.md, privacy notice and Turnstile box: decisions to confirm. The sentences listed there as no longer true are corrected.
- `starter.js` has 10 bytes left (limit 11,264): the next change needs room first. `osf.js` has 404 bytes.
- QUESTIONS.md, overlay and labelled box: decisions to confirm.
- The softer border of the Turnstile widget goes if Cloudflare changes the widget or checks start to fail.
- QUESTIONS.md, success message: decisions to confirm.
- QUESTIONS.md, remembered devices: decisions to confirm.
- QUESTIONS.md, data protection core and data protection guide: decisions to confirm. Among them: `monitor_checks` has no deletion time.
- Embed: old embed code still posts natively if `osf.js` itself is blocked; websites need the new code.
- Not tested: the on-screen keyboard of a phone and dead keys at the moment the form is wrapped
  (QUESTIONS-RESOLVED.md AI integration 6, QUESTIONS.md AI integration 9); embed polish.
- Hero illustration: under 50rem, and on very tall screens, its top passes under the header before the
  movement ends. QUESTIONS.md, hero illustration.
- QUESTIONS.md, docs site and 0.5.4: npm audit, favicon, document roots forced into `public_html`, alert timing.
- **MySQL cannot be installed** (found in U2, older than it): migration 003 fails on
  MariaDB 11. The upgrade page's MySQL path is therefore only tested with a stand-in.
- QUESTIONS.md also has: U1 and U2 (what the swap moves, release names, tests before release), 0.5.1
  (GitHub's rate limit, zips over 1 MB), 0.5.3 (two password-only re-entry flows without a code).
- QUESTIONS.md, lean workflow: decisions to confirm.
