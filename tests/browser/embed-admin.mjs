/*
 * OpenSendForm — what the admin panel says about embed code (REAL Firefox and Chromium).
 *
 * The form edit page marks the settings that change the embed code, warns while
 * they are edited, remembers a press of Copy, and shows a notice while the website
 * has older code. Everything but the live warning must also work without
 * JavaScript. The server side is tested in tests/Admin/EmbedNoticesTest.php.
 *
 * The script starts its own PHP server with a scratch database in a temporary
 * folder; your installation is not touched. Not part of `composer test` or CI.
 *
 *   npx playwright install firefox chromium
 *   node tests/browser/embed-admin.mjs [part of a test's name]
 *   node tests/browser/embed-admin.mjs --screenshots <folder>
 *
 * EXIT CODE: 0 iff every check passed in both browsers.
 */

import { execFileSync, spawn } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium, firefox } from 'playwright';

const ROOT = join(import.meta.dirname, '../..');
const WIDTHS = [280, 375, 768, 1280];
const PASSWORD = 'correct-horse-battery-staple';

const base = mkdtempSync(join(tmpdir(), 'osf-embed-admin-'));
const port = await new Promise((resolve) => {
  const probe = createServer().listen(0, '127.0.0.1', () => {
    const { port: free } = probe.address();
    probe.close(() => resolve(free));
  });
});
const HOST = `http://127.0.0.1:${port}`;
const OTHER = `http://localhost:${port}`;
const env = {
  ...process.env, OSF_BASE_DIR: base, DB_DSN: `sqlite:${base}/var/data/test.sqlite`, APP_ENV: 'dev', APP_SECRET: 'browser-test',
  // Every test signs in for its own session.
  RATE_LOGIN_PER_IP: '9999', RATE_LOGIN_PER_EMAIL: '9999',
  MAIL_ENABLED: '0', SMTP_HOST: '', UPDATE_CHECK_ENABLED: '0', PHP_CLI_SERVER_WORKERS: '8', XDEBUG_MODE: 'off',
};
const php = (code, ...args) => execFileSync('php', ['-r', `require '${ROOT}/vendor/autoload.php';
  use OpenSendForm\\Storage\\{Database, MigrationRunner}; use OpenSendForm\\Form\\FormRepository;
  $db = Database::connect(getenv('DB_DSN')); $repo = new FormRepository($db); ${code}`, '--', ...args], { env, encoding: 'utf8' });
mkdirSync(`${base}/var/data`, { recursive: true });
writeFileSync(`${base}/var/config.php`, '<?php return [];');
writeFileSync(`${base}/var/install.lock`, '');
php(`(new MigrationRunner($db, '${ROOT}/migrations'))->migrate();
  $hasher = new OpenSendForm\\Auth\\PasswordHasher(PASSWORD_BCRYPT);
  (new OpenSendForm\\Auth\\AdminRepository($db, $hasher, new OpenSendForm\\Auth\\RecoveryCodes($hasher)))->createAdmin('a@example.com', 'Admin', '${PASSWORD}');`);
const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'public/dev-router.php'], { cwd: ROOT, env, stdio: 'ignore', detached: true });
for (let i = 0; !(await fetch(`${HOST}/health`).then((r) => r.ok, () => false)); i++) {
  if (i > 50) throw new Error('The PHP server did not start.');
  await new Promise((r) => setTimeout(r, 100));
}

const newForm = (contact = '', nojs = false, turnstile = false) => Number(php(`
  $f = $repo->createForm('Contact', 'owner@example.com', ['https://example.com'], 3, true, $argv[2] === '1', $argv[1]);
  if ($argv[3] === '1') { $repo->setTurnstile($f['id'], 'site', 'secret'); } echo $f['id'];`, contact, nojs ? '1' : '0', turnstile ? '1' : '0'));
const record = (id) => JSON.parse(php("echo json_encode($repo->findById((int) $argv[1])['embed_copied']);", String(id)));
/** As if the code was copied from an older version: only the starter differs. */
const upgrade = (id) => php(`$r = $repo->findById((int) $argv[1])['embed_copied']; $r['fingerprint'] = $r['script'] = str_repeat('0', 64);
  $repo->setEmbedCopied((int) $argv[1], $r);`, String(id));
const legacy = (id) => php("$db->execute('UPDATE forms SET embed_notice = 1 WHERE id = :id', ['id' => (int) $argv[1]]);", String(id));

const equal = (what, actual, expected) => {
  if (JSON.stringify(actual) !== JSON.stringify(expected)) throw new Error(`${what}: expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`);
};
const ok = (what, value) => { if (!value) throw new Error(what); };

async function admin(browser, options = {}, host = HOST) {
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, ...options });
  // Pages of one browser share the clipboard, so keep each page's copies apart.
  await context.addInitScript(() => {
    if (navigator.clipboard) navigator.clipboard.writeText = async (text) => { window.copiedText = text; };
  });
  const page = await context.newPage();
  page.setDefaultTimeout(10000);
  await page.goto(`${host}/admin/login`);
  await page.fill('[name=email]', 'a@example.com');
  await page.fill('[name=password]', PASSWORD);
  await page.click('main button[type=submit], form button[type=submit]');
  await page.waitForURL(`${host}/admin`);
  return page;
}
const edit = (page, id, host = HOST) => page.goto(`${host}/admin/forms/${id}/edit`);
const save = (page) => page.getByRole('button', { name: 'Save changes' }).click();
const amber = (page) => page.locator('#embed-notice');
const warnings = (page) => page.locator('.osf-embed-warning').evaluateAll((all) => all.filter((n) => n.textContent).map((n) => n.dataset.embedWarning));
const copied = (page) => page.waitForResponse((r) => r.url().endsWith('/embed/copied'));
const CHANGED = 'Saved. Your website code has changed. Copy it again and update your website.';
const UNCHANGED = 'Saved. Your website code has not changed.';

const tests = {
  async 'warns beside a setting while it is edited'(b) {
    const page = await admin(b);
    await edit(page, newForm('hi@example.com'));
    equal('at first', await warnings(page), []);
    await page.fill('#name', 'Other');
    await page.check('#confetti');
    await page.fill('#recipient', 'x@example.com');
    equal('other settings', await warnings(page), []);
    await page.fill('#contact_email', 'new@example.com');
    equal('contact', await warnings(page), ['contact']);
    equal('text', await page.locator('[data-embed-warning=contact]').innerText(), 'Saving this will change your embed code.');
    await page.fill('#contact_email', 'hi@example.com');
    equal('back again', await warnings(page), []);
    await page.fill('#website_owner', 'Example Ltd');
    await page.fill('#privacy_url', 'https://example.com/privacy');
    await page.fill('#consent_label', 'Yes.');
    equal('owner and policy, but not the text of a box that is off', await warnings(page), ['owner', 'privacy']);
    await page.check('#consent');
    equal('and the tick box', await warnings(page), ['owner', 'privacy', 'consent']);
    await page.uncheck('#consent');
    await page.fill('#website_owner', ' ');
    await page.fill('#privacy_url', '');
    equal('all back again', await warnings(page), []);
    ok('Turnstile mark', await page.locator('[data-embed-mark]').isVisible());
    await page.check('#allow_nojs');
    equal('without JavaScript', await warnings(page), ['nojs']);
    // With Turnstile, sending without JavaScript is not in the code.
    await page.fill('#turnstile_sitekey', 'site');
    equal('half a pair', await warnings(page), ['nojs']);
    await page.fill('#turnstile_secret', 'secret');
    equal('both together', await warnings(page), ['turnstile']);

    await edit(page, newForm('', true, true));
    await page.fill('#turnstile_sitekey', '');
    equal('Turnstile off', await warnings(page), ['turnstile']);
    await page.uncheck('#allow_nojs');
    equal('and the option too', await warnings(page), ['turnstile']);
    await edit(page, newForm('', false, true));
    await page.fill('#turnstile_sitekey', '');
    equal('Turnstile off without the option', await warnings(page), ['turnstile']);
    await page.fill('#turnstile_sitekey', 'site');
    equal('and on again', await warnings(page), []);
  },
  async 'Copy is remembered, and the notice comes and goes'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    let answer = copied(page);
    await page.getByRole('button', { name: 'Copy embed code' }).click();
    equal('recorded', (await answer).status(), 204);
    await page.locator('[data-embed-status]').getByText('This page will tell you').waitFor();
    equal('address', record(id).url, HOST);
    const code = await page.locator('#embed > pre').innerText();
    equal('clipboard', (await page.evaluate(() => window.copiedText)).trim(), code.trim());

    await page.fill('#contact_email', 'hi@example.com');
    await save(page);
    await page.getByText(CHANGED).waitFor();
    await page.locator('.osf-flash--success').getByRole('link', { name: 'Go to the embed code' }).click();
    ok('at the code', page.url().endsWith('#embed') && await page.locator('#embed-heading').isVisible());
    await page.goto(`${HOST}/admin/forms`);
    await page.getByRole('row').filter({ has: page.locator(`a[href="/admin/forms/${id}/edit"]`) }).getByText('embed code changed').waitFor();

    await edit(page, id);
    ok('amber', await amber(page).isVisible());
    answer = copied(page);
    await amber(page).getByRole('button', { name: 'Copy: The opening form tag' }).click();
    equal('recorded', (await answer).status(), 204);
    await amber(page).waitFor({ state: 'detached' });
    equal('focus is not lost', await page.evaluate(() => document.activeElement.matches('[data-embed-status]')), true);
    await edit(page, id);
    equal('gone for good', await amber(page).count(), 0);
  },
  async 'Copy AI instructions: the whole text, and it counts as copying the code'(b) {
    const page = await admin(b);
    const id = newForm('hi@example.com');
    const press = async () => {
      const answer = copied(page);
      await page.getByRole('button', { name: 'Copy AI instructions' }).click();
      equal('recorded', (await answer).status(), 204);
    };
    await edit(page, id);
    await press();
    await page.locator('[data-embed-status]').getByText('This page will tell you').waitFor();
    equal('address', record(id).url, HOST);
    const text = await page.evaluate(() => window.copiedText);
    const code = await page.locator('#embed > pre').textContent();
    ok('the exact embed code', text.includes('````html\n' + code + '````\n'));
    ok('the whole file', text.endsWith(readFileSync(join(ROOT, 'templates/embed/osf-integration.md'), 'utf8')));
    ok('not the recipient', !text.includes('owner@example.com'));

    await page.fill('#contact_email', '');
    await save(page);
    await page.getByText(CHANGED).waitFor();
    ok('amber', await amber(page).isVisible());
    await press();
    await amber(page).waitFor({ state: 'detached' });
    ok('the new code', !(await page.evaluate(() => window.copiedText)).includes('data-osf-contact="hi@'));
    await edit(page, id);
    equal('gone for good', await amber(page).count(), 0);
  },
  async 'without JavaScript: the AI instructions can be opened and selected'(b) {
    const page = await admin(b, { javaScriptEnabled: false });
    const id = newForm();
    await edit(page, id);
    const text = page.locator('.osf-ai-instructions pre');
    ok('closed at first', await text.isHidden());
    await page.getByText('Show the AI instructions').click();
    ok('open', await text.isVisible());
    ok('form and file', /osf_[0-9a-f]+[\s\S]*# Add an openSendForm form to a website[\s\S]*More help/.test(await text.innerText()));
    await page.locator('#embed-copied button').click();
    await page.getByText('Noted. This page will tell you').waitFor();
    equal('recorded', record(id).url, HOST);
  },
  async 'the owner, the policy and the tick box: saved, offered, copied'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    ok('recommended', await page.getByText('add the address of your privacy policy').isVisible());
    let answer = copied(page);
    await page.getByRole('button', { name: 'Copy embed code' }).click();
    await answer;
    await page.fill('#website_owner', 'Example Ltd');
    await page.fill('#privacy_url', 'https://example.com/privacy');
    await page.check('#consent');
    await save(page);
    await page.getByText(CHANGED).waitFor();
    equal('no advice any more', await page.getByText('add the address of your privacy policy').count(), 0);
    equal('no warnings after saving', await warnings(page), []);
    const code = await page.locator('#embed > pre').innerText();
    ok('notice', code.includes('<p data-osf-notice>Example Ltd will use') && code.includes('<a href="https://example.com/privacy"'));
    ok('tick box', code.includes('name="consent" value="yes" required> I agree that Example Ltd may'));
    const buttons = amber(page).getByRole('button', { name: /^Copy: / });
    equal('parts', await buttons.count(), 2);
    await buttons.nth(0).click();
    answer = copied(page);
    await buttons.nth(1).click();
    equal('recorded', (await answer).status(), 204);
    await amber(page).waitFor({ state: 'detached' });
    await page.fill('#consent_label', 'Yes.');
    equal('the text counts now', await warnings(page), ['consent']);
  },
  async 'separate parts count only when all of them are copied'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    let answer = copied(page);
    await page.getByRole('button', { name: 'Copy embed code' }).click();
    await answer;
    await page.check('#allow_nojs');
    await save(page);
    let sent = 0;
    page.on('request', (r) => { if (r.url().endsWith('/embed/copied')) sent++; });
    const buttons = amber(page).getByRole('button', { name: /^Copy: / });
    equal('parts', await buttons.count(), 2);
    ok('a line to remove', await amber(page).getByText('Remove this line').isVisible());
    await buttons.nth(0).click();
    await page.waitForTimeout(300);
    equal('not yet', [sent, await amber(page).count()], [0, 1]);
    await buttons.nth(1).click();
    await amber(page).waitFor({ state: 'detached' });
    equal('recorded', [sent, record(id).nojs], [1, true]);
  },
  async 'code that changed in another tab is not recorded'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    const tab = await page.context().newPage();
    await edit(tab, id);
    await tab.fill('#contact_email', 'hi@example.com');
    await save(tab);
    await tab.getByText(CHANGED).waitFor();
    await page.getByRole('button', { name: 'Copy embed code' }).click();
    await page.getByText('Reload the page and copy it again.').waitFor();
    equal('nothing recorded', record(id), null);
  },
  async 'without JavaScript: every notice and button'(b) {
    const page = await admin(b, { javaScriptEnabled: false });
    const id = newForm();
    legacy(id);
    await edit(page, id);
    await page.getByText('Embed code was improved in version 0.6.0.').waitFor();
    await page.getByRole('button', { name: 'Dismiss' }).click();
    equal('dismissed', await page.getByText('Embed code was improved').count(), 0);
    await page.locator('#embed-copied button').click();
    await page.getByText('Noted. This page will tell you').waitFor();

    await page.fill('#name', 'Other');
    await save(page);
    await page.getByText(UNCHANGED).waitFor();
    equal('no notice', await amber(page).count(), 0);
    await page.fill('#contact_email', 'hi@example.com');
    await save(page);
    await page.getByText(CHANGED).waitFor();
    ok('the new form tag can be selected', (await amber(page).locator('pre').innerText()).includes('data-osf-contact="hi@example.com"'));
    await amber(page).getByRole('button', { name: 'I have copied it' }).click();
    equal('gone', await amber(page).count(), 0);

    upgrade(id);
    await edit(page, id);
    ok('neutral', await page.getByText('Newer embed code is available. Your current code keeps working.').isVisible());
    equal('no amber', await amber(page).count(), 0);
  },
  async 'another address: a note that names both'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    const answer = copied(page);
    await page.getByRole('button', { name: 'Copy embed code' }).click();
    await answer;
    const other = await admin(b, {}, OTHER);
    await edit(other, id, OTHER);
    const note = await other.locator('[data-embed-notice]').innerText();
    ok('both addresses', note.includes(HOST) && note.includes(OTHER));
    equal('no amber', await amber(other).count(), 0);
    await other.context().close();
  },
};
for (const width of WIDTHS) {
  tests[`${width}px wide: nothing wider than the page`] = async (b) => {
    const page = await admin(b, { viewport: { width, height: 900 } });
    const id = newForm();
    await edit(page, id);
    const answer = copied(page);
    await page.getByRole('button', { name: 'Copy embed code' }).click();
    await answer;
    await page.check('#allow_nojs');
    await page.fill('#contact_email', 'someone.with.a.long.address@subdomain.example.com');
    equal('warnings', await warnings(page), ['contact', 'nojs']);
    /** Nothing sticks out of the page, and nothing in the notices out of its box. */
    const fits = () => page.evaluate(() => {
      const wide = document.documentElement.scrollWidth - innerWidth;
      const out = [...document.querySelectorAll('.osf-flash *, .osf-table--forms .osf-badge')].filter((n) => !n.closest('pre,svg')).filter((n) => {
        const box = n.closest('td,.osf-flash').getBoundingClientRect(), r = n.getBoundingClientRect();
        return r.width && (r.right > box.right + 1 || r.left < box.left - 1);
      }).map((n) => n.outerHTML.slice(0, 80));
      return [wide > 0 ? wide : 0, out];
    });
    await page.getByText('Show the AI instructions').click();
    equal('while editing', await fits(), [0, []]);
    await save(page);
    ok('amber', await amber(page).isVisible());
    equal('after saving', await fits(), [0, []]);
    await page.goto(`${HOST}/admin/forms`);
    ok('badge', await page.getByText('embed code changed').first().isVisible());
    equal('list', await fits(), [0, []]);
  };
}

async function screenshots(folder) {
  mkdirSync(folder, { recursive: true });
  const b = await chromium.launch();
  let count = 0;
  for (const theme of ['light', 'dark']) {
    const page = await admin(b, { viewport: { width: 1100, height: 760 }, deviceScaleFactor: 2 });
    await page.evaluate((t) => localStorage.setItem('osf-theme', t), theme);
    const shot = async (name) => { await page.screenshot({ path: join(folder, `${name}-${theme}.png`) }); count++; };
    const copy = async () => { const answer = copied(page); await page.getByRole('button', { name: 'Copy embed code' }).click(); await answer; };
    const id = newForm();
    legacy(id);
    await edit(page, id);
    await shot('notice-before-0.6.0');
    await copy();
    await page.evaluate(() => scrollTo(0, 0));
    await shot('notice-copied');
    await page.locator('#embed').scrollIntoViewIfNeeded();
    await page.evaluate(() => document.querySelector('#embed').scrollIntoView());
    await shot('embed-panel');
    await edit(page, id);
    await page.fill('#contact_email', 'hello@example.com');
    await page.check('#allow_nojs');
    await page.locator('#contact_email').evaluate((n) => n.closest('.osf-field').scrollIntoView({ block: 'center' }));
    await shot('warning-contact-while-editing');
    await page.locator('#allow_nojs').evaluate((n) => n.closest('.osf-field').scrollIntoView({ block: 'center' }));
    await shot('warning-javascript-and-marks');
    await page.uncheck('#allow_nojs');
    await save(page);
    await shot('saved-changed-and-amber-notice');
    await page.goto(`${HOST}/admin/forms`);
    await shot('forms-list-badge');
    await edit(page, id);
    await copy();
    await page.check('#allow_nojs');
    await save(page);
    await edit(page, id);
    await shot('amber-notice-several-parts');
    await copy();
    await page.fill('#name', 'Contact us');
    await save(page);
    await shot('saved-not-changed');
    upgrade(id);
    await edit(page, id);
    await shot('notice-newer-code');
    await copy();
    php("$r = $repo->findById((int) $argv[1])['embed_copied']; $r['url'] = 'https://forms.example.com'; $f = $repo->findById((int) $argv[1]); $r['fingerprint'] = OpenSendForm\\Embed\\EmbedStatus::fingerprint($f, $r['url']); $repo->setEmbedCopied((int) $argv[1], $r);", String(id));
    await edit(page, id);
    await shot('notice-other-address');
    await page.context().close();
  }
  await b.close();
  console.log(`${count} screenshots in ${folder}`);
}

let failed = 0;
try {
  if (process.argv[2] === '--screenshots') {
    await screenshots(process.argv[3]);
  } else {
    const wanted = Object.entries(tests).filter(([name]) => name.includes(process.argv[2] ?? ''));
    await Promise.all([firefox, chromium].map(async (engine) => {
      const browser = await engine.launch();
      const queue = [...wanted];
      let passed = 0;
      await Promise.all(Array.from({ length: 4 }, async () => {
        for (let next; (next = queue.shift());) {
          await next[1](browser).then(() => { passed++; }, (e) => {
            failed++;
            console.log(`FAILED ${engine.name()}: ${next[0]}\n  ${e.message.slice(0, 600)}`);
          });
        }
      }));
      console.log(`${engine.name()} ${browser.version()}: ${passed} of ${wanted.length} passed`);
      await browser.close();
    }));
  }
} finally {
  process.kill(-server.pid); // and its workers, which would live on
  rmSync(base, { recursive: true, force: true });
}
process.exit(failed ? 1 : 0);
