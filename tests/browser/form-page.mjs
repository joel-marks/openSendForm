/*
 * OpenSendForm — the page of a form in the admin panel (REAL Firefox and Chromium).
 *
 * The bar that says what to do next, in every state; leaving with unsaved changes;
 * both kinds of switch; the fields that show with others; the code box and what a
 * copy does; the layout. With and without JavaScript. The server side is tested in
 * tests/Admin/FormBarTest.php.
 *
 * The script starts its own PHP server with a scratch database in a temporary
 * folder; your installation is not touched. Not part of `composer test` or CI.
 *
 *   npx playwright install firefox chromium
 *   node tests/browser/form-page.mjs [part of a test's name]
 *   node tests/browser/form-page.mjs --screenshots <folder>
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
const THEMES = ['light', 'dark'];
const PASSWORD = 'correct-horse-battery-staple';

const base = mkdtempSync(join(tmpdir(), 'osf-form-page-'));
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

const newForm = (nojs = false, turnstile = false) => Number(php(`
  $f = $repo->createForm('Contact', 'owner@example.com', ['https://example.com'], 3, true, $argv[1] === '1');
  if ($argv[2] === '1') { $repo->setTurnstile($f['id'], 'site', 'secret'); } echo $f['id'];`, nojs ? '1' : '0', turnstile ? '1' : '0'));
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
    document.addEventListener('copy', () => { window.copiedByHand = String(getSelection()); });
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
/** The bar's button with JavaScript, and the one at the bottom without. */
const save = (page) => page.locator('button[type=submit]:visible', { hasText: /^\s*Save\s*$/ }).last().click();
/** What the bar says, or null without one. */
const bar = async (page) => (await page.locator('.osf-bar').isVisible()
  ? (await page.locator('.osf-bar-row:visible > p').innerText()).replace(/\s+/g, ' ').trim() : null);
const barButtons = (page) => page.locator('.osf-bar-row:visible .osf-bar-buttons :is(button, [role=button])').evaluateAll((all) => all.filter((n) => n.offsetWidth).map((n) => n.textContent.trim()));
/** Away from unsaved changes, without the question. */
const leave = (page) => page.locator('[data-discard]').click();
/** At the end of the name, key by key: browsers ask before leaving only after a real key. */
const type = async (page, text) => { await page.locator('#name').evaluate((n) => { n.focus(); n.setSelectionRange(99, 99); }); await page.locator('#name').pressSequentially(text); };
const COPY = { name: 'Copy the embed code' };
const code = (page) => page.locator('#embed-code');
const toggle = (page) => page.locator('[data-code-toggle]');
/** Press the copy button in the code box, and wait until the server knows. */
const copyCode = async (page) => {
  const answer = copied(page);
  await page.getByRole('button', COPY).click();
  equal('recorded', (await answer).status(), 204);
};
/** Requests that record a copy. */
const counter = (page) => {
  const seen = { count: 0 };
  page.on('request', (r) => { if (r.url().endsWith('/embed/copied')) seen.count++; });
  return seen;
};
const copied = (page) => page.waitForResponse((r) => r.url().endsWith('/embed/copied'));
const UNSAVED = 'Unsaved changes.';
const WILL = 'Your website will need new code after saving.';
const NEEDS = 'Your website needs the new code.';
const COPIED = 'Copied. Update your website, then press Mark as done.';

const tests = {
  async 'unsaved: comes with a change, and goes when everything is set back'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    await copyCode(page);
    equal('at first', await bar(page), null);
    ok('the bar replaces the button at the bottom', !(await page.locator('[data-form-actions]').isVisible()));
    const changes = {
      name: () => page.fill('#name', 'Other'), days: () => page.locator('label[for=retention_days_5]').click(),
      confetti: () => page.check('#confetti'), recipient: () => page.fill('#recipient', 'x@example.com'),
      origins: () => page.fill('#origins', 'https://example.com\nexample.org'), secret: async () => { await page.check('#turnstile_on'); await page.fill('#turnstile_secret', 'x'); },
      nojs: () => page.check('#allow_nojs'), owner: () => page.fill('#website_owner', 'Example Ltd'), consent: () => page.check('#consent'), policy: () => page.fill('#privacy_url', 'privacy'),
      turnstile: () => page.check('#turnstile_on'),
    };
    const back = {
      name: () => page.fill('#name', ' Contact '), days: () => page.locator('label[for=retention_days_3]').click(),
      confetti: () => page.uncheck('#confetti'), recipient: () => page.fill('#recipient', 'owner@example.com'),
      origins: () => page.fill('#origins', 'https://example.com\n'), secret: async () => { await page.fill('#turnstile_secret', ''); await page.uncheck('#turnstile_on'); },
      nojs: () => page.uncheck('#allow_nojs'), owner: () => page.fill('#website_owner', ''), consent: () => page.uncheck('#consent'), policy: () => page.fill('#privacy_url', ''),
      turnstile: () => page.uncheck('#turnstile_on'),
    };
    const code = ['secret', 'nojs', 'owner', 'consent', 'policy', 'turnstile'];
    for (const name of Object.keys(changes)) {
      await changes[name]();
      equal(name, await bar(page), code.includes(name) ? `${UNSAVED} ${WILL}` : UNSAVED);
      equal('buttons', await barButtons(page), ['Save', 'Discard']);
      await back[name]();
      equal(`${name}, back`, await bar(page), null);
    }
    // A setting that is not in the code because another one is off.
    await page.check('#consent');
    await page.fill('#consent_label', 'Yes.');
    await page.uncheck('#consent');
    equal('only the hidden text', await bar(page), UNSAVED);
    // Never copied: no website to update.
    await leave(page);
    await edit(page, newForm());
    await page.check('#allow_nojs');
    equal('never copied', await bar(page), UNSAVED);
  },
  async 'Save, Discard, and Saved goes by itself'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    await page.fill('#name', 'Other');
    await page.getByRole('link', { name: 'Discard' }).or(page.getByRole('button', { name: 'Discard' })).click();
    await page.waitForFunction(() => document.querySelector('#name').value === 'Contact');
    equal('discarded', await bar(page), null);

    await page.fill('#name', 'Other');
    await save(page);
    await page.waitForFunction(() => document.querySelector('h1').textContent === 'Other');
    equal('saved', await bar(page), 'Saved.');
    await page.waitForTimeout(2500);
    equal('still there', await bar(page), 'Saved.');
    await page.waitForFunction(() => document.querySelector('.osf-bar').hidden, null, { timeout: 4000 });
    // Enter in a field saves too.
    await page.fill('#name', 'Third');
    await page.locator('#name').press('Enter');
    await page.waitForFunction(() => document.querySelector('h1').textContent === 'Third');
    // A change while Saved is shown.
    await page.fill('#name', 'Fourth');
    equal('unsaved wins', await bar(page), UNSAVED);
    await page.fill('#name', 'Third');
    equal('and Saved is over', await bar(page), null);
  },
  async 'a refused save keeps what was typed and stays unsaved'(b) {
    for (const javaScriptEnabled of [true, false]) {
      const page = await admin(b, { javaScriptEnabled });
      const id = newForm();
      await edit(page, id);
      await page.fill('#name', 'Typed');
      await page.fill('#privacy_url', 'ftp://example.com');
      await save(page);
      await page.getByText('The privacy policy must be a page on your website').waitFor();
      equal('typed', await page.inputValue('#name'), 'Typed');
      equal('bar', await bar(page), UNSAVED);
      equal('buttons', await barButtons(page), ['Save', 'Discard']);
      await page.fill('#privacy_url', '/privacy');
      await page.locator('.osf-bar button', { hasText: 'Save' }).click();
      await page.waitForFunction(() => document.querySelector('h1').textContent === 'Typed').catch(() => page.locator('h1', { hasText: 'Typed' }).waitFor());
      equal('then saved', await bar(page), 'Saved.');
      await page.context().close();
    }
  },
  async 'leaving with unsaved changes asks first, and only then'(b) {
    const page = await admin(b);
    const id = newForm();
    let asked = 0;
    let stay = true;
    page.on('dialog', async (d) => { asked++; equal('type', d.type(), 'beforeunload'); await (stay ? d.dismiss() : d.accept()); });
    const forms = () => page.getByRole('link', { name: 'Forms', exact: true }).first();
    const go = async () => { await forms().click(); await page.waitForURL(`${HOST}/admin/forms`); };
    await edit(page, id);
    await go();
    equal('nothing changed', asked, 0);
    await edit(page, id);
    await type(page, 'x');
    await forms().click({ noWaitAfter: true });
    await page.waitForTimeout(500);
    equal('asked, and stayed', [asked, page.url(), await page.inputValue('#name')], [1, `${HOST}/admin/forms/${id}/edit`, 'Contactx']);
    // The switch at the top would lose the changes too.
    await page.locator('.osf-active-switch button').click({ noWaitAfter: true });
    await page.waitForTimeout(500);
    equal('the switch', [asked, page.url()], [2, `${HOST}/admin/forms/${id}/edit`]);
    await page.fill('#name', 'Contact');
    await go();
    equal('set back', asked, 2);
    await edit(page, id);
    await type(page, 'x');
    await save(page);
    await page.locator('h1', { hasText: 'Contactx' }).waitFor();
    equal('saving', asked, 2);
    await type(page, 'y');
    await page.locator('[data-discard]').click();
    await page.waitForFunction(() => document.querySelector('#name').value === 'Contactx');
    equal('discarding', asked, 2);
    await type(page, 'z');
    stay = false;
    await go();
    equal('left', asked, 3);
    // A new form does not ask.
    await page.goto(`${HOST}/admin/forms/new`);
    await type(page, 'z');
    await go();
    equal('new form', asked, 3);
  },
  async 'new code: stays until Mark as done, also after copying and reloading'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    await copyCode(page);
    await page.locator('[data-embed-status]').getByText('This page will tell you').waitFor();
    equal('address', record(id).url, HOST);
    await page.fill('#website_owner', 'Example Ltd');
    await save(page);
    await page.locator('.osf-bar', { hasText: NEEDS }).waitFor();
    equal('buttons', await barButtons(page), ['Copy code', 'What changed', 'Mark as done']);
    await page.waitForTimeout(4500);
    equal('stays', (await bar(page)).replace('Saved. ', ''), NEEDS);

    const before = record(id);
    const sent = counter(page);
    await page.getByRole('button', { name: 'Copy code' }).click();
    equal('copied', await bar(page), COPIED);
    equal('clipboard', await page.evaluate(() => window.copiedText), await code(page).textContent());
    ok('new code', (await page.evaluate(() => window.copiedText)).includes('Example Ltd'));
    await page.fill('#name', 'Other');
    equal('unsaved is more important', await bar(page), UNSAVED);
    await page.fill('#name', 'Contact');
    equal('and then the copied text again', await bar(page), COPIED);
    await page.reload();
    equal('after reloading', await bar(page), NEEDS);
    for (const name of ['Copy the embed code', 'Copy AI instructions']) {
      await page.getByRole('button', { name }).click();
      equal(name, await bar(page), COPIED);
      await page.reload();
    }
    equal('nothing recorded', [sent.count, record(id)], [0, before]);
    await page.goto(`${HOST}/admin/forms`);
    await page.getByRole('row').filter({ has: page.locator(`a[href="/admin/forms/${id}/edit"]`) }).getByText('embed code changed').waitFor();
    await edit(page, id);
    await page.getByRole('button', { name: 'Mark as done' }).click();
    await page.locator('.osf-bar', { hasText: 'Done.' }).waitFor();
    equal('recorded', record(id).owner, 'Example Ltd');
    await edit(page, id);
    equal('gone for good', await bar(page), null);
  },
  async 'newer code: neutral, with the same buttons, with and without JavaScript'(b) {
    for (const javaScriptEnabled of [true, false]) {
      const page = await admin(b, { javaScriptEnabled });
      for (const make of [legacy, upgrade]) {
        const id = newForm();
        if (make === upgrade) {
          legacy(id);
          await edit(page, id);
          await page.getByRole('button', { name: 'Mark as done' }).click();
          await page.locator('.osf-bar', { hasText: 'Done.' }).waitFor();
        }
        make(id);
        await edit(page, id);
        equal('text', await bar(page), 'Newer code is available. Your current code keeps working.');
        equal('tone', await page.locator('.osf-bar').getAttribute('data-tone'), 'info');
        equal('buttons', await barButtons(page), [...(javaScriptEnabled ? ['Copy code'] : []), 'What changed', 'Mark as done']);
        if (!javaScriptEnabled) ok('the way to the code', await page.getByRole('link', { name: 'Go to the code' }).isVisible());
        await page.getByRole('button', { name: 'What changed' }).click();
        await page.locator('#bar-changes').getByText(make === legacy ? 'Replace all of the code.' : 'Replace the script.').waitFor();
        await page.getByRole('button', { name: 'Mark as done' }).click();
        await page.locator('.osf-bar', { hasText: 'Done.' }).waitFor();
        equal('recorded', record(id).url, HOST);
      }
      await page.context().close();
    }
  },
  async 'What changed: old and new lines, Copy for each part, by keyboard'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    await copyCode(page);
    await page.check('#allow_nojs');
    await page.fill('#website_owner', 'Example Ltd');
    await save(page);
    await page.locator('.osf-bar', { hasText: NEEDS }).waitFor();
    const button = page.getByRole('button', { name: 'What changed' });
    const panel = page.locator('#bar-changes');
    ok('closed', !(await panel.isVisible()) && await button.getAttribute('aria-expanded') === 'false');
    await button.focus();
    await page.keyboard.press('Enter');
    ok('open, on the same page', await panel.isVisible() && await button.getAttribute('aria-expanded') === 'true' && !page.url().includes('changes'));
    const text = await panel.innerText();
    for (const line of ['- <button type="submit" disabled>Send</button>', '+ <button type="submit">Send</button>', '- <p data-osf-notice><small>We will', '+ <p data-osf-notice><small>Example Ltd will', 'can stay']) {
      ok(line, text.includes(line));
    }
    const copies = panel.getByRole('button', { name: /^Copy: / });
    equal('a copy button for each part with a new line', await copies.count(), 3);
    await panel.getByRole('button', { name: 'Copy: The button' }).click();
    equal('clipboard', await page.evaluate(() => window.copiedText), '<button type="submit">Send</button>');
    equal('text', await bar(page), COPIED);
    ok('still open', await panel.isVisible());
    await page.fill('#name', 'Other');
    ok('not with unsaved changes', !(await panel.isVisible()));
    await page.fill('#name', 'Contact');
    ok('open again', await panel.isVisible());
    await button.click();
    ok('closed again', !(await panel.isVisible()));
  },
  async 'another address: a note that names both, and the bar keeps the old one'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    await copyCode(page);
    const other = await admin(b, {}, OTHER);
    await edit(other, id, OTHER);
    const note = await other.locator('#embed .osf-flash').innerText();
    ok('both addresses', note.includes(HOST) && note.includes(OTHER));
    equal('no bar', await bar(other), null);
    await other.check('#allow_nojs');
    await save(other);
    await other.locator('.osf-bar', { hasText: NEEDS }).waitFor();
    await other.getByRole('button', { name: 'Copy code' }).click();
    ok('the address of the website', (await other.evaluate(() => window.copiedText)).includes(`data-osf-url="${HOST}"`));
    // The code that was copied last is the code that is marked as done.
    await other.getByRole('button', COPY).click();
    ok('this address', (await other.evaluate(() => window.copiedText)).includes(`data-osf-url="${OTHER}"`));
    await other.getByRole('button', { name: 'Mark as done' }).click();
    await other.locator('.osf-bar', { hasText: 'Done.' }).waitFor();
    equal('recorded', record(id).url, OTHER);
    await other.context().close();
  },
  async 'code that changed in another tab is not recorded'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    const tab = await page.context().newPage();
    const change = async (owner) => {
      await edit(tab, id);
      await tab.fill('#website_owner', owner);
      await save(tab);
      await tab.locator('.osf-bar', { hasText: 'Saved.' }).waitFor();
    };
    await change('One');
    await page.getByRole('button', COPY).click();
    await page.getByText('Reload the page and copy it again.').waitFor();
    equal('nothing recorded', record(id), null);
    await edit(page, id);
    await copyCode(page);
    await change('Two');
    await edit(page, id);
    await change('Three');
    await page.getByRole('button', { name: 'Mark as done' }).click();
    await page.getByText('The code has changed since you opened this page.').waitFor();
    equal('still the first', record(id).owner, 'One');
  },
  async 'Active: at once, with a question before it stops'(b) {
    for (const javaScriptEnabled of [true, false]) {
      const page = await admin(b, { javaScriptEnabled });
      const id = newForm();
      const active = () => php("echo $repo->findById((int) $argv[1])['is_active'];", String(id));
      await edit(page, id);
      const button = page.getByRole('switch', { name: 'Active' });
      equal('on', [await button.getAttribute('aria-checked'), await page.locator('.osf-active-switch').innerText()], ['true', 'Active']);
      await button.focus();
      await page.keyboard.press('Space');
      await page.getByRole('heading', { level: 1 }).filter({ hasNotText: /^Contact$/ }).waitFor();
      equal('not yet', active(), '1');
      await page.getByRole('link', { name: 'Cancel' }).or(page.getByRole('button', { name: 'Cancel' })).click();
      await page.waitForURL(/\/edit$/);
      equal('cancelled', active(), '1');
      await button.click();
      await page.locator('main form[action$="/disable"] button').click();
      await page.waitForURL(/\/edit$/);
      equal('off', [active(), await button.getAttribute('aria-checked'), await page.locator('.osf-active-switch').innerText()], ['0', 'false', 'Paused']);
      await button.click();
      await page.locator('.osf-active-switch', { hasText: 'Active' }).waitFor();
      equal('on again, without a question', active(), '1');
      await page.context().close();
    }
  },
  async 'both switches: square, sliding, colours, focus and reduced motion'(b) {
    for (const theme of THEMES) {
      const page = await admin(b);
      await page.evaluate((t) => localStorage.setItem('osf-theme', t), theme);
      await edit(page, newForm());
      const look = (selector) => page.locator(selector).evaluate((n) => {
        const box = n.getBoundingClientRect(), s = getComputedStyle(n), t = getComputedStyle(n, '::before');
        const rgb = (c) => { const x = Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d'); x.fillStyle = c; x.fillRect(0, 0, 1, 1); return [...x.getImageData(0, 0, 1, 1).data].slice(0, 3); };
        const light = (c) => rgb(c).reduce((sum, v, i) => { const x = v / 255; return sum + [0.2126, 0.7152, 0.0722][i] * (x <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4); }, 0);
        const ratio = (p, q) => { const [x, y] = [light(p), light(q)].sort((m, k) => k - m); return (x + 0.05) / (y + 0.05); };
        let behind = n.parentElement; while (getComputedStyle(behind).backgroundColor === 'rgba(0, 0, 0, 0)') behind = behind.parentElement;
        const surface = getComputedStyle(behind).backgroundColor;
        return { w: box.width, h: box.height, radius: parseFloat(s.borderTopLeftRadius), thumbRadius: parseFloat(t.borderTopLeftRadius), thumb: [parseFloat(t.width), parseFloat(t.height)],
          track: rgb(s.backgroundColor), x: new DOMMatrix(t.transform === 'none' ? undefined : t.transform).m41 + (parseFloat(t.translate) || 0), onTrack: ratio(t.backgroundColor, s.backgroundColor), onPage: Math.max(ratio(s.backgroundColor, surface), ratio(s.borderTopColor, surface)) };
      });
      const on = await look('.osf-active-switch button');
      const off = await look('#turnstile_on');
      await page.check('#turnstile_on');
      await page.waitForTimeout(400);
      const checked = await look('#turnstile_on');
      for (const [name, s] of Object.entries({ on, off, checked })) {
        ok(`${theme} ${name}: size ${JSON.stringify(s)}`, Math.abs(s.w - 48) < 1 && Math.abs(s.h - 28) < 1 && s.radius > 0 && s.radius < s.h / 2 && s.thumbRadius > 0 && s.thumbRadius < s.thumb[1] / 2 && Math.abs(s.thumb[0] - s.thumb[1]) < 1);
        ok(`${theme} ${name}: contrast ${JSON.stringify(s)}`, s.onTrack >= 3 && s.onPage >= 3);
        ok(`${theme} ${name}: never red`, !(s.track[0] > s.track[1] + 40 && s.track[0] > s.track[2] + 40));
      }
      ok('green when on', checked.track[1] > checked.track[0] + 30 && JSON.stringify(checked.track) === JSON.stringify(on.track));
      ok('grey when off', Math.max(...off.track) - Math.min(...off.track) < 30);
      ok('slides to the right', checked.x > off.x + 10);
      await page.keyboard.press('Tab');
      for (const selector of ['.osf-active-switch button', '#turnstile_on']) {
        await page.locator(selector).focus();
        const ring = await page.locator(selector).evaluate((n) => { const s = getComputedStyle(n); return [s.outlineStyle, parseFloat(s.outlineWidth) >= 2]; });
        equal('focus ring', ring, ['solid', true]);
      }
      ok('an ordinary tick box is still one', await page.locator('#confetti').evaluate((n) => n.getBoundingClientRect().width < 24));
      await page.context().close();
    }
    const still = await admin(b, { reducedMotion: 'reduce' });
    await edit(still, newForm());
    ok('no sliding with reduced motion', parseFloat(await still.locator('#turnstile_on').evaluate((n) => getComputedStyle(n, '::before').transitionDuration)) < 0.001);
  },
  async 'Turnstile: the switch shows the keys and greys out sending without JavaScript'(b) {
    const box = (page) => page.locator('#allow_nojs');
    const OFF = 'Not available with Turnstile, which needs JavaScript.';
    const greyed = async (page) => [await box(page).isDisabled(), await page.getByText(OFF).isVisible(), await page.getByText('Lets visitors without JavaScript').isVisible()];
    const saved = (id) => JSON.parse(php("$f = $repo->findById((int) $argv[1]); echo json_encode([$f['allow_nojs'], OpenSendForm\\Turnstile\\TurnstileKeys::on($f), $f['turnstile_sitekey']]);", String(id)));
    for (const javaScriptEnabled of [true, false]) {
      for (const nojs of [true, false]) {
        const page = await admin(b, { javaScriptEnabled });
        const id = newForm(nojs, true);
        const keys = () => page.locator('#turnstile_sitekey').isVisible();
        await edit(page, id);
        equal('greyed out', await greyed(page), [true, true, false]);
        equal('still ticked or not', await box(page).isChecked(), nojs);
        await page.fill('#name', 'Other');
        await save(page);
        await page.locator('h1', { hasText: 'Other' }).waitFor();
        equal('kept', saved(id), [Number(nojs), true, 'site']);
        await page.uncheck('#turnstile_on');
        if (javaScriptEnabled) equal('at once', await greyed(page), [false, false, true]);
        equal('keys', await keys(), !javaScriptEnabled);
        await save(page);
        await page.locator('.osf-bar', { hasText: 'Saved.' }).waitFor();
        equal('off, with its keys', saved(id), [Number(nojs), false, 'site']);
        equal('available', await greyed(page), [false, false, true]);
        await page.check('#turnstile_on');
        ok('keys again', await keys());
        // Saving that would ask Cloudflare about the secret; PHPUnit covers it.
        await page.context().close();
      }
    }
    // On without both keys is refused, and a change made after turning Turnstile off counts.
    const page = await admin(b);
    let id = newForm();
    await edit(page, id);
    await page.check('#turnstile_on');
    await page.fill('#turnstile_sitekey', 'site');
    await save(page);
    await page.locator('.osf-flash--error').waitFor();
    ok('still on', await page.isChecked('#turnstile_on'));
    equal('nothing saved', saved(id), [0, false, null]);
    await leave(page);
    id = newForm(true, true);
    await edit(page, id);
    await page.uncheck('#turnstile_on');
    await box(page).uncheck();
    await save(page);
    await page.locator('.osf-bar', { hasText: 'Saved.' }).waitFor();
    equal('the change counts', saved(id), [0, false, 'site']);
  },
  async 'the consent text and the website address follow the fields'(b) {
    const page = await admin(b);
    await edit(page, newForm());
    const label = page.locator('#consent_label');
    ok('hidden', !(await label.isVisible()));
    await page.check('#consent');
    ok('shown', await label.isVisible());
    const prefix = page.locator('.osf-prefix');
    equal('prefix', await prefix.innerText(), 'https://example.com');
    await page.fill('#origins', 'www.example.org\nexample.com');
    equal('new address', await prefix.innerText(), 'https://www.example.org');
    // The same rule as on the server (FormRepositoryTest).
    for (const [typed, shown] of [['localhost', 'http://localhost'], ['LOCALHOST:5173', 'http://LOCALHOST:5173'], ['127.0.0.1:8000', 'http://127.0.0.1:8000'], ['[::1]:3000', 'http://[::1]:3000'],
      ['shop.localhost:4321', 'http://shop.localhost:4321'], ['localhost.example.com', 'https://localhost.example.com'], ['mylocalhost', 'https://mylocalhost'],
      ['127.0.0.10', 'https://127.0.0.10'], ['https://localhost:5173', 'https://localhost:5173'], ['http://example.com', 'http://example.com']]) {
      await page.fill('#origins', typed);
      equal(typed, await prefix.innerText(), shown);
    }
    await page.fill('#privacy_url', 'https://example.net/p');
    ok('not before a full address', !(await prefix.isVisible()));
    await leave(page);
    const plain = await admin(b, { javaScriptEnabled: false });
    await edit(plain, newForm());
    ok('always there without JavaScript', await plain.locator('#consent_label').isVisible() && await plain.locator('#turnstile_sitekey').isVisible());
  },
  async 'the bar sticks: no top border, and nothing is hidden behind it'(b) {
    for (const [width, height] of [[1280, 700], [375, 700], [280, 640]]) {
      const page = await admin(b, { viewport: { width, height } });
      const id = newForm();
      await edit(page, id);
      await copyCode(page);
      await page.fill('#website_owner', 'Example Ltd');
      await save(page);
      await page.locator('.osf-bar', { hasText: NEEDS }).waitFor();
      await toggle(page).click();
      const place = () => page.locator('.osf-bar').evaluate((n) => { const r = n.getBoundingClientRect(), s = getComputedStyle(n);
        return { top: r.top, bottom: r.bottom, height: r.height, off: parseFloat(s.borderTopLeftRadius) + parseFloat(s.borderTopWidth) }; });
      await page.evaluate(() => window.scrollTo(0, 900));
      let p = await place();
      ok(`${width}: border and corners are off the screen ${JSON.stringify(p)}`, Math.abs(p.top + p.off) < 0.6 && p.off > 6);
      ok(`${width}: small, ${p.height}px`, p.height <= (width < 600 ? 150 : 80));
      ok(`${width}: opaque`, await page.locator('.osf-bar').evaluate((n) => getComputedStyle(n).backgroundColor.startsWith('rgb(')));
      // Going backwards with Tab brings each field in below the bar.
      const behind = async (what) => {
        const top = await page.evaluate(() => document.activeElement.getBoundingClientRect().top);
        const b2 = (await place()).bottom;
        ok(`${width}: ${what} is behind the bar (${top} < ${b2})`, top >= b2 - 1);
      };
      for (const unsaved of [false, true]) {
        if (unsaved) await page.locator('#website_owner').fill('Other');
        await page.locator('#consent').focus();
        await page.evaluate(() => window.scrollTo(0, document.querySelector('#consent').getBoundingClientRect().top + scrollY - 140));
        for (let i = 0; i < 14; i++) {
          await page.keyboard.press('Shift+Tab');
          await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
          if (await page.evaluate(() => document.activeElement.closest('.osf-bar, .osf-appbar, .osf-title-row') !== null)) break;
          await behind(await page.evaluate(() => document.activeElement.id || document.activeElement.textContent));
        }
      }
      await page.evaluate(() => { location.hash = ''; location.hash = 'embed'; });
      await page.waitForTimeout(200);
      const heading = await page.locator('#embed-heading').evaluate((n) => n.getBoundingClientRect().top);
      ok(`${width}: the anchor`, heading >= (await place()).bottom - 1 && heading < height);
      // What changed scrolls inside the bar.
      await page.locator('#website_owner').fill('Example Ltd');
      await page.getByRole('button', { name: 'What changed' }).click();
      p = await place();
      ok(`${width}: leaves room for the page, ${p.height}px`, p.bottom < height * 0.85);
      ok(`${width}: panel does not make the page wider`, await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      await page.context().close();
    }
  },
  async 'the page does not jump when the bar comes and goes'(b) {
    const page = await admin(b, { viewport: { width: 1280, height: 700 } });
    await edit(page, newForm());
    const place = () => page.locator('#website_owner').evaluate((n) => n.getBoundingClientRect().top);
    for (const start of [0, 200]) {
      await page.evaluate((y) => window.scrollTo(0, y), start);
      const before = await place();
      await page.locator('#website_owner').pressSequentially('x');
      ok('comes', Math.abs(await place() - before) < 1.5);
      ok('visible', await page.locator('.osf-bar').evaluate((n) => n.getBoundingClientRect().bottom > 30));
      await page.locator('#website_owner').press('Backspace');
      ok('goes', Math.abs(await place() - before) < 1.5);
    }
  },
  async 'Copy AI instructions: the whole text, and it counts as copying the code'(b) {
    const page = await admin(b);
    const id = newForm();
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
    ok('the exact embed code', text.includes('````html\n' + await code(page).textContent() + '````\n'));
    ok('the whole file', text.endsWith(readFileSync(join(ROOT, 'templates/embed/osf-integration.md'), 'utf8')));
    ok('not the recipient', !text.includes('owner@example.com'));

  },
  async 'without JavaScript: all code is shown, and no button that does nothing'(b) {
    const page = await admin(b, { javaScriptEnabled: false });
    await edit(page, newForm());
    ok('the code', /^<form[\s\S]*<\/script>$/.test((await code(page).innerText()).trim()));
    ok('all of it', await code(page).evaluate((n) => n.scrollHeight <= n.clientHeight + 1 && n.clientHeight > 2000));
    equal('no buttons', await page.locator('#embed button').evaluateAll((all) => all.filter((n) => n.offsetWidth).length), 0);
    ok('links', await page.getByRole('link', { name: 'Full guide' }).isVisible() && await page.getByRole('link', { name: 'How it works' }).isVisible());
    await code(page).focus();
    ok('keyboard scrolls long lines', await code(page).evaluate((n) => n === document.activeElement));
  },
  async 'the code box: ten lines, all of them, and back'(b) {
    for (const width of [375, 1280]) {
      const page = await admin(b, { viewport: { width, height: 900 } });
      await edit(page, newForm());
      const state = () => code(page).evaluate((n) => ({ lines: Math.round((n.clientHeight - 16) / parseFloat(getComputedStyle(n).lineHeight)),
        hidden: n.scrollHeight - n.clientHeight > 20, fade: getComputedStyle(n.parentNode, '::after').content !== 'none', tab: n.tabIndex }));
      equal('at first', await state(), { lines: 10, hidden: true, fade: true, tab: -1 });
      equal('button', [await toggle(page).innerText(), await toggle(page).getAttribute('aria-expanded')], ['Show all code', 'false']);

      // Tab goes from the guide to Copy, then to the button below: never into hidden code.
      const stops = async () => {
        const found = [];
        await page.getByRole('link', { name: 'Full guide' }).focus();
        for (let i = 0; i < 3; i++) {
          await page.keyboard.press('Tab');
          found.push(await page.evaluate(() => document.activeElement.id || document.activeElement.textContent.trim()));
        }
        return found;
      };
      equal('stops', await stops(), ['Copy the embed code', 'Show all code', 'Copy AI instructions']);
      await toggle(page).focus();
      await page.keyboard.press('Enter');
      const all = await state();
      ok('all lines', all.lines > 200);
      equal('expanded', { ...all, lines: 0 }, { lines: 0, hidden: false, fade: false, tab: 0 });
      equal('button', [await toggle(page).innerText(), await toggle(page).getAttribute('aria-expanded')], ['Show less', 'true']);
      equal('stops', await stops(), ['embed-code', 'Copy the embed code', 'Show less']);
      await toggle(page).click();
      equal('back', await state(), { lines: 10, hidden: true, fade: true, tab: -1 });
      ok('the button is still in view', await toggle(page).evaluate((n) => { const r = n.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight; }));
      await page.context().close();
    }
  },
  async 'Copy: always all of the code, by mouse and by keyboard, and it says so'(b) {
    const page = await admin(b);
    for (const expanded of [false, true]) {
      for (const keyboard of [false, true]) {
        const id = newForm();
        await edit(page, id);
        if (expanded) await toggle(page).click();
        const button = page.locator('#embed .osf-code-copy');
        const opacity = () => button.evaluate((n) => getComputedStyle(n).opacity);
        const label = await button.innerHTML();
        await page.mouse.move(0, 0);
        await page.waitForTimeout(300);
        equal('not shown at first', await opacity(), '0');
        const answer = copied(page);
        if (keyboard) {
          await page.getByRole('link', { name: 'Full guide' }).focus();
          for (let i = 0; i < (expanded ? 2 : 1); i++) await page.keyboard.press('Tab');
          await page.waitForFunction((n) => getComputedStyle(n).opacity === '1', await button.elementHandle());
          await page.keyboard.press('Enter');
        } else {
          await code(page).hover({ position: { x: 20, y: 20 } });
          await page.waitForFunction((n) => getComputedStyle(n).opacity === '1', await button.elementHandle());
          await button.click();
        }
        equal('says so', await button.innerText(), 'Copied');
        equal('announced', await page.locator('body > [role=status]').textContent(), 'Copied');
        equal('recorded', (await answer).status(), 204);
        equal('all of it', await page.evaluate(() => window.copiedText), await code(page).textContent());
        equal('address', record(id).url, HOST);
        await page.waitForFunction(([n, html]) => n.innerHTML === html, [await button.elementHandle(), label]);
      }
    }
  },
  async 'Copy without the clipboard API, as on http: the page and the focus stay'(b) {
    const page = await admin(b);
    await page.addInitScript(() => Object.defineProperty(navigator, 'clipboard', { value: undefined }));
    const id = newForm();
    await edit(page, id);
    const button = page.locator('#embed .osf-code-copy');
    await button.focus();
    // Where the button is in the window: the line above may appear, and the browser makes up for it.
    const place = () => button.evaluate((n) => Math.round(n.getBoundingClientRect().top / 4));
    const before = await place();
    const answer = copied(page);
    await page.keyboard.press('Enter');
    equal('recorded', (await answer).status(), 204);
    equal('says so', await button.innerText(), 'Copied');
    equal('place', await place(), before);
    equal('focus', await page.evaluate(() => [document.activeElement.className.includes('osf-code-copy'), document.querySelectorAll('#embed textarea').length]), [true, 0]);
  },
  async 'copied by hand: counts only with all of the code'(b) {
    const page = await admin(b);
    const sent = counter(page);
    const copy = () => page.keyboard.press('ControlOrMeta+c');
    /** Click at one place and Shift-click at another, as people select long text. */
    const select = async (from, to) => {
      const at = (which) => code(page).evaluate((n, last) => {
        const all = n.querySelector('code'), range = document.createRange(), text = all.textContent;
        let left = last === 'end' ? text.trimEnd().length - 1 : last === 'line 5' ? text.split('\n', 5).join('\n').length - 1 : 0;
        // The colours put the code in many pieces.
        const pieces = document.createTreeWalker(all, NodeFilter.SHOW_TEXT);
        while (pieces.nextNode().data.length <= left) left -= pieces.currentNode.data.length;
        range.setStart(pieces.currentNode, left);
        range.setEnd(pieces.currentNode, left + 1);
        n.parentNode.scrollIntoView({ block: last === 'end' ? 'end' : 'start' });
        const r = range.getBoundingClientRect();
        return { x: last === 'start' ? r.left + 1 : r.right - 1, y: r.top + r.height / 2 };
      }, which);
      await page.locator('#embed-heading').click(); // lets go of an earlier selection
      let p = await at(from);
      await page.mouse.click(p.x, p.y);
      p = await at(to);
      await page.keyboard.down('Shift');
      await page.mouse.click(p.x, p.y);
      await page.keyboard.up('Shift');
    };

    // Expanded: a part, then all of it.
    let id = newForm();
    await edit(page, id);
    await toggle(page).click();
    await select('start', 'line 5');
    await copy();
    await page.waitForFunction(() => window.copiedByHand?.startsWith('<form'));
    await page.waitForTimeout(300);
    equal('a part does not count', [sent.count, record(id)], [0, null]);
    await select('start', 'end');
    let answer = copied(page);
    await copy();
    equal('recorded', (await answer).status(), 204);
    const all = (await code(page).textContent()).trim();
    const got = (await page.evaluate(() => window.copiedByHand)).trim();
    equal('the same code', [got.length, got.slice(0, 60), got.slice(-60)], [all.length, all.slice(0, 60), all.slice(-60)]);
    ok('exactly', got === all);
    equal('address', record(id).url, HOST);
    await page.locator('[data-embed-status]').getByText('This page will tell you').waitFor();

    // Collapsed: what can be seen, then everything.
    id = newForm();
    await edit(page, id);
    sent.count = 0;
    await select('start', 'line 5');
    await copy();
    await page.waitForTimeout(300);
    equal('the visible lines do not count', [sent.count, record(id)], [0, null]);
    await page.evaluate(() => getSelection().selectAllChildren(document.querySelector('#embed-code')));
    answer = copied(page);
    await copy();
    equal('recorded', (await answer).status(), 204);
    equal('the same code', (await page.evaluate(() => window.copiedByHand)).trim(), (await code(page).textContent()).trim());
    ok('address', record(id).url === HOST);

    // Other text, and text in a field.
    id = newForm();
    await edit(page, id);
    sent.count = 0;
    await page.locator('#name').selectText();
    await copy();
    await page.waitForTimeout(300);
    equal('a field does not count', [sent.count, record(id)], [0, null]);
  },
  async 'no hover: Copy is always visible'(b, engine) {
    // Firefox has no touch emulation, but a setting for what the pointer can do: coarse, no hover.
    const own = engine.name() === 'firefox'
      ? await engine.launch({ firefoxUserPrefs: { 'ui.primaryPointerCapabilities': 1, 'ui.allPointerCapabilities': 1 } }) : null;
    const page = await admin(own ?? b, { viewport: { width: 375, height: 800 }, ...(own ? {} : { isMobile: true, hasTouch: true }) });
    const id = newForm();
    await edit(page, id);
    ok('no hover here', await page.evaluate(() => matchMedia('(hover: none)').matches));
    const button = page.getByRole('button', COPY);
    equal('visible', await button.evaluate((n) => getComputedStyle(n).opacity), '1');
    const answer = copied(page);
    await (own ? button.click() : button.tap());
    equal('recorded', (await answer).status(), 204);
    await own?.close();
  },
  async 'five buttons for the days: keyboard, focus ring, contrast and width'(b) {
    const chosen = (page) => page.locator('[name=retention_days]:checked').getAttribute('value');
    const label = (page, days) => page.locator(`label[for=retention_days_${days}]`);
    for (const theme of THEMES) {
      const page = await admin(b);
      await page.evaluate((t) => localStorage.setItem('osf-theme', t), theme);
      await page.goto(`${HOST}/admin/forms/new`);
      const group = page.getByRole('radiogroup', { name: 'Keep undelivered messages for' });
      equal('names', await group.getByRole('radio').evaluateAll((all) => all.map((n) => n.labels[0].textContent)), ['1 day', '2 days', '3 days', '4 days', '5 days']);
      equal('default', await chosen(page), '3');

      // One stop for Tab, then the arrow keys.
      await page.focus('#recipient');
      await page.keyboard.press('Tab');
      equal('Tab', await page.evaluate(() => document.activeElement.id), 'retention_days_3');
      await page.keyboard.press('ArrowRight');
      equal('right', await chosen(page), '4');
      await page.keyboard.press('ArrowLeft');
      await page.keyboard.press('ArrowLeft');
      equal('left', await chosen(page), '2');
      equal('ring', await label(page, 2).evaluate((n) => { const s = getComputedStyle(n); return [s.outlineStyle, parseFloat(s.outlineWidth)]; }), ['solid', 2]);
      await label(page, 5).click();
      equal('mouse', await chosen(page), '5');
      await page.waitForTimeout(300);

      // The contrast of each text on what is really behind it.
      const contrast = await group.locator('label').evaluateAll((all) => all.map((n) => {
        const canvas = Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d', { willReadFrequently: true });
        const paint = (colours) => { for (const c of colours) { canvas.fillStyle = c; canvas.fillRect(0, 0, 1, 1); } return [...canvas.getImageData(0, 0, 1, 1).data]; };
        const light = (rgb) => [0.2126, 0.7152, 0.0722].reduce((sum, w, i) => { const v = rgb[i] / 255; return sum + w * (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4); }, 0);
        const behind = [];
        for (let e = n; e; e = e.parentElement) behind.unshift(getComputedStyle(e).backgroundColor);
        const [x, y] = [light(paint(behind)), light(paint([...behind, getComputedStyle(n).color]))].sort((p, q) => q - p);
        return (x + 0.05) / (y + 0.05);
      }));
      ok(`${theme}: contrast ${contrast.map((c) => c.toFixed(2))}`, contrast.every((c) => c >= 4.5));

      for (const width of [280, 375, 1280]) {
        await page.setViewportSize({ width, height: 900 });
        const box = await group.locator('label').evaluateAll((all) => ({
          tops: new Set(all.map((n) => Math.round(n.getBoundingClientRect().top))).size,
          joined: all.slice(1).every((n, i) => Math.abs(all[i].getBoundingClientRect().right - n.getBoundingClientRect().left - 1) < 0.6),
          fits: all.every((n) => n.scrollWidth <= n.clientWidth + 1),
          page: document.documentElement.scrollWidth <= innerWidth,
          corners: all.map((n) => { const s = getComputedStyle(n); return [s.borderTopLeftRadius, s.borderTopRightRadius].map((r) => (parseFloat(r) ? 1 : 0)).join(''); }).join(' '),
        }));
        equal(`${theme}, ${width}px`, box, { tops: 1, joined: true, fits: true, page: true, corners: '10 00 00 00 01' });
      }
      await page.context().close();
    }
    const still = await admin(b, { reducedMotion: 'reduce' });
    await edit(still, newForm());
    ok('no fade with reduced motion', parseFloat(await label(still, 1).evaluate((n) => getComputedStyle(n).transitionDuration)) < 0.001);
    for (const javaScriptEnabled of [true, false]) {
      const page = await admin(b, { javaScriptEnabled });
      const id = newForm();
      await edit(page, id);
      await label(page, 1).click();
      await save(page);
      await page.locator('.osf-bar', { hasText: 'Saved.' }).waitFor();
      equal('saved', [await chosen(page), php("echo $repo->findById((int) $argv[1])['retention_days'];", String(id))], ['1', '1']);
    }
  },
};
for (const width of WIDTHS) {
  tests[`${width}px wide: the layout, in every state of the bar`] = async (b) => {
    const page = await admin(b, { viewport: { width, height: 900 } });
    const id = newForm();
    await edit(page, id);
    await copyCode(page);
    /** Nothing sticks out of the page, or out of its card, the bar or a note. */
    const fits = () => page.evaluate(() => {
      const wide = document.documentElement.scrollWidth - innerWidth;
      const out = [...document.querySelectorAll('.osf-bar *, .osf-column section *, #embed *, .osf-flash *, .osf-table--forms .osf-badge')].filter((n) => !n.closest('pre,svg,.osf-visually-hidden')).filter((n) => {
        const box = n.closest('td,.osf-flash,.osf-bar,section').getBoundingClientRect(), r = n.getBoundingClientRect();
        return r.width && (r.right > box.right + 1 || r.left < box.left - 1);
      }).map((n) => n.outerHTML.slice(0, 80));
      return [wide > 0 ? wide : 0, out];
    });
    const columns = () => page.locator('.osf-column').evaluateAll((all) => {
      const [x, y] = all.map((n) => n.getBoundingClientRect()), code = document.querySelector('#embed').getBoundingClientRect(), all2 = document.querySelector('.osf-columns').getBoundingClientRect();
      return [Math.abs(x.top - y.top) < 1 && x.right < y.left && Math.abs(x.width - y.width) < 1, y.top > x.bottom - 1, code.top > Math.max(x.bottom, y.bottom), Math.abs(code.width - all2.width) < 1];
    });
    for (const theme of THEMES) {
      php("$repo->setPrivacy((int) $argv[1], OpenSendForm\\Form\\PrivacySettings::fromInput('', '', false, ''));", String(id));
      await page.evaluate((t) => localStorage.setItem('osf-theme', t), theme);
      await edit(page, id);
      equal('theme', await page.evaluate(() => document.documentElement.dataset.theme), theme);
      equal(`${theme}, no bar`, [await bar(page), await fits()], [null, [0, []]]);
      equal(`${theme}, columns`, await columns(), [width >= 1012, width < 1012, true, true]);
      ok('the copy button is in the box', await page.locator('.osf-code').evaluate((n) => {
        const box = n.getBoundingClientRect(), r = n.querySelector('button').getBoundingClientRect();
        return r.right <= box.right && r.left >= box.left && r.top >= box.top && r.bottom <= box.bottom;
      }));
      await toggle(page).click();
      await page.check('#consent');
      await page.check('#turnstile_on');
      await page.uncheck('#turnstile_on');
      await page.fill('#website_owner', 'Averylongnamewithoutanyspaces-'.repeat(3));
      equal(`${theme}, unsaved`, [await bar(page), await fits()], [`${UNSAVED} ${WILL}`, [0, []]]);
      await save(page);
      await page.locator('.osf-bar', { hasText: NEEDS }).waitFor();
      equal(`${theme}, new code`, await fits(), [0, []]);
      await page.getByRole('button', { name: 'What changed' }).click();
      equal(`${theme}, What changed`, await fits(), [0, []]);
      await page.getByRole('button', { name: 'Copy code' }).click();
      equal(`${theme}, copied`, [await bar(page), await fits()], [COPIED, [0, []]]);
    }
    await page.goto(`${HOST}/admin/forms`);
    ok('badge', await page.getByText('embed code changed').first().isVisible());
    equal('list', await fits(), [0, []]);
  };
}

async function screenshots(folder) {
  mkdirSync(folder, { recursive: true });
  const b = await chromium.launch();
  const made = await Promise.all(THEMES.flatMap((theme) => [['wide', 1280], ['narrow', 375]].map(async ([size, width]) => {
    let count = 0;
    const page = await admin(b, { viewport: { width, height: 900 }, deviceScaleFactor: 2, ...(size === 'narrow' ? { isMobile: true, hasTouch: true } : {}) });
    await page.evaluate((t) => localStorage.setItem('osf-theme', t), theme);
    const shot = async (name, part) => {
      await (part ? page.locator(part).first() : page).screenshot({ path: join(folder, `${name}-${theme}-${size}.png`), ...(part ? {} : { fullPage: true }) });
      count++;
    };
    const id = newForm();
    const view = async (name, y = 0) => {
      await page.evaluate((top) => window.scrollTo(0, top), y);
      await page.waitForTimeout(300);
      await page.screenshot({ path: join(folder, `${name}-${theme}-${size}.png`) });
      count++;
    };
    await edit(page, id);
    await shot('page');
    if (size === 'wide') await code(page).hover({ position: { x: 20, y: 20 } });
    await page.waitForTimeout(300);
    await shot('code', '#embed');
    await copyCode(page);
    await page.fill('#name', 'Contact form');
    await view('bar-unsaved');
    await save(page);
    await page.locator('.osf-bar', { hasText: 'Saved.' }).waitFor();
    await view('bar-saved');
    await page.fill('#website_owner', 'Example Ltd');
    await page.fill('#privacy_url', '/privacy');
    await page.check('#consent');
    await view('bar-unsaved-new-code');
    await save(page);
    await page.locator('.osf-bar', { hasText: NEEDS }).waitFor();
    await view('bar-needs-code');
    await view('bar-needs-code-stuck', 400);
    await page.getByRole('button', { name: 'What changed' }).click();
    await view('what-changed');
    await page.getByRole('button', { name: 'Copy code' }).click();
    await view('bar-copied');
    await page.getByRole('button', { name: 'Mark as done' }).click();
    await page.locator('.osf-bar', { hasText: 'Done.' }).waitFor();
    upgrade(id);
    await edit(page, id);
    await view('bar-newer-code');
    await shot('active-switch', '.osf-title-row');
    await page.check('#turnstile_on');
    await page.waitForTimeout(300);
    await shot('turnstile-switch', 'section[aria-labelledby=group-spam]');
    await leave(page);
    await page.goto(`${HOST}/admin/forms/new`);
    await shot('new-form');
    await page.goto(`${HOST}/admin/status/environment`);
    await view('system-menu');
    await page.context().close();
    return count;
  })));
  await b.close();
  console.log(`${made.reduce((a, n) => a + n)} screenshots in ${folder}`);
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
          await next[1](browser, engine).then(() => { passed++; }, (e) => {
            failed++;
            console.log(`FAILED ${engine.name()}: ${next[0]}\n  ${e.message.slice(0, 600)}\n  ${(e.stack.match(/form-page\.mjs:\d+/g) ?? []).join(' ')}`);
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
