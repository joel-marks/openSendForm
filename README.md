# openSendForm

[![CI](https://github.com/joel-marks/OpenSendForm/actions/workflows/ci.yml/badge.svg)](https://github.com/joel-marks/OpenSendForm/actions/workflows/ci.yml)

**openSendForm** (short name **`osf-php`**) is a free, open-source,
self-hostable **PHP form-to-email app for shared cPanel/PHP hosting**. It does
exactly one job - turn website form submissions into email - and is *not* a
general-purpose library, framework or "OSF" platform.

Install it once on any cPanel/PHP host - upload a zip, run a browser installer
- and any number of websites (static sites, WordPress, anything) embed a small
HTML snippet that posts form submissions to it. openSendForm validates each
submission, filters abuse programmatically, and relays it by authenticated
email to the site owner. No third-party form service, no subscriptions, no Node
or Docker on the server, and nothing for end clients to maintain.

The short name **`osf-php`** is used for the release zip (`osf-php-vX.Y.Z.zip`)
and the package metadata, so the project is never mistaken for an unrelated,
general-purpose "OSF".

## Stack
PHP 8.1+ · Slim 4 · SQLite (MySQL optional) · PHPMailer · optional
Cloudflare Turnstile. Server-rendered admin panel with 2FA.

## Installing

openSendForm is designed to install on ordinary shared cPanel/PHP hosting with
no command line - just a file upload and a short browser wizard. Grab the
release zip (`osf-php-vX.Y.Z.zip`) - see **Releases & upgrading** below for
where to get it and how to upgrade later.

1. **Upload and extract the zip** into a folder on your host, and point a
   domain or subdomain at that folder's `public/` directory (its document
   root). Everything the app needs is inside the zip - you never run Composer.
2. **Visit your site in a browser.** Until it's set up, every page sends you to
   the installer at `/install`.
3. **Follow the steps:**
   - *Hosting check* - the installer confirms your PHP version, required
     extensions and that its folders are writable. Anything marked
     “Action needed” must be fixed before you can continue; “Heads up” items
     are optional.
   - *Database* - choose the **built-in database (SQLite)** unless your host
     told you to use MySQL. If you pick MySQL, enter the database details from
     cPanel and the installer tests the connection for you.
   - *Administrator* - create the account you'll sign in with (a name, email
     and a password of at least 12 characters).
   - *Finish* - the installer writes its settings and locks itself so it can't
     be run again by accident.
4. **Sign in** at `/admin/login` with the account you just created.

**Email comes after first login.** A fresh install stores submissions but does
not send email yet; you enable email delivery from the admin panel once you're
signed in (see *Setting up email* below). Until then, submissions are safely
saved and can be delivered once mail is set up.

**Re-running the installer** is deliberate: delete the file
`var/install.lock` with your host's file manager, then reload `/install`.

## Releases & upgrading

### The release zip

Download releases from the project's
[GitHub releases page](https://github.com/joel-marks/openSendForm/releases).
Each release is a single file, `osf-php-vX.Y.Z.zip`. It contains
everything a shared-hosting install needs - the application code, its PHP
dependencies already bundled in `vendor/`, the database migrations, `bin/`, the
`.htaccess` files and a short `INSTALL.txt`. **You never run Composer** and there
is no build step. Unzipping gives you one folder, `osf-php/`, whose
contents you deploy.

**Releases are signed.** Next to the zip you will find `osf-php-vX.Y.Z.zip.sig`,
an ed25519 signature made by the project's release key, and `SHA256SUMS`. You
don't need either to install. To check a download, compare its checksum
(`sha256sum -c SHA256SUMS`), or verify the signature from a source checkout,
keeping the `.sig` beside the zip. That needs the PHP `sodium` extension or a
`composer install` first. The checkout must be of the same version as the zip:

```
php bin/verify-release.php osf-php-vX.Y.Z.zip --require-signature
```

The trusted public keys are in `src/Update/ReleaseKeys.php`. The zip also holds a
signed list of its own files (`MANIFEST.json` and `MANIFEST.json.sig`), which is
what the Upgrade page checks.

### Installing (cPanel walk-through)

The friction-free order is **upload and extract first, then point the document
root at the extracted `public/`** - not the other way around. You never need to
know or type an absolute path; you *discover* where things landed.

1. **Upload and extract first.** In the cPanel File Manager, upload
   `osf-php-vX.Y.Z.zip` into your hosting account and **Extract** it there.
   You get one folder, `osf-php/`, containing `bin`, `public`, `src`,
   `var` and others.
2. **Find where it landed - don't hard-code paths.** In File Manager, the
   install is simply the folder that contains both `bin` and `public`. If you're
   unsure where your host keeps sites, cPanel's own **Cron Jobs** page prints an
   example path to your home directory - that's the shape your host uses.
3. **Fix permissions.** Some hosts extract zips with loose or wrong modes. From
   inside the `osf-php/` folder (File Manager's Terminal, or SSH), run:
   ```
   find . -type d -exec chmod 755 {} \;
   find . -type f -exec chmod 644 {} \;
   chmod 755 bin/osf
   ```
   This sets the safe modes the app expects on shared hosting (directories 755,
   files 644, the `bin/osf` tool 755).
4. **Point the document root at `public/`.** Two supported layouts:
   - **Dedicated document root (recommended).** In *Domains* / *Subdomains*, set
     the site's Document Root to the `public/` directory **inside** the
     extracted `osf-php/` folder. Only `public/` is ever web-served;
     everything else stays private.
   - **Shared `public_html`.** If your host won't let you change the document
     root, move the **contents** of `osf-php/` into `public_html` so it
     holds `bin`, `public`, `src`, `var`, … The bundled `.htaccess` files then
     keep the non-public folders private on Apache hosts. Every server-side
     folder (`src/`, `templates/`, `migrations/`, `bin/`, `vendor/`, `var/`)
     ships a deny-all `.htaccess`. (Deny-all rules are Apache-specific; the
     recommended dedicated-`public/` layout does not depend on them.)
5. **Verify the certificate (HTTPS).** Before finishing setup, confirm the
   domain has a valid certificate - cPanel *SSL/TLS Status* / **AutoSSL**: run it
   and wait for the padlock. Sessions and submit tokens are safest over HTTPS.
6. **Run the installer.** Visit the site; every page redirects to `/install`
   until setup is done. Follow it (hosting check → database → administrator →
   email sending → finish), then sign in at `/admin/login`. The final screen
   gives you the two cron commands to add (monitoring and email retry) with the
   real paths already filled in.

> **Testing email delivery honestly.** A test message sent to a mailbox **on the
> same server** can bypass the SPF/DKIM/DMARC checks that real recipients apply,
> so it may look fine even when outside delivery is broken. For a true test,
> send to an **external** mailbox (e.g. a Gmail/Outlook address). See the
> *Email > Deliverability* page in the admin panel for the DNS records to publish.

### Upgrading

From version 0.4.0 on, you upgrade from the admin panel. Coming from 0.3.0 or
older? Do it once by hand (see *Upgrading by hand*); after that the page is there.

1. **Open *Status > Upgrade*,** or choose *Upgrade* in the account menu (your
   name, top right). A dot beside your name and beside *Upgrade* means that an
   update is waiting: amber for an ordinary one, red for a security update. The page first checks that your hosting is ready and tells you
   how to fix anything that isn't.
2. **Download the file the page names,** `osf-php-vX.Y.Z.zip`, with its download
   button. Do not use the "Source code" downloads on GitHub: they are not
   installable. Do not unzip the file. (Safari unzips downloads by itself: turn
   that off, or use another browser.)
3. **Upload the zip** with your current password, plus a two-factor code if you
   use one. The file is only checked at this point; nothing changes yet.
4. **Press *Upgrade now*.** You see each step as it happens. You can reload the
   page, or close it and come back later: it carries on where it stopped.

**What it does.** It accepts only a zip signed by the openSendForm release key,
with every file unchanged, that is newer than what you have. Then it:

1. pauses your forms (visitors are asked to try again in a minute),
2. copies the SQLite database to `var/backups/`,
3. moves the old files into `.osf-previous/` and the new ones into place,
4. updates the database,
5. checks that the new version works, and
6. turns your forms back on.

If putting the files in place, updating the database or the final check fails,
the old version is put back for you, and the database too if it had been changed.
The page then says which step failed.

The release zip is kept under 1.5 MB, so it fits hosts with PHP's default 2 MB upload
limit. The Upgrade page checks your host's limits against the size of the actual zip.

Checking the signature uses PHP's `sodium` extension. If your host has it turned
off, openSendForm uses a built-in fallback, so there is nothing to change.

Your settings, database and everything else in `var/` are kept. Files of yours in
`public/`, such as `.user.ini`, `.well-known/` or a site verification file, move
along, and so does the PHP version block cPanel writes in `public/.htaccess`.
Other edits to openSendForm's own files are replaced. Other folders beside
openSendForm are not touched.

**Rolling back.** Until your next upgrade, the Upgrade page has a *Roll back*
button that puts the previous version back. If the upgrade changed the database,
rolling back also restores the backup, so submissions and changes made since the
upgrade are lost; the page tells you when that applies. A copy of the database as
it was is kept in `var/backups/`.

**Backups contain your submissions,** including ones since deleted from the
admin panel. After each successful upgrade only the 3 most recent database copies
in `var/backups/` are kept (the ones a rollback leaves count too) and older ones
are deleted. You can delete them sooner yourself, but rolling back may need the
newest one. Files you put there under other names are left alone.

**If you use MySQL,** the database is not backed up for you. Make a backup in
cPanel first; the page asks you to confirm that you have. Rolling back restores
the app's files but not a MySQL database.

**From the command line.** The same upgrade, run as the user that owns the files:

```
php bin/osf upgrade osf-php-vX.Y.Z.zip    # add --yes to skip the question
php bin/osf upgrade                       # carry on with an interrupted upgrade
php bin/osf upgrade:status
php bin/osf upgrade:rollback
```

With MySQL, `--yes` also confirms that you have made a backup.

#### If an upgrade gets stuck

Your forms start working again by themselves after 15 minutes, even if nobody
does anything. Open the Upgrade page again (or run `php bin/osf upgrade`) to carry
on.

If the site doesn't load at all, open cPanel's File Manager and turn on *Show
Hidden Files*. For each item in `.osf-previous/`, **except its `.htaccess`**,
delete the item with the same name in the folder above and move the old one there.
Leave `var/` alone, apart from deleting `var/maintenance` and `var/upgrade/`.

#### Upgrading by hand

Use this from 0.3.0 or older, or when the page says your hosting can't do it.

1. **Make a backup,** then extract the new `osf-php-vX.Y.Z.zip` somewhere else.
2. **Copy the new files over your existing installation, replacing everything
   *except* the `var/` folder.** `var/` is where your settings, database and
   install lock live. If your host resets file permissions on upload, re-run the
   three `chmod` commands from *Installing* step 3.
3. **Apply any new database migrations** by running

   ```
   php bin/osf migrate
   ```

   When the schema is behind, the dashboard shows a red *update required* banner.
   `bin/osf version` prints the app version, the schema version and how many
   migrations are pending.

> To build an (unsigned) zip yourself from a checkout, run
> `php bin/build-release.php` in the dev container (see *Development*). The
> Upgrade page refuses an unsigned zip.

### Update notice

When a newer release is out, the admin dashboard shows a banner with *Upgrade*,
*Download* and *Release notes* links. You can dismiss it, and it stays away until
the next version. It is red and can't be dismissed if any release newer than yours
is a security release, even when the newest one isn't. The dot in the account
menu follows the same colours and stays until you upgrade. Nothing is
downloaded or installed for you, and no email is ever sent about updates.

- **When it checks.** Every 6 hours, as part of the `monitor:run` cron job you
  already have, and when you open *Status > Updates* or *Status > Upgrade* if the
  last check is more than 5 minutes old. You can also press *Check now* on the
  *Updates* page or run `php bin/osf update:check`.
- **What it sends.** One request to GitHub's public API (`api.github.com`).
  GitHub sees your server's IP address and the installed openSendForm version,
  nothing about your forms, submissions or administrators.
- **If it fails.** The error appears on the *Updates* page only, and it tries
  again 6 hours later, or when you next open one of those pages.
- **Turning it off.** Set `UPDATE_CHECK_ENABLED` to `false`: add
  `'UPDATE_CHECK_ENABLED' => 'false',` to the list in `var/config.php`, or set
  it as an environment variable. Nothing is fetched and no banner or dot is shown.

## Development
This repo is developed AI-assisted (Claude Code) under human architectural
direction. See CLAUDE.md, CONTEXT.md and HISTORY.md for project state and
process. Development happens natively on macOS; there is no container.

### Getting started
1. Install the tools with MacPorts (PHP 8.3 and Mailpit; Composer and
   Node are installed separately, Node via nvm). PHP needs `pdo_sqlite`,
   `pdo_mysql`, `zip`, `sodium`, `mbstring`, `intl`, `curl` and `openssl`
   (check with `php -m`). On MacPorts that is the `php83` port with the
   `php83-curl`, `php83-intl`, `php83-mbstring`, `php83-mysql`,
   `php83-openssl`, `php83-sodium`, `php83-sqlite` and `php83-zip`
   sub-ports.
2. Install dependencies from the lock files:
   ```
   composer install
   npm ci          # only for the browser checks in tests/browser/
   ```
3. Run the test suite:
   ```
   composer test
   ```
4. Start Mailpit (SMTP on `localhost:1025`, inbox on `http://localhost:8025`):
   ```
   mailpit
   ```
5. Start the dev server (serves `public/` on port 8080):
   ```
   composer serve
   ```
   Then check `http://localhost:8080/health`.

Dev email is captured by **Mailpit**. In `var/config.php` point
`SMTP_HOST` at `localhost` and `SMTP_PORT` at `1025`. No real SMTP server
is configured in this environment.

The browser checks in `tests/browser/` are not part of `composer test` or CI.
They use Playwright (`npx playwright install firefox chromium webkit`, once)
and need a running app with a throwaway admin; point them at a scratch
database rather than your own data. `2fa-double-submit.mjs` needs the server
started with higher sign-in limits; the command is at the top of the script.

### The website (docs/)

The site at https://opensendform.com, with the user guides, is built from `docs/`
with Astro Starlight. It is not part of the release zip. To run it locally:

```
cd docs
npm ci
npm run dev       # http://localhost:4321, updates as you edit
```

Search only works in the built site: `npm run build`, then `npm run preview`.
`npm run check` looks for broken links and third-party requests in the build.
Changes on `main` are published automatically.

### End-to-end local test (submission → email)

Drive a real submission all the way to a captured email. Point SMTP at
Mailpit first (`SMTP_HOST=localhost`, `SMTP_PORT=1025`).

1. Create a form and note its `form_key`:
   ```
   php bin/osf form:create --name="Contact" \
     --recipient="owner@example.com" --origin="http://localhost:8080"
   ```
   Metadata is always stored, and submitted content is always held
   in-flight so the relayed email carries the submitted fields and a failed
   send can be retried. The form's `store_content` toggle only decides
   whether that content is *retained* after a successful delivery - off by
   default, it's cleared once the email is sent; on, it stays. Toggle it per
   form from the admin UI (Forms → edit → *Retain content after delivery*),
   or directly for a quick local test:
   ```
   sqlite3 var/data/opensendform.sqlite "UPDATE forms SET store_content = 1;"
   ```

2. Start the dev server:
   ```
   composer serve
   ```

3. Fetch a submit token (`Origin` must match the form's allowlist):
   ```
   curl "http://localhost:8080/v1/form/<form_key>/token" \
     -H "Origin: http://localhost:8080"
   ```

4. Post a submission with that token. Wait ~3 seconds after fetching it -
   submissions faster than `MIN_SUBMIT_SECONDS` are treated as bots and
   silently dropped:
   ```
   curl "http://localhost:8080/v1/form/<form_key>/submit" \
     -H "Origin: http://localhost:8080" \
     --data-urlencode "_osf_token=<token>" \
     --data-urlencode "name=Ada Lovelace" \
     --data-urlencode "email=ada@example.com" \
     --data-urlencode "message=Hello from a real submission"
   ```
   The response is `{"ok":true}`.

5. Open Mailpit at `http://localhost:8025` - the relayed email is waiting,
   `From: openSendForm`, with the submitter's address as `Reply-To`.

`php bin/osf submissions:list` shows the row move to status `sent`. If SMTP
is unreachable it is left `failed` with a scheduled retry; `php bin/osf
mail:retry --quiet` (wire it to cron on cPanel) re-sends everything due. A quick
transport check without a submission: `php bin/osf mail:test --to=you@example.com`.

## Monitoring (optional, recommended)

Monitoring here is **zero-noise**: when everything is healthy, openSendForm
sends no email at all. Any message you get from it means *act now*. `php bin/osf
monitor:run` has two jobs.

**The dark canary.** Every run exercises the FULL public pipeline against one
active form - token fetch, min-time wait, POST, store, and a real SMTP
transaction - so you learn of a broken pipeline before your visitors do. The
probe is **dark**: its delivery is addressed to the service's own From/send
address, never the form's real recipient, so the accepted message lands in your
own service mailbox (carrying the `[openSendForm monitor]` marker) and reaches
no one else. The SMTP transaction genuinely happening is the proof the pipeline
works; nothing about the mail layer is faked. That address must therefore be a
real mailbox (see *The service mailbox* below). The synthetic submission is
flagged (excluded from dashboard stats and the default submissions list - see
the "synthetic" filter) and auto-purged after a couple of days. On an ok→fail
or fail→ok transition of the canary it emails one alert (to
`MONITOR_ALERT_EMAIL`, or the first admin).

The canary also works on a form with Turnstile. It cannot solve the challenge, so
it signs its submission with your server's `MONITOR_SECRET`. That signature works
once, for that form, for 2 minutes, and skips only the Turnstile check; every
other check still applies.

When the canary's message can't be sent, the alert, *Status > Monitoring*,
`monitor:run` and `monitor:status` all say why, for example that the service
address was rejected.

**Passive per-form observation.** Every other form is covered by its real
traffic, with no synthetic submissions sent on its behalf. A real submission
that fails to deliver already enters `failed`/`dead` via the normal retry
machinery; the monitor alerts once on a form's first entry into `failed` since
its last healthy delivery, once if it reaches `dead`, and sends a recovery
notice when a later delivery for that form succeeds. The dashboard and
*Status > Monitoring* show each form's last real delivery outcome. No repeat alerts.

Wire it to cron on cPanel, hourly, alongside `mail:retry`:

```
0 * * * * /usr/local/bin/php /home/USER/osf-php/bin/osf monitor:run --quiet
```

**Hourly is the recommended default.** The cron schedule is the only knob: a
lower-powered shared host can run `monitor:run` less often (say every few
hours) with no config change - each run does one canary check plus a passive
sweep, so a longer interval simply checks less often. There is no per-form
scheduling to tune.

With `--quiet` the job prints only when something changed since the last run: the
canary started failing or recovered, or a form's delivery state changed. cPanel
emails any cron output, so a lasting problem gets you one email, not one every
hour. To see the current state at any time, run `monitor:status` or open
*Status > Monitoring*.

`php bin/osf monitor:status` prints the canary's last run/result and each active
form's last real delivery outcome. The base URL, secret, retention, canary
form, send timeout and alert recipient are all configurable via `MONITOR_*`
settings (env or config file); the secret is generated and written back
automatically on first run.

### The service mailbox

The canary sends its message to your **From address**, so that address must be a
real mailbox that accepts mail. If it isn't, the mail server rejects the message
and the canary reports a failure. openSendForm checks this when you save the email
settings (in the installer too) and when you press *Check* on the *Email* tab. The
check asks the mail server and stops there; no message is sent. A server that
passes mail on to another one may accept any address, so an OK there is no proof.

One small message an hour adds up. To keep the mailbox empty in cPanel:

1. **Email Accounts** → *Create* the address, if it doesn't exist yet.
2. **Email Filters** → *Manage Filters* for that address → *Create a New Filter*.
3. Rule: *From* / *contains* / `@`. Action: *Discard Message*. Save.

**That filter deletes everything sent to the address.** If you also read mail
there, use the rule *Body* / *contains* / `[openSendForm monitor]` instead, which
removes only the canary's messages.

## Cloudflare Turnstile (optional, per form)

[Turnstile](https://developers.cloudflare.com/turnstile/) is Cloudflare's
free, privacy-friendly CAPTCHA alternative. It is **optional and configured
per form** - there is no global switch. A form uses Turnstile only once it
has *both* a sitekey and a secret stored; otherwise the challenge is skipped.

1. In the Cloudflare dashboard (free, no paid plan needed) create a Turnstile
   widget and note its **Site Key** (public) and **Secret Key** (private).
2. Enable it for a form, or clear it again:
   ```
   php bin/osf form:turnstile <ID> --sitekey=<SITE_KEY> --secret=<SECRET_KEY>
   php bin/osf form:turnstile <ID> --disable
   ```
   Both keys are required to enable; `--disable` clears both. The secret is
   stored server-side and is **never** returned by any endpoint - the token
   endpoint advertises only the sitekey (`{"...","turnstile":{"sitekey":...}}`)
   so the embed JS can render the widget.

The client sends the widget's token back in the reserved field **`_osf_cf`**.
The fields the widget injects itself (`cf-turnstile-response`, and
`g-recaptcha-response` in compatibility mode) are accepted as the token too.
Turnstile tokens are never stored as submission content and never relayed.
When Turnstile is enabled a missing token is rejected with `turnstile_required`
and a token Cloudflare rejects with `turnstile_failed`. The policy is
**fail-open**: if Cloudflare's verify API is unreachable, times out or replies
with malformed data the submission is allowed through (the honeypot, submit
token and rate limits still apply) - only a response that positively says the
token is invalid rejects it.

## The notification email

Each submission arrives as an HTML email with a plain-text alternative: a
"New message from {form name}" heading, a table of fields in the order they
were submitted, a reply hint when an `email` field is present, and a small
footer with the site, the time (UTC), a spam check line when Turnstile verified
the submission, "Relayed by" with this installation's host name (from
`MONITOR_BASE_URL`), and "Powered by openSendForm" with a plain link to
https://opensendform.com (no tracking). Turnstile tokens are never relayed.

## Admin panel

The admin panel is served from `/admin` - server-rendered plain PHP with a
bespoke stylesheet built on the openSendForm design tokens (see *Theming*
below), no JavaScript framework and no build step. Every screen works with
JavaScript disabled; JS only adds progressive enhancements (theme toggle,
click-to-copy, QR code, segmented 2FA inputs). The main tabs are
Dashboard, Forms, Submissions, Email, Admins and Status; on narrow screens they
simply wrap. *Email* and *Status* have several pages each, listed in a menu on
the left (above the content on narrow screens). Bookmarks from before version
0.5.0 still work: the old addresses redirect to the new ones.

### Screens

- **Dashboard** (`/admin`) - at-a-glance counts (active forms, submissions
  today, failed/dead totals) and the ten most recent failed/dead submissions,
  each linking through to the filtered submissions view.
- **Forms** (`/admin/forms`) - list every form (public key with a copy
  button, recipient, active and Turnstile badges) and create/edit them:
  recipient, allowed origins (one per line), the *retain content after
  delivery* toggle, retention days, active state and the optional Turnstile
  key pair. Forms can be enabled/disabled from the list.
- **Submissions** (`/admin/submissions`) - a paginated (50/page), filterable
  table of delivery **metadata only** - id, form, created, status, attempts
  and the last error. Failed/dead rows can be retried individually, and
  *Retry all due now* runs the whole due queue. The fields a visitor typed
  are never displayed (that content is the in-flight delivery payload; see
  the storage note above).
- **Email** - *Settings* (`/admin/email/settings`) is the mail-setup wizard: SMTP
  settings, a test send, the From address check and the cron commands.
  *Deliverability* (`/admin/email/deliverability`) checks your SPF, DKIM and DMARC
  records. See *Setting up email* below. While sending is off, the dashboard shows
  a dismissible nudge here.
- **Status** - a live health check, one page per subject:
  - *Environment* (`/admin/status/environment`) - PHP, extensions, folders, database
  - *Security* (`/admin/status/security`) - your two-factor state, folder permissions
  - *Mail* (`/admin/status/mail`) - whether sending is set up, and the DNS records
  - *Database* (`/admin/status/database`) - schema version and pending migrations
  - *Updates* (`/admin/status/updates`) - the latest release, and *Check now*
  - *Upgrade* (`/admin/status/upgrade`) - upload a new release and install it, or go
    back to the previous version. See *Upgrading* above.
  - *Monitoring* (`/admin/status/monitoring`) - the canary and each form's last delivery
  - *Scheduled tasks* (`/admin/status/scheduled-tasks`) - whether cron is set up
- **Account** (`/admin/account`) - your own account: change your display
  name, your email (requires your current password) and your password (current
  password plus a new one, at least 12 characters, twice; your session id is
  rotated on success). Reach it from your name in the top nav.
- **Admins** (`/admin/admins`) - the admin roster (email, name, 2FA and active
  badges, last login); add a new admin with an initial password; deactivate,
  reactivate, or permanently delete accounts.

### Admin model

openSendForm is **single-tenant**: an installation has one shared workspace and
every administrator is a co-operator of it. All admins see all forms and all
submissions - there are no roles, per-form permissions or ownership. This is by
design; it keeps a self-hosted, single-site tool simple.

- **The first admin** is created by the browser installer (see *Installing*
  above) or, for developers, from the CLI (`php bin/osf admin:create`, below).
  There is no public sign-up.
- **Adding admins** - any signed-in admin can create another from **Admins →
  Add an admin**, setting an initial password (≥ 12 characters). Share it over
  a secure channel and ask the new admin to change it from their **Account**
  screen after first sign-in.
- **Retiring admins** - the reversible option is to **deactivate** an account
  from the Admins screen. A deactivated admin can no longer sign in, and any
  live session they hold is invalidated on its next request. Reactivate them
  the same way. A safety guard prevents deactivating the **last remaining
  active admin** (including yourself), so an installation can never lock
  itself out of its own admin area.
- **Deleting admins** - an admin can also be **permanently deleted** from the
  same screen. Deletion is irreversible, so it is guarded more heavily than
  deactivation: an admin can never delete their own account; the **last
  remaining active admin** can never be deleted (deleting an *inactive* admin
  is always allowed, whatever the active count); and the confirmation step
  requires the acting admin to re-enter their own current password, states
  plainly that the action cannot be undone, and shows the target's email so
  there is no ambiguity about which account is being removed. All three
  guards are enforced server-side - the delete button is also hidden wherever
  a guard would refuse it, but a forged request cannot bypass the check.
  `bin/osf admin:delete ID` offers the same operation from the command line
  (still refuses the last active admin) without a password prompt, since
  shell access to the server is already a higher privilege than the admin
  panel itself.
- **Sensitive changes are re-authenticated** - changing an email or password,
  disabling 2FA, regenerating recovery codes, or deleting an admin always
  requires the current password (and, for the two 2FA actions, a current
  authenticator code). Every action is a
  CSRF-protected POST with flash feedback.

### Theming

Colour is defined in one place: **`public/assets/tokens.css`** declares the
`--osf-*` design-token contract (surfaces, text, borders, accent, status,
focus, type, shape). Dark is the default (`:root`); the light palette lives
under `[data-theme="light"]`. Every other stylesheet - the bespoke
`public/assets/admin.css` - and every template consumes those tokens only; a
PHPUnit test forbids any hardcoded colour outside `tokens.css`.

The palette values are the GitHub **Primer primitives** (`@primer/primitives`,
MIT) vendored as resolved hex, each token annotated with the Primer source it
maps from. All colour pairs meet WCAG AA contrast. The `data-palette`
attribute on `<html>` is reserved for alternative palettes; only `github` is
implemented today. Because the token contract is shared verbatim with the docs
site, the app and **osf-php.com** render in one visual language - the docs
site loads the same `tokens.css`.

The theme toggle in the top nav cycles **Dark → Light → Auto** (Auto follows
`prefers-color-scheme`), persisted in `localStorage` under `osf-theme`. A tiny
blocking script (`public/assets/theme-init.js`, first in `<head>`) applies the
stored choice before first paint, so there is no flash of the wrong theme. Its
sun/moon/monitor icons are from the vendored Lucide subset (ISC) and inherit
`currentColor`, so they stay visible in every theme. Nothing is fetched from a
CDN at runtime, and a strict Content-Security-Policy on `/admin` keeps every
source self-hosted.

### Administrators & 2FA

Administrators are **provisioned both from the CLI and, once you have one
account, from the UI** - there is no public sign-up. Create the first admin
from the CLI (you are prompted for the password interactively; it is never
passed on the command line, and input is hidden when a terminal is
available; passwords must be at least 12 characters):

```
php bin/osf admin:create --email=you@example.com --name="Your Name"
```

Then browse to `/admin/login` (e.g. `http://localhost:8080/admin/login` with
the dev server) and sign in.

#### Two-factor authentication

Two-factor authentication (TOTP) is optional and set up from the dashboard
after signing in (**Set up two-factor authentication**): scan the QR code
(rendered in-browser; the secret never leaves the page) or enter the key
manually into an authenticator app, then confirm with the 6-digit code. From
then on, signing in takes your password and a current code. While 2FA is off,
the dashboard shows a per-session nudge to enable it.

**Each code works once.** A code that was just used, for example to sign in, is
refused with "That code has already been used. Wait for the next code in your
app and try again." A new code appears every 30 seconds. "That code is
incorrect." means the code itself is wrong: check that you picked the right
account in the app and that the clocks of your phone and server are right (a
difference of up to 30 seconds is allowed for).

#### Recovery codes

Turning on 2FA gives you ten **recovery codes**, for signing in when you do not
have your authenticator. Each works exactly once.

- **They are shown only once, when they are created.** Save them right away with
  **Copy all** or **Download (.txt)**. Only hashes are stored, so nobody can look
  them up later.
- The 2FA page (**manage** on your account page, or `/admin/totp/setup`) shows how many unused
  codes you have left, and warns you at two or fewer.
- **Lost them, or running low?** Choose **Regenerate recovery codes** on that
  page. It asks for your current password and a current code. The old codes
  stop working.
- Turning 2FA off on the same page asks for the same two things and removes the
  secret and all recovery codes.
- No authenticator and no recovery codes left? See the next section.

Forms can equally be provisioned from the CLI - see `php bin/osf form:create`
and `php bin/osf form:turnstile` above - so scripted setup and the UI stay
interchangeable.

### Locked out?

Every way to recover admin access needs only **shell access** - the cPanel
*Terminal* (or SSH). No database surgery, and no password prompt (shell access
already outranks the admin panel).

- **Lost your password**, or no admin account exists any more: create a fresh
  administrator, sign in, then remove the old one from **Admins** if needed.

  ```
  php bin/osf admin:create --email=you@example.com --name="Your Name"
  ```

- **Lost your authenticator** (2FA device gone and recovery codes used up or lost):
  reset two-factor authentication for your account by its numeric ID (the first
  admin created is `#1`). This clears the TOTP secret and all recovery codes and
  marks 2FA unenrolled, so your next sign-in needs only your password and the
  dashboard prompts you to enrol a new authenticator. Any old recovery codes
  stop working immediately.

  ```
  php bin/osf admin:reset-2fa 1
  ```

## Setting up email

Open **Email** in the admin nav to turn a fresh install from "saving submissions"
into "emailing them to you". Steps 1 and 2 are on its *Settings* page, step 3 on
its *Deliverability* page. You can come back to them any time.

1. **Sending account (SMTP).** Enter the host, port, encryption, username and
   password your mailbox or hosting provider gives you - the same details an
   email program uses. Each choice has a one-line explanation. The password is
   write-only: it is never shown back, and leaving it blank on a later save
   keeps the one already stored. Also set the **From** address and name your
   recipients will see, and the **Send emails for new submissions** switch.
   Settings are written to `var/config.php`; a server environment variable, if
   set, still overrides a saved value, and the page tells you when one does.
   Saving also checks that the From address accepts mail, because the hourly
   self-check needs it to; *Check* repeats that (see *The service mailbox*).
2. **Send a test email.** This sends one message through your *saved* settings
   (defaulting to your own address). The email arriving is the proof it works -
   if it does and sending is still off, one click turns it on.
3. **Deliverability (SPF, DKIM, DMARC).** These three DNS records are what stop
   your mail landing in spam: **SPF** lists who may send for your domain,
   **DKIM** signs each message so it can't be forged, and **DMARC** tells
   receivers what to do with anything that fails the first two. The page checks
   your From domain and, for anything missing, shows the exact record to add
   (with a copy button) and where to add it - your registrar's DNS manager or
   cPanel's *Zone Editor*. Use **Re-check** after publishing a record.

From the command line, `php bin/osf mail:status` prints the current mail
configuration (never any secret) and runs the same three DNS checks as live
lookups for the configured From domain.

## Configuration reference

Settings come from three layers, lowest priority first: shipped defaults, then
`var/config.php` (written by the installer), then environment variables (which
always win). Most installs never touch these; the security-relevant knobs are:

**Rate limits.** Fixed-window counters. The defaults reproduce the values that
shipped before they were made configurable, so an untouched install behaves
exactly as before.

| Variable | Default | Meaning |
| --- | --- | --- |
| `RATE_IP_PER_MINUTE` | `5` | Public submissions allowed per client IP per minute. |
| `RATE_FORM_PER_HOUR` | `60` | Public submissions allowed per form per hour. |
| `RATE_LOGIN_PER_IP` | `10` | Admin password attempts per IP per login window. |
| `RATE_LOGIN_PER_EMAIL` | `5` | Admin password attempts per email per login window. |
| `RATE_LOGIN_WINDOW_SECONDS` | `900` | Window (seconds) shared by the login and two-factor limiters. |
| `RATE_TOTP_PER_ADMIN` | `5` | Second-factor (TOTP/recovery) attempts per admin per window. |
| `RATE_TOTP_PER_IP` | `10` | Second-factor attempts per IP per window. |

Re-entering the current password or a code for a sensitive action (regenerating
recovery codes, disabling two-factor authentication, changing the account
email or password, deleting another admin, and the upgrade page's upload and
rollback) shares these SAME counters with login: a failure on any of those
pages and at login add up together, and the lockout message is identical.

**Trusted proxies.**

| Variable | Default | Meaning |
| --- | --- | --- |
| `TRUSTED_PROXIES` | *(empty)* | Comma-separated proxy IPs and/or CIDR ranges. |

By default the client IP is `REMOTE_ADDR` and `X-Forwarded-For` is **ignored**,
so a client can never spoof its address with a header. If openSendForm runs
behind a reverse proxy or CDN you control, list that proxy's address(es) here
(plain IPs or CIDR ranges, IPv4 or IPv6). Only when the direct peer is on the
list is `X-Forwarded-For` consulted, and the client IP is then the *rightmost*
forwarded entry that is not itself a trusted proxy. This value feeds both the
rate limiter and the IP stored with each submission.

**Update check.** See *Update notice* above.

| Variable | Default | Meaning |
| --- | --- | --- |
| `UPDATE_CHECK_ENABLED` | `true` | Check GitHub for a newer release (every 6 hours, and when you open the Updates or Upgrade page). `false` means nothing is fetched. |
| `UPDATE_REPO` | `joel-marks/openSendForm` | The GitHub repository (`owner/name`) to check. |

### TLS / HTTPS

Terminate HTTPS at your host (cPanel's AutoSSL / Let's Encrypt) and serve the
whole app over TLS. Session cookies are marked `Secure` automatically on HTTPS
requests. openSendForm deliberately does **not** emit an HSTS
(`Strict-Transport-Security`) header: whether and for how long to force
HTTPS-only is the host's decision - and a mistake there can make a domain
unreachable - so enable HSTS at the web-server/host level if you want it.

## Embedding a form

Put a form on any website in two pastes. The admin **form-edit** screen shows
this snippet ready-filled with your form's key and this installation's URL
(**Embed code** panel, with a copy button).

**1 - a plain HTML form** (edit the fields to taste; keep the `<form>` wrapper
and its `data-osf-*` attributes):

```html
<form action="https://forms.example.com/v1/form/osf_YOURKEY/submit" method="post"
      data-osf-key="osf_YOURKEY" data-osf-url="https://forms.example.com">
  <label>Your email <input type="email" name="email" required></label>
  <label>Message <textarea name="message" required></textarea></label>
  <button type="submit">Send</button>
</form>
```

**2 - one script line** (anywhere on the page; `?v=` busts the long cache when
you upgrade):

```html
<script src="https://forms.example.com/embed/osf.js?v=0.0.1" defer></script>
```

That is the whole integration - no build step, no dependencies, no other
markup. Multiple forms on one page each initialise independently.

**No-JavaScript guarantee.** With the script absent, blocked or broken the form
still POSTs directly to the endpoint (its `action`) and the server answers with
a readable "Message sent" / error HTML page that links back - so a form is
never dead, but whether the message is actually relayed by email depends on a
per-form setting (the admin form-edit "Allow submissions without JavaScript"
checkbox, `forms.allow_nojs`):
- **Off (default).** A no-JS post carries no submit token (only the JS injects
  one), so it gets an honest error page - *"This form requires JavaScript to
  submit. Your message was not sent."* - and nothing is stored or delivered.
- **On.** A no-JS post is accepted and delivered like any other submission.
  This knowingly waives the token's min-time bot check for that subset of
  traffic; origin allowlist, rate limits, the honeypot (the snippet now embeds
  it as a hidden field so it protects no-JS posts too), and email validation
  still apply. A form with Turnstile enabled cannot be submitted without
  JavaScript either way, since Turnstile itself requires the script.

With the script running, submission goes over `fetch`: a submitting spinner, an
in-page "Message sent" confirmation and a "Send another" reset, inline
field-level errors (e.g. a bad email attaches to the email input), invisible
token refresh-and-retry on expiry, an injected honeypot, and - when the form has
Turnstile enabled - the Cloudflare widget above the submit button.

**Theming.** The script injects one namespaced `<style>` (every class is
`.osf-`-prefixed; no global styles are touched) driven by CSS variables you can
override on the page:

| Variable | Controls |
| --- | --- |
| `--osf-accent` / `--osf-on-accent` | button colour / its text |
| `--osf-error` | error text and field outline |
| `--osf-radius` | corner radius |
| `--osf-surface` / `--osf-overlay-bg` | dialog background / the success overlay |
| `--osf-border` | the submitted-panel border |

It respects `prefers-reduced-motion` and the success dialog is focus-trapped
(Esc or OK closes, focus returns to the form).

**Events.** The script dispatches CustomEvents on the `<form>` element for
integrators: `osf:submit`, `osf:success` (`detail.data` is the JSON response)
and `osf:error` (`detail.code`, `detail.message`). Add `data-osf-ui="none"` to
the form to suppress all built-in UI and drive your own from these events.

There is a manual test checklist for every state at `/embed/manual.html`
(dev only), documented at the top of `tests/embed-manual.html`.

## Public API (v1)

The public API is JSON-only and CORS-aware. All responses share one shape:

```jsonc
// success
{ "ok": true }
// failure
{ "ok": false, "error": { "code": "snake_case_code", "message": "..." } }
```

Error `code` values are stable and machine-readable; `message` is for
humans and may change. HTTP status is `200` on success, and `400` / `403`
/ `405` / `413` / `429` / `503` for the various failures.

**While openSendForm is being upgraded** both endpoints answer `503` with the code
`maintenance` and a `Retry-After` header. The submission is **not** stored, so send
it again a little later. This normally lasts less than a minute and never longer
than 15:

```json
{"ok":false,"error":{"code":"maintenance","message":"Temporarily unavailable, please try again in a minute."}}
```

`osf.js` shows that message and keeps what the visitor typed. A form posted without
JavaScript gets the same message as a page.

### `GET /v1/form/{form_key}/token`
Issues a short-lived submit token for a form. The request's `Origin` must
be in the form's allowlist. Returns `{"ok":true,"token":"<ts>.<hmac>"}`.
Failures: `unknown_form` (unknown/inactive key), `origin_not_allowed`.
The embed JS calls this before rendering a form and refreshes it on
`token_expired`.

### `POST /v1/form/{form_key}/submit`
Accepts `application/x-www-form-urlencoded`, `multipart/form-data` or
`application/json`. The form key travels in the URL, not the body, so
CORS preflights can be resolved exactly per form. Reserved body fields:

- `_osf_token` - the token from the endpoint above
- `_osf_hp` - honeypot; must be left empty
- `_osf_cf` - Turnstile token; only required when the form has Turnstile
  enabled (see above)

Everything else is treated as user form data. If a field named `email` is
present its syntax and mail-capable DNS record are checked.

The request passes an ordered gauntlet: method/size → field hygiene →
form lookup → origin allowlist → per-IP then per-form rate limits →
honeypot → token → Turnstile (if enabled) → email validation → store.
Abuse checks that only a
bot would trip (filled honeypot; missing, forged or too-fast token) return
a normal `{"ok":true}` and silently discard the submission - bots get no
signal. A legitimate but **expired** token is the one honest timing
failure: it returns `400 token_expired` so the client can refresh and
retry. Other failures return specific codes: `invalid_fields`,
`unknown_form`, `origin_not_allowed`, `rate_limited`, `payload_too_large`,
`method_not_allowed`, `invalid_email`, `email_domain_invalid`,
`turnstile_required`, `turnstile_failed`.

The one exception to "bot checks fail silently" is the HTML-negotiated (no-JS)
path on a form with `allow_nojs` off: there a missing/invalid token returns an
honest `400 javascript_required` HTML page instead of the fake-success JSON
behaviour above, because a full-page navigation that silently claims success
would mislead a genuine no-JS submitter. See the no-JS guarantee above.

A stored submission is relayed by authenticated SMTP to the form's
recipient. One send is attempted in-request; a failure never changes the
`{"ok":true}` response - the submission is safely stored and retried by the
operator's `mail:retry` cron. `From` is always the configured service
address; the submitter's `email` field, when valid, becomes `Reply-To` and
nothing else the submitter typed can reach a mail header. With no SMTP host
configured the app runs storage-only and submissions stay at `received`.
`OPTIONS` on both routes returns a `204` CORS preflight.

The response is JSON by default and for any client that sends
`Accept: application/json` (the embed `fetch` does). A native browser form POST
- a top-level navigation that prefers `text/html` - instead receives a
self-contained HTML success/error page (the no-JS fallback); the JSON contract
above is unchanged for API and `fetch` callers.

## Troubleshooting

**Too many emails from cron?** cPanel emails you whatever a cron job prints to
stdout, and the openSendForm jobs used to print a summary on every run - so an
hourly schedule meant hourly mail. The fix is the `--quiet` flag on both cron
commands (`monitor:run --quiet` and `mail:retry --quiet`); the installer's
*Scheduled tasks* step and the admin *Email* tab now emit them with it already
added. Quiet runs print nothing when there is nothing to report, so you only
get an email when something changed: the canary started failing or recovered, a
form's delivery state changed, or the retry sweep actually re-sent something. A
problem that lasts is reported once, not on every run (from version 0.4.1). If you
set up cron before this change, re-copy the commands from the *Email* tab.

**"The service address ... rejected the check message"?** Your From address is not
a mailbox that accepts mail. Create it as described under *The service mailbox*.

**"This is GitHub's 'Source code' download" on the Upgrade page?** Download
`osf-php-vX.Y.Z.zip` from the same release instead.

**A visitor sees "Your message was not sent" and a 405 error?** The browser
opened the submit URL as a page instead of posting the form. Check that the form
tag has `method="post"`, that its `action` starts with `https://` (an `http://`
address gets redirected, which drops the submission), and that the snippet is
not nested inside another form.

**Host resource warnings?** The hourly `monitor:run` drives exactly one real
submission through the full pipeline (token fetch, a short min-submit-time wait,
POST, and delivery) - the dark canary - plus a cheap passive sweep that just
reads each form's last real delivery outcome. Its cost is bounded: there is only
ever one synthetic submission per run (not one per form), and delivery is
synchronous, so the probe is usually confirmed `sent` the instant its POST
returns (`MONITOR_SEND_TIMEOUT_SECONDS` defaults to 10 and is only a short grace
window). If your host still flags the job, run it less often: hourly is only the
recommended default, and every few hours works fine. The non-quiet `monitor:run`
ends with a one-line `runtime:` summary (elapsed seconds) if you want to measure
a run on your host.

## License
MIT - see LICENSE.