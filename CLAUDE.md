# OpenSendForm — standing orders for Claude Code

## Data protection
**openSendForm passes messages on. It does not keep them.** These rules come before
convenience and apply to every task:
- Collect nothing without a written purpose and a deletion time. Both go in the README
  table "What it stores, and for how long" in the same change.
- Delete automatically. Every timed deletion is in `src/Privacy/Sweep.php`; do not add a
  second place, and never leave deletion to the site owner.
- Every retention promise has a test that proves the data is gone, by reading the
  database or the files directly.
- Never store or log a visitor's IP address, browser details or email address. Rate limit
  rows hold a keyed hash. Text from outside goes through `Privacy\Redact` first.
- Tell visitors and site owners plainly what happens to a message.
- Name every third party that receives data, and what it gets.
- Write "designed to support GDPR compliance", never "GDPR compliant".

## What this project is
OpenSendForm is a free, open-source, self-hostable form-to-email service
for shared cPanel/PHP hosting. Site owners install it once (zip upload +
browser installer); any website then posts form submissions to it via a
static HTML snippet + one vanilla JS file. Submissions are validated,
abuse-filtered programmatically, and relayed by authenticated SMTP to the
site owner.

## Hard constraints — never violate
- Production target: shared cPanel hosting. PHP 8.1 is the minimum
  version; write nothing that requires newer syntax or extensions not
  present on stock shared hosting.
- No Node, no Docker, no build step, no daemon in PRODUCTION. Node is used
  for dev tooling only (Playwright browser checks).
- Stack: Slim 4, Composer-managed, PHPMailer, SQLite default (MySQL
  optional via PDO). Server-rendered admin UI, plain PHP templates, no
  JS frameworks.
- All dependencies ship inside the release zip. End users never run
  Composer.
- Security is non-negotiable: prepared statements only, output escaping,
  CSRF tokens on all admin actions, no submitter-supplied content in any
  email header, argon2id for passwords.
- Dev email goes to the native Mailpit (SMTP localhost:1025, inbox
  http://localhost:8025). Never configure a real SMTP server in this
  environment.
- No em dashes in user-facing copy. User-facing strings (templates,
  installer, CLI output, flash/error messages, README/INSTALL.txt) never
  use the em dash (—); use a plain hyphen "-" instead, or restructure the
  sentence. Source-code comments and docblocks are exempt.

## Development environment
- There is no devcontainer. Development is native on Joel's Intel Mac
  (macOS 15, zsh). Any mention of a devcontainer or dev container in a sprint
  prompt means this native Mac environment.
- Packages come from MacPorts, never Homebrew. Never use or suggest brew.
  PHP 8.3 and Mailpit are MacPorts ports, Composer lives in ~/.local/bin,
  Node comes from nvm. Do not run sudo; if a system package is missing, stop
  and give Joel the MacPorts command.
- Sessions run in auto mode, never with permission checks skipped.
- Reports for Joel are written only when he asks for them, and go in `_to-delete/`
  in the repo (it is gitignored and excluded from the release zip), never on the
  Desktop.
- `composer serve` serves http://localhost:8080; `mailpit` gives SMTP on
  localhost:1025 and the inbox on http://localhost:8025. CI still tests on
  PHP 8.1 and 8.2.

## Testing
Testing matches the risk of the change. Say at the start of a sprint which level
applies. A task prompt can ask for more, and it is the only thing that can.
- **Small change** (look, wording, layout, admin pages, guides): while working,
  only the tests for what changed. Before the pull request, PHPUnit once and the
  affected browser checks in one browser.
- **Risky change** (form script, submit pipeline, sign-in, sessions, database,
  upgrade): PHPUnit, the matching browser suite once in both browsers, and one run
  with old website code (`STARTER=v0.11.0`).
- **Release:** the full browser suites once, on GitHub, before the tag:
  `gh workflow run browser.yml --ref main`. `release.yml` refuses a tag without it.
- Never repeat a passing run. If a check fails, rerun only that check, alone. Stop
  and report if it fails three times.
- Run nothing else beside browser tests.
- No screenshots or recordings unless Joel asks for them.
- Every sprint deletes the files and processes it made.

## Design changes: preview first
For a design change: make it, start `composer preview`, and wait for Joel. Change
it until he says approved. Only then write or update tests and open the pull
request. Several approved changes go into one release.

## Admin UI design notes
- The header is two rows (`.osf-appbar`): brand row, then the top tabs. No
  sidebars, with ONE exception (architect's amendment, 0.5.0): a left
  sub-navigation (`.osf-subnav`) within a top-level section, on the System
  tab only (0.11.0: Status and Email became one tab). Do not add it to another section without a ruling.
- Its pages are listed in `src/Admin/SubNav.php`; the routes and the menu are
  built from that list. On narrow screens it stacks above the content.

## The website and documentation (docs/)
- `docs/` is the public site https://opensendform.com: Astro Starlight, with its
  own `package.json`. Pages are in `docs/src/content/docs/`; the sidebar is in
  `docs/astro.config.mjs` and lists only pages that exist.
- Commands, run in `docs/`: `npm ci`, `npm run dev`, `npm run build`,
  `npm run check` (links and third-party requests), `npm test`.
- The app's code is the source of truth. Check every step, label, path and
  command against it; log a mismatch with README or INSTALL.txt in QUESTIONS.md.
- A sprint that changes user-visible behaviour updates the matching guide.
- main deploys immediately (`.github/workflows/docs.yml`). Docs for an unreleased
  feature wait until the release that contains it.
- Colours come only from `public/assets/tokens.css`, mapped in
  `docs/src/styles/bridge.css`. Never copy the tokens or write a colour in docs/.
- The site makes no third-party requests: no web fonts, analytics or embeds.
- `docs/` never goes into the release zip.

## Project state files — maintain every sprint
These files are read by the project architect between sprints. Keeping
them accurate is part of every task, not optional housekeeping.

- CONTEXT.md — current-state snapshot. Overwrite each sprint: what
  exists, what works, key decisions made, known gaps, open items.
  Keep it under ~150 lines; it is a snapshot, not a log.
- HISTORY.md — append-only sprint log. Add one entry per sprint:
  date, branch, tasks completed, test results, deviations from the
  task prompt and why. Never rewrite past entries.
- QUESTIONS.md — open questions for the architect (see below).

A sprint reads only CLAUDE.md, CONTEXT.md and, in `docs-internal/DECISIONS.md`, the
subjects for the part it changes. It does not read HISTORY.md, QUESTIONS.md or the
archives in `docs-internal/` in full. `docs-internal/` stays out of the release zip
and the website. A new ruling that stays in force goes into DECISIONS.md under its
subject; a resolved question moves to `docs-internal/QUESTIONS-RESOLVED.md`.

## Workflow rules
- NEVER commit to main. Work on the branch named in the task prompt; if
  none is named, create feature/<short-task-name>.
- NEVER push to main or force-push anything.
- Commit in small logical units with clear messages.
- Every increment must include tests (PHPUnit). For a design change, after Joel's
  approval. All tests run for the change's level must pass (see Testing).
- Do not add a Composer dependency unless the task prompt authorises it.
  If you believe one is needed, record the case in QUESTIONS.md and
  implement without it or stop.
- Do not refactor code outside the scope of the current task.

## When blocked or uncertain
- Do not guess on architecture, security, or scope questions. Append the
  question to QUESTIONS.md (create it if absent), commit what is safely
  complete, and end the session with a summary of state and open items.

## Definition of done for any task
1. Acceptance criteria in the task prompt met.
2. The tests for the change's level are green (see Testing).
3. CONTEXT.md updated, HISTORY.md entry appended, any open questions
   in QUESTIONS.md.
4. Code committed to the correct branch.
5. SUMMARY: a short note in the final message covering what changed,
   test results, and anything logged to QUESTIONS.md.