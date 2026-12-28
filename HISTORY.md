# OpenSendForm — sprint history (append-only)

## 2026-08-20 — Sprint 0: bootstrap
- Branch: main (direct; pre-code, human-pushed)
- Repo initialised, devcontainer (PHP 8.1 + Node 20 + Claude Code +
  Mailpit sidecar) added, standing orders (CLAUDE.md) and state files
  seeded. No application code. No tests.

## 2026-08-21 — Devcontainer hotfix (PR #1)
- Branch: fix/devcontainer-yarn-key → merged to main via PR #1.
- Removed a stale Yarn apt repository/signing key from the base image
  Dockerfile that broke `apt-get update` during container build.
  Recorded here for completeness; work predates Increment 0.

## 2026-08-21 — Increment 0: application skeleton
- Branch: feature/increment-0-skeleton (off latest main).
- Housekeeping: tracked `.devcontainer/devcontainer-lock.json` and the
  updated `.claude/settings.json` (adds `git checkout` permission).
- Composer project `opensendform/opensendform` (MIT, PHP >=8.1). Deps:
  slim/slim ^4, slim/psr7, php-di/php-di, phpunit (dev) — exactly the
  authorised set. Scripts: `test` (phpunit), `serve` (php built-in
  server on :8080 from public/).
- Front controller `public/index.php` → `src/AppFactory.php`, which
  builds the Slim app + php-di container and is drivable from tests via
  `$app->handle()` (no HTTP serving in the factory).
- `src/Config.php`: defaults + env overrides (APP_ENV, SMTP_HOST,
  SMTP_PORT, DB_DSN); default DB `sqlite:var/data/opensendform.sqlite`;
  blank/false env values fall back to defaults; no secrets in code.
- Storage: `src/Storage/Database.php` (thin PDO wrapper, exceptions on,
  prepared statements only, sqlite + mysql) and
  `src/Storage/MigrationRunner.php` (numbered .sql, ordered, tracked in
  `schema_migrations`, idempotent, per-migration transaction).
  `migrations/001_create_schema_migrations.sql` creates the tracking
  table only — no domain tables.
- One route: `GET /health` → 200 `{"status":"ok","version":"0.0.1"}`;
  version sourced from `src/Version.php` (single constant).
- `var/` contents gitignored, directory kept via `.gitkeep`; vendor/
  remains ignored.
- Tests (PHPUnit, phpunit.xml at root): `/health` via the factory;
  migration runner clean apply + idempotent second run on in-memory
  sqlite; Config env-override behaviour.
- README: added a Development "Getting started" section (reopen in
  container, composer install/test/serve, Mailpit at localhost:8025).
- Test results: **OK — 8 tests, 22 assertions, all green.** Smoke-tested
  `/health` via `php -S` (200 + expected JSON; unknown route → 404).
- Deviations from prompt: none. No new/unauthorised Composer deps.
  QUESTIONS.md unchanged (no blockers).

## 2026-08-23 — Increment 1: schema + form/API-key model
- Branch: feature/increment-1-schema (off latest main).
- Housekeeping: composer `test` script now runs `XDEBUG_MODE=off
  phpunit`, silencing the Xdebug step-debug "could not connect" warnings
  during the phpunit run. (A single warning still emits from composer's
  own process before the script runs; the phpunit run itself is clean.)
- Migration 002 (`forms`): id PK, form_key TEXT NOT NULL UNIQUE, name,
  recipient_email, allowed_origins (JSON array TEXT), store_content
  INTEGER DEFAULT 0, retention_days INTEGER DEFAULT 30, is_active
  INTEGER DEFAULT 1, created_at, updated_at. Portable types only.
- Migration 003 (`submissions`): id PK, form_id, created_at, remote_ip,
  origin (nullable), user_agent (nullable), status DEFAULT 'received',
  content (nullable). Index idx_submissions_form_created on
  (form_id, created_at).
- `src/Form/FormKey.php`: `generate()` → `osf_` + 32 lowercase hex from
  `random_bytes(16)`. Keys are public identifiers, stored plain.
- `src/Form/FormRepository.php`: createForm (key gen + filter_var email
  validation + origin normalisation/validation), findByKey (active
  only), findById, listForms, setActive, normaliseOrigins. Origins
  reduced to scheme+host+optional port (lower-cased, trailing slash
  stripped, path/query/fragment/credentials rejected, deduped);
  http/https only. Prepared statements throughout.
- `src/Submission/SubmissionRepository.php`: recordSubmission (content
  stored only when form.store_content = 1), purgeExpired (per-form
  cutoff computed in PHP, portable DELETE), findById.
- `bin/osf`: executable CLI (plain argv, no libs) — form:create,
  form:list, form:enable ID, form:disable ID; prints generated key on
  create; usage text on no/unknown command. Applies pending migrations
  before dispatch.
- Tests added: forms/submissions migrations apply cleanly + idempotently
  and create the tables/index; FormKey format + 1000-generation
  uniqueness; FormRepository create/find/list/setActive, origin
  normalisation, and rejection of bad emails and bad origins (path,
  no scheme, non-http scheme, query, empty list, empty name), findByKey
  excluding inactive forms; SubmissionRepository content toggle both
  ways and purgeExpired honouring differing retention_days across two
  forms. Existing MigrationRunnerTest updated to expect versions
  [1, 2, 3].
- Test results: **OK — 30 tests, 1074 assertions, all green.** CLI
  smoke-tested (create/list/enable/disable, bad email, bad id, usage).
- Deviations from prompt: none. No new Composer deps. Existing routes
  untouched, no HTTP endpoints added. QUESTIONS.md unchanged (no
  blockers).
## 2026-08-23 — Increment 2: submission endpoint + validation/abuse stack
- Branch: feature/increment-2-submission (off latest main).
- Config: added APP_SECRET (empty by default; dev-only fallback
  'dev-secret-do-not-use' when APP_ENV=dev — the installer generates a
  real secret in production) plus env-overridable caps/timers:
  MAX_BODY_BYTES 65536, MAX_FIELDS 50, MAX_FIELD_NAME_BYTES 100,
  MAX_FIELD_VALUE_BYTES 10240, MIN_SUBMIT_SECONDS 3,
  TOKEN_MAX_AGE_SECONDS 3600, RATE_IP_PER_MINUTE 5, RATE_FORM_PER_HOUR 60.
  Typed accessors added for each.
- Migration 004 (`rate_counters`): bucket TEXT, window_start INTEGER,
  count INTEGER DEFAULT 0, PRIMARY KEY (bucket, window_start). Portable.
- `src/Clock/Clock.php` (+ SystemClock): injectable unix-seconds clock,
  shared by the rate limiter and submit token so tests control time.
- `src/RateLimit/RateLimiter.php`: fixed-window increment-and-check
  (`hit(bucket, limit, windowSeconds)`); read-then-write increment kept
  portable across sqlite/mysql (no dialect UPSERT); prunes the bucket's
  stale windows opportunistically (scoped per-bucket so mixed window
  widths don't evict each other).
- `src/Security/SubmitToken.php`: issue() → '<ts>.<hmac_sha256(ts.form_key,
  APP_SECRET)>'; verify() → VALID/TOO_YOUNG/EXPIRED/INVALID. Signature
  checked (hash_equals, constant-time) before age, so a forgery is always
  INVALID. Injectable clock.
- `src/Validation/DnsChecker.php` interface + SystemDnsChecker (checkdnsrr
  MX, then A) + tests/Support/FakeDnsChecker (never hits the network).
- `src/Http/OriginMatcher.php`: normalise/resolve/match — Origin header,
  falling back to the Referer's origin, compared against the form's
  normalised allowlist. `src/Http/ApiResponse.php`: the frozen JSON
  success/error contract + CORS header helper.
- Pipeline: each stage a small class implementing `Submit\Stage`, wired in
  fixed order by `Submit\SubmitPipeline::create()` — MethodBody →
  FieldHygiene → FormLookup → Origin → RateLimit → Honeypot → Token →
  EmailValidation → Store. Runner returns on the first stage that yields a
  SubmitOutcome (success or error). Bot-facing checks (honeypot, missing/
  forged/too-young token) return a silent {"ok":true} and store nothing;
  an authentic EXPIRED token returns 400 token_expired.
- Routes (v1): GET /v1/form/{form_key}/token (origin-checked, CORS,
  unknown_form/origin_not_allowed); OPTIONS preflights for the token
  endpoint (GET) and /v1/submit (POST); POST /v1/submit runs the pipeline.
  /v1/submit is mapped for non-POST verbs too so a wrong method returns
  the contract's 405 method_not_allowed body rather than Slim's default.
- AppFactory now wires Database, Clock, DnsChecker, the repositories,
  RateLimiter, SubmitToken and the SubmitPipeline into the container;
  create() takes optional Database/DnsChecker/Clock so tests inject an
  in-memory DB, fake DNS and a fixed clock.
- Tests added (86 total): Config defaults/overrides + APP_SECRET dev
  fallback; SubmitToken all four verdicts incl. wrong-key/wrong-secret/
  malformed; RateLimiter fill/reset/independent-buckets/mixed-widths/
  prune; OriginMatcher; pipeline stage-order lock; and full endpoint
  coverage through the app factory — happy path stores + returns ok, JSON
  body, store_content on/off, honeypot/missing/forged/too-young token all
  silent-success-and-store-nothing, expired → token_expired, every honest
  rejection code with its status, per-IP and per-form rate limits with
  clock roll-over, and the order proof (bad origin + filled honeypot →
  origin_not_allowed). Existing migration tests updated to versions
  [1, 2, 3, 4] and a rate_counters existence assertion added.
- Test results: **OK — 86 tests, 1222 assertions, all green.**
- Deviations from prompt: none functional; no new Composer deps.
  Clarification logged to QUESTIONS.md re: the /v1/submit CORS *preflight*,
  where the form key is not yet known — see that file.

## 2026-08-24 — Fix: move form key into the submit URL (resolves QUESTIONS.md item)
- Branch: fix/submit-route-form-key (off latest main).
- Architect's decision on the open preflight question: the any-active-form
  match was rejected as an origin-enumeration risk (a bad actor could probe
  which origins are registered anywhere in the installation). Instead the
  form key moved out of the body and into the URL so every check —
  including the preflight — resolves one specific form.
- `POST /v1/submit` → `POST /v1/form/{form_key}/submit`. `_osf_key` removed
  as a reserved body field; reserved fields are now just `_osf_token` and
  `_osf_hp`. `SubmitContext` takes the form key from the constructor
  (populated from the route, not from parsed body fields); FieldHygieneStage
  no longer reads or sets it. FormLookupStage is otherwise unchanged — it
  still consumes `$context->formKey`, only the source changed.
- `OPTIONS /v1/form/{form_key}/submit` now resolves the specific form by key
  (mirroring the existing token preflight) and echoes
  `Access-Control-Allow-Origin` only if that form's allowlist matches the
  request's Origin/Referer. Unknown/inactive key or a disallowed origin: no
  ACAO header, same as before. `FormRepository::isOriginAllowedByAnyActiveForm()`
  and its call site were deleted outright — no remaining callers.
  All other routes are still mapped for non-POST verbs so a wrong method on
  the new path still returns the contract's 405 method_not_allowed.
- Pipeline order, stage classes, and all behaviour (silent bot failures,
  honest expired-token error, status codes) are unchanged; only where the
  form key comes from moved.
- Tests: `tests/Submit/SubmitEndpointTest.php` updated to hit
  `/v1/form/{form_key}/submit` and drop `_osf_key` from submitted fields;
  added two tests for the new preflight semantics — unknown form key
  withholds ACAO, and a second form's allowed origin is not echoed for the
  first form's preflight (proves no cross-form enumeration). No other test
  files needed changes (`isOriginAllowedByAnyActiveForm` had no direct
  test coverage).
- Test results: **OK — 88 tests, 1226 assertions, all green.**
- Docs: README v1 API section updated to the new URL and reserved-field
  list. QUESTIONS.md item resolved (decision recorded above); CONTEXT.md
  updated.
- Deviations from prompt: none; no new Composer deps.

## 2026-08-24 — Housekeeping: GitHub Actions CI
- Branch: chore/ci-workflow (off latest main).
- Added `.github/workflows/ci.yml`: job `tests` on ubuntu-latest, 2-entry
  matrix (PHP 8.1, PHP 8.2), `fail-fast: false` so both legs report
  independently. Triggers on `pull_request` and `push` to `main`. Steps:
  checkout, `shivammathur/setup-php@v2` (extensions: pdo_sqlite; coverage:
  none; XDEBUG_MODE=off), Composer package cache keyed on
  `hashFiles('composer.lock')`, `composer install --no-interaction
  --prefer-dist`, then `composer test`.
- README: added the CI status badge under the title, linking to the
  workflow's Actions page.
- No application code or test files touched, as instructed. No new
  Composer dependencies.
- Test results (local): **OK — 88 tests, 1226 assertions, all green.**
  CI itself will be exercised for real once this branch's PR is opened.
- Deviations from prompt: none. QUESTIONS.md unchanged (no blockers).

## 2026-08-24 — Increment 3: SMTP relay (PHPMailer) with retry
- Branch: feature/increment-3-mail (off latest main).
- Dependency: added phpmailer/phpmailer ^6 (v6.12.0) — the only authorised
  new dependency, runtime.
- Config: added SMTP_USER, SMTP_PASS, SMTP_ENCRYPTION (none|starttls|smtps,
  default none for Mailpit), MAIL_FROM_ADDRESS (noreply@localhost),
  MAIL_FROM_NAME (OpenSendForm), MAIL_MAX_ATTEMPTS (5),
  MAIL_RETRY_BACKOFF_MINUTES (1,5,30,120) + typed accessors (encryption
  normalised to a known value; backoff parsed to positive ints with a
  [1]-minute fallback; max attempts floored at 1). Added
  `Config::fromValues()` for explicit construction that honours an intentional
  empty string (fromEnvironment still protects defaults from blank env);
  refactored the shared dev-secret step into finalise().
- Migration 005: submissions gains attempts (INTEGER NOT NULL DEFAULT 0),
  last_attempt_at, next_attempt_at, last_error — one portable ADD COLUMN
  statement each. MigrationRunnerTest/SchemaMigrationsTest version locks
  bumped to [1,2,3,4,5] (as each migration-adding increment has done).
- `src/Mail/MessageBuilder.php` (+ `BuiltMessage`): builds subject and
  plain-text body from a form + fields and extracts Reply-To. Enforces the
  mail policy — subject/name control chars (newlines included) collapsed;
  Reply-To only a filter_var-valid `email` field (injection attempts fail and
  yield none); body values normalised, control-stripped (tab/newline kept)
  and truncated at a cap. Directly unit-tested with hostile inputs.
- `src/Mail/MailerInterface.php` (throws on failure) + `PhpMailerMailer`
  (isSMTP, host/port/timeout/encryption/auth from Config, exceptions on,
  From = service identity, CharSet UTF-8, plain text). PHPMailer's address
  validator set to `html5` so single-label hosts like `noreply@localhost`
  (the dev default) are accepted; our own boundaries validate addresses more
  strictly. `tests/Support/FakeMailer` records calls and is scriptable to
  fail (always / first-N).
- `src/Mail/DeliveryService.php`: attemptDelivery(id) loads submission+form,
  builds + sends; success → `sent` (attempts+1, last_attempt_at); failure →
  `failed` (attempts+1, truncated last_error, next_attempt_at from the
  backoff list, last value repeating past the list length) escalating to
  `dead` once attempts reach MAIL_MAX_ATTEMPTS. retryDue(now?) re-attempts
  every due `failed` row (portable lexicographic timestamp compare) and
  returns a summary. SubmissionRepository gained markSent/markFailed/markDead/
  findDueForRetry/listSummaries.
- Pipeline wiring: StoreStage is now non-terminal (returns null, stashing the
  new submission id on the context); the new terminal `DeliveryStage` makes at
  most one in-request send and ALWAYS returns success — the endpoint stays
  `{"ok":true}` on send failure (asserted). Delivery is skipped (status left
  `received`) when no mailer is wired, SMTP_HOST is empty, or nothing stored.
  AppFactory::create() takes an optional MailerInterface and builds the
  DeliveryService only when one is supplied; public/index.php wires a real
  PhpMailerMailer only when SMTP_HOST is non-empty (storage-only otherwise).
  SubmitPipelineOrderTest updated to expect the DeliveryStage terminal.
- `bin/osf`: mail:retry (runs retryDue, prints a summary, always exit 0 —
  cPanel cron), mail:test --to=ADDRESS (fixed message via configured SMTP,
  exit 0/1), submissions:list [--status=X] (id, form_key, created, status,
  attempts — never content).
- Tests added (120 total, was 88): MessageBuilder hostile-input suite (14);
  DeliveryService success/backoff/escalation/retry-due with a fake clock (7);
  pipeline integration through the app factory — ok:true + `sent` with a
  working transport, ok:true + `failed` with a failing transport, empty
  SMTP_HOST and no-mailer both leaving `received` (4); Config mail defaults/
  overrides/parsing/fromValues (7). Existing migration version-lock tests and
  the pipeline order test updated as above; no other existing test touched.
- Verification: full suite green (120 tests, 1343 assertions). Also smoke-
  tested for real against the dev Mailpit — `mail:test` delivers, and a full
  HTTP token→submit run produced status `sent` and an email in Mailpit
  (From OpenSendForm, Reply-To the submitter, subject "New form submission:
  Contact", body listing the fields).
- Docs: README gained an end-to-end local test recipe (create form, enable
  store_content, token flow, curl submit, see it in Mailpit) and the v1 API
  mail note updated. CONTEXT.md overwritten; this entry appended.
- Deviations from prompt: none functional. Two items logged to QUESTIONS.md:
  (1) delivery reads stored `content`, so with store_content OFF (default) the
  email lists no fields and retries carry none — an architecture decision for
  the owner; (2) the storage-only guard keys off an empty SMTP_HOST, which the
  env parser can't express, so it is implemented via fromValues()/the front
  controller and a dedicated MAIL_ENABLED flag is suggested for later.

## 2026-08-24 — Follow-up: mail content lifecycle + MAIL_ENABLED
- Branch: fix/mail-content-lifecycle (off latest main, PR #7 merged).
  Resolves both Increment 3 QUESTIONS.md items per the architect's rulings.
- Ruling 1 (content lifecycle): `SubmissionRepository::recordSubmission()`
  now always persists `content` as the in-flight delivery payload,
  regardless of the owning form's `store_content` toggle (previously it was
  discarded at record time when the toggle was off). Added
  `SubmissionRepository::clearContent($id)`; `DeliveryService::
  attemptDelivery()` calls it right after `markSent()` when the form's
  `store_content` is 0. Failed/dead submissions keep content untouched (for
  retry and operator recovery); the retention purge is the only other thing
  that removes it. `store_content` now means "retain content after
  successful delivery," not "store content at all" — docblocks in
  SubmissionRepository, StoreStage and DeliveryService, and the README's
  end-to-end recipe, reworded to say exactly that.
- Ruling 2 (MAIL_ENABLED): added `MAIL_ENABLED` to Config (default '1',
  env-overridable, typed `mailEnabled(): bool` accessor accepting
  1/true/yes/on case-insensitively). `DeliveryStage::shouldAttempt()` and
  `public/index.php`'s mailer wiring both now require `mailEnabled() &&
  smtpHost() !== ''` — MAIL_ENABLED is the primary switch, the SMTP_HOST
  emptiness check remains as a secondary guard (kept for the storage-only-
  via-fromValues() seam already in place).
- Tests: rewrote the store_content toggle tests in SubmissionRepositoryTest
  and SubmitEndpointTest to assert content is stored regardless of the
  toggle; added SubmissionRepositoryTest::testClearContentNullsTheColumn;
  added four DeliveryServiceTest cases (sent+store_content=0 nulls content,
  sent+store_content=1 retains, failed retains content for retry, dead
  retains content); added MailDeliveryPipelineTest::
  testMailDisabledLeavesSubmissionReceivedEvenWithSmtpConfigured; added two
  MAIL_ENABLED cases to ConfigMailTest. Full suite green (127 tests, 1364
  assertions, was 120).
- Docs: CONTEXT.md overwritten, both QUESTIONS.md Increment-3 items marked
  RESOLVED with one-line decision notes, this entry appended.
- Deviations from prompt: none. No new Composer dependencies added.

## 2026-08-24 — Increment 4: Cloudflare Turnstile (optional, per form)
- Branch: feature/increment-4-turnstile (off latest main, PR #8 merged).
  Adds optional per-form Turnstile verification. No new Composer
  dependencies — server-side verification uses PHP's curl extension directly.
- Data model: migration 006 adds `forms.turnstile_sitekey` and
  `forms.turnstile_secret` (both TEXT NULL, one portable ADD COLUMN per
  statement). A form is Turnstile-enabled iff BOTH are non-empty; there is no
  global switch. `FormRepository::setTurnstile(id, sitekey, secret)` enforces
  both-or-neither (blanks/nulls collapse to disabled) and hydrate() now
  surfaces both columns (null when unset). The secret is never returned by any
  endpoint.
- Verification seam: `src/Turnstile/` — `TurnstileResult` (PHP 8.1 enum
  VALID/INVALID/UNAVAILABLE), `TurnstileVerifierInterface`
  (`verify(secret, token, remoteIp): TurnstileResult`), `CurlTurnstileVerifier`
  (POST to challenges.cloudflare.com/turnstile/v0/siteverify; connect 2s /
  total 3s; sends remoteip only when non-empty; any curl error, non-2xx,
  non-string or malformed/`success`-less body → UNAVAILABLE), and
  `tests/Support/FakeTurnstileVerifier` (records calls, scriptable result,
  defaults VALID).
- Pipeline: new `Submit\Stages\TurnstileStage` inserted between TokenStage and
  EmailValidationStage. It returns instantly (no network) when the form is not
  Turnstile-configured; else missing `_osf_cf` → 400 `turnstile_required`,
  INVALID → 400 `turnstile_failed` (nothing stored), and VALID/UNAVAILABLE both
  proceed (fail-open). Reserved field `_osf_cf` added to SubmitContext and
  captured by FieldHygieneStage. Verifier threaded through
  `AppFactory::create` and `SubmitPipeline::create` (6th/8th optional arg,
  defaults to CurlTurnstileVerifier); SubmitPipelineOrderTest updated to lock
  the new 11-stage order.
- Token endpoint: `GET /v1/form/{key}/token` now returns
  `{"ok":true,"token":"...","turnstile":{"sitekey":"..."}}` iff the form has
  Turnstile enabled (sitekey only — the secret is never exposed).
- CLI: `bin/osf form:turnstile ID --sitekey=X --secret=Y` (enable) and
  `bin/osf form:turnstile ID --disable` (clear both), plus usage text.
- Housekeeping: added `XDEBUG_MODE: "off"` to the app service in
  .devcontainer/docker-compose.yml (with a comment; takes effect on next
  container rebuild) so bin/osf CLI runs stop emitting Xdebug connect warnings.
- Tests: added TurnstilePipelineTest (enabled+VALID → store/send; enabled+
  INVALID → turnstile_failed, nothing stored; enabled+missing token →
  turnstile_required, zero verify calls; enabled+UNAVAILABLE → fail-open
  proceeds; disabled form → zero verify calls; token endpoint includes/omits
  sitekey), CliTurnstileTest (shells out to bin/osf against a temp SQLite DB:
  enable/disable round-trip, both-keys-required guard, unknown-ID report),
  setTurnstile cases in FormRepositoryTest, and turnstile-column + version
  assertions in SchemaMigrationsTest / MigrationRunnerTest. Full suite green
  (144 tests, 1440 assertions; was 127).
- README: added a "Cloudflare Turnstile" section (where to get the free keys,
  the two CLI commands, the `_osf_cf` reserved field, the one-sentence
  fail-open policy) and folded the new stage/codes into the API section.
- Docs: CONTEXT.md overwritten, this HISTORY entry appended, QUESTIONS.md
  unchanged (nothing ambiguous this sprint).
- Deviations from prompt: none.

## 2026-08-24 — Increment 5a: admin authentication stack
- Branch: feature/increment-5a-admin-auth (off latest main).
- Scope: a WORKING but UNSTYLED server-rendered admin login. argon2id
  passwords, optional TOTP 2FA + recovery codes, per-session CSRF, hardened
  sessions with idle/absolute timeouts. No new Composer dependencies
  (authorised: none) — TOTP and base32 implemented in-repo.
- Migration 007: `admins` (email UNIQUE, display_name, password_hash,
  totp_secret NULL, totp_enabled, recovery_codes NULL, created_at,
  updated_at, last_login_at NULL). Portable types only.
- Auth primitives (`src/Auth/`): `PasswordHasher` (argon2id when
  `PASSWORD_ARGON2ID` is defined, else PASSWORD_DEFAULT; injectable algorithm;
  hash/verify/needsRehash); `Base32` (RFC 4648, unpadded encode,
  padding-agnostic/whitespace-tolerant/case-insensitive decode); `Totp`
  (RFC 6238 SHA1/6-digit/30s, +/-1 window scanned in full for constant time,
  hash_equals, otpauth:// URI, secret from random_bytes); `RecoveryCodes`
  (10×10-char, unambiguous alphabet, stored as a JSON array of
  password_hashes, single-use consume, input-tolerant).
- `AdminRepository` (prepared statements throughout): createAdmin (hashes),
  findByEmail (case-insensitive)/findById, recordLogin, updatePassword/
  updatePasswordHash, setTotp/enableTotp/disableTotp, setRecoveryCodes,
  consumeRecoveryCode.
- Session seam: `SessionInterface` (get/set/remove/regenerate/destroy),
  `NativeSession` (lazy start so the public API emits no cookie; HttpOnly,
  SameSite=Strict, Secure on HTTPS; regenerate/destroy) — the only place
  $_SESSION is touched — and `tests/Support/FakeSession` (array-backed,
  counts regenerate/destroy). `Csrf` (per-session token, hash_equals,
  fail-closed).
- `AuthService`: attemptLogin → `LoginOutcome` enum (RateLimited/Invalid/
  NeedsTotp/Success), rate-limited per-IP AND per-email via the existing
  RateLimiter; unknown email still verifies against a lazy dummy hash and
  returns the SAME Invalid outcome as a wrong password (no enumeration);
  opportunistic rehash on login; session id regenerated on every privilege
  change; idle (30 min) and absolute (12 h) timeouts enforced in
  currentAdmin(); verifyTotp() accepts a TOTP or a single-use recovery code.
- Admin HTTP (`src/Admin/`): `AdminRoutes` + `AdminController`, plain-PHP
  templates in `templates/admin/` rendered by `TemplateRenderer` with an
  `h()` escaper. Routes: GET/POST /admin/login, GET/POST /admin/totp
  (recovery-code path included), POST /admin/logout, GET /admin (placeholder
  dashboard: signed-in name + logout, nothing else), plus the enrolment flow
  GET/POST /admin/totp/setup and POST /admin/totp/recovery-codes/regenerate
  (regeneration gated on a current TOTP code; recovery codes shown ONCE with a
  stern copy-them-now note). `SecurityHeadersMiddleware` (X-Frame-Options
  DENY, X-Content-Type-Options nosniff, Referrer-Policy no-referrer,
  Cache-Control no-store) wraps the whole /admin group; `AuthMiddleware`
  protects everything except the login/totp routes.
- Wiring: `AppFactory::create` gains a 7th optional arg `?SessionInterface`
  (defaults to NativeSession; tests inject FakeSession) and registers the auth
  stack in the container, then calls `AdminRoutes::register`. public/index.php
  unchanged (session defaults).
- CLI: `bin/osf admin:create --email= --name=` prompts for the password
  interactively (hidden via `stty` on a TTY, visible fallback with a warning),
  refuses passwords < 12 chars, prints nothing sensitive; usage text updated.
- Tests (+86, 144 → 230; 1721 assertions): RFC 6238 SHA1 vectors + window
  (TotpTest); RFC 4648 vectors + random round-trips + tolerant decode
  (Base32Test); PasswordHasher verify/forced-bcrypt-fallback/needsRehash;
  RecoveryCodes single-use + tolerance; AuthService full outcome matrix with
  FakeSession + FixedClock (rate limiting after N failures, dummy-hash timing
  path executed for unknown email via a spy hasher, session regenerated on
  login, TOTP gate only when enabled, recovery-code single-use, idle/absolute
  timeouts); Csrf reject on missing/wrong/never-issued token; HTTP-level
  AdminHttpTest through the app factory (login renders, wrong creds → generic
  401, good creds+TOTP off → dashboard, good creds+TOTP on → totp → dashboard,
  protected route redirects logged-out, security headers present, logout
  destroys session, CSRF reject missing/wrong); CliAdminTest (shells out:
  create, weak-password refusal, mismatch, duplicate email); admins-table +
  version 7 assertions in Schema/MigrationRunner tests. Full suite green.
- README: added an "Admin panel" section (create an admin via CLI, browse to
  /admin/login, TOTP + recovery-code note, and a note that styling arrives in
  the next increment).
- Docs: CONTEXT.md overwritten, this HISTORY entry appended, QUESTIONS.md
  unchanged (nothing ambiguous this sprint).
- Deviations from prompt: none. Escaping helper is provided as a real function
  `OpenSendForm\Admin\h()` (used as `h()` in templates via `use function`),
  matching the prompt's `h()` call site.

## 2026-08-24 — fix/5a-hardening: TOTP rate limit, pending expiry, session strict mode
- Branch: fix/5a-hardening (off latest main). Follow-up patch implementing
  four architect rulings from code review of Increment 5a. No new Composer
  dependencies (authorised: none).
- Ruling 1 — `AuthService::verifyTotp()` now takes a `$ip` parameter and
  returns a new `TotpOutcome` enum (RateLimited/Invalid/Success) instead of
  bool. Before any code/recovery-code verification it hits two RateLimiter
  buckets — `admintotp:admin:<id>` (max 5) and `admintotp:ip:<ip>` (max 10),
  both over the existing 900s window — mirroring the login limiter's
  both-buckets-must-pass shape. `AdminController::totp()` passes the
  request's remote IP and, on `RateLimited`, renders the totp view with
  "Too many attempts. Please try again later." at HTTP 429.
- Ruling 2 — parking `SESSION_PENDING_TOTP` now also stamps
  `SESSION_PENDING_TOTP_AT` with the current clock time.
  `pendingTotpAdminId()` clears both keys and returns null once more than
  300s have elapsed, so a stale password-verified step can't be replayed
  indefinitely; `verifyTotp()` and `totpForm()`/`totp()` fall through to
  their existing "no pending login" handling (redirect to /admin/login),
  so no controller branching was needed beyond passing `$ip` through.
- Ruling 3 — `NativeSession::ensureStarted()` sets
  `ini_set('session.use_strict_mode', '1')` before `session_start()`
  (skipped when a session is already active, as before), with a comment on
  why: refuses attacker-supplied session ids (session fixation).
- Ruling 4 — added `AdminHttpTest::testLoginEscapesSubmittedEmailInErrorResponse`:
  POSTs `"/><script>alert(1)</script>` as the email with a wrong password
  and asserts the raw `<script>alert(1)</script>` sequence is absent while
  its `htmlspecialchars`-escaped form is present. Passed without further
  code changes — the login template already re-renders `email` through the
  `h()` escaper — so this is a regression lock, not a fix.
- Tests (+9, 239 total; 1759 assertions): AuthServiceTest gained TOTP
  rate-limit coverage (per-admin cap, per-IP cap, window rollover via
  FixedClock at a shortened 60s window kept inside the 300s pending TTL so
  the two mechanisms don't confound each other) and pending-TOTP-expiry
  coverage (fake clock past 300s ⇒ `pendingTotpAdminId()` null and
  `verifyTotp()` treats it as no pending login; just-under-300s stays
  alive). AdminHttpTest gained HTTP-level coverage for the 429 outcome
  (5 wrong attempts then a 429 with the generic message) and the expired
  -pending redirect, plus the XSS regression test above. Existing
  `verifyTotp()` call sites (AuthServiceTest, AdminController) updated for
  the new `(code, ip): TotpOutcome` signature. Full suite green.
- Docs: CONTEXT.md updated (Admin authentication section describes the
  hardening; "What exists now" notes the follow-up patch and its new file
  `src/Auth/TotpOutcome.php`), this HISTORY entry appended. QUESTIONS.md
  unchanged — the architect's rulings for this patch were prescriptive, not
  open questions, so nothing new was logged there.
- Deviations from prompt: none.

## 2026-08-24 — Increment 5b: admin screens + design system
- Branch: feature/increment-5b-admin-ui (off latest main, after PR #11).
- Vendored assets (authorised, both MIT, licence headers + pinned versions
  in-file and in CONTEXT): Pico.css v2.0.6 → `public/assets/vendor/
  pico.min.css`; qrcode-generator by Kazuhiko Arase v1.4.4 →
  `public/assets/vendor/qrcode.js`. Fetched from npm at those pinned
  releases; no CDN references at runtime. No Composer dependencies added.
- Design system: admin layout now loads Pico + one overrides file
  (`public/assets/admin.css`) defining a brand palette via CSS custom
  properties for BOTH light and dark schemes (auto via prefers-color-scheme
  plus a manual toggle). Pre-paint `theme.js` (blocking, in <head>) applies
  the stored choice before first paint and wires the nav toggle;
  `admin.js` (deferred) holds all other progressive enhancements. A top-nav
  partial (`_nav.php`: Dashboard/Forms/Submissions + theme toggle + admin
  name + CSRF logout) and a flash partial (`_flash.php`) were added, backed
  by a `Flash` session helper and an `AdminView` chrome renderer. Strict
  `Content-Security-Policy` (`default-src 'self'; script-src 'self';
  style-src 'self'; img-src 'self' data:; frame-ancestors 'none'`) added to
  SecurityHeadersMiddleware — admin only; the public JSON API stays CSP-free.
  Every screen works with JS disabled; no inline scripts/styles/handlers.
- Dashboard (`AdminController::dashboard`): counts of active forms,
  submissions today (cutoff from the injected clock), and failed/dead
  totals, plus the 10 most recent failed/dead submissions (metadata only)
  linking to the filtered submissions view.
- Forms screens (`FormsController` + `forms_list.php`/`form_edit.php`):
  list (key click-to-copy, recipient, active + Turnstile badges),
  create/edit (origins textarea round-tripped to the JSON array,
  store_content explained inline, retention_days [validated 1–3650],
  is_active, Turnstile sitekey+secret with both-or-neither enforcement).
  The secret is write-only — never echoed; a set/not-set hint is shown and
  a blank secret on edit keeps the stored one, clearing the sitekey
  disables Turnstile. Validation failures re-render inline (422) with input
  preserved (never the secret). Enable/disable from the list.
- Submissions screen (`SubmissionsController` + `submissions.php`):
  paginated 50/page (id, form, created, status, attempts, truncated last
  error), filter by status and form; per-row Retry (POST) and bulk "Retry
  all due now" both drive DeliveryService (guarded when no mailer is wired)
  and redirect back to the same filtered view. No stored content is ever
  displayed — WHY noted in a template comment (in-flight payload / privacy).
- TOTP UX (the three architect-logged items): (a) setup renders the
  otpauth URI as an SVG QR client-side from a data-attribute via the
  vendored qrcode.js, manual key + URI kept as the no-JS fallback, secret
  never leaves the page; (b) login and setup code fields upgrade to six
  auto-advancing/paste-aware/auto-submitting one-digit boxes built from the
  plain input (degrade to one field with JS off); (c) recovery-codes screen
  gained copy-all, download-as-.txt (Blob URL) and a "saved" checkbox
  gating the continue link, codes still plainly listed without JS.
- Repository additions (no controller-side validation): FormRepository
  `updateForm`, extended `createForm` (store_content/retention/active),
  retention-range validation, `countActive`; SubmissionRepository
  `countSince`/`countByStatus`/`recentByStatuses` and
  `listPage`/`countFiltered` (portable status+form filter, all
  metadata-only, content never selected). `AppFactory` registers `Flash`.
- Tests (+26, 265 total; 1912 assertions): `tests/Admin/AdminUiTest.php`
  covers dashboard counts, forms list/create/edit happy paths + validation
  failures (bad email, bad origin, Turnstile one-key-only) with input
  preserved, enable/disable (incl. CSRF reject), the write-only secret
  (never echoed, kept on blank edit, cleared with the sitekey), submissions
  pagination + status/form filters, content-never-shown, per-row retry
  (success + repeat-failure via the scriptable FakeMailer) and bulk
  retry-due, CSP present on admin / absent on the public API, vendored +
  enhancement assets existing and referenced by the layout, and templates
  carrying no inline handlers or inline scripts. Full suite green.
- Docs: CONTEXT.md overwritten (new Admin UI section, vendored-asset
  pins), this HISTORY entry appended, README Admin section expanded
  (screens overview, theming note, CLI+UI provisioning). QUESTIONS.md
  unchanged — all prior items resolved; no new blockers (the retention
  bounds and the "keep secret on blank edit" convenience were in-scope
  UX decisions, not architecture questions).
- Deviations from prompt: none.

## 2026-08-24 — Follow-up patch: 5b UX defects (field testing)
- Branch: fix/5b-ux-defects (off main, after PR #12).
- Defect 1 — invalid TOTP code showed no visible error after the
  segmented-box auto-submit re-render. Diagnosis: the error line was already
  present in the HTML (`<p role="alert">`) but carried no styling, so it
  blended into the page — inconsistent with `totp_setup.php` and
  `recovery_codes.php`, which already used the `osf-flash osf-flash--error`
  class for the same kind of message. Fix: `templates/admin/totp.php` now
  reuses that existing class (no new CSS). Confirmed the segmented-box
  enhancement already re-initialises correctly on the re-render (empty
  boxes, focus on box 1) — it is a fresh full-page load each time, not an
  in-place DOM patch, so `admin.js`'s `buildBoxes()` runs from scratch; the
  server never echoes the failed code back into the input, so nothing to
  reset. No JS change was needed for this half of the defect, only the
  regression test.
- Defect 2 — recovery codes (10-char alphanumeric) couldn't be typed into
  the 6-digit segmented boxes with JS on. Ruling implemented: consolidated
  `totp.php` from two forms (a boxed `code` field plus a separate unboxed
  "Lost your device?" `code` field) to ONE form with ONE `name="code"`
  field, with the `pattern="[0-9]*"`/`maxlength="6"`/`inputmode="numeric"`
  restrictions removed so the bare field accepts either code type — this is
  the "single plain input serves both cases" no-JS fallback the ruling
  describes. `admin.js`'s `buildBoxes()` gained an opt-in
  `data-totp-recovery-toggle` attribute (set only on this field, not on
  `totp_setup.php`'s enrolment-confirmation field, where a recovery code
  makes no sense): when present, a "Use a recovery code instead" link
  toggles the same input between hidden-carrier-behind-six-boxes and a
  plain visible text field (clearing values both ways, relabelling, no
  auto-submit in text mode since box-only listeners never touch the plain
  input), with a "Use authenticator code instead" link back. New
  `.osf-link-button` style in `admin.css`.
- Defect 3 — forms list page reported as rendering unstyled. Investigation:
  built and ran the app end-to-end (PHP built-in server, real admin +
  form), diffed the raw HTTP response against the dashboard, and found no
  bypass — `FormsController::index()` already goes through the same
  `AdminView::renderPage()` → `TemplateRenderer::render()` → `layout.php`
  path as every other screen, with identical `pico.min.css`/`admin.css`
  `<link>` tags, both assets serving 200 with the correct content type.
  Could not reproduce a code-level defect (recorded here rather than
  QUESTIONS.md since it isn't blocking — the required regression test
  closes the gap regardless of root cause, which may have been a one-off
  browser-cache artefact during the original field test). Added
  `AdminUiTest::testEveryAdminScreenReferencesPicoCss()`, looping over
  dashboard/forms-list/form-create/form-edit/submissions/totp-setup and
  asserting each 200 response body references `/assets/vendor/pico.min.css`,
  so a single unstyled admin page can never ship unnoticed again.
- Tests (+3, 268 total; 1939 assertions): `AdminHttpTest` gained
  `testInvalidTotpCodeShowsAlertRegion` (401 body contains the exact styled
  `role="alert"` markup with "Invalid code."; the carrier input has no
  leftover `value="000000"`) and
  `testTotpRecoveryCodeFallbackMarkupAndSubmission` (GET body has
  `data-totp-recovery-toggle` and no `maxlength="6"`/`pattern="[0-9]*"`;
  POSTing a real recovery code through the single `code` field returns
  302 → `/admin`). `AdminUiTest` gained the pico.min.css route-loop above.
  Full suite green. Also manually verified live against the PHP built-in
  server: enrolled TOTP, hit `/admin/totp` with a wrong code (saw the
  styled alert), then signed in with a recovery code through the same
  field (302 to `/admin`).
- Docs: CONTEXT.md updated (TOTP UX + forms-list sections), this HISTORY
  entry appended. QUESTIONS.md unchanged — defect 3's non-reproduction is
  noted above, not a blocking open question.
- Deviations from prompt: none.

## 2026-08-25 — Increment 5c: admin account management + 2FA lifecycle UX
- Branch: feature/increment-5c-account (from main @ 767b963).
- Single-tenant admin model made explicit and documented: all admins are
  co-operators of one installation and see all forms/submissions; no roles,
  no per-form ownership; no account deletion — retirement is deactivation.
- Migration 008 (`008_admins_is_active.sql`) adds
  `admins.is_active INTEGER NOT NULL DEFAULT 1`. `AdminRepository` hydrates
  `is_active` and gains `listAll/countActive/setActive/updateDisplayName/
  updateEmail`. `AuthService`: after a correct password an inactive admin is
  refused with the SAME generic `Invalid` outcome (no status disclosure), and
  `currentAdmin()` invalidates a live session whose admin has since been
  deactivated (or deleted) on its very next request.
- Account screen: `Admin\AccountController` + `templates/admin/account.php`.
  Change display name (CSRF only); change email (current password required +
  format validation + uniqueness against other admins; normalised to lower
  case); change password (current password + new ≥ 12 chars entered twice;
  session id regenerated on success, mirroring login's privilege-change
  rotation). `_nav.php` now renders the admin's name as an "Account" link and
  gained an "Admins" nav item.
- Admins screen: `Admin\AdminsController` + `templates/admin/admins.php`.
  Roster (email, name, 2FA on/off badge, active badge, last login); create an
  admin with an initial password ≥ 12 (inline guidance to change it after
  first sign-in); deactivate/reactivate. GUARD (server-enforced AND button
  hidden): the last remaining ACTIVE admin can never be deactivated, including
  self-deactivation when last active. No delete action.
- 2FA nudge: `AdminController::dashboard` computes `showNudge` (TOTP off AND
  not dismissed this session); `dismissNudge` (CSRF POST) sets a session flag.
  Dismissible-per-session banner in `dashboard.php`; absent when 2FA on.
- 2FA disable: `AdminController::disableTotp` on the enabled `totp_setup.php`
  view — requires current password AND a current TOTP code; on success clears
  `totp_secret`/`totp_enabled`/`recovery_codes`, flashes, and re-arms the
  dashboard nudge (removes the dismiss flag). New `/admin/totp/disable` route,
  separated `.osf-danger-zone` section.
- Recovery/2FA UX consistency: login `totp.php` states "Enter ONE of your
  recovery codes" and hints at the 10-character format; `recovery_codes.php`
  lists codes one per line in a monospace `.osf-recovery-block` `<pre>`
  (copy-all still preserves line breaks) and says each works exactly once; the
  regenerate-recovery-codes confirm input now uses the same `data-totp-code`
  six-box enhancement as the login screen (shared admin.js, no divergent
  markup) — no JS change was needed.
- Routes: `/admin/account` (+ `/name`,`/email`,`/password` POSTs),
  `/admin/admins` (+ `/{id}/deactivate`,`/{id}/reactivate`, create POST),
  `/admin/totp/disable`, `/admin/nudge/dismiss` — all behind AuthMiddleware.
- Tests (+28, 296 total; 2069 assertions): new
  `tests/Admin/AccountAdminsHttpTest.php` covers account name/email/password
  changes incl. wrong-current-password rejections, mismatch/too-short, email
  uniqueness + normalisation, and session regeneration on password change;
  admins list/create (incl. short-password 422 and duplicate 422) /
  deactivate / reactivate; the last-active guard (button hidden AND server
  refusal) incl. self-deactivation, plus the allowed self-deactivation when
  not last (session then invalidated); inactive-admin login refused
  generically AND a live session invalidated when the admin is deactivated;
  nudge present/dismiss/absent-when-enabled; the 2FA disable matrix (wrong
  password / wrong code / success + state cleanup + nudge re-arm); and the
  recovery-screen copy. `SchemaMigrationsTest`/`MigrationRunnerTest` version
  lists bumped to include 8 and the admins-columns check gained `is_active`;
  `AdminUiTest`'s pico.min.css route-loop gained the account + admins screens.
  Full suite green.
- Docs: README "Admin model" subsection added (single shared workspace, all
  admins see all forms, how to add/deactivate admins, first admin from the
  installer or CLI) plus Account/Admins screens and the 2FA nudge/disable/
  regenerate notes; CONTEXT.md overwritten; this HISTORY entry appended.
  QUESTIONS.md unchanged — nothing ambiguous this sprint.
- Deviations from prompt: none.

## 2026-08-25 — Increment 6a: browser installer, part one (engine)
- Branch: feature/increment-6a-installer (from main @ 125e89a).
- Config refactor (`src/Config.php`): added `fromFile(path)` (reads a PHP array
  file over defaults; trusted, so explicit empties are honoured) and the merged
  `load(?file, ?env)` factory with precedence defaults < file < environment —
  env always wins, so the dev container is unchanged and a fileless boot equals
  `fromEnvironment()`. Added `generateSecret()` (bin2hex of 32 random bytes → 64
  hex), `defaultConfigFilePath()`, new `DB_USER`/`DB_PASS` keys with
  `dbUser()`/`dbPass()` accessors (null when empty). `public/index.php` and
  `bin/osf` now boot via `Config::load($paths->configPath)` and pass DB creds to
  `Database::connect`. Existing Config tests unchanged; new `ConfigMergeTest`
  covers file<env precedence, the fileless path, blank-env non-clobber, secret
  format and the credential accessors.
- Installed-state model: installed iff BOTH `var/config.php` and
  `var/install.lock` exist (`Install\Paths::isInstalled()`, one definition).
  `Install\InstallStateMiddleware` (app-level, outermost): not installed → every
  non-install route (public API included) redirects to /install; installed → all
  /install routes 404, except /install/done which stays reachable and
  self-guards on a one-time session flag. Gating is OPT-IN: enabled only when
  install `Paths` are passed to `AppFactory::create` (new 8th param), so the
  existing suite — which passes none — behaves as installed and is untouched.
  `public/index.php` passes `Paths::production()`.
- Requirements (`Install\Requirements` + injectable `EnvironmentProbe`, real
  `SystemProbe`): pass/warn/fail rows each with plain-language remedy. PHP≥8.1
  (fail), pdo_sqlite (fail only when pdo_mysql also absent, else warn), pdo_mysql
  (warn), openssl (fail), curl (warn — Turnstile note), var/ + var/data/ writable
  (fail), HTTPS (warn, request-aware incl. X-Forwarded-Proto). `hasFailures()`
  blocks Continue.
- Installer service (`Install\InstallerService`; `DbConnector` seam +
  `PdoDbConnector`): `prepareDatabase` (sqlite default file under var/data with a
  writability check; mysql host/port/dbname/user/pass → DSN), `connect` (live
  test; friendly `InstallerException`, never a raw driver string), `migrate`,
  `createAdmin` (via `AdminRepository`, ≥12 twice, friendly errors), and `commit`
  — write `var/config.php` then `var/install.lock` atomically (temp+rename,
  chmod 0600); a lock-write failure unlinks the just-written config so no partial
  install remains. Written config: APP_ENV=production, generated APP_SECRET,
  DB_DSN/DB_USER/DB_PASS, MAIL_ENABLED=0 (email is set up later, in 6b); header
  documents the env-override precedence. Lock holds installed_at + version.
- Wizard (`Install\InstallController`/`InstallRoutes`, `templates/install/{layout,
  welcome,database,admin,finish,done}.php`; reuses the admin design system + the
  strict CSP via the shared `SecurityHeadersMiddleware`): GET /install (welcome +
  requirements table, Continue disabled on any fail), GET/POST /install/database
  (choice + creds + live test), GET/POST /install/admin (first admin), GET/POST
  /install/finish (review + atomic commit), GET /install/done (success: sign-in
  link, delete-the-lock-to-reinstall note, email-next reminder). Step order held
  in the session; jumping ahead bounces to the earliest incomplete step; every
  POST CSRF-protected; the DB and admin passwords are never echoed back into a
  field. Each step also HARD-refuses to run once installed (not just routing).
- CLI: `bin/osf install:status` prints installed/not-installed, config/lock
  presence and (when present) the lock's timestamp/version — no DB connection,
  no secrets. `OSF_BASE_DIR` relocates the writable var/ tree; `Paths::production`,
  the front controller and the CLI all honour it.
- Tests (+40, 336 total; 2244 assertions): `tests/Install/RequirementsTest`
  (every pass/warn/fail branch + remedy present via `FakeProbe`),
  `InstallerServiceTest` (mysql fake-connector success + friendly failure,
  config/lock contents incl. 64-hex secret + MAIL_ENABLED=0, unique secrets,
  commit atomicity on induced lock failure), `InstallerHttpTest` (full happy-path
  wizard into a temp SQLite dir then admin login; step-order enforcement; bad
  CSRF; password-never-echoed; not-installed redirects incl. public API;
  installed→404; CSP + pico + no-inline templates), `WelcomeTemplateTest`
  (Continue disabled on fail), `tests/ConfigMergeTest`, `tests/Cli/
  CliInstallStatusTest` (both states via OSF_BASE_DIR); support `FakeProbe`,
  `FakeDbConnector`. Full suite green.
- Docs: README gained an end-user "Installing" section (upload zip, visit
  /install, follow steps, email after first login, delete the lock to re-run)
  with the developer section intact; the admin-model note updated (first admin
  now from the installer). CONTEXT.md overwritten and trimmed to ~150 lines
  (Mail/Turnstile condensed, 6a section added). This HISTORY entry appended.
- QUESTIONS.md: no new questions; Increment 3 item 2 explicitly anticipated this
  installer increment (MAIL_ENABLED flag), now the installer writes MAIL_ENABLED=0.
- Deviations from prompt: added a GET /install/finish review page (the prompt
  listed only POST /install/finish) so the commit is an explicit confirmation
  step rather than an implicit redirect; and an OSF_BASE_DIR override on
  `Paths::production()` to keep install:status testable and allow relocating
  var/. Neither changes public API behaviour.

## 2026-08-25 — Increment 6b: mail-setup wizard (SMTP + deliverability) + polish
- Branch: feature/increment-6b-mail-wizard, based on
  feature/increment-6a-installer (NOT main). 6a is not yet merged to main, and
  6b depends on its atomic config writer, `Config::load/fromFile`, DB_USER/PASS
  and the installer done screen; branching from main would have dropped all of
  that and broken task 4. Logged to QUESTIONS.md (Increment 6b item 1) as a
  merge-order flag. No new Composer dependencies (authorised: none).
- DNS seam: `Mail\DnsResolver` (TXT-only interface), `Mail\SystemDnsResolver`
  (dns_get_record, `@`-suppressed so an offline host yields [] not an error),
  and `tests/Support/FakeDnsResolver` (scriptable, never touches the network).
- `Mail\DeliverabilityChecker` (pure; over the resolver): checks the From
  address's domain for SPF (TXT `^v=spf1`), DKIM (`{selector}._domainkey`,
  matched on `v=DKIM1`/`p=`) and DMARC (`_dmarc` `^v=DMARC1`). Each result is a
  stable array (state, ok/amber, found record, recommended copy-paste record,
  one-line explain, where-to-add). A TXT that exists but lacks the version tag
  reads as absent (the "malformed" case). Recommendations: SPF seeds an
  `include:` from the SMTP host's registrable domain (last two labels; omitted
  for localhost/IP/single-label); DMARC seeds `rua=mailto:` the admin; DKIM has
  no synthesizable value (the host supplies the key) so only the record name is
  shown. `domainOf()` is a public static helper (used by the CLI too).
- Config write-back: `Install\ConfigWriter` reads the current var/config.php
  array, merges the changed keys over it (untouched keys — APP_SECRET, DB_* —
  preserved) and writes atomically (temp file in the same dir, chmod 0600,
  rename). `currentFileValues()`/`fileValue()` expose the stored file layer for
  the keep-existing-password rule and env-shadow detection. Env still overrides
  the file at load (Config::load precedence unchanged, re-asserted by a test).
- `Admin\MailController` + `templates/admin/mail.php` at `/admin/mail` (nav
  "Email"): (1) settings form (host/port/encryption[none/starttls/smtps with a
  plain line each]/user/password + From address/name + MAIL_ENABLED), validated
  (valid From email, non-empty From name, port 1–65535, host required to enable)
  and re-rendered inline on failure with values preserved (never the password).
  Password is WRITE-ONLY: blank keeps the stored FILE value; the stored secret is
  never rendered (a set/not-set hint shows). An env-shadow notice names any
  setting whose stored value the environment is overriding. (2) Test send
  (POST /mail/test) via the container `MailerInterface` on the SAVED config,
  recipient defaulting to the logged-in admin; success/failure flashed, the
  error sanitised (control chars collapsed) and truncated to 300 chars; a
  success while sending is off unlocks a one-click "Enable sending now"
  (POST /mail/enable → MAIL_ENABLED=1). (3) Deliverability section, keyed on the
  From domain, with a re-checkable DKIM selector (GET form), green/amber states,
  the exact record + a copy button (reusing the shared `[data-copy]`) and one
  sentence on where to add it.
- Wiring: AppFactory gains a 9th `?DnsResolver` param (defaults SystemDnsResolver)
  and registers `MailerInterface` (the injected fake, else a PhpMailerMailer over
  current Config — always available so a test can be sent while sending is off),
  `Install\ConfigWriter` (on `Paths::configPath`) and `DeliverabilityChecker`.
  AdminRoutes adds the four mail routes and `/nudge/mail/dismiss`.
- Handoff: installer `done.php` links `/admin/mail`; the dashboard shows a
  second dismissible nudge "Email sending is not set up yet" (mirrors the 2FA
  nudge) whenever MAIL_ENABLED is off, via `AdminController::dismissMailNudge`
  and a per-session flag.
- Installer polish (field-test finding): `/install/database`'s MySQL section is
  now `<section data-mysql-details>` (still visible with JS off), hidden by the
  new `public/assets/install.js` while the SQLite radio (`data-db-driver`) is
  selected and shown for MySQL; the install layout loads the script.
- CLI: `bin/osf mail:status` prints the mail config state (sending on/off, host
  set?, port, encryption, auth present?, From address — never a secret) then runs
  live SPF/DKIM/DMARC lookups for the From domain (labelled live; skips when the
  domain is unusable or the resolver is offline).
- Tests (+45, 381 total; 2401 assertions): `DeliverabilityCheckerTest`
  (present/absent/malformed for each record, recommendation text, selector
  normalisation, invalid From); `ConfigWriterTest` (merge/preserve, load-back,
  keep-password, env-still-wins, unwritable-dir); `MailWizardHttpTest` (save
  round-trip, keep/replace password, validation, password-never-rendered,
  env-shadow notice, test-send success/default-recipient/failure/invalid,
  enable-now, deliverability states + selector re-check + invalid-From prompt,
  dashboard banner shown/dismiss/absent-when-enabled, nav link);
  `InstallerDatabaseToggleTest` (toggle hooks present, no-JS visible, JS + layout
  wiring); `CliMailStatusTest` (config-state output, graceful domain skip, no
  secrets). `InstallerHttpTest` done-screen gains a `/admin/mail` link assertion.
  Full suite green. Also smoke-tested for real: `mail:status` (live DNS) and a
  `mail:test` delivering to the dev Mailpit.
- Docs: README gained a "Setting up email" end-user section (the three parts,
  why SPF/DKIM/DMARC matter in three sentences, the test email as proof) and an
  Email nav entry; the Installing note dropped the "wizard lands later" caveat.
  CONTEXT.md overwritten (6b section; ~150 lines), this HISTORY entry appended,
  QUESTIONS.md gained the branch/merge-order flag.
- Deviations from prompt: branch based on 6a rather than main (necessary; see
  above and QUESTIONS.md). No functional deviations otherwise.

## 2026-08-26 — Increment 7: embed snippet + submission JS
- Branch: feature/increment-7-embed (off main).
- The client artefact: `public/embed/osf.js` — one static, dependency-free
  vanilla-ES2017 file, no build step. Per form (`form[data-osf-key]`,
  initialised independently): fetches a token from
  `{data-osf-url}/v1/form/{key}/token` and holds it; injects a visually-hidden
  `_osf_hp` honeypot; submits over `fetch` (urlencoded, `Accept:
  application/json`) with `_osf_token`/`_osf_hp`/`_osf_cf`. Rich UX: submitting
  spinner + disabled button; success = focus-trapped overlay dialog ("Message
  sent" + OK/Esc) covering the wrapped form area, then a submitted panel with
  "Send another" that resets the form and re-fetches a token; failure = inline
  field error for `invalid_email`/`email_domain_invalid` (attached to
  `[name=email]`, value preserved) else a form-level strip; `token_expired`
  handled invisibly (refresh token, retry once, only then surface); Turnstile
  loaded once and rendered above the submit when the token response carries a
  sitekey, reset on `turnstile_failed`/`turnstile_required`. Namespaced injected
  `<style>` (`.osf-` prefix), CSS-variable themable, `prefers-reduced-motion`,
  aria-live announcements. Events `osf:submit`/`osf:success`/`osf:error` on the
  form; `data-osf-ui="none"` suppresses UI but keeps events + wire handling.
  Every unexpected path degrades to the native POST; the file never throws
  uncaught.
- Server additions (minimal): `src/Http/SubmitHtmlPage.php` renders the no-JS
  success/error page (self-contained inline styles, back-link from a validated
  http(s) Referer only). `Routes::submit` now content-negotiates — a client that
  prefers `text/html` and does not ask for JSON gets the HTML page; the frozen
  JSON contract is unchanged for `fetch`/API callers (Accept empty or containing
  `application/json` → JSON). New routes: `GET /embed/osf.js` (served with
  `Cache-Control: public, max-age=31536000, immutable`; the front-controller
  fallback/header seam — Apache serves the static file directly in prod) and
  `GET /embed/manual.html` (the manual checklist, dev-only, 404 elsewhere).
- Admin: form-edit gains an **Embed code** panel (existing forms only) with the
  ready-filled copy-paste snippet (form action = submit URL for the no-JS
  fallback, `data-osf-key`/`data-osf-url`, and the `?v=`-versioned script tag),
  reusing the `[data-copy]` button. `FormsController` derives the installation
  base URL from the request; empty host → no panel (so path-only test requests
  and the new-form screen show nothing).
- Tests (+14, 395 total, 2445 assertions): `SubmitHtmlResponseTest` (HTML
  success stores + renders, HTML error message + safe back-link, non-http
  Referer rejected, well-formed page, and three JSON-contract regressions:
  no-Accept, Accept application/json, and json-preferred-over-html);
  `EmbedAssetTest` (cache headers + body markers, size ceiling, `node --check`
  parse gate skipped if node absent, manual page dev-only 200 vs 404);
  `EmbedPanelTest` (snippet key/URL/version present on edit, absent on new).
  Full suite green. Also smoke-tested the running dev server: text/html POST →
  HTML "Message sent" page, application/json POST → JSON, `/embed/osf.js` served.
  `tests/embed-manual.html` added for human-driven state checks against the live
  dev API (Mailpit for delivery).
- Docs: README gained an "Embedding a form" end-user section (two-paste snippet,
  no-JS guarantee sentence, theming-variable table, events, `data-osf-ui`,
  manual page) and a content-negotiation note on the submit endpoint.
- Deviations from prompt:
  1. `osf.js` is 15.4 KB unminified, over the brief's 12 KB target. The locked
     rich-UX feature set does not fit 12 KB as readable/unminified source (even
     fully de-indented/comment-stripped it is ~12.5 KB); "no build step" +
     "unminified" preclude minifying. Kept readable (2-space indent to trim),
     size-guarded at 16 KB against regression. Flagged in QUESTIONS.md #2 for
     ratification.
  2. No-JS submissions are accepted-and-silently-discarded (no email) because
     the LOCKED token stage treats a missing token as a bot signal; not changed
     (out of scope + security). The no-JS HTML rendering ships; delivery of no-JS
     posts awaits an architect ruling — QUESTIONS.md #1.
  3. `osf.js` uses 2-space indentation (repo default is 4) purely to reduce the
     shipped asset's size.

## 2026-08-26 — Sprint: no-JS submission policy (fix/nojs-policy)
- Branch: fix/nojs-policy (off latest main, PRs #15–#17 merged).
- Follow-up patch resolving both Increment 7 QUESTIONS.md items per explicit
  architect rulings.
- Migration 009: `forms.allow_nojs INTEGER NOT NULL DEFAULT 0`. Threaded
  through `FormRepository::createForm/updateForm` (new optional trailing
  param, default off — every existing caller unaffected) and `hydrate()`.
- `SubmitContext` gained `prefersHtml` (computed once from the Accept header
  in the constructor) so pipeline stages can see the same content-negotiation
  decision `Routes::submit` uses to pick JSON vs HTML rendering; `Routes`
  now reuses `$context->prefersHtml` instead of recomputing it.
- `TokenStage` no-JS policy (JSON/fetch path untouched in every branch):
  on the HTML-negotiated path, `allow_nojs = 0` (default) turns a
  missing/forged/too-young token into an honest `400 javascript_required`
  error ("This form requires JavaScript to submit. Your message was not
  sent.") and nothing is stored; `allow_nojs = 1` skips the check only for a
  *missing* token (proceeds to store + deliver), while a present-but-invalid
  token on that same path still falls through to the ordinary silent
  discard. `HoneypotStage` behaviour needed no code change (its unconditional
  success outcome already renders the generic HTML success page, not the
  honest error) — documented why in both stage docblocks.
- Honeypot hardening: the admin embed-code panel's snippet now ships `_osf_hp`
  as a static hidden `<input>` (`display:none`, `aria-hidden="true"`,
  `tabindex="-1"`) so it protects no-JS posts; `osf.js` reuses an existing
  `[name="_osf_hp"]` field instead of injecting a duplicate (file stays at
  15,642 bytes, under the 16 KB guard).
- Admin form-edit: "Allow submissions without JavaScript" checkbox with an
  inline trade-off sentence (reduced bot protection; Turnstile-enabled forms
  can't be submitted without JavaScript either way). `bin/osf form:list` now
  shows an `[allow_nojs]` tag.
- README: replaced the single no-JS guarantee sentence with a two-mode
  description (off = honest error/nothing sent; on = delivered with the
  min-time check waived) and a note on the new `javascript_required` error
  code as the one HTML-only exception to "bot checks fail silently".
- Tests (+11, 404 total, 2483 assertions): `SubmitHtmlResponseTest` gained
  default-form tokenless/invalid-token HTML → honest error + nothing stored;
  `allow_nojs` form tokenless HTML → stored + delivered (via `FakeMailer`) +
  success page; `allow_nojs` + honeypot-filled HTML → generic success page
  but discarded, mailer never called; `allow_nojs` + forged token HTML →
  still silent discard; two JSON-path regression locks (default and
  `allow_nojs` forms both keep the original fake-success-and-discard
  behaviour). `EmbedPanelTest` extended to assert the snippet's static
  honeypot markup. `AdminUiTest` gained a checkbox round-trip test (defaults
  off, posts on, re-render shows checked, omitting the field on a later post
  clears it). `SchemaMigrationsTest`/`MigrationRunnerTest` updated for the
  9th migration. Full suite green.
- No new Composer dependencies or vendored assets (none authorised, none
  needed).
- QUESTIONS.md: both Increment 7 items resolved with decision notes (#1 per
  the ruling above; #2 — the 15.4 KB `osf.js` size — ratified as-is, no code
  change).

## 2026-08-27 — Housekeeping: dev-server router, Composer timeout, root
## landing, migrate command
- Branch: chore/dev-serve-and-migrate (off latest main).
- `public/dev-router.php` for `composer serve`: PHP's built-in server 404s a
  request whose path resembles a static file (e.g. `/embed/manual.html`)
  instead of handing it to a router script; this router serves an existing
  file under `public/` natively (`return false`) and otherwise requires
  `public/index.php`. Dev-only — headed comment states it's never the
  production entry point. `composer.json` `serve` script updated to pass it.
- `composer.json`: `config.process-timeout` set to `0` — the default 300s was
  killing `composer serve` five minutes into every dev session.
- `GET /` route added (`Routes.php`): 302 to `/admin/login`. Previously an
  installed instance's root URL fell through to Slim's raw 404 (no route
  registered at all); the existing `InstallStateMiddleware` already redirects
  everything to `/install` when not installed, so that half needed no change.
- `bin/osf migrate`: new explicit command, checked for and documented as the
  fix for a live incident (migration 009 `allow_nojs` shipped, an
  already-installed instance that only unzipped the new code kept hitting
  `Undefined array key "allow_nojs"` warnings on every form read because
  nothing had ever re-run the migrator against it). Checks
  `Paths::isInstalled()` itself — error + exit 1 before the browser installer
  has run — then runs `MigrationRunner::migrate()`, prints each newly-applied
  filename or "Already up to date.", exit 0. Idempotent; safe to re-run. The
  pre-existing implicit auto-migrate at every other `bin/osf` command's boot
  is unchanged.
- `MigrationRunner::pendingCount()` added (directory listing + one SELECT, no
  schema changes) and wired into `AdminController::dashboard()` to drive a
  new non-dismissible red banner in `templates/admin/dashboard.php`:
  "Database update required — run bin/osf migrate (N pending)". Dashboard
  only; deliberately no auto-migration triggered by any web request.
- Removed a stray untracked `public/embed/manual.html` left over from local
  testing; `Routes::embedManual` serves the real one from
  `tests/embed-manual.html` (the single source), unaffected.
- Tests (+11, 415 total, 2516 assertions): `DevRouterTest` (router file
  content/shape, serve script + process-timeout wiring in composer.json);
  `Http/RootRedirectTest` (installed root → 302 `/admin/login`);
  `Cli/CliMigrateTest` (refuses pre-install; applies pending migrations to a
  stale DB fixture built from copies of the real numbered migration files and
  reports each one; idempotent second run reports "Already up to date.";
  fresh install applies all nine); `Admin/DashboardStaleSchemaTest` (banner
  present against a version-8 fixture DB, absent on a current schema). Full
  suite green.
- No new Composer dependencies. Nothing logged to QUESTIONS.md — no
  architecture/security/scope questions arose.

## 2026-08-27 — Patch: admin deletion with guards
- Branch: fix/admin-delete.
- Architect ruling reversal: 5c had deferred admin deletion by design
  (deactivation-only, see 5c entry below); this patch adds a guarded hard
  delete alongside it. Deactivation remains the reversible option.
- `AdminRepository::deleteAdmin(int $id): bool` — prepared `DELETE`,
  returns whether a row was actually removed (`PDOStatement::rowCount()`).
- `AdminsController`: new `deleteConfirm` (GET) / `delete` (POST) actions at
  `/admin/admins/{id}/delete`. Three server-enforced guards, re-checked on
  the POST regardless of what the GET step showed (so a forged POST can't
  bypass them): target must exist; the last remaining ACTIVE admin can never
  be deleted (deleting an INACTIVE admin is always allowed, whatever the
  active count — checked first, mirroring the existing deactivate guard); an
  admin can never delete their own account (checked second — structurally,
  an HTTP-reachable "last active but not self" case can't occur, since the
  acting admin must themselves be active to be logged in at all, so this
  ordering only affects which message a simultaneous self+last-active hit
  shows). The POST also re-verifies the ACTING admin's current password
  (`PasswordHasher::verify`, same re-authentication pattern as
  `AccountController`); a wrong password re-renders the confirmation screen
  with a 401 and an error instead of redirecting.
- New template `templates/admin/admin_delete_confirm.php`: shows the
  target's email, states plainly that deletion is permanent/irreversible,
  and the current-password field. `templates/admin/admins.php` gets a
  "Delete" action per row, hidden for the signed-in admin's own row and for
  the last active admin (same visibility rule the guards enforce).
- `bin/osf admin:delete ID`: refuses the last active admin (deleting an
  inactive one always allowed), prints what it deleted. Deliberately no
  password prompt — shell access to run `bin/osf` is already a higher
  privilege than the admin panel itself, documented inline and in the CLI
  usage text.
- README "Admin model" section rewritten: deletion documented with its
  three guards, deactivation reframed as the reversible alternative
  (previously said accounts are "never deleted").
- Tests (+14, 429 total): `Auth/AdminRepositoryTest` (`deleteAdmin` removes
  the row / returns false for an unknown id); `Admin/AccountAdminsHttpTest`
  guard matrix (delete button hidden for self and for the last active admin;
  self-delete refused by a forged POST even with a second active admin
  present; last-active-admin delete refused server-side with its own
  message; an inactive admin is always deletable; wrong current password
  re-renders 401 with an error and does not delete; confirmation screen
  shows the target's email and states permanence; success path removes the
  row, redirects, and flashes); `Cli/CliAdminTest` (`admin:delete` happy
  path, refuses the last active admin, deleting inactive always allowed,
  refuses an unknown id, refuses a non-numeric id). Full suite green.
- No new Composer dependencies. Nothing logged to QUESTIONS.md.

## 2026-08-27 — Increment 8: packaging (release zip, versioning, upgrade path)
- Branch: feature/increment-8-packaging (off latest main).
- Version bumped to **0.1.0** — the first packaged version. `src/Version.php`
  stays the single source of truth; the build reads it to name the zip and
  everything else derives from it. `VersionTest` locks the semver shape and the
  0.1.0 value.
- `bin/build-release.php`: PHP build script (dev container / CI only). Exports
  committed HEAD via `git archive` into a temp `opensendform/` folder, runs
  `composer install --no-dev --optimize-autoloader` inside it, prunes the
  exclusion list, writes `INSTALL.txt` (short: upload → docroot at public/ or
  fallback → visit /install; upgrade: replace all except var/, run migrate) and
  `vendor/.htaccess`, then zips to `dist/opensendform-v{VERSION}.zip`. `dist/`
  gitignored. Excluded: tests/, .devcontainer, .github, .claude, .git,
  .gitignore, phpunit.xml, the four state files, and the build tooling itself
  (build-release/verify-release/release_lib). `dev-router.php` ships (inert in
  prod); `tests/embed-manual.html` does not (tests/ excluded wholesale).
- `bin/verify-release.php`: unzips the artefact to a temp dir and asserts no
  excluded path leaked, every required path is present (public/index.php,
  public/embed/osf.js, the seven-file .htaccess set, vendor/autoload.php,
  migrations/*.sql, bin/osf, LICENSE, INSTALL.txt, src/Version.php), the shipped
  autoloader resolves `OpenSendForm\Version` (real `php -r` smoke), and the
  embedded version matches src/Version.php + the zip name + INSTALL.txt.
  Non-zero exit on any failure. Manually confirmed it fails on a missing zip and
  on a zip with an injected excluded path.
- `bin/release_lib.php`: shared, side-effect-free helpers (version read,
  recursive delete, checked command runner, zip/unzip). zip/unzip prefer
  `ZipArchive` and fall back to the `zip`/`unzip` CLIs — this container has no
  zip extension (see QUESTIONS.md Increment 8 #1).
- `.htaccess` set: deny-all in var/, migrations/, bin/, templates/, src/
  (committed; a `.gitignore` exception tracks var/.htaccess) and vendor/
  (written at build). `public/.htaccess`: front-controller rewrite + gzip
  (mod_deflate) + one-month cache for static assets (mod_expires) + `-Indexes`.
  Each rule carries a plain-language comment. Only the fallback layout relies on
  the deny files; the recommended docroot-at-public/ layout does not.
- `bin/osf version`: prints app version + current schema version (highest
  applied migration) + pending-migration count. Runs BEFORE the auto-migrate
  boot so the pending count is truthful; read-only; reports n/a when not
  installed (and no DB_DSN override) so it never creates a stray database.
- CI: new `package` job (PHP 8.1 leg, `zip` extension) runs build + verify on
  every PR/push to main and uploads the zip via `actions/upload-artifact@v4`
  (`if-no-files-found: error`). Existing `tests` job unchanged.
- README: new "Releases & upgrading" section — the release zip's contents, the
  cPanel install walk-through (create subdomain → upload+extract → docroot to
  public/ → /install), the fallback .htaccess layout for docroot-locked hosts,
  the upgrade procedure (replace all except var/, then `bin/osf migrate` or the
  dashboard banner), and exactly what var/ preserves. Installing intro updated
  (the zip now exists).
- Tests (+6, 435 total): `VersionTest` (semver + 0.1.0), `Cli/CliVersionTest`
  (`bin/osf version` against a throwaway DB reports schema 0 and all migrations
  pending — proves it does not auto-migrate first), `Release/ReleaseManifestTest`
  (tokenises both scripts and asserts the build/verify exclusion lists stay in
  sync, plus spot-checks the required list). The build/verify scripts themselves
  are exercised by the CI package job, not PHPUnit. Full suite green.
- Deviation: the zip PHP extension the prompt assumed is absent from the
  container; handled with a ZipArchive-or-CLI fallback + `zip` ext in CI. Logged
  to QUESTIONS.md Increment 8 #1. No new Composer dependencies.

## 2026-08-27 — Increment 5d: design-system overhaul (token contract + GitHub/Starlight parity)
- Branch: feature/increment-5d-design (off latest main).
- Single source of colour: new `public/assets/tokens.css` declares the
  `--osf-*` contract (surfaces, text, borders, accent, status +subtle
  variants, focus, type, shape) on `:root` (dark default) and
  `[data-theme="light"]`. Values are @primer/primitives v11.10.0 (MIT)
  resolved hex, fetched from the vendored functional dark/light theme files;
  each token is annotated with the Primer source token it maps from (bg=
  bgColor-default, text=fgColor-default, accent=fgColor-accent, etc.).
  `data-palette="github"` set on `<html>` and reserved for future palettes.
  Colour pairs are Primer's own AA-clearing pairs (not degraded).
- Pico.css retired (`public/assets/vendor/pico.min.css` removed); `admin.css`
  rewritten from scratch as a bespoke, token-only stylesheet — element
  defaults + the component set the admin/installer actually use. No hardcoded
  colour outside tokens.css (the one fixed exception, the QR quiet-zone white,
  is a token, `--osf-qr-bg`).
- Navigation: `_nav.php` rebuilt as a TOP header bar (`.osf-header`) on
  `--osf-bg-raised` with a hairline border — NO sidebar/tree/search/
  breadcrumbs. Brand left; six links (Dashboard/Forms/Submissions/Email/
  Admins/Account, active = accent-subtle bg + accent text via aria-current);
  external Docs link (opensendform.com, book-open icon, target=_blank
  rel=noopener, "opens in a new tab" for AT); theme toggle; admin name;
  logout. Links WRAP on narrow viewports (no hamburger/JS menu).
- Theme: default dark; toggle cycles Dark/Light/Auto (Auto = prefers-color-
  scheme), persisted in localStorage `osf-theme`. New external
  `public/assets/theme-init.js` is the FIRST element in `<head>`, blocking;
  it sets `data-theme` (resolved) + `data-theme-mode` (choice) before paint —
  no flash. The old `theme.js` apply path was deleted; the toggle UI logic
  moved into the deferred `admin.js`. Fixes the known invisible-in-light
  toggle glyph: icons are currentColor SVGs, shown per `data-theme-mode`.
- Icons: vendored Lucide subset (ISC, licence note retained) as
  `src/Admin/icons.php` — helper `icon($name,$class,$label)` returning inline
  SVG, loaded by `TemplateRenderer` alongside `helpers.php`. The 15 required
  glyphs (sun/moon/monitor/copy/download/trash-2/pencil/check/x/alert-triangle/
  info/book-open/log-out/eye/eye-off) render valid `<svg>` with
  stroke=currentColor; unknown names render ''. Wired into nav, flash, copy/
  delete/edit buttons.
- Responsive: data tables carry `class="osf-table"` + per-cell `data-label`,
  collapsing to stacked label+value cards under 640px (no horizontal scroll,
  all info visible). Submission/dashboard last-error cells are no-JS
  `<details>` expanders showing the full text. Destructive actions (Disable/
  Deactivate/Delete/Disable-2FA) use the `.osf-danger` (danger + danger-subtle)
  treatment; deactivated admin rows are muted; flash/banners use status-subtle
  backgrounds + matching icons.
- Installer shares the design system (same tokens.css/admin.css/theme-init.js;
  no admin nav). Housekeeping: `.devcontainer/Dockerfile` now installs the
  `zip` PHP extension (libzip-dev + docker-php-ext-install zip) — closes the
  Increment 8 base-image gap on the next container rebuild; the CLI fallback
  stays.
- Tests: reworked the 5b asset-reference tests (pico refs → tokens.css +
  admin.css + theme-init.js on every admin AND installer page; pico/theme.js
  asserted ABSENT) in AdminUiTest + InstallerHttpTest, and added a live nav/
  Docs-link assertion. New `tests/Admin/DesignSystemTest.php`: the
  no-hardcoded-colours grep enforcement (templates + assets, exempt tokens.css
  + vendor/qrcode.js), theme-init-first-in-head, the full token contract,
  icon-renders-valid-SVG (+ ISC note), top-nav/Docs/no-sidebar shape, and the
  card-collapse + details/summary hooks. Full suite green: 444 tests, 2878
  assertions (was 435).
- README: the existing Theming note rewritten around the token file, the
  data-palette reservation, the shared-with-docs contract, and the no-flash
  bootstrap.
- Scope fence honoured: `public/embed/osf.js` and its injected styles, and the
  public API, are untouched. No new Composer dependencies. Nothing logged
  blocking to QUESTIONS.md (one assumption noted there).

## 2026-08-27 — Patch: 5d polish (fix/5d-polish)
- Branch: fix/5d-polish (off main, PR #21 merge point). Architect ruling
  from a side-by-side review of the 5d design system against github.com
  dark, addressing five gaps: palette accuracy, nav structure, spacing
  discipline, and control consistency.
- **Palette correction.** `tokens.css` values replaced wholesale with an
  architect-supplied reference set captured directly from github.com's
  deployed dark/light UI ("GitHub classic as deployed") — e.g. dark
  `--osf-bg-raised` #151b23→#161b22, `--osf-text` #f0f6fc→#e6edf3,
  `--osf-accent` #4493f8→#58a6ff, `--osf-border` #3d444d→#30363d; light
  `--osf-accent-subtle` etc. now literal `rgba()` rather than hex+alpha.
  Token NAMES unchanged; the previous @primer/primitives v11.10.0
  vendoring is superseded (Primer's current published package has
  diverged from what github.com itself renders — the file's docblock
  records this explicitly, and the required "primer" provenance mention
  is kept so `testVendoredAndEnhancementAssetsExist` still holds).
- **Header/tab-nav split.** `_nav.php` rewritten: the header
  (`.osf-header`) now carries ONLY the brand and right-aligned Docs
  link/theme toggle/admin-name/logout; the five section links (Dashboard,
  Forms, Submissions, Email, Admins) moved to a new GitHub-UnderlineNav-
  style tab bar (`.osf-tabnav`/`.osf-tab-link`) directly beneath it, on
  `--osf-bg` (not raised) with a hairline bottom border, a 2px
  `--osf-accent-emphasis` underline on the active tab, and wrapping on
  narrow viewports. "Account" is no longer a nav item — it lives solely
  on the admin-name link in the header. Installer's chrome-free header
  restructured to the same `.osf-header-inner`/`.osf-header-actions`
  shape (brand left, "Setup" label right) for visual consistency, no tabs.
- **Spacing system.** `tokens.css` gains `--osf-space-1..6` (4/8/12/16/
  24/32px). Applied systematically through `admin.css`: table cells
  (space-3 vertical/space-4 horizontal), labels (space-4 top/space-1
  bottom), section/card padding (space-5), the page `<h1>` (no top
  margin, space-5 bottom), buttons (space-2 vertical/space-4
  horizontal), inputs (space-2/space-3), and a new `.osf-actions` flex
  wrapper (space-2 gap) for button groups. Most other ad-hoc rem values
  in the file were converted to the nearest token.
- **Control consistency.** The root cause of Reactivate/Deactivate
  rendering smaller than Delete/Edit/Disable was a `.osf-inline-form
  button` override (0.3rem/0.85rem) applied only to form-wrapped
  buttons — removed; every button now inherits one shared rule
  (`inline-flex`, centred icon+label, fixed gap, uniform padding). The
  Forms-list "Edit" link (previously a bare `<a>`, unstyled) is now a
  `role="button" class="secondary"` control matching its row siblings.
  `.osf-copy` utility buttons (Copy/Re-check) keep a deliberately
  smaller compact size — a distinct utility tier, not an inconsistency.
  Badges were already one shared `.osf-badge` size (only colour varies)
  and inputs already shared one rule; both left in place, now on the
  spacing scale.
- Templates: `forms_list.php` and `admins.php` Actions cells,
  `form_edit.php` and `admin_delete_confirm.php` submit/cancel rows, and
  `recovery_codes.php`'s copy/download row all wrapped in
  `.osf-actions`. No behavioural change — markup/CSS only.
- Tests: `AdminUiTest::testTopNavRendersWithActiveLinkAndDocsLink` and
  `DesignSystemTest::testNavIsATopHeaderWithDocsLinkAndNoSidebar`
  rewritten for the header/tab-bar split (tab-bar presence, active-tab
  class, Account-as-header-link-not-tab). No new tests needed for the
  spacing/control changes (markup shape unchanged; the existing
  no-hardcoded-colours grep test continues to pass since the corrected
  hexes/rgba live only in tokens.css). Full suite green: 444 tests, 2882
  assertions.
- Manually verified against the running dev server (logged in via a
  throwaway `bin/osf admin:create` admin, cleaned up after): header/tab
  markup, Forms-list Edit/Disable button parity, and admins actions all
  render as designed.
- Scope fence honoured: admin + installer templates/CSS only; embed and
  public API untouched; no new Composer dependencies; no behavioural
  changes. Nothing new logged to QUESTIONS.md.

## 2026-08-27 — Patch: 5d polish v2 (fix/5d-polish, continued)
- Same branch, continuing on top of the "5d polish" commits above (not yet
  merged to main). Architect ruling from a second, LIVE side-by-side check
  of github.com's computed styles plus a fresh layout review, superseding
  several of the first pass's values/decisions.
- **Palette re-corrected, this time live-verified.** The first pass's dark
  values turned out to still be slightly off; this pass's dark hex/rgba
  values were read directly off github.com's computed styles (not
  eyeballed) — e.g. `--osf-bg-raised` #161b22→#151b23, `--osf-text`
  #e6edf3→#f0f6fc, `--osf-text-muted` #8b949e→#9198a1, `--osf-border`
  #30363d→#3d444d, `--osf-border-muted` now `#3d444db3` (hex+alpha, not
  `rgba()`), `--osf-accent` #58a6ff→#4493f8, `--osf-accent-subtle` to match.
  `--osf-success` is a **deliberate exception**: kept green (`#3fb950`)
  even though Primer's own `--fgColor-success` alias currently resolves to
  a blue upstream, because green is what github.com's UI actually renders.
  Light-mode values were already correct and are unchanged. New token (both
  modes): `--osf-tab-active: #f78166` (GitHub UnderlineNav's active-tab
  orange, architect-supplied, not derived from the surface/accent/status
  families). Also added `--osf-shadow-dropdown` (both modes) so the new
  account-menu panel can have a shadow without a literal `rgba()` outside
  tokens.css.
- **Header restructured to two rows, one surface.** `_nav.php`/`admin.css`:
  both the brand/actions row and the tab row now share `--osf-bg-raised`
  (the tab row was `--osf-bg` before) and the divider between them was
  removed — the header's own `border-bottom` is gone; the tab row's
  existing `border-bottom` is now the ONLY hairline, sitting under the
  second row. Both rows tightened for GitHub-like density (header row
  padding space-3→space-2; tab-link padding space-3→space-1 vertical, so
  the tab row reads visibly tighter than the top row). The active-tab
  underline now references `--osf-tab-active` instead of
  `--osf-accent-emphasis`.
- **Account menu.** The admin-name header link is now a
  `<details class="osf-account-menu"><summary>` dropdown trigger (native,
  no JS, CSP-safe — GitHub's own pattern) with a vendored `chevron-down`
  Lucide icon that rotates on open via CSS. The panel (`.osf-account-panel`,
  right-aligned, `--osf-bg-raised`/`--osf-border`/`--osf-radius`/
  `--osf-shadow-dropdown`) holds two `.osf-account-item` entries: "Your
  account" (→ `/admin/account`) and the existing CSRF logout `<form>`
  restyled as a danger-toned menu item (`.osf-account-item--danger`). The
  standalone "Log out" button is gone — logging out is now only reachable
  through the menu. No JS added for outside-click dismissal, per the
  ruling (native `<details>` behaviour is accepted as-is).
- **Spacing.** New `.osf-field` wrapper (label+input+hint, `space-4`
  bottom margin, own top margin zeroed) applied to `account.php`'s three
  field groups and the Admins "Add an admin" form's three fields, so a run
  of fields in one section reads evenly regardless of what precedes it.
  Submissions filter bar rebuilt: the boxed `<fieldset role="group">` is
  now a plain `role="group"` div with a new `.osf-filter-bar` (flex,
  `space-2` gap, wraps) rule; it and the "Retry all due now" form now sit
  in a shared `.osf-toolbar` (flex, `space-4` gap, wraps, `justify-content:
  space-between`) so the two stay visually separated instead of stacking
  ad hoc. Two leftover ad-hoc values converted to tokens (checkbox
  `margin-right` 0.4rem→space-1; `.osf-error-detail[open] summary`
  margin-bottom 0.35rem→space-1).
- **Controls.** New `.osf-btn-sm` (space-1/space-3 padding, 0.85rem)
  applied to every action button inside a table row — Forms-list
  Edit/Disable/Enable, Admins Deactivate/Reactivate/Delete, Submissions
  Retry — so same-context row actions now match in height/width. The
  pre-existing `.osf-copy` compact tier (Copy/Re-check) is left as its own
  distinct, already-smaller tier, per CONTEXT's existing documentation of
  that as intentional rather than an inconsistency to fold in.
- **Banners.** `.osf-nudge` (the dismissible 2FA/mail-setup banners) no
  longer wraps (`flex-wrap: nowrap`, message `flex: 1 1 auto`, dismiss form
  `flex: none`) so the dismiss control can never drop to its own line. The
  "Dismiss" text button is now an icon-only `osf-btn-sm` with the vendored
  `x` glyph and an `aria-label="Dismiss"`.
- Tests updated: `AdminUiTest::testTopNavRendersWithActiveLinkAndDocsLink`
  and `AccountAdminsHttpTest::testAccountScreenRendersAndNavHasAccountLink`
  rewritten for the details/summary account menu (no more direct
  `<a>`-as-admin-name assertion) and assert exactly one logout form exists
  (no standalone button). `DesignSystemTest` gained three new tests: the
  two-row/one-surface/one-hairline header shape (parses the `.osf-header`
  and `.osf-tabnav` CSS rule bodies directly), the active-tab
  `--osf-tab-active` reference, and the details/summary account-menu shape
  (menu panel, account link, logout form, danger class, exactly one logout
  form in the partial); `chevron-down` added to the vendored-icon coverage
  list. No-hardcoded-colours grep still passes (all new colour values live
  only in tokens.css; the new shadow token avoided introducing a literal
  `rgba()` in admin.css). Full suite green: 447 tests, 2909 assertions (was
  444/2882).
- Manually verified against the running dev server + a headless Chromium
  (Playwright, installed for this session) screenshot pass: two-row header
  with the single hairline, orange active-tab underline, the account menu
  open state (Your account / Log out), the submissions toolbar/filter-bar
  layout, admins table small-button parity, dark AND light themes, and a
  420px-wide viewport (tabs + filter bar wrap gracefully, dismiss buttons
  stay pinned). Screenshots not committed (scratchpad only). Login used a
  throwaway `bin/osf admin:create` admin in the gitignored `var/` sqlite
  DB; confirmed via `git status` that nothing under `var/` is tracked.
- Scope fence honoured: admin + installer templates/CSS only; embed and
  public API untouched; no new Composer dependencies; no behavioural
  changes beyond the logout control's relocation into the account menu
  (still the same CSRF POST). Nothing logged to QUESTIONS.md.

## 2026-08-27 — fix/5d-polish-v3: header surfaces, tab icons, admin status
  toggle, button sizing, systematic field-spacing audit
- Branch: fix/5d-polish-v3, off latest main (which already had fix/5d-polish
  v1+v2 merged via PR #24). Third architect-directed polish round on the
  design system (side-by-side review round 3). No new Composer deps.
  Vendored assets: five Lucide glyphs (`layout-dashboard`, `file-text`,
  `inbox`, `mail`, `users`) added to `src/Admin/icons.php`'s `icon_paths()`
  (ISC licence note maintained, unchanged).
- **Header surfaces (GitHub alignment).** `.osf-header` (top row: brand,
  Docs, theme toggle, account menu) moved from `--osf-bg-raised` to
  `--osf-bg-inset` (the near-black); `.osf-tabnav` (tab row) moved from
  `--osf-bg-raised` to `--osf-bg` (the page background) — the two rows now
  sit on visibly DIFFERENT surfaces, correcting v2's "same surface, one
  hairline" read of the architect's brief. No divider was added between the
  rows (unchanged); the hairline stays under the tab row only. Both bars
  were already full-width with only their `-inner container` children
  column-aligned, so no structural change was needed there — confirmed by
  a new `DesignSystemTest::testHeaderAndTabBarSpanTheViewportWithColumnAlignedContent`.
- **Tab icons.** Each of the five tabs (`_nav.php`'s `$tab()` closure)
  gained a fourth `$iconName` argument rendered before the label via the
  existing `icon()` helper; `.osf-tab-link` gained `gap: space-1` for the
  icon/label spacing. No colour CSS was needed for active/inactive/hover —
  the SVGs already use `stroke="currentColor"` and `.osf-icon` sizes to
  `1em`, so they inherit the tab link's existing text colour and size
  automatically.
- **Admins status toggle (replaces Deactivate/Reactivate buttons).** New
  `.osf-switch` CSS component: a `<button>`-as-track with a `::before`
  thumb, `--osf-text-subtle` track when inactive, `--osf-success` track +
  translated thumb when `[aria-pressed="true"]`, `:disabled` dims to 0.5
  opacity. `admins.php`'s Status column now renders this switch inside the
  existing CSRF POST `<form action=".../deactivate|reactivate">` (same
  endpoints, same server-side guards, unchanged) with `role="switch"`,
  `aria-pressed`, and an `aria-label` naming the action (e.g. "Deactivate
  x@example.com"). Where deactivation isn't permitted (the last active
  admin, including self-as-last), the switch is a disabled `<button
  type="button">` with NO form/action URL and a `title` explaining why —
  works without JS either way (plain submit, or nothing to submit when
  disabled). The Actions column now holds only Delete (or an em-dash when
  neither is available); the old "last active admin" badge is gone,
  replaced by the disabled switch's title. `admin_delete_confirm.php`'s
  "use Deactivate instead" copy reworded to "use the status toggle".
- **Equal-width buttons.** New `.osf-btn-equal` utility (`min-width:
  5.5rem; justify-content: center`) applied to Forms-list Edit +
  Disable/Enable so "Edit" and "Disable"/"Enable" render the same width
  across every row (previously ragged because the labels differ in
  length). Not applied to Admins row actions — after the switch change
  that column holds at most one button (Delete), so there is no pair left
  to align there; the architect's "e.g. admins row actions" framing in the
  brief predates the switch decision in the same review round.
- **Add-an-admin section spacing.** New `.osf-section-top` utility
  (`margin-top: space-6`) applied to the Admins page's "Add an admin"
  `<section>`, which previously sat flush against the admins table above
  it (the table wrapper carries no bottom margin of its own).
- **Systematic field-spacing audit.** The `.osf-field` wrapper (label +
  control + optional hint/error; `space-4` between fields via
  `margin-bottom`, `:last-child` zeroed since the enclosing `section`'s own
  `space-5` padding provides the boundary gap; `label { margin-top: 0 }`
  inside the wrapper) already existed from v1/v2 for account.php and the
  admins add-form. This sprint converted every remaining template to it:
  login (`<p><label><br><input></p>` → `.osf-field`), totp, totp_setup (all
  three branches: regenerate, disable, initial setup), recovery_codes (the
  JS-revealed "I have saved these" checkbox gate), admin_delete_confirm
  (current-password field), form_edit (every field — the biggest
  conversion: `<label for=X>Text<input></label>` nested pattern rewritten
  to the sibling `<div class="osf-field"><label><input></div>` pattern used
  everywhere else, including the three checkboxes-in-fieldsets and the
  Turnstile sitekey/secret pair), mail.php (SMTP settings including the
  port/encryption `.grid` pair, test-send, the DKIM-selector `.grid` +
  re-check row), submissions.php's filter-bar selects (wrapped in
  `.osf-field` for the audit rule, but `.osf-filter-bar .osf-field {
  margin: 0 }` neutralises the wrapper's vertical rhythm since the bar's
  own flex gap already handles horizontal spacing), and every
  templates/install/ step with controls (admin, database — including the
  db-driver radio fieldset and the always-rendered MySQL-details fields;
  welcome/done/finish have no visible controls to wrap). Dashboard and
  forms_list carry no visible controls beyond hidden CSRF inputs, so
  neither needed conversion. Verified `admin.js`'s `buildBoxes()` (segmented
  TOTP boxes) and its recovery-code-toggle button still work unmodified —
  both operate on `input.parentNode` and a `querySelector('label')` inside
  it, neither of which cares whether that parent is a `<p>` or a
  `.osf-field` div.
- **New regression test:** `Tests\Support\AdminUiFieldWrapperAssertions`
  (shared DOM/XPath helper, not a TestCase) parses a page's rendered HTML
  and asserts every `<input>`/`<select>`/`<textarea>` (hidden inputs and
  the `_csrf` field exempt) has an `.osf-field`-classed ancestor. Wired into
  four HTTP test suites so it runs against real rendered output, not
  template source: `AdminUiTest::testEveryAdminScreenWrapsControlsInTheFieldPattern`
  (login, dashboard, forms list/create/edit, submissions, mail, account,
  admins), `AccountAdminsHttpTest::testTotpAndDeleteScreensWrapControlsInTheFieldPattern`
  + `testTotpSetupDisabledBranchWrapsControlsInTheFieldPattern` (totp
  pending-login, totp/setup both branches, recovery-codes, admin-delete
  confirm), and `InstallerHttpTest::testEveryInstallStepWrapsControlsInTheFieldPattern`
  (welcome, database, admin).
- Other test updates: `DesignSystemTest`'s header-surface test rewritten
  (`testHeaderIsTwoRowsOnGithubAlignedSurfacesWithOneHairlineUnderTheSecond`,
  replacing the v2 "same surface" version) plus new tests for the tab-icon
  wiring, the switch component + disabled-state CSS, the equal-width button
  CSS, and the add-admin spacing class; the five new icon names added to
  `testIconHelperRendersValidInlineSvg`'s coverage list.
  `AdminUiTest::testTopNavRendersWithActiveLinkAndDocsLink`'s Dashboard-tab
  regex updated to expect the icon SVG before the label, plus a new
  per-tab-icon assertion loop. `AccountAdminsHttpTest::testAdminsListShowsColumnsAndBadges`
  and `testLastActiveAdminCannotBeDeactivatedServerSide` updated for the
  switch markup (no more `osf-badge--ok`-as-status-badge assertion). No-
  hardcoded-colours grep still passes (the switch/equal-width/section-top
  CSS is 100% token-driven). Full suite green: 455 tests, 3026 assertions
  (was 447/2892).
- Manually verified against the running dev server + a headless Chromium
  (Playwright) screenshot pass in both dark and light theme: the header's
  two visibly-distinct surfaces with the tab icons, the admins-page switch
  (green/right for active, muted/left for a pre-existing deactivated admin)
  with the add-admin section's top gap, and the forms-page Edit/Disable
  buttons rendering at identical width. Login used a throwaway `bin/osf
  admin:create` admin in the gitignored `var/` sqlite DB, deleted again
  after the check; confirmed via `git status` that nothing under `var/` is
  tracked.
- Scope fence honoured: admin + installer templates/CSS only; embed
  untouched; no behavioural change beyond the Deactivate/Reactivate
  buttons' presentation becoming the status switch (same endpoints, same
  guards). Nothing logged to QUESTIONS.md — no architecture/security/scope
  blockers this sprint.

## 2026-08-27 — Micro-patch: tab-row surface (fix/tab-row-surface)
- Branch: fix/tab-row-surface (off latest main, PR #25 merged).
- Investigated a reported defect: the tab row (`.osf-tabnav`) rendering on
  the grey raised surface instead of `--osf-bg`. Live-verified via a
  headless-Chromium (Playwright) render of the actual template + CSS in
  both themes: `.osf-header`/`.osf-tabnav` already computed exactly
  `--osf-bg-inset`/`--osf-bg` as ruled — no shadowing rule, shared wrapper,
  or specificity bug existed on main. The only real defect was a stale
  doc-comment above `.osf-header` in `admin.css` (leftover from v2's "same
  surface" reading, claiming both rows sat on `--osf-bg-raised`);
  corrected to describe the v3 ruling.
- Hardened `DesignSystemTest::testHeaderIsTwoRowsOnGithubAlignedSurfacesWithOneHairlineUnderTheSecond`:
  exact-token regex for the tab row's `var(--osf-bg)` (the prior
  `assertStringContainsString('--osf-bg', ...)` would also pass for
  `--osf-bg-raised`, a substring match bug), an explicit
  no-raised-surface assertion on the top row, a sibling-adjacency
  assertion (`</header>` immediately followed by the tab `<nav>`, so no
  wrapper can be reintroduced between them), and a single-definition
  assertion per selector. Confirmed the strengthened test fails against a
  reintroduced `--osf-bg-raised` regression, then reverted the probe.
  Full suite green: 455 tests, 3030 assertions.
- Deviation: CLAUDE.md's definition-of-done implies a defect to fix: none
  was found in the ruled CSS itself, only in a comment. Proceeded with the
  test-hardening + comment-correction as the substantive fix, per the task
  prompt's own item 2 (strengthen the test) and item 1's "or fix so the
  computed background is exactly var(--osf-bg)" (already true, now also
  proven by the harness rather than just asserted).

## 2026-09-03 — Micro-patch: header surfaces pinned + dashboard stat accents (fix/header-surfaces-pinned)
- Branch: fix/header-surfaces-pinned (off latest main).
- Re-investigated the reported "tab row renders grey" defect from the DOM
  finding `nav.osf-tabnav > div.osf-tabnav-inner.container`,
  `header.osf-header > div.osf-header-inner.container`, `main.container`.
  Identified painter: **none** — confirmed for a second time (after
  fix/tab-row-surface) via a live headless-Chromium (puppeteer-core driving
  the system `chromium` package over CDP) render of the real app through
  `public/dev-router.php` + the actual front controller, logged in as a
  real admin, computed styles read with `getComputedStyle(...).backgroundColor`
  before and after this patch. `.container` already declared no background;
  `.osf-header-inner`/`.osf-tabnav-inner`/`.osf-tab-link` had no background
  rule at all and simply inherited the correct parent surface via the
  initial `transparent` value — not a bug, just unpinned. BEFORE and AFTER
  tables (identical, confirming no visual regression):

  | selector                    | before             | after               |
  |------------------------------|--------------------|----------------------|
  | body                         | rgb(13, 17, 23)     | rgb(13, 17, 23)      |
  | .osf-header                  | rgb(1, 4, 9)        | rgb(1, 4, 9)         |
  | .osf-header-inner            | rgba(0, 0, 0, 0)    | rgba(0, 0, 0, 0)     |
  | .osf-tabnav                  | rgb(13, 17, 23)     | rgb(13, 17, 23)      |
  | .osf-tabnav-inner            | rgba(0, 0, 0, 0)    | rgba(0, 0, 0, 0)     |
  | .osf-tab-link (active)       | rgba(0, 0, 0, 0)    | rgba(0, 0, 0, 0)     |
  | main                         | rgba(0, 0, 0, 0)    | rgba(0, 0, 0, 0)     |

  (dark theme; rgb(13,17,23) = `--osf-bg`, rgb(1,4,9) = `--osf-bg-inset`,
  rgba(0,0,0,0) = the CSS initial `transparent`, i.e. "shows the parent".)
- Pinned `admin.css` as defence-in-depth regardless: `.osf-header-inner`,
  `.osf-tabnav-inner`, `.osf-tab-link` (base/hover/`[aria-current="page"]`)
  now explicitly declare `background: transparent` rather than relying on
  the initial value, so a future rule addition can't silently shadow
  `.osf-header`'s/`.osf-tabnav`'s surface. `.container`/`main.container`
  were already background-free; no stale declaration existed to remove.
- Dashboard stat cards (`templates/admin/dashboard.php`): each `.osf-stat`
  article gained a state modifier class (`osf-stat--success` / `--accent` /
  `--warning` / `--danger` for Active forms / Submissions today / Failed
  (retrying) / Dead (gave up)); `admin.css` adds the four modifiers as a
  3px `border-left` in the state token plus a matching `.osf-stat-value`
  colour tint — no filled background, the card keeps its existing
  `--osf-bg-raised`/`--osf-border-muted`/`--osf-radius-lg` surface.
- Tests: `DesignSystemTest::testContainerIsLayoutOnlyAndHeaderBlockChildrenArePinnedTransparent`
  (new) asserts `.container`/`main.container` carry no background and the
  five pinned selectors above declare exactly `background: transparent`;
  `DesignSystemTest::testDashboardStatCardsHaveStateAccentBorderAndValueTintOnly`
  (new) asserts each modifier's border/value-tint token and that no
  modifier adds a `background`; `AdminUiTest::testStatCardsCarryStateModifierClasses`
  (new) renders `/admin` and asserts the four cards carry their modifier
  class in the fixed render order. `testNoHardcodedColoursOutsideTokens`
  still passes (all new declarations are `--osf-*` tokens or the literal
  `transparent` keyword, which the grep doesn't forbid). Full suite green:
  458 tests, 3080 assertions (455 + 3 new).
- Verification housekeeping: created a throwaway admin
  (`verify-render@example.com`) via `bin/osf admin:create` to drive the
  Chromium render against a real login session, deleted it afterwards via
  `bin/osf admin:delete`, and cleared the `rate_counters` rows the repeated
  headless login attempts accumulated in the shared dev SQLite DB (dev data
  only, not app code). Nothing logged to QUESTIONS.md — no architecture/
  security/scope blockers this sprint.

## 2026-09-03 — fix/tabnav-grey-and-stat-tones: Firefox pixel diagnostic, versioned assets, stat-tone restyle
- Branch: fix/tabnav-grey-and-stat-tones (off main @ 0c6d3f5, after PR #27).
  No new Composer dependencies (authorised: none). Playwright added as a
  dev-only npm devDependency (authorised for this task); Firefox obtained via
  `npx playwright install firefox --with-deps`. Node/npm exist only in the dev
  container — production still has no Node/Docker/build step.
- TASK 1 — DIAGNOSTIC (real Firefox, painted pixels, VERDICT): the operator
  kept reporting `.osf-tabnav` (row 2) rendering GREY/raised in Firefox on
  macOS (dark) after PRs #26 and #27, while two prior passes verified the CSS
  as correct only via headless Chromium / CSS-text review. Since getComputedStyle
  reports the DECLARED value, not the COMPOSITED pixel, this pass sampled the
  ACTUAL painted pixels. Method: `composer serve` against the seeded dev DB
  (a `diag@example.com` admin + two forms + failed/dead submissions); a
  Playwright script driving the REAL Firefox engine logged in, loaded `/admin`
  in BOTH dark and light, screenshotted the header, and read pixels back
  through the browser's own PNG decoder + a canvas (true composited pixels, no
  extra decode dep). Sampled multiple points inside row 1 (`.osf-header`) and
  row 2 (`.osf-tabnav`) away from text/icons/borders, comparing each to the
  token hex resolved from tokens.css AT RUNTIME. Also dumped
  getComputedStyle(background-color) for html/body/header/header-inner/tabnav/
  tabnav-inner + the tabnav→body ancestor chain, and walked `elementsFromPoint`
  at several coords inside the row.
  FINDINGS: every sampled pixel matched its token EXACTLY in both themes —
  dark: row 1 `#010409` (`--osf-bg-inset`), row 2 `#0d1117` (`--osf-bg`);
  light: row 1 `#f6f8fa`, row 2 `#ffffff`. NO `--osf-bg-raised` (`#151b23`, the
  "grey") was painted anywhere. The elementsFromPoint walk showed only the
  transparent `.osf-tabnav-inner.container` over the `nav.osf-tabnav`
  (`--osf-bg`) over body — no sticky/fixed overlay, no wrapper between the
  rows, no translucent-border compositing, no Firefox `<nav>`/`<details>`
  default surface. Each explicitly-listed alternative hypothesis was ruled out
  by the walk. VERDICT (Task 1d): the code is PROVEN CORRECT on a clean Firefox
  profile; the operator's grey is STALE CACHED CSS (a pre-fix admin.css served
  from Firefox's disk cache). Task 2 is the structural elimination.
- TASK 2 — VERSIONED ASSET URLS (structural cache elimination): added one
  shared helper `OpenSendForm\Admin\asset($path)` (src/Admin/helpers.php) that
  appends `?v=<Version::STRING>` (sourced from src/Version.php — no hand-typed
  version anywhere). Both layouts (templates/admin/layout.php,
  templates/install/layout.php) now emit every `/assets/` `<link>`/`<script>`
  through it: theme-init.js, tokens.css, admin.css, admin.js, install.js and
  the admin layout's extraScripts loop (qrcode.js). Embed assets
  (public/embed/*) left untouched (out of scope). The dev-router and Apache
  both serve the file for `…?v=X` (the query is ignored for file resolution),
  verified live (`/assets/admin.css?v=0.1.0` → 200 text/css). A released
  CSS/JS change can now never be served stale after an upgrade.
- TASK 3 — REGRESSION SCRIPT: the Task-1 pixel check is committed as
  `tests/browser/header-surface-check.mjs` (clearly separated from PHPUnit,
  NOT wired into `composer test`/CI — it needs a ~90 MB Firefox download). Its
  header documents how to run it and its env overrides (OSF_BASE_URL /
  OSF_ADMIN_EMAIL / OSF_ADMIN_PASSWORD / OSF_DIAG / OSF_SHOT_DIR). It resolves
  the expected surfaces from tokens.css at runtime and EXITS NON-ZERO if either
  row's sampled pixels deviate from the token expectation in either theme.
  `node_modules` and `tests/browser/*.png` are gitignored; package.json +
  package-lock.json are tracked (devDependencies only) and pruned from the
  release zip (added to both bin/build-release.php and bin/verify-release.php
  exclusion lists — kept in sync per ReleaseManifestTest).
- TASK 4 — STAT-CARD TONES (architect-directed restyle of PR #27's heavier
  colourisation): the four dashboard stat cards now use ONLY the `-subtle`
  token family — a quiet background tint + a thin (3px) left border in the same
  subtle colour; no saturated fills, no coloured numerals (PR #27's
  full-strength borders + tinted 2rem numerals removed). The value→tone mapping
  is computed in PHP via a new helper `statCardToneClass(int $value, bool
  $failureStat)` (never JS): value 0 → `osf-stat--info` (blue) regardless of
  what the stat measures; non-zero → `osf-stat--success`, EXCEPT the
  failure-measuring stats (Failed (retrying), Dead (gave up)) → `osf-stat--danger`.
  templates/admin/dashboard.php passes `false` for Active forms / Submissions
  today and `true` for Failed / Dead. The retired `--osf-stat--accent` /
  `--warning` tones are gone.
- Tests (466, was 458; 3141 assertions, all green): DesignSystemTest — replaced
  the PR #27 stat-accent test with `testDashboardStatCardsUseSubtleTonesOnly`
  (each tone uses only its `-subtle` token for background + border, no
  full-strength status colour, no numeral colour; template wires cards via
  statCardToneClass), added a `statToneCases` dataprovider locking the
  zero=info / non-zero=success / failure=danger mapping, added
  `testAssetHelperAppendsTheAppVersion` (asset() = path + `?v=`Version::STRING;
  no hand-typed version in either layout), and loosened the theme-init
  first-in-head regex to tolerate the versioned src. AdminUiTest — replaced
  `testStatCardsCarryStateModifierClasses` with
  `testAllZeroStatCardsUseTheInfoTone` (fresh install: all counts 0 → all
  info) and `testNonZeroStatCardsUseSuccessExceptFailureStatsWhichUseDanger`,
  added `testEveryAdminAssetUrlCarriesTheCurrentVersion` (every `/assets/` URL
  on every admin screen carries `?v=`Version::STRING, none unversioned), and
  strengthened `testLayoutReferencesSelfHostedAssets` to assert the versioned
  form. InstallerHttpTest — added `testInstallerAssetUrlsCarryTheCurrentVersion`.
- Live verification: re-ran the Firefox diagnostic after all changes — both
  rows still paint their exact token surfaces in both themes (PASS). Confirmed
  the restyled stat cards render as quiet subtle tints (green for Active
  forms/Submissions today, red for Failed/Dead, plain white numerals) via a
  Firefox screenshot.
- Housekeeping: seeded a `diag@example.com` admin + failed/dead submissions in
  the shared dev SQLite DB for the diagnostic (dev data only, not app code);
  removed the temporary seed script and screenshots afterwards.
- Docs: CONTEXT.md overwritten (condensed snapshot with the header-grey verdict,
  versioned assets, stat tones, and the dev-only Node tooling), this HISTORY
  entry appended. QUESTIONS.md unchanged — no architecture/security/scope
  blocker arose.
- Deviations from prompt: added package.json/package-lock.json/node_modules to
  the release exclusion lists (a direct consequence of introducing the dev-only
  Node manifest — keeps the "no Node in production" constraint clean; not a
  behavioural change).

## 2026-09-03 — fix/tabnav-match-header-surface: architect ruling reverses the two-surface header split to one shared surface
- Branch: fix/tabnav-match-header-surface (off main @ 9502746, after PR #28).
  No new Composer dependencies (authorised: none).
- THIS IS A SPEC REVERSAL, NOT A BUG FIX. fix/5d-polish-v3 (and its two
  follow-up diagnostics, incl. last sprint's real-Firefox pixel check) had
  CORRECTLY implemented and pixel-VERIFIED a two-row header on two DIFFERENT
  surfaces: row 1 `.osf-header` on `--osf-bg-inset`, row 2 `.osf-tabnav` on
  `--osf-bg`. The architect's operator art-direction ruling this sprint
  overturns that decision on aesthetic grounds: the two rows must now read as
  ONE shared surface block. Both rows are `--osf-bg-inset` in both themes.
  Nothing about the prior implementation was wrong; the requirement changed.
- TASK 1 — CSS: `.osf-tabnav` background changed from `var(--osf-bg)` to
  `var(--osf-bg-inset)` in `public/assets/admin.css`. The single hairline
  `border-bottom: 1px solid var(--osf-border)` stays on `.osf-tabnav` only
  (the divider between the header block and the page below) — no divider was
  ever between the two rows, and none was added. Updated the doc comment
  above the header rules to record the one-surface ruling and date. Tab
  states (active `--osf-text` + 2px `--osf-tab-active` underline, inactive
  `--osf-text-muted`, hover underline `--osf-border`) were reviewed against
  `--osf-bg-inset` in both themes: no adjustment needed — dark's near-black
  inset (`#010409`) only *increases* contrast for muted text versus the
  previous `--osf-bg` (`#0d1117`); light's inset (`#f6f8fa`) is a hairline off
  pure white and `--osf-border` against it is the same combination already
  used elsewhere in the header (e.g. the account-menu panel), so no new
  contrast risk. No tab-state rule was changed.
- TASK 2 — TESTS: `tests/Admin/DesignSystemTest.php` —
  `testHeaderIsTwoRowsOnGithubAlignedSurfacesWithOneHairlineUnderTheSecond`
  renamed to `testHeaderIsTwoRowsOnOneSharedSurfaceWithOneHairlineUnderTheSecond`
  and rewritten: the tab-row assertion now requires the exact token
  `background: var(--osf-bg-inset)` (previously `var(--osf-bg)`) and the
  `--osf-bg-inset`-exclusion check on that block was removed (it's now the
  required value, not a forbidden one); the `--osf-bg-raised` exclusion and
  the single-hairline/no-divider/single-definition assertions are unchanged.
  Updated a cross-reference comment on the header-surfaces-pinned test.
- TASK 3 — BROWSER CHECK: `tests/browser/header-surface-check.mjs` — updated
  its header comment and the three `tabnav` sample points to expect
  `expInset`/`--osf-bg-inset` instead of `expBg`/`--osf-bg`. Ran it against
  the real Firefox engine (already installed) with the existing seeded
  `diag@example.com` dev admin and the already-running `composer serve`
  instance: every sampled pixel passed in both themes —
  dark: all six points `#010409` (row 1 and row 2 identical); light: all six
  points `#f6f8fa` (row 1 and row 2 identical, matching the light palette's
  `--osf-bg-raised` value too, which is expected/unrelated — token VALUES are
  out of scope). Full PASS output:
  ```
  === THEME: dark (data-theme=dark) ===
    PASS  header@40%..60%   got #010409  expect #010409 (--osf-bg-inset)
    PASS  tabnav@60%..92%   got #010409  expect #010409 (--osf-bg-inset)
  === THEME: light (data-theme=light) ===
    PASS  header@40%..60%   got #f6f8fa  expect #f6f8fa (--osf-bg-inset)
    PASS  tabnav@60%..92%   got #f6f8fa  expect #f6f8fa (--osf-bg-inset)
  PASS: both header rows paint their token surfaces in both themes.
  ```
  Also eyeballed both theme screenshots: the header now reads as one
  continuous block in both themes, the active-tab orange underline and
  inactive/hover tab states remain clearly legible. Screenshots written to a
  scratch directory outside the repo, not committed.
- TASK 4 — INSTALLER: `templates/install/layout.php` uses `.osf-header` only
  (no tab row) — untouched; installer test suite unaffected by this change.
- Tests (466 tests, 3140 assertions, all green — same count as before this
  sprint; no tests added or removed, only rewritten in place).
- Docs: CONTEXT.md overwritten (design-system section updated to the
  one-surface ruling), this HISTORY entry appended. QUESTIONS.md unchanged —
  no architecture/security/scope blocker arose.
- Deviations from prompt: none.

## 2026-09-08 — fix/delivery-sweep-dns-timeout-field-errors: five operator-found defects

Branch: `fix/delivery-sweep-dns-timeout-field-errors` off `main`. No new
Composer dependencies (none authorised). An operator eyes-on play-through of
the embed + delivery path surfaced four correctness defects and one
test-harness gap; all fixed.

- TASK 1 — STRANDED 'received' SUBMISSIONS (high). A submission accepted while
  `MAIL_ENABLED=0` (or with SMTP unavailable pre-attempt) stays 'received'
  with attempts=0; `mail:retry` only swept 'failed', so enabling mail later
  never delivered it. `SubmissionRepository::findDueForRetry` now also returns
  `received` rows with `attempts = 0`, treated as immediately due (no backoff —
  they have never been attempted). `DeliveryService::attemptDelivery` skips a
  `received` row untouched when mail cannot be sent (`mailEnabled() &&
  smtpHost() !== ''`, mirroring `DeliveryStage`), so a disabled sweep never
  burns an attempt or schedules a retry it cannot make. Admin per-row Retry
  now accepts `received` (`SubmissionsController` guard + `retryMessage`
  SKIPPED case; `submissions.php` `$retryable`); `bin/osf` cmdMailRetry
  docblock + usage text updated. Tests added to `DeliveryServiceTest`:
  received+mail-enabled → sent; received+mail-disabled → skipped and remains
  'received' (attempts 0, no next_attempt_at, mailer not called).
  PROVEN AGAINST DEV #7: restored #7 to its received specimen state and ran
  the real CLI — `mail:retry — attempted 1: sent 1, failed 0, dead 0,
  skipped 0`; #7 is now `sent` (attempts=1). The seeded 'failed' rows 3–5
  were correctly NOT swept (attempted 1, not 4), which is exactly the Task 2
  artifact below.

- TASK 2 — RETRY SWEEP INVESTIGATION. VERDICT: **seeded-data artifact, not a
  due-computation bug.** Dev rows 3,4,5 (failed, attempts=2, error "SMTP
  connect timeout") and row 6 (dead, attempts=5) all had
  `last_attempt_at = NULL` AND `next_attempt_at = NULL` AND `content = NULL`.
  A real failure ALWAYS goes through `markFailed`, which sets both
  `last_attempt_at` and `next_attempt_at`; `findDueForRetry`'s failed branch
  correctly requires `next_attempt_at IS NOT NULL`, so these malformed rows
  were rightly skipped — they were seeded without the scheduling fields real
  failures get. PROOF: created a REAL failure on the live dev DB via the
  production `DeliveryService`+`PhpMailerMailer` pointed at `badhost.invalid`
  ("SMTP Error: Could not connect to SMTP host") — it recorded
  `last_attempt_at=2026-09-08 05:52:50`, `next_attempt_at=…05:53:50` (+1 min
  backoff), and `retryDue()` with an elapsed cutoff then delivered it via
  Mailpit → sent. The malformed seed rows 3,4,5,6 were purged so the dev
  dashboard reflects reality (now 8 sent, 0 failed, 0 dead, 0 received after
  #7 delivery). No code change; regression coverage for real due-computation
  already exists in `DeliveryServiceTest` (unchanged).

- TASK 3 — DNS TIMEOUT ON EMAIL VALIDATION. `checkdnsrr`/`dns_get_record`
  accept no timeout, so an unreachable domain held submitters ~16 s.
  MECHANISM CHOSEN: a bounded raw-UDP DNS client, not a subprocess. Rationale:
  a `php -r` subprocess is unreliable on shared hosting under mod_php/FPM
  (`PHP_BINARY` points at the SAPI binary, not a CLI that runs `-r`), whereas
  a UDP query to the system resolver is self-contained, needs no shell, and
  is exactly what the stub resolver does anyway. New `BoundedDnsChecker`
  (implements `DnsChecker`) speaks DNS over `UdpDnsTransport` (a `DnsTransport`
  seam for testing), reading nameservers from `/etc/resolv.conf`. The whole
  MX-then-A lookup shares ONE deadline (`DEFAULT_TIMEOUT = 3.0` s total,
  across every nameserver and both queries). FAIL-OPEN: only a definitive
  negative (NOERROR with no MX and no A, or NXDOMAIN) rejects — exactly as
  `checkdnsrr` did; every inconclusive outcome (timeout, socket error,
  SERVFAIL/REFUSED, malformed/mismatched/truncated reply, or no configured
  nameserver) ACCEPTS and lets SMTP be the arbiter. Wired as the AppFactory
  default (`BoundedDnsChecker::fromSystem()`), replacing the now-removed
  unbounded `SystemDnsChecker`. Tests (`BoundedDnsCheckerTest`, 13): MX
  accepts; A fallback; authoritative-negative rejects; NXDOMAIN rejects;
  timeout/SERVFAIL/truncated/no-nameserver fail open; empty domain rejects;
  total bound respected (real wall-clock < 0.9 s against a 0.4 s budget with a
  transport that burns its budget on every nameserver+query); packet
  encode/interpret unit tests. `FakeDnsTransport` added to tests/Support.

- TASK 4 — FIELD-SCOPED ERRORS IN osf.js. `showError` rewritten to an explicit
  `FIELD_FOR_CODE` map (invalid_email/email_domain_invalid → the email input;
  unmapped codes → form-level strip only). FINDING (recorded honestly): the
  reported "same message under EVERY field" duplication DID NOT reproduce on
  current `main` — a headless (Firefox) DOM check of BOTH the committed HEAD
  osf.js and this version showed each email error attaching to ONLY the email
  field and `rate_limited` showing only the form strip. This change hardens
  and self-documents the mapping; it is not a behavioural fix. Client-side
  presentation only (frozen JSON contract untouched). osf.js is 16034 bytes,
  under the 16384 EmbedAssetTest ceiling; `node --check` clean. See
  QUESTIONS.md for the non-reproduction note. Code→field map:
  `invalid_email → email`, `email_domain_invalid → email`; all other codes →
  form-level strip.

- TASK 5 — MANUAL-HARNESS NO-JS MODE. `tests/embed-manual.html` mounted the
  form entirely via JS, so with JS off no form existed. DECISION (recorded):
  pure HTML cannot read the `?key=` query value into a form's `action`, and
  the harness must not server-render, so completing the action needs JS. Best
  achievable: the form is now STATIC in the raw HTML (same shape as the admin
  snippet, `_osf_hp` honeypot included) and ALWAYS renders. With JS on, the
  inline script completes its `action` + `data-osf-*` from `?key=` and osf.js
  enhances it (event log + key-input config form unchanged); with JS off, the
  form still renders and a visible `<noscript>` block states plainly how to
  finish the action by hand, plus a JS-rendered key-filled copy-ready snippet
  for a genuine no-JS submit. Verified in Firefox both ways: JS-off renders
  form+honeypot+instructions (action left null, as documented); JS-on sets the
  action to `…/v1/form/<key>/submit`. EmbedAssetTest still green (dev-only
  serving + 'embed manual test' string preserved).

- TASK 6 — HOUSEKEEPING. Deleted `public/nojs-test.html` (untracked operator
  scratch file); confirmed nothing referenced it.

- Tests: full PHPUnit suite green — 481 tests, 3176 assertions (was 466; +15
  new: 2 DeliveryService, 13 BoundedDnsChecker). Browser DOM/harness checks
  ran outside CI (no DOM harness in the repo by policy) and were not
  committed.
- Docs: CONTEXT.md overwritten; this HISTORY entry appended; QUESTIONS.md
  gained one non-blocking note (Task 4 non-reproduction).
- Deviations from prompt: Task 4 fixed no observable bug (the mapping was
  already field-scoped on main); delivered the requested explicit mapping and
  recorded the non-reproduction rather than inventing a defect.

## 2026-09-08 — fix/forms-table-scroll-and-stat-links: forms-table overflow + stat-card links

Branch: `fix/forms-table-scroll-and-stat-links` off `main`. No new Composer
dependencies (none authorised). Presentation only — no pipeline/mail/embed/
contract changes. Diagnosed live with a headless-Chromium Playwright script
(dev-only, run from `tests/browser/`, not committed) against `composer serve`
+ a seeded admin, comparing rendered column/table widths with a disabled vs.
all-active form set.

- TASK 1 — FORMS TABLE HORIZONTAL SCROLLBAR. ROOT CAUSE (CSS-only, no markup
  defect): `.osf-table` uses the browser's default AUTO table layout, and
  every cell in a column carries `white-space: nowrap` (badges, buttons).
  Auto layout sizes each column to its WIDEST row's content and applies that
  width to every row in the column. The Status badge text "disabled" (8
  chars) is wider than "active" (6 chars); with even one disabled form
  present, the Status column widened by ~15px versus the all-active baseline,
  pushing the table's total width from 912px to ~926px inside a 912px-wide
  `.osf-table-wrap` — 14px past the container, triggering `overflow-x: auto`'s
  scrollbar. Verified precisely: measured `getBoundingClientRect().width` per
  cell in both states via the diagnostic script; only the Status column's
  rendered width changed (83.36px -> 98.59px), matching the observed overflow
  to the pixel. FIX: new `.osf-table--forms` modifier (applied only to
  `templates/admin/forms_list.php`'s table, not the shared `.osf-table` base
  used by dashboard/submissions/admins/installer) sets `table-layout: fixed`
  with explicit per-column percentage widths summing to 100%, plus
  `overflow-wrap: anywhere` on its cells so any long, unbreakable value (a
  40-char form key, a long email) wraps within its fixed column instead of
  forcing the table wider. Re-verified with the same diagnostic script: 0px
  overflow with the disabled form present (912px === 912px), screenshot
  confirms the Key/Recipient cells wrap cleanly onto multiple lines. The
  under-640px card-collapse rule is untouched (table-layout is moot once the
  media query switches cells to `display: block`). Regression assertion
  added (`DesignSystemTest::testFormsTableUsesFixedLayoutToPreventHorizontalOverflow`)
  locking the modifier class + `table-layout: fixed` + the 100%-summed column
  widths, since a future column change could silently reopen the same class
  of bug. `testDataTablesCarryCardCollapseHooks` loosened from an exact
  `class="osf-table"` substring match to a whole-class-token regex so the new
  second class doesn't break it.

- TASK 2 — STAT-CARD LINKS. Each dashboard stat card's outer element changed
  from a non-interactive `<article>` to a whole-card `<a href="...">`
  (`templates/admin/dashboard.php`) — the entire card, not just the numeral
  or label, is now the click target. Destinations: Active forms ->
  `/admin/forms`; Submissions today -> `/admin/submissions`; Failed
  (retrying) -> `/admin/submissions?status=failed`; Dead (gave up) ->
  `/admin/submissions?status=dead`. The two filtered links reuse
  `SubmissionsController`'s existing `status=` query parameter — read from
  its `cleanStatus()`/`STATUSES` handling rather than invented. CSS
  (`.osf-stat`): reset the anchor's default colour/underline
  (`color: inherit; text-decoration: none;`), added `.osf-stat:hover` (a
  `filter: brightness(1.08)` affordance, tokens-only) and
  `.osf-stat:focus-visible` (`outline: 2px solid var(--osf-focus-ring)`).
  CAUGHT IN VERIFICATION: the base stylesheet's `a:hover { text-decoration:
  underline; }` (specificity 0,1,1) outranks a bare `.osf-stat { text-
  decoration: none; }` (0,1,0) on hover, so the reset was silently losing on
  :hover — screenshotted and caught before commit; fixed by declaring
  `text-decoration: none` directly inside `.osf-stat:hover` (0,2,0, wins).
  Visually verified in both rest/hover/keyboard-focus states via Playwright
  screenshots. Tests updated: `AdminUiTest`'s three stat-card assertions
  (`<article ...>` -> `<a href="..." ...>` with the exact destination);
  `DesignSystemTest` gained `testDashboardStatCardsAreLinksToTheirDestinations`
  locking the four hrefs + the hover/focus-ring/text-decoration rules.

- TASK 3 — STAT-CARD LEFT-EDGE BRIGHTNESS (architect-directed). The three
  tone rules (`.osf-stat--info/--success/--danger`) kept their `background`
  on the `-subtle` token family unchanged, but `border-left` now references
  the FULL-STRENGTH token (`--osf-info`/`--osf-success`/`--osf-danger`)
  instead of `-subtle` — same 3px width, brighter colour, in both themes
  (themes differ only via the token values in `tokens.css`, untouched).
  Numerals remain uncoloured. `DesignSystemTest::testDashboardStatCardsUseSubtleTonesOnly`
  replaced with `testDashboardStatCardsUseSubtleBackgroundAndFullStrengthEdge`,
  which now asserts the split explicitly (subtle background + full-strength
  edge + exact-token match so the old `-subtle` edge value can't silently
  regress back in) instead of asserting both properties on the same token.

- Tests: full PHPUnit suite green — 483 tests, 3192 assertions (was 481; +2
  new: 1 forms-table fixed-layout lock, 1 stat-card-links lock; 2 existing
  tests rewritten in place for the border/link changes, none removed).
  `DesignSystemTest`'s hardcoded-colour scan stayed green throughout (only
  `--osf-*` tokens used). Manually verified in a real running instance
  (`composer serve` + headless Chromium via Playwright, dev-only, not
  committed): forms-table zero-overflow with a disabled row, stat cards
  navigate to their destinations, hover/focus states screenshotted.
- Docs: CONTEXT.md overwritten; this HISTORY entry appended. QUESTIONS.md
  unchanged — no architecture/security/scope blocker arose.
- Deviations from prompt: none.

## 2026-09-08 — Form & submission deletion (feature/form-submission-deletion)
- Branch: feature/form-submission-deletion (off latest main). No new Composer
  deps (task authorised none).
- Repositories (prepared statements, portable sqlite+mysql, return row counts):
  `SubmissionRepository::deleteById`, `deleteAllForForm(formId)`,
  `deleteAll(?status)` (null = every submission; a status = only that status);
  `FormRepository::deleteForm(id)` (row only — the controller/CLI orchestrate
  the cascade so counts are reportable).
- Form deletion (web): forms list gains a danger `.osf-btn-sm` Delete link
  (outside the equal-width Edit/Disable group, same height). GET
  `/admin/forms/{id}/delete` renders `form_delete_confirm` stating the form
  name, key and the EXACT submission count that will be destroyed (0 phrased
  "its 0 stored submissions"). POST (CSRF) cascades submissions-first-then-form,
  flashes both counts, redirects to the list. Active AND disabled forms are
  deletable — confirmation is the only gate.
- Submission deletion (web): submissions table gains a per-row danger
  `.osf-btn-sm` Delete (same tier as Retry) and a danger "Delete all" control
  in the toolbar that respects the CURRENT STATUS filter ("Delete all <status>
  submissions (N)" / "Delete all submissions (N)"), disabled at zero count (no
  dead-end confirm). GET confirm pages (`submission_delete_confirm`,
  `submissions_delete_all_confirm`) state the scope/count; POSTs (CSRF) delete
  and redirect preserving the filter. Delete-all is status-scoped only (never
  the form filter), matching the `deleteAll(?status)` contract.
- Routes: literal `/admin/submissions/delete-all` registered before the
  `/{id}` routes so it is never parsed as an id.
- Embed: a deleted form's key dies naturally — `findByKey` returns null →
  existing `unknown_form` 403 on the submit endpoint (regression test added).
- CLI: `bin/osf form:delete ID` (cascade, prints form + submission count, no
  prompt — shell access is the higher privilege, matching admin:delete) and
  `bin/osf submissions:purge [--status=STATUS] [--form=ID]` (prints the count;
  --status and --form cannot be combined — see QUESTIONS.md). Both refuse
  unknown/non-numeric IDs with a clear message and nonzero exit. Usage updated.
- Tests: repository deletion + cascade counts (SubmissionRepositoryTest,
  FormRepositoryTest); HTTP flows incl. confirm-page counts, CSRF rejection,
  cascade, filter preservation, delete-all scope/disabled-state, field-wrapper
  audit on the new confirm pages (DeletionHttpTest); deleted-form-key
  regression (SubmitEndpointTest); CLI incl. unknown-ID refusal (CliDeleteTest);
  danger-tone design-system check (DesignSystemTest). Full suite green
  (518 tests, 3354 assertions).
- Out of scope (untouched): admin account deletion, retention-purge,
  soft-delete/undo, audit logging, the embed, the pipeline, tokens.css.

## 2026-09-09 — Increment 9: synthetic monitoring + alerting
- Branch: feature/synthetic-monitoring (off main).
- Goal: the operator must learn of breakage before clients do. Scheduled
  fake-but-real submissions exercise the FULL public pipeline end to end
  (token fetch → min-time wait → POST → store → SMTP delivery to the form's
  real recipient), plus state-transition alerting.
- Migration 010 (`010_synthetic_monitoring.sql`, portable): adds
  `submissions.is_synthetic` (INTEGER NOT NULL DEFAULT 0) and the
  `monitor_checks` table (id, form_id, checked_at, ok, detail) + an index.
  Updated the three tests that pin the applied-versions list (now [1..10]) and
  the dashboard stale-schema fixture (now migrates to v9 so exactly one — 010 —
  is pending).
- Pipeline marking: new reserved field `_osf_monitor` (SubmitContext constant +
  `monitorSecret` property; FieldHygieneStage populates it, still stripped from
  stored content). `StoreStage` gains a `$monitorSecret` ctor arg and marks the
  stored row synthetic ONLY when a non-empty configured `MONITOR_SECRET` matches
  the marker in constant time (`hash_equals`). Marking happens AT the store, so
  a filled honeypot / bad token still discards even with the right secret — the
  reserved field never bypasses a stage. `SubmitPipeline::create` passes
  `$config->monitorSecret()`; the 11-stage order is unchanged (order test green).
- SubmissionRepository: `recordSubmission` gains `bool $isSynthetic`;
  dashboard stats (`countSince`, `countByStatus`, `recentByStatuses`) and the
  default list (`listPage`/`countFiltered` via `filter()`) now exclude
  `is_synthetic = 1`; a `$syntheticOnly` flag inverts the list filter for the
  admin "synthetic" view. New `purgeSyntheticOlderThan`, `newestSyntheticForForm`,
  `maxSyntheticId`.
- Config: seven `MONITOR_*` defaults + typed accessors (secret, retention days,
  canary form id, form interval hours, send-timeout seconds, alert email, base
  URL; base URL defaults to http://localhost:8080 for dev).
- Monitor module (`src/Monitor/`): `HttpClient` interface + `CurlHttpClient`
  (curl, no new dep) + `HttpResponse`/`HttpTransportException`; `Sleeper` +
  `RealSleeper` (min-time wait & delivery poll seam); `MonitorRepository`
  (record/latest/last-result/failing-forms — the ONLY monitor state);
  `MonitorSchedule` (pure due/stagger planner — canary every run, others ≤ once
  per interval, never-checked introduced one per run); `MonitorService` (secret
  ensure+write-back, purge, schedule, per-form check token→min-time→POST→poll,
  ok↔fail alert/recovery transitions, run/status).
- Alerting: one email on each ok→fail (or first-ever fail) and fail→ok
  transition via the existing MailerInterface, to `MONITOR_ALERT_EMAIL` or the
  first admin; no repeat while a form stays failed (state from monitor_checks).
  If a needed alert can't send, `run()` reports it and `monitor:run` exits
  nonzero (cron backstop) — otherwise it always exits 0 when checks ran.
- Dashboard: red banner (stale-schema pattern) naming the form(s) whose LATEST
  check failed, cleared by a later passing check; the monitor query is skipped
  while migrations are pending (its table may not exist yet on a stale schema),
  and — new — the dashboard now defaults its submission stats to zero when the
  schema is behind so it always renders the migrate banner.
- Submissions screen: a "synthetic (monitor)" filter option lists probes only;
  "Delete all" is disabled in that view (probes auto-purge). Filter is preserved
  across retry/delete redirects.
- CLI: `bin/osf monitor:run` (single cron entry point) and `monitor:status`
  wired with a `buildMonitorService` assembler; usage text updated with a
  suggested hourly cPanel cron line beside the mail:retry guidance. README gains
  a "Synthetic monitoring" section.
- Tests (+30, 548 total / 3462 assertions, all green): marking (right secret
  marks, wrong/absent/empty-config doesn't, honeypot still discards) via the
  real app; stats/list exclusion + purge + helpers (repository); pure
  due/stagger planner; end-to-end MonitorService against an in-process app
  (`InProcessHttpClient`) with `FakeMailer`/`FixedClock`/`FakeSleeper` — pass
  path delivers to the real recipient with the marker, failing delivery alerts
  once, no-repeat-then-recovery, alert-send-failure reported, unreachable
  endpoint = failed check that alerts, purge, secret write-back, status; dashboard
  banner (present/absent/cleared); synthetic filter view (HTTP); CLI monitor:run
  /monitor:status/usage (shelled out, no live server). Network + sleep bound
  behind interfaces so the suite needs no server and never sleeps.
- Deviations / decisions logged to QUESTIONS.md: (1) unreachable-endpoint
  transport errors are treated as failed checks (alert), nonzero exit reserved
  for "cannot alert"; (2) synthetics share the server IP against the per-IP
  rate limit — staggering keeps normal runs safe, documented not special-cased;
  (3) the delivered probe's marker is in the body (subject derives from the form
  name), while the alert emails carry it in the subject.
- Out of scope (untouched): webhooks/external ping services, admin UI for
  monitor config, embed/tokens.css, the frozen JSON contract, the stage order.

## 2026-09-16 — Hardening sweep (feature/hardening-sweep)
- Branch: feature/hardening-sweep (off latest main). Final pre-deployment
  defence-in-depth pass; production instance will share a cPanel unix user with
  unrelated client WordPress sites. No new Composer deps (none authorised).
- **T1 Installer session destruction.** `InstallController::finish()` now calls
  `$session->destroy()` before setting the one-time done flag, so a pre-install
  session (id + data) — a stray admin login, CSRF token, or installer working
  state — can never cross into the installed app. Verified real NativeSession
  destroy→write starts a fresh session (session_status NONE after destroy).
  Test: InstallerHttpTest::testCommitDestroysAnyPreInstallSession.
- **T2 `bin/osf admin:reset-2fa ID`.** Clears TOTP secret + recovery codes and
  unenrols 2FA via `AdminRepository::disableTotp` (no password prompt, refuses
  unknown ID); usage + notes updated, cross-referenced with the lockout runbook.
  Tests in CliAdminTest incl. old recovery codes stop working after reset.
- **T3 Production error pages + favicon.** New `src/Http/ErrorHandler.php`
  registered via `ErrorMiddleware::setDefaultErrorHandler`. 404/500 in production
  render with NO trace/class/path: frozen JSON contract for `/v1` + non-HTML,
  minimal design-system HTML (tokens.css + admin.css, new `.osf-error` block) for
  browser/admin/installer; dev stays verbose. `/favicon.ico` → 204. Tests:
  ErrorPageTest (unit + through-the-app 404/500 for JSON/admin/installer, dev
  verbose, favicon) asserting no `Slim\`, `Trace`, `.php`, class/path markers leak.
- **T4 TOTP replay prevention.** Migration 011 adds `admins.totp_last_timestep`.
  `Totp::matchedCounter()` returns the matched timestep; `AuthService::acceptTotpCode`
  is the single acceptance point (login step-up + AdminController re-auth +
  enrolment all route through it / record the timestep) and accepts only a
  strictly-later timestep, then advances the shared per-admin marker. `disableTotp`
  clears the marker. Tests: AuthServiceTest (replay refused, single-use per
  timestep), AccountAdminsHttpTest (disable refuses the just-used login code).
  Existing TOTP HTTP tests updated to advance the FixedClock a period between
  login and re-auth (reusing a code is now correctly refused).
- **T5 No-auto-migration doctrine verified + locked.** Reality already matched
  ("web never migrates → banner; CLI auto-migrates at boot; installer migrates").
  New AutoMigrationDoctrineTest proves a stale DB (v10) still serves the dashboard
  with the banner and unchanged schema on web requests, and that a plain CLI
  command auto-migrates the DB to current at boot. No code change needed.
- **T6 Rate-limit tuning config-driven.** Submit limits already `RATE_*`; added
  `RATE_LOGIN_PER_IP/PER_EMAIL/WINDOW_SECONDS`, `RATE_TOTP_PER_ADMIN/PER_IP`
  (defaults reproduce the previously hard-coded AuthService values, clamped ≥1),
  wired in AppFactory. Documented in README Configuration reference. Tests:
  ConfigTest (defaults/overrides/clamp), AdminHttpTest (per-IP override takes
  effect end to end).
- **T7 Security headers audit.** Referrer-Policy changed no-referrer →
  strict-origin-when-cross-origin on admin/installer; new app-wide
  `BaselineHeadersMiddleware` adds X-Content-Type-Options nosniff to EVERY
  response (public JSON API included, which stays CSP/framing-free). Full set
  locked in AdminHttpTest + InstallerHttpTest; public nosniff-only in AdminUiTest.
  No HSTS (README TLS note explains why).
- **T8 Trusted-proxy ruling.** New `src/Http/ClientIpResolver.php` + `TRUSTED_PROXIES`
  (CSV IPs/CIDRs, IPv4+IPv6, default empty). Client IP = REMOTE_ADDR, XFF ignored
  unless the direct peer is trusted, then the rightmost non-trusted XFF entry wins.
  Wired into SubmitContext (feeds rate limiter + stored remote_ip) and
  AdminController login/2FA IPs. Tests: ClientIpResolverTest (default ignores XFF,
  opted-in derives, spoof-from-untrusted never wins, CIDR/IPv6/port parsing),
  SubmitEndpointTest (stored IP + rate-limit keying behind a trusted proxy).
- **T9 Runbook + docs.** README gains a "Locked out?" runbook (admin:create /
  admin:reset-2fa from the cPanel Terminal, shell-only) and a "Configuration
  reference" section documenting every RATE_* var, TRUSTED_PROXIES, and the
  TLS/no-HSTS deployment note.
- Migration count 10 → 11; version/schema tests updated. DashboardStaleSchemaTest
  fixture bumped to migrate to v10 (011 the pending one).
- Test results: **OK — 589 tests, 3659 assertions, all green** (up from 548).
- Deviations from prompt: none. No unauthorised Composer deps. QUESTIONS.md:
  three non-blocking notes appended (shared TOTP replay counter UX; no admin:list
  companion for reset-2fa; doctrine already matched reality).

## 2026-09-20 — Onboarding v2 (feature/onboarding-v2)
- Branch: feature/onboarding-v2 (off latest main). A live cPanel deployment
  walk-through surfaced onboarding, mail-UX, docs and packaging defects; this
  sprint fixes them. Rulings prescriptive. No Composer deps (none authorised).
  Docs-site links (opensendform.com/guides/…) are the agreed permanent URLs;
  the site is not yet live.
- **T1 Installer small fixes.** Admin-step label "Your name" → "Account name".
  Installer forward buttons (admin "Continue", database "Test and continue")
  wrapped in `.osf-actions.osf-step-actions` (new CSS: `margin-top:
  var(--osf-space-5)`) for clear top spacing. Done-screen "turn on email next"
  removed; rerun paragraph reworded (locked = safe, cannot be re-run by
  visitors) with a /guides/reinstall link; optional Turnstile mention added
  (/guides/turnstile).
- **T2 Installer mail step + operations onboarding.** New skippable
  `/install/mail` step after admin creation, reusing a shared SMTP-fields
  partial (`templates/_shared/mail_fields.php`) and `MailSettingsForm`. Opens
  with cPanel guidance (a subdomain creates no mailbox → make an Email Account,
  SMTP under Connect Devices) + a one-line non-cPanel note. Save / test send /
  skip; skip leaves MAIL_ENABLED=0 and says so. Test send builds a mailer from
  the just-typed settings via a new `MailerFactory` seam (`PhpMailerFactory`
  prod; `FixedMailerFactory` in tests) — no config written, no real SMTP under
  test. `InstallerService::commit($dbConfig, $extra)` now writes the SMTP config
  and MONITOR_BASE_URL; MONITOR_BASE_URL is captured from the request scheme+host
  at completion (env still overrides at load). Done screen prints the TWO cron
  commands verbatim (php via PHP_BINARY + /usr/local/bin/php fallback note;
  bin/osf path from the app's own location) with the three-step cPanel recipe
  and one sentence per job.
- **T3 Mail page UX (/admin/mail, shared with the installer step).** Fields
  reordered to the cPanel convention (username, password, then host); encryption
  select leads its row, port second; JS auto-fills the conventional port
  (587/465/25, then editable); SSL/TLS is the fresh-setup default; password
  show/hide eye toggle (Lucide, CSP-safe admin.js); failed save clears the
  password and the copy says to re-enter it; From-address suggestion derived
  from the SMTP host domain (strips mail./smtp./mx., never overwrites input);
  MAIL_ENABLED is a switch-styled `:checked` checkbox (reuses `.osf-switch`
  visuals) with storage-only copy. FormsController now redirects a newly-created
  form to its own page anchored to the embed panel (`#embed`).
- **T4 Deliverability tab.** SPF/DKIM/DMARC checker moved off the Email page to
  its own nav tab (`/admin/deliverability`, new `DeliverabilityController` +
  template, shield-check icon). Each result names its source (live DNS lookup of
  a named record for the domain); page states the records concern the sending
  domain only — recipients are unlimited and need no DNS changes.
- **T5 CLI output UX.** monitor:run, monitor:status and mail:status gained a
  clear heading, a plain-language verdict ("All checks passed …" / "PROBLEM: …"
  / "Email sending is OFF …") and empty-state guidance ("No forms yet — create
  your first form …"), with the machine-parsable detail lines kept beneath.
- **T6 Permissions guarantee.** The build stamps a shared mode policy into the
  zip — dirs 0755, files 0644, bin/osf 0755 — via `osf_zip_dir`'s `$modeFor`
  callback (external attributes on the ZipArchive path; on-disk chmod before the
  `zip` CLI fallback). verify-release asserts those exact modes from the
  archive's own central-directory attributes (`osf_verify_modes`), so a
  permissive umask on extraction can't mask a wrong stored mode.
  `osf_release_mode` is the single source of truth. INSTALL.txt gained the
  post-extract find/chmod step with the why. Real build+verify confirmed
  end-to-end (bin/osf 755, dirs 755, files 644 in the produced zip).
- **T7 Install docs rewrite.** INSTALL.txt + README deployment section now
  prescribe the friction-free order (upload+extract FIRST, then docroot →
  extracted public/) and teach path discovery (the folder containing bin and
  public; cPanel's cron page shows where sites live) — no absolute paths.
  Cover dedicated docroot (recommended) + shared public_html; AutoSSL/cert
  verification step; upgrade path (replace all except var/, re-chmod, then
  bin/osf migrate); and the note that same-server recipients bypass DNS auth so
  a true deliverability test sends to an external mailbox.
- Tests: new DeliverabilityHttpTest, InstallerMailStepTest, ReleaseModesTest,
  FixedMailerFactory support; MailWizardHttpTest slimmed (deliverability moved),
  InstallerHttpTest extended for the mail step + reworked done screen, CLI tests
  updated for the new headings/verdicts, AdminUiTest create-redirect assertion
  updated. Test results: **OK — 600 tests, 3746 assertions, all green** (up from
  589). AppFactory::create() gained a 10th optional param (`?MailerFactory`).
- Deviations from prompt: none. Four interpretive decisions recorded in
  QUESTIONS.md (checkbox-styled MAIL_ENABLED switch; fresh-install detection via
  config-key absence; PHP_BINARY with documented fallback; which "Continue"
  button got the spacing). Out-of-scope items (Status tab, rebrand, etc.)
  untouched.

## 2026-09-20 — Chrome / rhythm / onboarding (feature/chrome-rhythm-onboarding)
Structural sprint following an operator walkthrough of onboarding-v2 that found
two structural defects (spacing composed per page, not by components; the
two-row header not a single enforced component — login had no header, one
installer screen lost row 2) plus a UX verdict that the final onboarding steps
conflated "installed" with "operational". Architect rulings were prescriptive
and operator-approved.

- **T1 One header component (`.osf-appbar`).** New `src/Admin/appbar.php`
  (`appbar()`, loaded by TemplateRenderer beside helpers/icons) renders the
  ENTIRE two-row header inside one `.osf-appbar` wrapper — row 1 the brand
  surface (product name; Docs, theme toggle, and the account menu only where a
  session exists), row 2 the tab strip — so it is structurally impossible to
  render one row without the other. Variants by parameter, not separate markup:
  `full` (admin, tabs + account menu) and `chrome-only` (login, installer,
  SubmitHtmlPage, HTML error pages — no account menu; row 2 present but empty of
  nav, keeping its shared surface + hairline via a new `.osf-tabnav-inner:empty
  { min-height }`). The login "chrome-free" styling was REVERSED. Every layout
  now renders its chrome through this one function: admin/layout, install/layout,
  ErrorHandler and SubmitHtmlPage (the last two converted from bespoke inline
  markup to the design system + appbar). `templates/admin/_nav.php` removed.
  Browser titles are all `osf - {page name}` (layouts prefix `osf - `; login
  title trimmed to "Sign in"; installer/error/submit set their own). New
  AppbarTest walks admin routes + login + HTML error/submit asserting exactly
  one `.osf-appbar` with both rows and the title; InstallerHttpTest gained the
  same walk over every installer step; DesignSystemTest header/account tests
  re-pointed at the component source.
- **T2 Component-owned vertical rhythm.** admin.css block components now own
  their vertical margins from the `--osf-space` scale: `.osf-actions` carries a
  standard top margin (space-5) so no page hand-adds one (table-cell + toolbar
  action groups pinned to `margin-top: 0`), and `.osf-table-wrap` owns its
  trailing gap. The `.osf-step-actions` one-off margin was stripped — it now only
  lays the stepper row out (`justify-content: flex-end`; a `.osf-step-skip`
  child gets `margin-right: auto` so the secondary/skip sits left and the primary
  right, a lone primary still right). Guard test (DesignSystemTest) forbids any
  inline `style=` block-spacing (margin/padding/gap) in `templates/**` and
  asserts admin.css owns the component margins. New non-CI
  `tests/browser/rhythm-check.mjs` samples computed action-row `margin-top` in
  real Firefox — verified 24px on the installer step row and an admin action row
  in both themes.
- **T3 Installer as an 8-step onboarding stepper.** Welcome → Requirements →
  Database → Admin account → Email sending → Scheduled tasks → Bot protection →
  Finish. Welcome (intro only) and Requirements (the hosting-check table, moved
  off the old combined welcome) are now distinct steps. Each step shares the
  shell: chrome-only appbar with the step name in row 2, a shared `_progress.php`
  "Step N of 7" indicator, and one action row. The count is the SEVEN
  configurable steps; Finish is the terminal page, outside the count. NEW
  Scheduled tasks step: plain-language purpose of both cron jobs, the two
  commands verbatim with runtime-derived absolute paths (new shared
  `Install\CronCommands`), the cPanel recipe, and a recorded choice ("I've set
  these up" / "I'll do this later") — no verification pretence. NEW Bot
  protection step: a Turnstile signpost only (guide link + skip; commit posts
  from here). Finish REPLACED Done as a status CHECKLIST (App installed / Email /
  Scheduled tasks / Bot protection) built from what was PERSISTED at commit,
  keeping the reinstall note and one "Go to your dashboard". New `CRON_SETUP`
  config key ('' | done | later) + `Config::cronSetup()`; the cron block is
  findable post-install in the admin Email tab (`/admin/mail#cron`) with a
  `POST /admin/mail/cron-done` mark-set-up control; a dashboard reminder banner
  shows while the choice is `later` and no monitor run has been observed
  (new `MonitorRepository::hasAnyCheck()`), self-clearing on either signal. The
  review-screen `finish.php` template was removed (commit stayed at
  `POST /install/finish`, driven by the bot-protection step; there is no
  `GET /install/finish`).
- **T4 Small admin items.** Account `<details>` menu gained an external
  "Reinstall app" link (→ /guides/reinstall, new-tab + noopener, styled like
  Docs), landed with the appbar. New `bin/osf admin:list` — id, name, email,
  active state, 2FA state; oldest first; metadata only — the companion to
  admin:reset-2fa/admin:delete which take a raw id; usage text + notes updated.
- Icons: added `rotate-ccw`, `clock`, `shield` to the vendored Lucide subset.
- Tests: new AppbarTest, DashboardCronBannerTest, rhythm-check.mjs; extended
  InstallerHttpTest (8-step walk, cron-confirm variant, appbar/title walk),
  InstallerMailStepTest + WelcomeTemplateTest (now RequirementsTemplateTest in
  spirit — renders the requirements step), MailWizardHttpTest (cron block +
  markCronDone), CliAdminTest (admin:list), DesignSystemTest (rhythm guard,
  appbar source, reinstall link, install table → requirements). Header
  surface-check retuned: the six-tab strip now reaches ~60% width, so its
  empty-surface samples moved past the strip. Test results: **OK — 614 tests,
  3969 assertions, all green** (up from 600). Both non-CI Firefox checks pass in
  both themes.
- Deviations from prompt: none. Three interpretive decisions recorded in
  QUESTIONS.md (chrome-only appbar keeps Docs + theme toggle on no-session pages;
  "Step N of 7" counts the seven configurable steps with Finish terminal outside
  it; the cron reminder self-clears on monitor_checks evidence). Out-of-scope
  items (Status tab, rebrand, embed/osf.js, frozen JSON contract, tokens.css
  VALUES) untouched.

## 2026-10-15 — Fix: quiet cron mode + monitor:run cost (fix/cron-noise-and-monitor-cost)
- Branch: fix/cron-noise-and-monitor-cost (off main). Trigger: a week of
  live cPanel soak flooded the operator with cron mail (cPanel mails ALL
  cron stdout and our CLI printed a headed summary every run) and raised
  host resource-overuse warnings (the hourly monitor was an expensive,
  long-lived PHP process). The operator deleted the cron jobs; this sprint
  fixes the causes so they can be re-enabled.
- **T1 Quiet cron mode.** `bin/osf mail:retry` and `monitor:run` now accept
  `--quiet`: no stdout when the run is unremarkable, full existing output
  only when something needs a human. mail:retry speaks when it attempted
  anything (`attempted > 0`); monitor:run speaks when any check failed, any
  alert was sent, or an alert could not be sent. Exit codes unchanged; the
  nonzero "could not alert" line still goes to stderr regardless of --quiet.
  `Install\CronCommands::monitorCommand()/retryCommand()` (the single source
  for the installer step AND the admin Email `#cron` block) now bake in
  `--quiet`; README, INSTALL.txt and both template blocks gained a sentence
  on cPanel's mail-on-output behaviour ("output now means attention needed").
- **T2 monitor:run cost.** (a) `MONITOR_SEND_TIMEOUT_SECONDS` default 30→10;
  the delivery poll now does an immediate read then a few short re-checks at
  an interval derived from the timeout (`timeout / 5`, min 1s) instead of
  thirty 1s polls — delivery is synchronous so the immediate read nearly
  always sees 'sent'; a row still 'received' at timeout is an honest failure.
  (b) The pre-POST min-time wait is `MIN_SUBMIT_SECONDS + 1` (named
  `MIN_SUBMIT_MARGIN_SECONDS`), derived from config, never a fixed worst case.
  (c) New `MONITOR_TIME_BUDGET_SECONDS` (default 45): the canary always runs
  first, then the run stops STARTING new form checks once the budget is spent
  and defers the rest to the next run (deferral is not a failure; reflected in
  the summary + output). (d) Non-quiet output ends with a one-line `runtime:`
  summary (elapsed seconds, checks run/deferred, budget).
- **T3 Cadence surfacing.** README, INSTALL.txt and the installer Scheduled
  tasks step note that hourly is the recommended default and lower-powered
  hosts can run monitor:run less often (the cron schedule is the knob;
  `MONITOR_FORM_INTERVAL_HOURS` already spaces non-canary checks). No new
  config for cadence.
- **T4 Docs.** README gained a "Troubleshooting" section with "Too many emails
  from cron?" (--quiet explanation) and "Host resource warnings?" (what
  monitor:run costs, the time budget, cadence advice) entries.
- Tests: MonitorServiceTest +5 (immediate-sent short-circuits the poll;
  min-time wait derives from MIN_SUBMIT_SECONDS; row-still-received-at-timeout
  fails with the derived poll cadence; time budget defers after the canary;
  generous budget checks every form with no deferral). CliMonitorTest +3
  (quiet no-forms prints nothing, unknown-option rejected, non-quiet prints
  runtime). New CliMailRetryTest +4 (quiet silent when nothing due, quiet
  prints when it attempted, non-quiet always prints, unknown-option rejected).
  InstallerHttpTest + MailWizardHttpTest tightened to assert the emitted cron
  commands include `--quiet`. Test results: **OK — 626 tests, 4011 assertions,
  all green** (up from 614).
- Deviations from prompt: none. Three non-blocking interpretive decisions
  recorded in QUESTIONS.md (secret-generation is silent under --quiet per the
  prescriptive noteworthy list; the derived poll interval = timeout/5;
  monitor:status is unchanged — deferral surfaces in the run summary, and a
  deferred form simply reads "due now" until the next run picks it up).
  Out-of-scope items (alert state machine, the pipeline, embed, Status tab,
  rebrand, tokens.css, frozen contract) untouched.

## 2026-10-18 — Status tab + rebrand (feature/status-tab-and-rebrand)
- Branch: feature/status-tab-and-rebrand (off main). The final build sprint
  before v0.2.0: the Status tab, the openSendForm/osf-php rebrand, and four
  operator-verification defects. Authorised Composer deps: none (none added).
- **Status tab (task 1).** New rightmost nav tab "Status" (Lucide `activity`
  icon) at `/admin/status` → `Admin\StatusController`. Logic lives in a testable
  `Admin\StatusReport`:
  - Environment: re-probes live every view (no caching) via the installer's
    `Install\Requirements` + `SystemProbe` (PHP vs required, extensions, var/
    writability) plus an added live DB-reachability row, rendered with the same
    pass/warn/fail badges (fail = red).
  - Security: the viewing admin's 2FA state (red `osf-flash--error` + setup link
    when off) and a world-writable app-directory probe (0002 bit; red when found).
  - Mail: configured yes/no + sending on/off, then the FULL deliverability
    readout rendered from the shared partial (see below) — not forked.
  - Operations: app version, schema version (max applied), pending migrations,
    monitor last-run + result from `monitor_checks` with a red "has not run
    recently" state when the newest check is older than 2× the hourly cadence
    (`MonitorRepository::latest()` added), and CRON_SETUP state.
  - Tests: `StatusHttpTest` (rows render, red failure states, 2FA on/off,
    world-writable red, stale/fresh monitor, shared-deliverability + single
    markup source) and `StatusReportTest` (stale-cron + world-writable logic).
- **Rebrand (task 2).** Display name → "openSendForm" everywhere user-facing
  (appbar brand, installer/admin copy, From-name default, monitor marker +
  alerts, test-email subjects, CLI banner/usage/version, curl remedy, generated
  config header). Page titles stay `osf - {page}`. README rewritten up front as
  a PHP form-to-email app for shared hosting, short-form `osf-php` introduced.
  Release folder → `osf-php/`, zip → `osf-php-vX.Y.Z.zip` (build/verify/CI/
  INSTALL.txt/README/cron examples). composer name → `opensendform/osf-php`;
  package.json description aligned. `Version` 0.1.0 → 0.2.0. PHP namespace
  `OpenSendForm`, all code identifiers, the embed osf.js and source/asset header
  comments are EXEMPT and unchanged; state files kept as records.
- **Switch rhythm (task 3).** `.osf-switch-field` had `margin:0` and collided
  with adjacent copy; it now owns component-level bottom rhythm (like
  `.osf-field`), collapsing at `:last-child`. Mail + admins switches verified.
- **Optional SMTP auth (task 4).** Username/password are optional (anonymous
  relays / Mailpit): empty username = no auth (already honoured by
  `PhpMailerMailer`; now covered by `PhpMailerMailerAuthTest` via a new
  `configure()` seam). Admin page + installer step reject a password with no
  username in clear language and save fine with empty auth; From stays required.
- **Mail conveniences (task 5).** Deliverability skips placeholder/reserved From
  domains (localhost, example.*, .test/.invalid/.local/…), stating plainly that
  checks apply to real domains; the DMARC rua now references the From domain's
  own postmaster, not a borrowed/fabricated mailbox. A dev-only "Fill with local
  test settings (Mailpit)" link (+ a ? help link) was added to the shared
  mail-fields partial, driven by admin.js, hidden in production — shown on both
  the admin page and the installer step; both visibility states tested.
- **Deliverability sharing.** The results readout was extracted to
  `templates/admin/_deliverability.php`; the Deliverability tab and the Status
  page both require it (one markup source, asserted by a test).
- **Test results:** full suite **OK — 666 tests, 4124 assertions** (from 626).
- **Release proof:** `php bin/build-release.php` then `php bin/verify-release.php`
  against committed HEAD both pass — builds `dist/osf-php-v0.2.0.zip` (single
  top-level `osf-php/` folder) and verifies all release checks.
- **Deviations / notes:** package.json `name` left as `opensendform-dev-tools`
  (the task said it was "already osf-scoped" — it was not; description aligned,
  name left per the literal instruction) — logged in QUESTIONS.md. osf.js and
  source/asset header comments deliberately out of scope.

## 2026-10-18 — Installer polish r2 (10 operator-reported items)
- Branch: fix/installer-polish-r2 (off latest main).
- **No em dashes (task 1, new standing rule).** Added to CLAUDE.md: user-facing
  copy never uses "—", a plain hyphen "-" instead (source comments/docblocks
  exempt). Swept every user-facing string found: all `templates/` output text,
  `bin/osf` CLI stdout/stderr + help text, the installer/admin mail-controller
  error message, `DeliverabilityChecker`/`MailSettingsForm`/`Requirements`/
  `InstallerService`/`SubmitHtmlPage` strings, and README.md. Added
  `tests/NoEmDashTest.php`: tokenizes each PHP file (so comments are correctly
  excluded) and asserts no "—"/`&mdash;` survives in templates, the key
  src/CLI sources, or README.md.
- **Copy changes (task 2).** Welcome heading → "Setup"; MySQL radio label
  dropped its trailing explainer → "MySQL database"; Finish-page reinstall
  note reworded per the exact text supplied (dropped "and that's safe" /
  "or take over your site").
- **Stepper skip standardisation (task 3).** Email sending and Scheduled tasks
  steps gained a single top-of-content, right-aligned "Skip" control (a
  `.osf-link-button` wired to the step's real `<form>` via the HTML `form=`
  attribute, so it works with JS off) and lost their old bottom-row skip
  button. Bot protection (last step) is the named exception: its skip stays
  in the bottom action row, relabelled "Skip and complete", beside "Finish
  setup". New `.osf-step-skip-top` CSS component.
- **Mailpit prefill polish (task 4).** The prefill affordance is now a real
  `<button>` ("Use test settings", secondary/small) instead of a link; the "?"
  help link renders inside a CSS-drawn circle (`.osf-help-link`); the prefill
  (admin.js `initMailpitPrefill`) now also sets `mail_from_name` so every
  required field is filled and the form saves with no further input — locked
  by a new `MailWizardHttpTest` assertion against the admin.js source.
- **Appbar row-1 order + installer chrome (task 5).** Row 1 action-group order
  is now account menu (innermost) → Docs → theme toggle (far right), was
  Docs → toggle → account. The installer's chrome-only appbar already shared
  the same component so Docs + the theme toggle were already present on every
  step; `AppbarTest`/`InstallerHttpTest` gained explicit order/presence
  assertions.
- **Content-width drift (task 6) — root cause: the vertical scrollbar.** A
  page tall enough to scroll (Email, Admins, Status) narrows the viewport by
  the scrollbar's width versus a short page (Dashboard), so the same
  `.container` rule resolved to a different pixel width purely as a function
  of page height. Fixed with one rule, `scrollbar-gutter: stable` on `html`
  (admin.css), reserving the gutter unconditionally. Locked by a new
  PHPUnit rule-presence test and a new non-CI Playwright script
  `tests/browser/content-width-check.mjs` (asserts equal `main.container`
  width across Dashboard/Email/Admins/Status, both themes — passes). See
  QUESTIONS.md for a caveat on verifying the actual pixel drift in this
  container's headless Firefox.
- **Mail-page switch (task 7) — root cause: a CSS specificity gap.** The
  browser-default `input[type="checkbox"], input[type="radio"] { width: auto
  }` rule (an attribute selector) is MORE specific than the bare `.osf-switch`
  class, so it won the width cascade on the checkbox-markup switch (the mail
  "send emails" toggle) and collapsed it to native size, while the
  `<button class="osf-switch">` instances (admins page) were unaffected
  because that rule never matches a `<button>`. Fixed by repeating
  `width`/`height` on the highest-specificity selector for the checkbox,
  `input[type="checkbox"].osf-switch`. Locked by two new DesignSystemTest
  assertions (shared markup pattern + matching declared size).
- **Reinstall link relocation (task 8).** Removed from the account-menu
  dropdown (`src/Admin/appbar.php`); added as a plain "Instructions to
  reinstall app" line beneath the dashboard's two-factor-setup line, linking
  to the same guide URL. `DesignSystemTest`/`AdminUiTest` updated.
- **Test results:** full suite **OK — 676 tests, 4250 assertions** (from 666).
- **Deviations / notes:** none blocking; three interpretive judgment calls
  (help-glyph rendering, top-skip button style, content-width fix verification
  caveat) logged in QUESTIONS.md.

## 2026-10-18 — Dark-canary monitoring redesign + DMARC fallback + skip button (fix/dark-canary-dmarc-skip)
- Branch: fix/dark-canary-dmarc-skip (off main).
- **Core doctrine change (architect-ratified): a HEALTHY system sends ZERO
  email, to anyone, ever.** Every unsolicited message from openSendForm now
  means "act now".
- **Task 1 - dark-canary monitoring redesign.**
  - ABOLISHED per-form scheduled delivery checks. `MonitorSchedule` and its test
    deleted; `MONITOR_FORM_INTERVAL_HOURS` and `MONITOR_TIME_BUDGET_SECONDS`
    (plus their Config getters, the stagger/defer logic, and the `deferred`/
    `checks_ran`/`failures` run-summary fields) retired. Migration history kept
    intact: `monitor_checks` stays.
  - **Chosen dark-canary mechanism (stated per ruling):** the hourly canary
    still runs ONE real submission through the FULL public pipeline (token ->
    min-time -> POST -> store -> SMTP) against one active form, but
    `DeliveryService` addresses a synthetic submission to the service's own
    `MAIL_FROM_ADDRESS` instead of the form's recipient. The SMTP transaction
    genuinely executes (the proof the pipeline works - nothing in the mail layer
    is faked); the self-addressed message lands in the service mailbox and
    reaches no human. The synthetic row is purged as before. Canary ok<->fail
    single-alert machinery unchanged.
  - **Passive per-form observation** replaces active per-form checks: each run
    reads every active form's last REAL (non-synthetic) delivery outcome
    (`SubmissionRepository::latestRealDeliveryOutcomeForForm`) and, on a
    transition, alerts once - first entry into `failed`, once on `dead`, and a
    recovery notice when a later delivery succeeds. State lives in
    `monitor_checks` under a new `kind` column (migration 012: `canary` vs
    `form`), detail carrying the passive state word. No synthetic noise.
  - `MonitorRepository` is now kind-aware (`record`/`latest`/`latestForForm`/
    `lastResultForForm` take a kind; added `lastPassiveState`); `failingForms`
    now reflects passive `form` state (so the dashboard banner tracks real
    delivery, not the canary, whose failure is alerted + shown on Status).
  - Status tab + `monitor:status` reworked: canary last run/result + per-form
    last real delivery outcome; no "next due". `StatusReport` gained a per-form
    delivery-outcome section (now injects Form/Submission repositories).
  - Alerts extended with an `UNDELIVERABLE` (dead) variant beside FAILURE/
    RECOVERED; `MONITOR_ALERT_EMAIL` remains the ONLY monitor-origin email.
  - Docs: README monitoring section rewritten (zero-noise, dark canary, passive
    observation), troubleshooting updated; installer Scheduled-tasks step copy,
    admin Email-tab cron copy and the shipped INSTALL.txt aligned.
- **Task 2 - DMARC organizational-domain fallback (RFC 7489).** When
  `_dmarc.<from-domain>` has no record, the checker now also looks up
  `_dmarc.<organizational domain>` and reports the record as present, labelling
  the name it was found on (new `note` field, rendered in the shared partial).
  Pragmatic v1 heuristic (NO vendored PSL): last two labels, or three under a
  known two-part suffix (co.uk, com.au, ...); limits noted in a code comment.
  New `DeliverabilityChecker::organizationalDomain()`.
- **Task 3 - stepper skip button.** The top-right installer "Skip" on the
  Email-sending and Scheduled-tasks steps is now a real secondary button (same
  component as Continue, primary stays accent-filled) instead of a text link;
  placement and the Bot-protection "Skip and complete" bottom-row exception
  unchanged. CSS `.osf-step-skip-top button` margin reset.
- **Tests:** rewrote `MonitorServiceTest` for the new model (dark canary never
  emails a form recipient; SMTP still genuinely exercised; passive failed/dead/
  recovery transitions; synthetic rows ignored by passive; purge; status).
  Added DMARC fallback + org-domain heuristic tests; a skip-button style lock;
  a migration-012 column test. Updated migration-count expectations
  (SchemaMigrationsTest, MigrationRunnerTest, AutoMigrationDoctrineTest,
  DashboardStaleSchemaTest) and the dashboard banner test (passive kind).
- **Test results:** full PHPUnit suite green - 689 tests, 4286 assertions.
- **Deviations / notes:** retired two `MONITOR_*` config keys and deleted
  `MonitorSchedule` (in scope: the redesign abolishes scheduling). Dark-canary
  mechanism and the DMARC heuristic limits logged in QUESTIONS.md.

## 2026-10-20 — Version bump to 0.2.1 (housekeeping)
- Branch: fix/version-bump-0-2-1 (off main).
- The dark-canary release shipped with git tag `v0.2.1` but `src/Version.php`
  was left at `0.2.0`. `Version::STRING` set to `'0.2.1'`; `VersionTest`'s
  exact-version assertion updated to match.
- Verified the release pipeline reads the bumped constant: rebuilt and
  verified the zip (`bin/build-release.php` + `bin/verify-release.php`) -
  produces and passes `osf-php-v0.2.1.zip`. Note: `build-release.php` exports
  via `git archive HEAD`, so the version commit had to land before the build
  picked it up; the first build/verify attempt against the uncommitted edit
  correctly failed with a version mismatch, confirming the check works.
- **Test results:** full PHPUnit suite green - 689 tests, 4286 assertions.
- **Deviations / notes:** none; one-item scope, no composer dependencies
  touched.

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
