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

**Data protection:** openSendForm passes messages on and does not keep them. A message is
deleted as soon as it is delivered. It is designed to support GDPR compliance. See
[Data protection and GDPR](https://opensendform.com/guides/data-protection/) for what is
stored, for how long, and who receives data.

The short name **`osf-php`** is used for the release zip (`osf-php-vX.Y.Z.zip`)
and the package metadata, so the project is never mistaken for an unrelated,
general-purpose "OSF".

## Stack
PHP 8.1+ · Slim 4 · SQLite (MySQL optional) · PHPMailer · optional
Cloudflare Turnstile. Server-rendered admin panel with 2FA.

## What it stores, and for how long

openSendForm passes messages on. It does not keep them. It is designed to support GDPR
compliance; what your own privacy notice must say is up to you.

| What | How long |
| --- | --- |
| A message that was delivered | Deleted at once |
| A message that could not be delivered | 1 to 5 days, as set for the form (3 by default). We keep trying to deliver for this long, then delete the message |
| The delivery record: form, website, times, status and last error, without the message | 30 days after the message was delivered or deleted |
| The visitor's IP address | Never stored. To limit how often someone can send or sign in, a keyed hash of it is kept for a time window (1 minute for submissions, 15 minutes for sign-ins) and deleted by the next clean-up after that |
| Browser details | Never stored |
| A form's settings, among them the website owner's name, the privacy policy address and the text of the consent tick box. Purpose: to run the form and to tell visitors who uses their details. These three are public, in the website's code | Until you change them or delete the form |
| A tick in the consent box, if the form has one. It is a field of the message like any other. Purpose: to show the recipient that the visitor agreed | With the message: deleted at once when it is delivered |
| An administrator's sign-in session, in `var/sessions/`, with one cookie. Purpose: to stay signed in while working | Ends after 2 hours without use, and after 12 hours in any case; the file is deleted by the next clean-up |
| An administrator's remembered devices: a short name such as "Firefox on macOS", dates, and a hash of the key in a second cookie. Purpose: to sign in on that device without a password or code. Only if the administrator ticks the box | 30 days after the sign-in, or sooner when removed |
| The database copies that upgrades make | 30 days, and the 3 newest at most |

Deletion is automatic. The two hourly cron jobs do the clean-up, and so do a submission
and a dashboard visit, at most once an hour. On a site with no cron jobs and no visits
nothing runs, so set up the cron jobs. On SQLite, deleted data is also overwritten in the
database file.

**Who else gets something.** Your own mail server gets every message, and the mail
servers after it. Cloudflare gets the visitor's IP address, only on forms with
Turnstile. GitHub gets your server's address when openSendForm looks for a new version.

The delivered email is in your mailbox. How long you keep it there is up to you, and so is
any backup that your host makes of the whole account.

## Installing

openSendForm is designed to install on ordinary shared cPanel/PHP hosting with
no command line - just a file upload and a short browser wizard.

**Follow the [install guide](https://opensendform.com/guides/install).** It shows every
step in cPanel, with fixes for what can go wrong. In short:

1. **Download** `osf-php-vX.Y.Z.zip` from the
   [latest release](https://github.com/joel-marks/openSendForm/releases/latest),
   upload it to your hosting account and extract it. You never run Composer.
2. **Point a subdomain at the `public/` folder** inside the extracted `osf-php/`
   folder.
3. **Open the site** and follow the installer: hosting check, database,
   administrator, email sending, scheduled tasks and bot protection. The email and
   scheduled tasks steps can be skipped and done later under *System > Email settings*;
   until email is set up, messages are not sent, and are deleted after 3 days.
4. **Sign in** at `/admin/login` with the account you just created.

**The document root is required.** It must be the `public/` folder, on a domain or
subdomain of its own. openSendForm does not work in a subfolder of a website, or
with its files moved into `public_html`. If you cannot set the document root,
ask your host to. Every folder beside `public/` also ships a deny-all `.htaccess`, as
extra protection on hosts that only allow document roots inside `public_html`.

**Re-running the installer** is deliberate: delete the file `var/install.lock` with
your host's file manager, then open `/install`. Before you do:

- Anyone who opens the address can run the setup until you have finished it.
- Your settings in `var/config.php` are replaced, so have your email settings ready.
- If you keep the database, the administrator you create needs an email address
  that no admin has yet.

To put a form on a website, see the guides [Embed a form](https://opensendform.com/guides/embed/) and
[Build with AI](https://opensendform.com/guides/build-with-ai/).

The [reinstall guide](https://opensendform.com/guides/reinstall) covers what to back up
and what is kept.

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

> **Testing email delivery honestly.** A test message sent to a mailbox **on the
> same server** can bypass the SPF/DKIM/DMARC checks that real recipients apply,
> so it may look fine even when outside delivery is broken. For a true test,
> send to an **external** mailbox (e.g. a Gmail/Outlook address). See the
> *System > Deliverability* page in the admin panel for the DNS records to publish.

### Upgrading

From version 0.4.0 on, you upgrade from the admin panel. Coming from 0.3.0 or
older? Do it once by hand (see *Upgrading by hand*); after that the page is there.

1. **Open *System > Upgrade*** (before 0.11.0: *Status > Upgrade*), or choose *Upgrade*
   in the account menu (your name, top right). A dot beside your name and beside *Upgrade* means that an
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

**Database copies can contain messages,** so openSendForm deletes them after 30 days.
After each successful upgrade it also keeps only the 3 newest (the ones a rollback leaves
count too). You can delete them sooner yourself. If the upgrade changed the database, you
can only go back while its copy exists; after that, the Upgrade page says so and refuses.
Files you put in `var/backups/` under other names are left alone.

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
   install lock live. If your host resets file permissions on upload, run
   this inside the `osf-php/` folder:

   ```
   find . -type d -exec chmod 755 {} \;
   find . -type f -exec chmod 644 {} \;
   chmod 755 bin/osf
   ```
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
  already have, and when you open *System > Updates* or *System > Upgrade* if the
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
`remember-device.mjs` starts its own server and database.

### The website (docs/)

The site at https://opensendform.com, with the user guides, is built from `docs/`
with Astro Starlight. It is not part of the release zip. To run it locally:

```
cd docs
npm ci
npm run dev       # http://localhost:4321, updates as you edit
```

Search only works in the built site: `npm run build`, then `npm run preview`.
`npm run check` looks for broken links and third-party requests in the build, and checks
`/osf-integration.md` and `/llms.txt`.
Changes on `main` are published automatically.

### End-to-end local test (submission → email)

Drive a real submission all the way to a captured email. Point SMTP at
Mailpit first (`SMTP_HOST=localhost`, `SMTP_PORT=1025`).

1. Create a form and note its `form_key`:
   ```
   php bin/osf form:create --name="Contact" \
     --recipient="owner@example.com" --origin="http://localhost:8080"
   ```
   The message is stored until it is delivered, and deleted at once after that.
   `--keep-days=1` to `--keep-days=5` sets how long an undelivered one is kept (3 by
   default); `php bin/osf form:keep-days ID DAYS` changes it later. `--owner=NAME`,
   `--privacy-url=PATH_OR_URL`, `--consent=on` and `--consent-label=TEXT` fill in the notice about
   personal details and the consent tick box; `php bin/osf form:privacy ID` with the same options
   changes them later.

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
mail:retry --quiet` (wire it to cron on cPanel) re-sends everything due. The waits are 1,
5, 30 and 120 minutes, then 6 hours each time, with a last attempt about 2 hours before
the message expires. Then the message is deleted and the row is `dead`. A quick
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
the "Test messages" filter) and deleted after 2 days. On an ok→fail
or fail→ok transition of the canary it emails one alert (to
`MONITOR_ALERT_EMAIL`, or the first admin).

The canary also works on a form with Turnstile. It cannot solve the challenge, so
it signs its submission with your server's `MONITOR_SECRET`. That signature works
once, for that form, for 2 minutes, and skips only the Turnstile check; every
other check still applies.

When the canary's message can't be sent, the alert, *System > Monitoring*,
`monitor:run` and `monitor:status` all say why, for example that the service
address was rejected.

**Passive per-form observation.** Every other form is covered by its real
traffic, with no synthetic submissions sent on its behalf. You get one email when
a message could not be delivered for the first time, one 24 hours before undelivered
messages will be deleted (part of the first email if they are kept for 1 day), one
when messages have been deleted undelivered, and one when deliveries work again.
These emails hold the form's name, counts and times, never a message. The dashboard shows
the same warnings, because a broken mail server cannot send email. It does the same, once each
way, when a form's Turnstile set-up stops working (see *Cloudflare Turnstile*). The dashboard and
*System > Monitoring* show each form's last real delivery outcome. No repeat alerts.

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
canary started failing or recovered, or a form's delivery or Turnstile state changed. cPanel
emails any cron output, so a lasting problem gets you one email, not one every
hour. To see the current state at any time, run `monitor:status` or open
*System > Monitoring*.

`php bin/osf monitor:status` prints the canary's last run/result and each active
form's last real delivery outcome. The base URL, secret, retention, canary
form, send timeout and alert recipient are all configurable via `MONITOR_*`
settings (env or config file); the secret is generated and written back
automatically on first run.

### The service mailbox

The canary sends its message to your **From address**, so that address must be a
real mailbox that accepts mail. If it isn't, the mail server rejects the message
and the canary reports a failure. openSendForm checks this when you save the email
settings (in the installer too) and when you press *Check* under *System > Email settings*. The
check asks the mail server and stops there; no message is sent. A server that
passes mail on to another one may accept any address, so an OK there is no proof.

One small message an hour adds up. To keep the mailbox empty in cPanel:

1. **Email Accounts** → *Create* the address, if it doesn't exist yet.
2. **Email Filters** → *Manage Filters* for that address → *Create a New Filter*.
3. Rule: *Body* / *contains* / `[openSendForm monitor]`. Action: *Discard Message*. Save.

That removes only the canary's messages. **Do not discard anything else.** Your mail
server can accept a form email that the recipient's server then refuses. The notice about
that, a *bounce*, comes to this address, and it is the only sign that the message did not
arrive: openSendForm has deleted its own copy by then. So look in this mailbox now and
then, or forward it to one you read. If you made a filter that discards everything
(earlier versions suggested one), replace it with this one.

## Cloudflare Turnstile (optional, per form)

[Turnstile](https://developers.cloudflare.com/turnstile/) is Cloudflare's
free, privacy-friendly CAPTCHA alternative. It is **optional and configured
per form** - there is no global switch. A form uses Turnstile only while
it is switched on and has *both* a sitekey and a secret stored; otherwise the challenge is skipped.

1. In the Cloudflare dashboard (free, no paid plan needed) create a Turnstile
   widget and note its **Site Key** (public) and **Secret Key** (private).
2. Turn it on for a form, or off and on again:
   ```
   php bin/osf form:turnstile <ID> --sitekey=<SITE_KEY> --secret=<SECRET_KEY>
   php bin/osf form:turnstile <ID> --disable
   php bin/osf form:turnstile <ID> --enable
   ```
   Both keys are needed to turn it on; `--disable` keeps them. The secret is
   stored server-side and is **never** returned by any endpoint - the token
   endpoint advertises only the sitekey (`{"...","turnstile":{"sitekey":...}}`)
   so the embed JS can render the widget.

A new secret is checked with Cloudflare when you save it, in the admin panel and on
the command line. If Cloudflare says it is wrong, nothing is saved. If Cloudflare
cannot be reached, it is saved and you are told that it could not be checked.
Turnstile needs PHP's `curl` extension and cannot be turned on without it.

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

A **mistake in the set-up** is not an outage: Cloudflare refuses the secret, or
PHP has no `curl`. Submissions are still accepted, but the dashboard and the form's
page show a warning until it is fixed, and the hourly monitor sends one email when
the problem starts and one when it is over.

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
Dashboard, Forms, Submissions, Admins and System; on narrow screens they
simply wrap. *System* has several pages, in the groups Health, Email and Version, listed in
a menu on the left (above the content on narrow screens). Bookmarks from before version
0.5.0 still work: the old addresses redirect to the new ones.

### Screens

- **Dashboard** (`/admin`) - at-a-glance counts (active forms, submissions
  today, messages being tried again, messages not delivered) and the ten most recent
  delivery problems, each linking through to the filtered submissions view.
- **Forms** (`/admin/forms`) - list every form (public key with a copy
  button, recipient, active and Turnstile badges) and create/edit them:
  recipient, the website owner and privacy policy
  for the notice in the form, an optional consent tick box, website addresses (one per line),
  how many days undelivered messages are kept and the optional Turnstile switch with its
  keys. A form can be paused and activated from the list and beside its title. One bar at the top
  of the form's page says what to do next (save, or update the website), and a badge in the list
  says when a website needs new embed code.
- **Submissions** (`/admin/submissions`) - a paginated (50/page), filterable
  table of delivery **metadata only** - id, form, created, status, attempts
  and the last error. While a message is not delivered yet, its row says when it will be
  deleted and has a *Retry* button; *Retry all due now* tries every one that is due. The
  fields a visitor typed are never displayed.
- **System** - a live health check, the email settings and upgrades, one page per subject:
  - *Environment* (`/admin/status/environment`) - PHP, extensions, folders, database
  - *Database* (`/admin/status/database`) - schema version and pending migrations
  - *Security* (`/admin/status/security`) - your two-factor state, folder permissions
  - *Monitoring* (`/admin/status/monitoring`) - the canary and each form's last delivery
  - *Scheduled tasks* (`/admin/status/scheduled-tasks`) - whether cron is set up
  - *Email settings* (`/admin/email/settings`) - SMTP settings, a test send, the From address
    check and the cron commands. See *Setting up email* below. While sending is off, the
    dashboard shows a dismissible nudge here.
  - *Deliverability* (`/admin/email/deliverability`) - your SPF, DKIM and DMARC records
  - *Updates* (`/admin/status/updates`) - the latest release, and *Check now*
  - *Upgrade* (`/admin/status/upgrade`) - upload a new release and install it, or go
    back to the previous version. See *Upgrading* above.
- **Account** (`/admin/account`) - your own account: change your display
  name, your email (requires your current password) and your password (current
  password plus a new one, at least 12 characters, twice; your session id is
  rotated on success). It also lists your *remembered devices*, each with a
  **Remove** button (see below). Reach it from your name in the top nav.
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
  Add an admin**, setting an initial password (≥ 12 characters) and entering
  their own current password. Share the initial password over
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
  authenticator code). So does adding an admin, changing the recipient of an
  existing form, and changing the SMTP or From settings; a form asks only when
  one of those values really changes. Every action is a
  CSRF-protected POST with flash feedback.

### Theming

Colour is defined in one place: **`public/assets/tokens.css`** declares the
`--osf-*` design-token contract (surfaces, text, borders, accent, status,
focus, type, shape). Dark is the default (`:root`); the light palette lives
under `[data-theme="light"]`. Every other stylesheet - the bespoke
`public/assets/admin.css` - and every template consumes those tokens only; a
PHPUnit test forbids any hardcoded colour outside `tokens.css`.

The colours of the embed code are Primer's syntax colours, applied by `src/Embed/CodeColours.php`.

The palette values are the GitHub **Primer primitives** (`@primer/primitives`,
MIT) vendored as resolved hex, each token annotated with the Primer source it
maps from. Most text meets WCAG AA contrast (4.5:1), but not every pair does:
`--osf-text-subtle` reaches 3.8 to 4.5 on the dark backgrounds and 4.3 on the light raised
one, and in the light palette the accent, warning and danger colours reach 4.2 to 4.4 on
their own `-subtle` backgrounds. The `data-palette`
attribute on `<html>` is reserved for alternative palettes; only `github` is
implemented today. Because the token contract is shared verbatim with the docs
site, the app and **opensendform.com** render in one visual language - the docs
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

#### Staying signed in

A session ends after 2 hours without use, and after 12 hours in any case. The session
files are in `var/sessions/`, so that other websites on the same hosting account cannot
clean them up.

**Keep me signed in on this device for 30 days** is a box on the sign-in page, or on the
code page if you use two-factor authentication. Do not tick it on a shared computer. That
browser then signs in without a password or code until the 30 days are over; using it does
not make them longer.

- **Your devices are listed under Account**, with the dates of each. **Remove** or
  **Remove all** also signs those devices out.
- **Logging out removes the device you are using.**
- **All your devices are removed** when your password or email changes, when two-factor
  authentication is turned on, off or reset, and when your account is deactivated or deleted.
- **A copied cookie does not last.** The key in the cookie is replaced each time it starts a
  new session. If an old one is used more than 60 seconds later, the device is removed and
  that browser must sign in again.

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
  marks 2FA unenrolled, and removes your remembered devices, so your next sign-in needs only your password and the
  dashboard prompts you to enrol a new authenticator. Any old recovery codes
  stop working immediately.

  ```
  php bin/osf admin:reset-2fa 1
  ```

## Setting up email

Open **System > Email settings** in the admin panel to turn a fresh install from "saving submissions"
into "emailing them to you". Steps 1 and 2 are on that page, step 3 is
on the *Deliverability* page below it. You can come back to them any time.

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
email or password, adding or deleting an admin, changing a form's recipient or
the SMTP and From settings, and the upgrade page's upload and rollback) shares these SAME counters with login: a failure on any of those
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
forwarded entry that is not itself a trusted proxy. The rate limiter uses this
address, and Turnstile gets it. It is never stored.

**Update check.** See *Update notice* above.

| Variable | Default | Meaning |
| --- | --- | --- |
| `UPDATE_CHECK_ENABLED` | `true` | Check GitHub for a newer release (every 6 hours, and when you open the Updates or Upgrade page). `false` means nothing is fetched. |
| `UPDATE_REPO` | `joel-marks/openSendForm` | The GitHub repository (`owner/name`) to check. |

### TLS / HTTPS

Terminate HTTPS at your host (cPanel's AutoSSL / Let's Encrypt) and serve the
whole app over TLS. The admin panel's cookies are marked `Secure` automatically on
HTTPS requests. openSendForm deliberately does **not** emit an HSTS
(`Strict-Transport-Security`) header: whether and for how long to force
HTTPS-only is the host's decision - and a mistake there can make a domain
unreachable - so enable HSTS at the web-server/host level if you want it.

## Embedding a form

The guides explain this step by step: [Embed a form](https://opensendform.com/guides/embed/), and
[Build with AI](https://opensendform.com/guides/build-with-ai/) for AI coding tools. **Copy AI
instructions**, below the code on the form's page, copies the form's embed code and public details together with
[the rules for using it](templates/embed/osf-integration.md). That file is the one master: the website
publishes it as https://opensendform.com/osf-integration.md. Raise its version and date when you change it.

Paste one piece of code into any website. The admin **form-edit** screen shows it ready-filled
with your form's key and this installation's URL (**Add this form to your website**, with a copy button in the code).
It is a plain HTML form and a small script, the *starter*. Edit the fields to taste; keep the
`<form>` tag with its `data-osf-*` attributes, the hidden `_osf_hp` field, the button's `type`
and the script as they are. Style and translate the notice about personal details, but keep it:

```html
<form data-osf-key="osf_YOURKEY" data-osf-url="https://forms.example.com" data-osf-embed="3" data-osf-load="focus">
  <label>Your email
    <input type="email" name="email" required>
  </label>
  <label>Message
    <textarea name="message" required></textarea>
  </label>
  <input type="text" name="_osf_hp" style="display:none" aria-hidden="true" tabindex="-1" autocomplete="off">
  <p data-osf-notice><small>We will use your details to respond to your message. Our form system normally deletes its copy once the message has been delivered.</small></p>
  <p data-osf-note>This form needs JavaScript.</p>
  <button type="submit" disabled>Send</button>
</form>
<script>
// openSendForm starter: loads osf.js and helps if it can't.
// WordPress alters ampersands and tags: use none.
(() => {
const api = window.openSendForm = window.openSendForm || {};
if (api.start) return api.start();
const doc = document, style = getComputedStyle;
const make = (tag, textContent, props) => Object.assign(doc.createElement(tag), { textContent }, props);
const load = (src) => new Promise((resolve, reject) => {
	const done = () => api.attach ? resolve() : reject({});
	if (api.attach) return done();
	setTimeout(done, 8000);
	doc.head.append(make('script', '', { src, onload: done, onerror: done }));
});
const adopt = (form) => {
const { osfUrl, osfLoad, osfUi, osfLayout } = form.dataset, bare = osfUi === 'none', css = form.style;
const button = form.querySelector('[type=submit],button:not([type])') || make('button'), live = make('div'),
	local = /^(localhost|127\.0\.0\.1|\[::1\])$|\.(localhost|test)$/.test(location.hostname);
const field = (node) => node.matches('input,textarea,select') ? node !== button : 0;
let state, tries = 0, osf, timer, panel, again, last, kept, fault, pending, asked, tried, unsure, line, row, cell, note, due, told, used, idle, pad;
const say = (text) => { live.textContent = text; };
const emit = (type, detail) => form.dispatchEvent(new CustomEvent(type, { detail, bubbles: true }));
const on = (types, run, node = form) => types.split(' ').forEach((type) => node.addEventListener(type, run));
const inside = () => form.contains(doc.activeElement);
const typed = () => [...form.elements].some((f) => f.selectedIndex > 0
	|| f.checked !== f.defaultChecked || f.value !== (f.defaultValue ?? f.value));
const released = async () => { while (doc.querySelector(':is(form,button,input):active')) await new Promise((go) => setTimeout(go, 50)); };
const label = (text) => {
	if (bare) return;
	const content = button.matches('input') ? 'value' : 'innerHTML';
	kept ||= button[content];
	button[content] = text || kept;
	if (!text) kept = '';
	if (again) again.textContent = text || 'Try again';
};
const fade = (node) => {
	node.inert = true;
	node.animate({ opacity: 0 }, matchMedia('(prefers-reduced-motion)').matches ? 0 : 200).onfinish = () => node.remove();
};
const cover = (inert) => [...form.children].forEach((node) => { if (node !== panel) node.inert = inert; });
const hide = (preventScroll) => {
	if (!panel) return;
	const old = panel, focused = inside();
	panel = again = 0;
	cover(0);
	css.paddingBottom = pad;
	if (focused) (pending ? button : last || [...form.elements].find((f) => field(f) ? f.offsetHeight : 0) || button).focus({ preventScroll });
	fade(old);
};
const explain = () => {
	const down = fault === 'maintenance', doubt = down ? 0 : unsure, empty = tried ? 0 : !typed();
	return [empty ? 'This form is not available right now'
		: doubt ? 'We could not confirm that your message was sent'
		: tried ? 'Your message has not been sent' : 'This form cannot send right now',
	(empty ? 'It could not connect.' + (down ? '' : ' If you use a VPN or privacy tool, that may be why.')
		: (doubt ? 'It may not have arrived.' : 'The form lost its connection.') + ' Everything you typed is still here.')
		+ (local ? fault === 'token_failed' ? `\n\nThis form is not connected. Add ${origin} to Website addresses in openSendForm.` : '' : '')];
};
const ground = (at, color) => {
	const { backgroundColor: fill, backgroundImage: image } = style(at);
	return image !== 'none' ? color.split(',')[1] > 127 ? '#222' : '#fff'
		: /^rgba|^tr|\//.test(fill) ? (at = at.parentElement) ? ground(at, color) : 'Canvas' : fill;
};
const press = () => {
	tries = 0;
	if (tried) {
		if (!form.checkValidity()) back();
		return button.click();
	}
	asked = 1;
	again.textContent = 'Connecting';
	connect();
};
const grow = () => {
	if (!panel) return;
	css.paddingBottom = pad;
	const more = panel.firstChild.offsetHeight - panel.offsetHeight;
	if (more > 0) css.paddingBottom = `calc(${style(form).paddingBottom} + ${more}px)`;
};
const show = () => {
	const words = explain(), all = words.join('. '), focused = inside();
	due = 0;
	told = 1;
	line?.remove();
	if (!panel) {
		const look = style(form);
		pad = css.paddingBottom;
		panel = make('div', '', { className: 'osf-over', tabIndex: -1, role: 'group', onkeydown: ({ key }) => { if (key === 'Escape') back(); } });
		panel.style = `--_b:${ground(form, look.color)};inset:-${look.borderWidth.replaceAll(' ', ' -')}`;
		form.lastElementChild.before(panel);
		new ResizeObserver(grow).observe(form);
	}
	const key = (text, onclick) => make('button', text, { type: 'button', onclick });
	panel.textContent = '';
	panel.appendChild(make('div')).append(make('strong', words[0]), make('p', words[1]), again = key('Try again', press), key('Back to form', back));
	panel.ariaLabel = all;
	grow();
	say(focused ? '' : all);
	if (focused) panel.focus({ preventScroll: 1 });
	cover(1);
};
const offer = async () => {
	clearTimeout(idle);
	if (!due) return;
	const left = inside() ? used + 2000 - Date.now() : 0;
	if (left > 0) return idle = setTimeout(offer, left);
	await released();
	if (due) show();
};
const back = () => {
	pending = asked = 0;
	label();
	hide();
};
const fail = (code, sent) => {
	if (sent) unsure = 1;
	if (cell) if ((cell.lastChild || note) === note) {
		cell.style.display = '';
		if (code !== 'turnstile_failed_to_load') cell.append(note);
	}
	const mine = pending || asked, fresh = code !== fault;
	if (fresh) console.warn(`openSendForm: ${code} on ${origin}. Help: https://opensendform.com/guides/${local ? 'local-testing' : 'install'}`);
	state = 'failed';
	fault = code;
	pending = asked = 0;
	label();
	if (10 > tries) timer = setTimeout(retry, [15e3, 15e3, 3e4][tries++] || 6e4);
	if (!fresh) if (!mine) return;
	const message = explain().join('. ');
	emit('osf:error', { code, message });
	if (bare) return say(message);
	if (told) if (!panel) if (!mine) return;
	due = 1;
	offer();
};
const connect = async () => {
	if (state === 'connecting') return;
	state = 'connecting';
	clearTimeout(timer);
	try {
		await load(`${osfUrl}/embed/osf.js${fault ? '?retry=' + Date.now() : ''}`);
		if (cell) if (!api.box) {
			await released();
			cell.remove();
			row.className = row.style = '';
			cell = null;
		}
		osf ||= api.attach(form, { say, connect, fail });
		await osf.connect();
	} catch ({ code }) {
		return fail(code || 'script_failed');
	}
	state = 'ready';
	const own = !(!fault || asked || pending);
	const news = !own || !tried ? 'This form is working again.' : 'Connected again. ' + (!unsure || fault === 'maintenance'
		? 'Your message has not been sent yet. Press Send to try again.'
		: 'We could not confirm your last message. Press Send to send it again.');
	if (fault) if (told || tried || bare) say(news);
	fault = asked = tries = due = told = 0;
	hide(own);
	label();
	const box = note?.nextSibling;
	if (box) new ResizeObserver(() => { if (box.offsetHeight) fade(note); }).observe(box);
	if (own) if (tried) if (!bare) {
		line = make('p', news, { className: 'osf-line' });
		(button.isConnected ? button : form).after(line);
	}
	emit('osf:ready');
	if (pending) osf.send();
	pending = 0;
};
const retry = () => { if (state === 'failed') if (!doc.hidden) if (form.isConnected) connect(); };
const begin = (e) => { if (!state) if (!e?.target.closest('a')) connect(); };
on('submit', (e) => {
	e.preventDefault();
	tried = 1;
	used = due = 0;
	line?.remove();
	if (state === 'ready') return osf.send();
	pending = 1;
	label('Connecting');
	say('Connecting');
	connect();
});
on('osf:success', () => { tried = unsure = 0; });
on('focusin click', begin);
on('keydown input focusin', ({ target, type }) => {
	if (panel || !field(target)) return;
	last = target;
	if (!due || type !== 'focusin') used = Date.now();
});
on('focusout', () => {
	used = 0;
	setTimeout(offer);
});
on('online', retry, window);
on('visibilitychange', retry, doc);
form.dataset.osfInit = 1;
live.setAttribute('role', 'status');
live.style = 'position:fixed;clip-path:inset(50%)';
if (!bare) form.after(make('style', `.osf-bar{display:flex;flex-wrap:wrap;gap:1em;flex:1 100%;width:100%;grid-column:1/-1;container-type:inline-size}
.osf-bar>*{flex:0 0 100%;box-sizing:border-box;margin:0!important;align-self:flex-end!important}
.osf-bar>:is(button,[type]){flex:0 1 auto;margin-inline-start:auto!important}
.osf-bar>.osf-cf~:is(button,[type]){flex:1;min-width:clamp(0px,(var(--_osf) - 100%)*999,100%);max-width:max-content}
.osf-cf{flex:none;width:300px;min-height:65px;margin:0 0 1em;line-height:0;color-scheme:normal;border-radius:0!important}
@container(max-width:299.9px){.osf-cf{width:150px;min-height:140px}}
.osf-cf .osf-in{animation-duration:1.2s}
.osf-wait{display:none}
.osf-cf>.osf-wait{position:absolute;inset:0;display:flex;align-items:center;gap:8px;padding:0 .8em;font-size:13px;line-height:1.3;border:1px dashed color-mix(in srgb,currentColor 30%,transparent)}
.osf-wait>*{opacity:.6}
.osf-wait>svg{flex:0 0 20px;fill:none;stroke:currentColor;stroke-width:2}
:where([data-osf-embed]){position:relative}
.osf-over{position:absolute;z-index:9;display:grid;place-items:center;max-width:none;margin:0!important;border-radius:inherit;outline:0;backdrop-filter:blur(2px);background:color-mix(in srgb,var(--_b) 60%,transparent)}
.osf-over>div{position:sticky;top:1em;bottom:1em;max-width:25em;padding:1em 1em .5em;background:var(--_b);white-space:pre-line;overflow-wrap:anywhere}
.osf-over>div,.osf-over button{border:1px solid var(--osf-border,currentColor);border-radius:var(--osf-radius,6px)}
.osf-over p{margin:.5em 0 1em}
.osf-over button{width:auto;margin:0 .5em .5em 0;padding:.5em 1em;font:inherit;color:inherit;background:none}`));
form.after(live);
form.querySelector('[data-osf-note]')?.remove();
button.disabled = false;
const free = osfLayout !== 'none', check = 'osfTurnstile' in form.dataset;
if (button.isConnected) if (!bare) if (free || check) {
	const { marginBlock } = style(button);
	row = make('div', '', { className: 'osf-bar' });
	if (check) {
		const [icon, path] = ['svg', 'path'].map((tag) => doc.createElementNS('http://www.w3.org/2000/svg', tag));
		icon.setAttribute('viewBox', '0 0 24 24');
		path.setAttribute('d', 'M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1zM9 12l2 2 4-4');
		icon.append(path);
		note = make('div', '', { className: 'osf-wait', ariaHidden: 'true' });
		note.append(icon, make('span', 'Security check starts when you use the form'));
		row.append(cell = make('div', '', { className: 'osf-cf', ariaHidden: 'true' }));
		cell.style = 'background:none;position:relative';
		cell.append(note);
	}
	button.before(row);
	if (free) row.append(button);
	row.style = free ? `margin-block:${marginBlock};--_osf:${Math.max(480, button.offsetWidth + 340)}px` : 'margin-bottom:1em';
}
if (inside()) begin();
else if (osfLoad !== 'focus') new IntersectionObserver((seen) => { if (seen.pop().isIntersecting) begin(); },
	{ rootMargin: '100% 0px' }).observe(form);
};
api.start = () => doc.querySelectorAll('form[data-osf-embed]:not([data-osf-init])').forEach(adopt);
api.init = api.init || api.start;
doc.addEventListener('astro:page-load', () => api.init());
api.start();
})();
</script>
```

**WordPress:** paste the whole code into one Custom HTML block. WordPress escapes `&` in scripts in page
content and adds tags around others, so the starter contains no `&` and no `<` (EmbedCodeTest). Embed code
from before 0.7.0 has them and does not work there: copy it again.

That is the whole integration - no build step, no dependencies, no other markup. A page can have
several forms; each has its own copy of the starter, and running it again is harmless.

**A form never takes the visitor away from the website.** The form has no `action`, and its button
is off until the starter turns it on. Without JavaScript, or where inline scripts are blocked, it
says "This form needs JavaScript" and does nothing. The exception is a form with **Allow submissions
without JavaScript** on (`forms.allow_nojs`): its code keeps the `action` and a working button, so a
visitor without JavaScript is taken to the openSendForm address, which shows whether the message was
sent. That knowingly gives up the token's min-time bot check for those messages; the origin
allowlist, rate limits, honeypot and email validation still apply. A form with Turnstile cannot be
sent without JavaScript either way, so it gets the default code, and the setting is greyed out.
Its saved value is kept.

**The notice** (`<p data-osf-notice>`) says who uses the visitor's details, and that openSendForm
normally deletes its copy after delivery. It is plain HTML, so it can be read without JavaScript. Its
text is in a `<small>` element, which you can restyle.
*Website owner* on the form's page puts a name in it instead of "We", and *Privacy policy* adds a
link: a path such as `/privacy`, which works on every website address of the form, or a full https
address elsewhere. That link opens in a new tab, so that nobody loses what they typed.

**The consent tick box** is off by default. Most contact forms do not need it: use it only if you rely
on consent, for example for sensitive details. *Ask for consent with a tick box* adds a required,
unticked box named `consent`, with a text that you can change. The email then says "Consent: yes".
**The server accepts a message without the tick,** because websites with older embed code would otherwise
stop working. So a missing line in the email means that no consent was given there.

**When to copy it again.** An upgrade never forces you to. These settings are part of the code:
*Website owner*, *Privacy policy*, the consent tick box and its text, *Allow submissions without
JavaScript*, and turning Turnstile on or off. The bar on the form's page says so before you save, and
asks for the new code until you press *Mark as done*. *What changed* shows the old and new lines, so that
you can keep your own fields. The first copy of a form, with a button or by hand, records what the
website has; after that, *Mark as done* does.

**Connecting.** Nothing is requested from openSendForm or Cloudflare until someone clicks in the form,
moves into a field or presses Send; opening a link in the form does not count. Then the starter loads
`osf.js` and asks for a submit token. With `data-osf-load="near"`, and in code from before 0.10.0, it
does so when the form is within about one screen height. The connection counts as working only when
openSendForm itself answered with a token and, for a form with Turnstile, the widget has loaded.
A security check page from the hosting server does not count, whatever its status code. If someone
sends the form before that, the button says "Connecting" and the message goes out as soon as it can.

**When the connection fails** the visitor stays on your website, and nothing on the page moves. The form
keeps its place and its text. An overlay covers it, with a small dialog and two buttons: *Try again* and
*Back to form*. The rest of the page stays usable. A very small form grows just enough to fit the dialog.

The overlay never appears while someone is typing. It waits until they have not typed for two seconds,
leave the field or press Send. If the connection returns before that, nothing is shown. *Back to form*, or
Escape, goes back to the field used last, and the overlay stays away until the visitor sends again.

If the message was on its way and no answer came back, the dialog says "We could not confirm that
your message was sent", because it may have arrived.

*Try again* connects again and, if the visitor had pressed Send, sends the message. The form also
tries again by itself for a while, when the browser comes back online and when the tab is opened
again, but it never sends a message that way. When it gets through like this, the overlay fades out. If
Send was pressed before, a line by the button stays until the next send or the next failure:

| Before | The line |
| --- | --- |
| Send was pressed, but the message did not leave | Connected again. Your message has not been sent yet. Press Send to try again. |
| The message left and no answer came back | Connected again. We could not confirm your last message. Press Send to send it again. |

Code from before 0.13.0 keeps its panel beside the button. Copy the new code once to get the overlay.

`"Message sent"` is only ever shown when openSendForm confirmed it. The server silently drops
submissions faster than `MIN_SUBMIT_SECONDS` (3 by default), so the script waits until the token is
at least 4 seconds old, or one second more than that setting if this is longer. While sending there is a spinner; then
one message takes the place of the form: "Message sent", a line of text and *Send another*, which brings
back an empty form. It is at least as high as the form, so nothing below it moves. Field errors attach to their
input, and an expired token is replaced invisibly.

**Attributes** on the `<form>` tag:

| Attribute | Meaning |
| --- | --- |
| `data-osf-key`, `data-osf-url` | the form and the installation; filled in for you |
| `data-osf-embed` | the format of the embed code, now `3`; filled in for you |
| `data-osf-turnstile` | the form uses Turnstile, so the starter keeps a place free for the widget; filled in for you |
| `data-osf-load` | `focus`, as in the generated code: no request at all until someone uses the form. `near`, or no attribute: connect when the form is near the screen |
| `data-osf-theme` | `light`, `dark` or `system` (default) for the Turnstile widget. Read when the form connects |
| `data-osf-ui="none"` | no built-in UI; use the events below |
| `data-osf-layout="none"` | leave the button where your page puts it |

**The last row.** Below the last field come the consent tick box, if there is one, the notice, and one
row with your button at its right edge. With Turnstile, the box is at the left edge of that row, with
its bottom edge in line with the button's, and its place is kept free from the start. Until the form is
used, a dashed outline says "Security check starts when you use the form"; it goes when the widget is there. If the form is too
narrow for both, the button is below the box, at full width. Nothing moves when the form connects. The
widget has a fixed size (300 x 65 pixels, or 150 x 140 in a form under 300 pixels wide) and square corners:
never scale or style it. The width of the form decides, not that of the window. Your button keeps its own
styling; it is moved into a `<div class="osf-bar">`, so a CSS rule like `form > button` no longer matches
it. `data-osf-layout="none"` does not move the button, and puts the Turnstile box above it.

Code from before 0.12.0 keeps the layout it had: the button on the left, and the box on the right. Copy the
new code once to change it. Only code from before 0.10.0, which keeps no place free for the box, gets the new
row when a form with Turnstile connects.

**Confetti.** *Celebrate with confetti when a message is sent*, on the form's page, fires one short
burst from the *Send another* button. It is off by default and never changes the embed code. Its small script
is loaded from your installation, and only for forms that use it. There is no confetti for visitors
who prefer reduced motion, in a hidden tab or with `data-osf-ui="none"`.

**Forms added later.** Call `window.openSendForm.init()` after adding a form to the page. It is safe
to repeat, and runs by itself on Astro's `astro:page-load` event. A `<script>` that is inserted with
`innerHTML` does not run, so at least one starter must be in the page itself.

**Pages that block inline scripts.** With a Content Security Policy that forbids the starter, either
allow it by its hash or load the script directly instead. The form then works, with a message in the
form instead of the overlay, and connects when the page loads:

```html
<script src="https://forms.example.com/embed/osf.js" defer></script>
```

Browsers keep `osf.js` for an hour and then ask whether it has changed, so an upgrade reaches your
websites within the hour. An address that ends in `?v=...`, from older embed code, is kept for a year.

**Embed code from before the starter** (a form with an `action` and the script line above) keeps
working in the same way. But if `osf.js` itself is blocked, such a form still posts to the
openSendForm address. Copy the current code to your website to prevent that.

**Theming.** The dialog uses the page's own font and colours. Every class is `.osf-`-prefixed, no global
styles are touched, and these CSS variables can be set on the page:

| Variable | Controls |
| --- | --- |
| `--osf-accent` / `--osf-on-accent` | colour of the *Send another* button, and some of the confetti / the text on it. Without them it looks like the text around it |
| `--osf-error` | error text and field outline |
| `--osf-radius` | corner radius |
| `--osf-border` | the border of the dialog and its buttons |

It respects `prefers-reduced-motion`. The success message gets the focus, unless the visitor is typing
somewhere else, and is read out once. Variables that older versions used do nothing now.

**Events.** CustomEvents on the `<form>` element: `osf:ready` (connected, also after a failure),
`osf:submit`, `osf:success` (`detail.data` is the JSON response) and `osf:error` (`detail.code`,
`detail.message`). Besides the API's own codes, `osf:error` has one for each way to fail:

| Code | Meaning |
| --- | --- |
| `script_failed` | `osf.js` did not load |
| `token_failed` | no valid answer to the token request: blocked, offline, or the website address is not in the form's list |
| `turnstile_failed_to_load` | connected, but the Turnstile widget did not load |
| `maintenance` | openSendForm is being upgraded |
| `network_error` | no valid answer when sending, so the message may or may not have arrived |
| `turnstile_incomplete` | the visitor has not completed the security check |

Each connection fault also gives one browser console warning, with the page's origin.

There is a manual test checklist at `/embed/manual.html` (dev only). The browser tests are
`tests/browser/embed-resilience.mjs` and, for the form's page in the admin panel,
`tests/browser/form-page.mjs`; how to run them is at the top of each file.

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

The embed code keeps what the visitor typed, says that it cannot send, and connects again by
itself. A form posted without JavaScript gets the message as a page.

### `GET /v1/form/{form_key}/token`
Issues a short-lived submit token for a form. The request's `Origin` must
be in the form's allowlist. Returns `{"ok":true,"token":"<ts>.<hmac>","min_seconds":3}`, plus
`"turnstile":{"sitekey":"..."}` for a form with Turnstile and `"confetti":true` for a form with
confetti. `min_seconds` is `MIN_SUBMIT_SECONDS`:
how old the token must be when you submit with it.
Failures: `unknown_form` (unknown/inactive key), `origin_not_allowed`.
The embed JS calls this to connect the form, and again on `token_expired`.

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
`{"ok":true}` response - the submission is stored and retried by the
operator's `mail:retry` cron until it is delivered or its period is over. `From` is always the configured service
address; the submitter's `email` field, when valid, becomes `Reply-To` and
nothing else the submitter typed can reach a mail header. With no SMTP host
configured nothing is sent: submissions stay at `received` and are deleted after the
form's period.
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
*Scheduled tasks* step and the *Email settings* page now emit them with it already
added. Quiet runs print nothing when there is nothing to report, so you only
get an email when something changed: the canary started failing or recovered, a
form's delivery state changed, or the retry sweep actually re-sent something. A
problem that lasts is reported once, not on every run (from version 0.4.1). If you
set up cron before this change, re-copy the commands from *System > Email settings*.

**"The service address ... rejected the check message"?** Your From address is not
a mailbox that accepts mail. Create it as described under *The service mailbox*.

**"This is GitHub's 'Source code' download" on the Upgrade page?** Download
`osf-php-vX.Y.Z.zip` from the same release instead.

**A visitor sees "Your message was not sent" and a 405 error?** The browser
opened the submit URL as a page instead of posting the form. Check that the form
tag has `method="post"`, that its `action` starts with `https://` (an `http://`
address gets redirected, which drops the submission), and that the snippet is
not nested inside another form. A security check on the hosting server can cause it too: ask
your host to exempt the openSendForm address.

**A form says that it is not available, or that it cannot send?** It got no valid answer from
openSendForm. Open `/health` on the openSendForm address: it must show JSON. If you see a check page
("One moment, please" or similar), ask your host to exempt that address from its bot protection. If
`/health` is fine, check the form's website addresses.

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