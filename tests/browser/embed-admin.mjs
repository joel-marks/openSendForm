/*
 * OpenSendForm — what the admin panel says about embed code (REAL Firefox and Chromium).
 *
 * The form edit page marks the settings that change the embed code, warns while
 * they are edited, remembers a copy by button or by hand, and shows a notice while the
 * website has older code. The code box shows its first lines, with the copy button
 * inside it. Without JavaScript all code is shown and the notices still work. The server side is tested in tests/Admin/EmbedNoticesTest.php.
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
const THEMES = ['light', 'dark'];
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
const save = (page) => page.getByRole('button', { name: 'Save changes' }).click();
const amber = (page) => page.locator('#embed-notice');
const warnings = (page) => page.locator('.osf-embed-warning').evaluateAll((all) => all.filter((n) => n.textContent).map((n) => n.dataset.embedWarning));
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
    let answer;
    await copyCode(page);
    await page.locator('[data-embed-status]').getByText('This page will tell you').waitFor();
    equal('address', record(id).url, HOST);
    const text = await code(page).innerText();
    equal('clipboard', (await page.evaluate(() => window.copiedText)).trim(), text.trim());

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
    ok('the exact embed code', text.includes('````html\n' + await code(page).textContent() + '````\n'));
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
        const text = n.querySelector('code').firstChild, range = document.createRange(), end = text.data.trimEnd().length;
        range.setStart(text, last === 'end' ? end - 1 : last === 'line 5' ? text.data.split('\n', 5).join('\n').length - 1 : 0);
        range.setEnd(text, range.startOffset + 1);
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
  async 'Turnstile greys out sending without JavaScript, and its value is kept'(b) {
    const box = (page) => page.locator('#allow_nojs');
    const OFF = 'Not available with Turnstile, which needs JavaScript.';
    const greyed = async (page) => [await box(page).isDisabled(), await page.getByText(OFF).isVisible(), await page.getByText('Lets visitors without JavaScript').isVisible()];
    const saved = (id) => JSON.parse(php("$f = $repo->findById((int) $argv[1]); echo json_encode([$f['allow_nojs'], $f['turnstile_sitekey'] !== null]);", String(id)));
    for (const javaScriptEnabled of [true, false]) {
      for (const nojs of [true, false]) {
        const page = await admin(b, { javaScriptEnabled });
        const id = newForm('', nojs, true);
        await edit(page, id);
        equal('greyed out', await greyed(page), [true, true, false]);
        equal('still ticked or not', await box(page).isChecked(), nojs);
        await page.fill('#name', 'Other');
        await save(page);
        await page.getByText(UNCHANGED).waitFor();
        equal('kept', saved(id), [Number(nojs), true]);
        // Turnstile off again.
        await page.fill('#turnstile_sitekey', '');
        if (javaScriptEnabled) equal('at once', await greyed(page), [false, false, true]);
        await save(page);
        await page.getByText('Saved.').waitFor();
        equal('kept', saved(id), [Number(nojs), false]);
        equal('available', await greyed(page), [false, false, true]);
        await page.context().close();
      }
    }
    // Live, on a new form, and a change made after turning Turnstile off.
    const page = await admin(b);
    await page.goto(`${HOST}/admin/forms/new`);
    equal('available', await greyed(page), [false, false, true]);
    await page.fill('#turnstile_sitekey', 'site');
    equal('one key is not enough', await greyed(page), [false, false, true]);
    await page.fill('#turnstile_secret', 'secret');
    equal('both keys', await greyed(page), [true, true, false]);
    const id = newForm('', true, true);
    await edit(page, id);
    await page.fill('#turnstile_sitekey', '');
    await box(page).uncheck();
    await save(page);
    await page.getByText('Saved.').waitFor();
    equal('the change counts', saved(id), [0, false]);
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
      await page.getByText(UNCHANGED).waitFor();
      equal('saved', [await chosen(page), php("echo $repo->findById((int) $argv[1])['retention_days'];", String(id))], ['1', '1']);
    }
  },
  async 'My website is up to date: one button in every notice'(b) {
    for (const javaScriptEnabled of [true, false]) {
      const page = await admin(b, { javaScriptEnabled });
      const button = page.getByRole('button', { name: 'My website is up to date' });
      const press = async (id) => {
        equal('one button', await button.count(), 1);
        await button.click();
        await page.getByText('Noted. This page will tell you').waitFor();
        equal('gone', await button.count(), 0);
        equal('recorded', record(id).url, HOST);
      };
      const id = newForm();
      await edit(page, id);
      equal('nothing to answer', await button.count(), 0);
      legacy(id);
      await edit(page, id);
      await press(id);
      upgrade(id);
      await edit(page, id);
      await press(id);
      await page.fill('#contact_email', 'hi@example.com');
      await save(page);
      await page.getByText(CHANGED).waitFor();
      await press(id);
      await page.context().close();
    }
  },
  async 'the owner, the policy and the tick box: saved, offered, copied'(b) {
    const page = await admin(b);
    const id = newForm();
    await edit(page, id);
    ok('recommended', await page.getByText('Recommended:').isVisible());
    let answer;
    await copyCode(page);
    await page.fill('#website_owner', 'Example Ltd');
    await page.fill('#privacy_url', 'https://example.com/privacy');
    await page.check('#consent');
    await save(page);
    await page.getByText(CHANGED).waitFor();
    equal('no advice any more', await page.getByText('Recommended:').count(), 0);
    equal('no warnings after saving', await warnings(page), []);
    const text = await code(page).innerText();
    ok('notice', text.includes('<p data-osf-notice>Example Ltd will use') && text.includes('<a href="https://example.com/privacy"'));
    ok('tick box', text.includes('name="consent" value="yes" required> I agree that Example Ltd may'));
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
    let answer;
    await copyCode(page);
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
    await page.getByRole('button', COPY).click();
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
    legacy(id);
    await edit(page, id);
    await page.getByRole('button', { name: 'My website is up to date' }).click();
    await page.getByText('Noted. This page will tell you').waitFor();

    await page.fill('#name', 'Other');
    await save(page);
    await page.getByText(UNCHANGED).waitFor();
    equal('no notice', await amber(page).count(), 0);
    await page.fill('#contact_email', 'hi@example.com');
    await save(page);
    await page.getByText(CHANGED).waitFor();
    ok('the new form tag can be selected', (await amber(page).locator('pre').innerText()).includes('data-osf-contact="hi@example.com"'));
    await amber(page).getByRole('button', { name: 'My website is up to date' }).click();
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
    await copyCode(page);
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
    await copyCode(page);
    await page.check('#allow_nojs');
    await page.fill('#contact_email', 'someone.with.a.long.address@subdomain.example.com');
    equal('warnings', await warnings(page), ['nojs', 'contact']);
    /** Nothing sticks out of the page, and nothing in the notices out of its box. */
    const fits = () => page.evaluate(() => {
      const wide = document.documentElement.scrollWidth - innerWidth;
      const out = [...document.querySelectorAll('.osf-flash *, .osf-table--forms .osf-badge')].filter((n) => !n.closest('pre,svg')).filter((n) => {
        const box = n.closest('td,.osf-flash').getBoundingClientRect(), r = n.getBoundingClientRect();
        return r.width && (r.right > box.right + 1 || r.left < box.left - 1);
      }).map((n) => n.outerHTML.slice(0, 80));
      return [wide > 0 ? wide : 0, out];
    });
    for (const theme of THEMES) {
      await page.evaluate((t) => localStorage.setItem('osf-theme', t), theme);
      await edit(page, id);
      equal(`${theme}, short`, await fits(), [0, []]);
      equal('theme', await page.evaluate(() => document.documentElement.dataset.theme), theme);
      ok('the copy button is in the box', await page.locator('.osf-code').evaluate((n) => {
        const box = n.getBoundingClientRect(), r = n.querySelector('button').getBoundingClientRect();
        return r.right <= box.right && r.left >= box.left && r.top >= box.top && r.bottom <= box.bottom;
      }));
      await toggle(page).click();
      equal(`${theme}, all code`, await fits(), [0, []]);
    }
    await page.check('#allow_nojs');
    await page.fill('#contact_email', 'someone.with.a.long.address@subdomain.example.com');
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
  const made = await Promise.all(THEMES.flatMap((theme) => [['wide', 1280], ['narrow', 375]].map(async ([size, width]) => {
    let count = 0;
    const page = await admin(b, { viewport: { width, height: 900 }, deviceScaleFactor: 2, ...(size === 'narrow' ? { isMobile: true, hasTouch: true } : {}) });
    await page.evaluate((t) => localStorage.setItem('osf-theme', t), theme);
    const shot = async (name, part) => {
      await (part ? page.locator(part).first() : page).screenshot({ path: join(folder, `${name}-${theme}-${size}.png`), ...(part ? {} : { fullPage: true }) });
      count++;
    };
    const id = newForm();
    await edit(page, id);
    await shot('page');
    if (size === 'wide') await code(page).hover({ position: { x: 20, y: 20 } });
    await page.waitForTimeout(300);
    await shot('code', '#embed');
    await copyCode(page);
    await shot('code-copied', '#embed');
    await toggle(page).click();
    await shot('code-all', '#embed');
    await page.fill('#contact_email', 'hello@example.com');
    await save(page);
    await shot('notice-changed', '#embed-notice');
    await copyCode(page);
    upgrade(id);
    await edit(page, id);
    await shot('notice-newer', '[data-embed-notice]');
    const old = newForm('', true, true);
    legacy(old);
    await edit(page, old);
    await shot('notice-before-0.6.0', '[data-embed-notice]');
    await page.focus('#recipient');
    await page.keyboard.press('Tab');
    await shot('days', 'section[aria-labelledby=group-delivery]');
    await shot('greyed-out', 'section[aria-labelledby=group-spam]');
    await page.goto(`${HOST}/admin/forms/new`);
    await shot('new-form');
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
