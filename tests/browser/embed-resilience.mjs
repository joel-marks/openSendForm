/*
 * OpenSendForm — the embed code when things go wrong (REAL Firefox and Chromium).
 *
 * WHY THIS EXISTS
 * ---------------
 * Security software on a hosting server can answer osf.js, the token request or
 * the submission with an HTML check page, sometimes with status 200. Forms then
 * used to post natively: the visitor left the website and the message was lost.
 * This proves that it cannot happen again: no navigation, no lost text, no false
 * "Message sent", and recovery without a reload. It also checks the Turnstile row,
 * the confetti and the addresses of the scripts.
 *
 * HOW IT WORKS
 * ------------
 * The script starts its own PHP server with a scratch database in a temporary
 * folder; your installation is not touched and no email is sent. The pages are on
 * https://shop.example.net and use the installation https://forms.example.org.
 * Neither is contacted: every request is intercepted and passed to the scratch
 * server, or answered with a fault. Cloudflare is always a stub; turnstile-real.mjs
 * uses the real widget.
 *
 * Not part of `composer test` or CI, like the other checks here.
 *
 * HOW TO RUN
 * ----------
 *   npx playwright install firefox chromium
 *   node tests/browser/embed-resilience.mjs [part of a test's name]
 *   node tests/browser/embed-resilience.mjs --screenshots <folder>
 *   PART=1/3 node tests/browser/embed-resilience.mjs    one third of the tests, to
 *                                                       run the parts side by side
 *   BROWSER=firefox node tests/browser/embed-resilience.mjs  one browser only
 *   TRACE=<folder> node tests/browser/embed-resilience.mjs   save a trace and the state of the page
 *                                                       for each check that fails
 *   STARTER=v0.6.0 node tests/browser/embed-resilience.mjs   with the starter of that release,
 *                                                       without the checks of the reserved box (before 0.10)
 *                                                       and of the current layout
 *
 * About ten minutes in one go, one browser at a time. EXIT CODE: 0 iff every check passed in both browsers.
 */

import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import * as playwright from 'playwright';
import { freePort, scratch, serveApp } from './server.mjs';

const ROOT = join(import.meta.dirname, '../..');
const SITE = 'https://shop.example.net';
const OSF = 'https://forms.example.org';
const EMAIL = 'visitor@example.com';
/** Starters from before 0.10.0 use the old name of the setting, and make no box. That is format 1; 0.10 and 0.11 have format 2. */
const FORMAT_TWO = ['v0.10.0', 'v0.11.0'];
/** The format of today, but with the panels and the grey box of before 0.13.0. */
const LAST = 'v0.12.0';
const OLD_BOX = process.env.STARTER && ![...FORMAT_TWO, LAST].includes(process.env.STARTER);
/** From 0.13.0 a failure is an overlay over the form. Older starters show a panel. */
const OVERLAY = !process.env.STARTER;
const ADDRESSES = OLD_BOX ? 'Allowed origins' : 'Website addresses';
const PARALLEL = Number(process.env.PARALLEL ?? 10);

// --- The scratch installation -------------------------------------------------

const base = scratch('osf-embed-');
const port = await freePort();
const LOCAL = `http://127.0.0.1:${port}`;
const env = {
  ...process.env, OSF_BASE_DIR: base, DB_DSN: `sqlite:${base}/var/data/test.sqlite`, APP_ENV: 'dev',
  APP_SECRET: 'browser-test', MAIL_ENABLED: '0', SMTP_HOST: '', RATE_IP_PER_MINUTE: '9999', RATE_FORM_PER_HOUR: '9999',
  UPDATE_CHECK_ENABLED: '0', PHP_CLI_SERVER_WORKERS: '8', XDEBUG_MODE: 'off',
};
const php = (code, ...args) => execFileSync('php', ['-r', `require '${ROOT}/vendor/autoload.php';${code}`, '--', ...args], { env, encoding: 'utf8' });

mkdirSync(`${base}/var/data`, { recursive: true });
writeFileSync(`${base}/var/config.php`, '<?php return [];');
writeFileSync(`${base}/var/install.lock`, '');
const forms = JSON.parse(php(`
  use OpenSendForm\\Embed\\EmbedCode; use OpenSendForm\\Form\\FormRepository; use OpenSendForm\\Storage\\{Database, MigrationRunner};
  $db = Database::connect(getenv('DB_DSN')); (new MigrationRunner($db, '${ROOT}/migrations'))->migrate();
  $repo = new FormRepository($db); $out = [];
  foreach (['plain', 'second', 'third', 'nojs', 'nojsTurnstile', 'party', 'shield', 'told', 'toldShield'] as $name) {
    $form = $repo->createForm($name, 'owner@example.com', ['${SITE}'], 3, true, str_starts_with($name, 'nojs'), $name === 'party');
    if (in_array($name, ['nojsTurnstile', 'shield', 'toldShield'], true)) { $repo->setTurnstile($form['id'], 'site', 'secret'); $form = $repo->findById($form['id']); }
    if (str_starts_with($name, 'told')) {
      $repo->setPrivacy($form['id'], OpenSendForm\\Form\\PrivacySettings::fromInput('Example Ltd', '${SITE}/privacy', true, ''));
      $form = $repo->findById($form['id']);
    }
    $out[$name] = ['id' => $form['id'], 'key' => $form['form_key'], 'code' => EmbedCode::forForm($form, '${OSF}')];
  }
  echo json_encode($out);`));
for (const form of Object.values(forms)) {
  // As generated, it waits for use. Most checks here want a form that connects by itself.
  form.generated = form.code;
  form.code = form.code.replace('data-osf-load="focus"', 'data-osf-load="near"');
}
/** The same code as an older release made it: its starter, its format, and no <small> in the notice. */
const aged = (code, version) => code.replace(/<script>[^]*<\/script>/, () => `<script>\n${readFileSync(join(ROOT, `tests/browser/fixtures/starter-${version}.js`), 'utf8')}</script>`)
  .replace(version === LAST ? '' : 'data-osf-embed="3"', version === LAST ? '' : `data-osf-embed="${FORMAT_TWO.includes(version) ? 2 : 1}"`).replace(version === LAST ? /$^/ : /<\/?small>/g, '');
// The code that is on websites already, against this version of the server and osf.js.
if (process.env.STARTER) {
  for (const form of Object.values(forms)) for (const kind of ['code', 'generated']) form[kind] = aged(form[kind], process.env.STARTER);
}
await serveApp(port, env);
// The same installation with a longer minimum age.
const SLOW = await serveApp(await freePort(), { ...env, MIN_SUBMIT_SECONDS: '6' });

/** Everything stored for one message text, so that parallel tests don't mix. */
const stored = (text) => JSON.parse(php(`
  $db = OpenSendForm\\Storage\\Database::connect(getenv('DB_DSN'));
  echo json_encode($db->fetchAll('SELECT form_id, content FROM submissions WHERE content LIKE :t', ['t' => '%' . $argv[1] . '%']));`, text));

// --- Faults ---------------------------------------------------------------------

const CHECK_PAGE = '<!DOCTYPE html><html><head><title>One moment, please...</title></head><body>Please wait while your request is being verified...</body></html>';
const html = (status) => (route) => route.fulfill({ status, contentType: 'text/html', body: CHECK_PAGE });
const json = (body, status = 200) => (route) => route.fulfill({
  status, contentType: 'application/json', headers: { 'access-control-allow-origin': '*' }, body: JSON.stringify(body),
});
const FAULTS = { 'HTML 200': html(200), 'HTML 403': html(403), timeout: () => {} };
const MAINTENANCE = json({ ok: false, error: { code: 'maintenance', message: 'Temporarily unavailable.' } }, 503);

const TURNSTILE = `window.turnstile = {
  render(box, options) {
    window.cf = options; window.cfResets = 0;
    // The sizes in Cloudflare's documentation.
    const size = window.cfInvisible ? '' : options.size === 'compact' ? 'width:150px;height:140px' : 'width:300px;height:65px';
    box.innerHTML = window.cfInvisible ? '<div></div>' : '<div style="box-sizing:border-box;border:1px solid;line-height:1.2;' + size + '">widget</div>';
    if (!window.cfManual) setTimeout(() => options.callback('response-0'), 20);
    return 'w1';
  },
  reset() { window.cfResets++; if (!window.cfManual) setTimeout(() => window.cf.callback('response-' + window.cfResets), 20); },
};`;

// --- One page per test ------------------------------------------------------------

/**
 * @param fault  { script, token, submit }: a handler for that request, or null to let it through.
 * @param fast   true: the timeouts of 8 s and 30 s end after 2 s. { retry }: the waits between retries, in ms.
 */
async function open(browser, body, { fault = {}, fast = false, head = '', url = `${SITE}/`, context: extra = {}, init, turnstile, local = LOCAL, go = true, quirks = false, html: page_ = null } = {}) {
  const context = await browser.newContext({ viewport: { width: 1000, height: 700 }, ...extra });
  const page = await context.newPage();
  const t = { page, context, fault, quirks, requests: [], warnings: [], navigations: 0, body: page_ ?? `${body}` };
  page.on('console', (m) => { if (m.type() === 'warning' && m.text().startsWith('openSendForm')) t.warnings.push(m.text()); });
  page.on('framenavigated', (f) => { if (f === page.mainFrame()) t.navigations++; });
  t.count = (kind) => t.requests.filter((r) => r.kind === kind).length;

  await context.route('**/*', async (route) => {
    const request = route.request();
    const at = new URL(request.url());
    if (at.origin === new URL(url).origin && !at.pathname.startsWith('/embed/') && !at.pathname.startsWith('/v1/')) {
      return route.fulfill({
        contentType: 'text/html',
        body: `${t.quirks ? '' : '<!DOCTYPE html>'}<html lang="en"><head><title>Shop</title><meta name="viewport" content="width=device-width">${head}</head><body>${t.body}</body></html>`,
      });
    }
    if (at.hostname === 'challenges.cloudflare.com') {
      t.requests.push({ kind: 'turnstile', url: request.url() });
      return t.fault.turnstile ? t.fault.turnstile(route) : route.fulfill({ contentType: 'text/javascript', body: TURNSTILE });
    }
    if (at.origin !== OSF) return route.abort();
    const kind = at.pathname === '/embed/osf.js' ? 'script' : at.pathname === '/embed/confetti.js' ? 'confetti' : at.pathname.endsWith('/token') ? 'token' : at.pathname.endsWith('/submit') ? 'submit' : 'other';
    t.requests.push({ kind, url: request.url(), type: request.resourceType(), data: request.postData(), at: Date.now() });
    if (t.fault[kind]) return t.fault[kind](route);
    if (kind === 'token' && turnstile) return json({ ok: true, token: 'stub', turnstile: { sitekey: 'site' }, ...(turnstile === 'party' ? { confetti: true } : {}) })(route);
    if (kind === 'submit' && turnstile) return json({ ok: true })(route);
    // A test may end, and close its page, with a request under way.
    const response = await route.fetch({ url: local + at.pathname + at.search, maxRedirects: 0 }).catch(() => null);
    return (response ? route.fulfill({ response }) : route.abort()).catch(() => {});
  });
  await page.addInitScript((quick) => {
    window.events = [];
    for (const name of ['osf:ready', 'osf:submit', 'osf:success', 'osf:error']) {
      document.addEventListener(name, (e) => window.events.push(name.slice(4) + (e.detail?.code ? ':' + e.detail.code : '')));
    }
    // What the visitor did, for the report of a failing check.
    window.input = [];
    for (const type of ['focusin', 'focusout', 'keydown', 'input', 'mousedown', 'click', 'invalid', 'submit']) {
      document.addEventListener(type, (e) => window.input.push(`${Math.round(performance.now())} ${type} ${e.target.name || e.target.tagName}`), true);
    }
    window.waits = [];
    // Everything that a screen reader is told.
    window.said = [];
    new MutationObserver((changes) => {
      for (const { target } of changes) {
        if (target.nodeType === 1 && target.matches('[role=status],[aria-live]')) window.said.push(target.textContent);
      }
    }).observe(document, { subtree: true, childList: true });
    const real = window.setTimeout;
    window.setTimeout = (run, ms, ...rest) => {
      window.waits.push(ms);
      const short = quick === true ? (ms === 8000 || ms === 30000) && 2000 : ms > 8000 && quick.retry;
      return real(run, short || ms, ...rest);
    };
  }, fast);
  if (init) await page.addInitScript(init);
  // A request that hangs also holds up the load event.
  if (go) await page.goto(url, { waitUntil: 'domcontentloaded' });
  t.events = () => page.evaluate(() => window.events);
  t.navigationsBefore = t.navigations;
  /** The visitor is still on the same page load, and nothing says that it was sent. */
  t.stayed = async () => {
    equal('no navigation', t.navigations, t.navigationsBefore);
    equal('same address', page.url(), url);
    ok('nothing left the page natively', t.requests.every((r) => r.type !== 'document'));
  };
  t.noSuccess = async () => {
    equal('no "Message sent"', await page.getByText('Message sent').filter({ visible: true }).count(), 0);
    ok('no osf:success', !(await t.events()).includes('success'));
  };
  return t;
}

const equal = (what, actual, expected) => {
  if (JSON.stringify(actual) !== JSON.stringify(expected)) throw new Error(`${what}: expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`);
};
const ok = (what, value) => { if (!value) throw new Error(what); };
const until = async (what, check, ms = 25000) => {
  for (const end = Date.now() + ms; ; await new Promise((r) => setTimeout(r, 50))) {
    if (await check()) return;
    if (Date.now() > end) throw new Error(`waited in vain: ${what}`);
  }
};
let serial = 0;
const unique = (name) => `msg-${name}-${process.pid}-${++serial}-end`;
const fill = async (page, text) => {
  await page.fill('[name=email]', EMAIL);
  await page.fill('[name=message]', text);
};
/** A fault that waits, so that the text is there before the form fails. */
const held = (fault) => {
  let release;
  const gate = new Promise((r) => { release = r; });
  return Object.assign(async (route) => { await gate; return fault(route); }, { release });
};
const button = (page) => page.locator('form [type=submit]');
const panel = (page) => page.locator('.osf-panel,.osf-over:not([inert])');
/** Its buttons, with something typed and with nothing. */
const NEW = ['Try again', 'Back to form'];
const BUTTONS = OVERLAY ? NEW : ['Try again', 'Copy message'];
const EMPTY = OVERLAY ? NEW : ['Try again'];
/** Older starters leave the form usable beside the panel. */
const leave = async (page) => { if (OVERLAY) await press(page, 'Back to form'); };
/** Not in an overlay that is fading out. */
const press = (page, name) => page.getByRole('button', { name }).and(page.locator(':not([inert] *)')).click();
const message = (page) => page.getByRole('group', { name: 'Message sent' });
const sent = (page) => message(page).getByText('Thanks - your message has been sent.').waitFor({ timeout: 25000 });
const connected = (t) => until('osf:ready', async () => (await t.events()).includes('ready'));

const TEXT = {
  b: ['This form is not available right now', 'It could not connect. If you use a VPN or privacy tool, that may be why.'],
  early: ['This form cannot send right now', 'The form lost its connection. Everything you typed is still here.'],
  c: ['Your message has not been sent', 'The form lost its connection. Everything you typed is still here.'],
  d: ['We could not confirm that your message was sent', 'It may not have arrived. Everything you typed is still here.'],
};
const LINE = {
  unsent: 'Connected again. Your message has not been sent yet. Press Send to try again.',
  doubt: 'Connected again. We could not confirm your last message. Press Send to send it again.',
  works: 'This form is working again.',
};
const line = (page) => page.locator('.osf-line');
const online = (page) => page.evaluate(() => window.dispatchEvent(new Event('online')));
/** The panel has given way to one visible line by the button, announced once. */
async function cameBack(t, text) {
  await line(t.page).waitFor({ timeout: 25000 });
  equal('the line', await line(t.page).allInnerTexts(), [text]);
  equal('no panel', await t.page.locator('.osf-panel,.osf-over:not([inert]),.osf-form-error').count(), 0);
  ok('right after the button', await line(t.page).evaluate((p) => p.previousElementSibling.matches('[type=submit]')));
  ok('the line is not announced itself', await line(t.page).evaluate((p) => !p.closest('[role=status],[aria-live]')));
  await t.page.waitForTimeout(200);
  equal('announced once', (await t.page.evaluate(() => window.said)).filter((s) => s === text).length, 1);
  await t.page.evaluate(() => { window.said = []; });
}
async function shows(page, [heading, text], buttons) {
  await panel(page).getByText(heading, { exact: true }).waitFor({ timeout: 25000 });
  equal('panel text', await panel(page).locator('p').innerText(), text);
  equal('panel buttons', await panel(page).locator('button,a').allInnerTexts(), buttons);
}

const { plain, second, third, nojs, nojsTurnstile, party, shield, told, toldShield } = forms;
const focusMode = (form) => form.generated;
const silent = (form) => form.code.replace('data-osf-embed=', 'data-osf-ui="none" data-osf-embed=');
const oldCode = (form) => `<form action="${OSF}/v1/form/${form.key}/submit" method="post"
      data-osf-key="${form.key}" data-osf-url="${OSF}">
  <label>Your email <input type="email" name="email" required></label>
  <label>Message <textarea name="message" required></textarea></label>
  <input type="text" name="_osf_hp" style="display:none" aria-hidden="true" tabindex="-1" autocomplete="off">
  <button type="submit">Send</button>
</form>
<script src="${OSF}/embed/osf.js?v=0.5.3" defer></script>`;
/** A button that is really switched on, seen through the DOM. */
const enabled = (page) => button(page).first().isEnabled();

// --- Tests ------------------------------------------------------------------------

const tests = {
  async 'JavaScript off: harmless and says so'(b) {
    const t = await open(b, plain.code, { context: { javaScriptEnabled: false } });
    ok('the line is visible', await t.page.getByText('This form needs JavaScript').isVisible());
    ok('the button is off', !(await enabled(t.page)));
    await fill(t.page, 'x');
    await t.page.press('[name=email]', 'Enter');
    await t.page.waitForTimeout(400);
    equal('address', t.page.url(), `${SITE}/`);
    equal('requests', t.requests.length, 0);
    await t.context.close();
  },
  async 'JavaScript off, allowed: posts natively and is stored'(b) {
    const t = await open(b, nojs.code, { context: { javaScriptEnabled: false } });
    const text = unique('nojs');
    ok('no JavaScript line', !(await t.page.getByText('needs JavaScript').count()));
    await fill(t.page, text);
    await button(t.page).click();
    await t.page.getByRole('heading', { name: 'Message sent' }).waitFor();
    ok('at the openSendForm address', t.page.url().startsWith(`${OSF}/v1/form/`));
    equal('stored', stored(text).length, 1);
    await t.context.close();
  },
  async 'allow_nojs with JavaScript: stays on the page, failure keeps the text'(b) {
    const t = await open(b, nojs.code, { fault: { submit: html(200) } });
    const text = unique('nojs-js');
    await fill(t.page, text);
    await button(t.page).click();
    await shows(t.page, TEXT.d, BUTTONS);
    await t.stayed();
    await t.noSuccess();
    t.fault = {};
    await press(t.page, 'Try again');
    await sent(t.page);
    equal('stored once', stored(text).length, 1);
    await t.context.close();
  },
  async 'inline scripts blocked: harmless'(b) {
    const t = await open(b, plain.code, { head: `<meta http-equiv="Content-Security-Policy" content="script-src ${OSF}">` });
    ok('the line is visible', await t.page.getByText('This form needs JavaScript').isVisible());
    ok('the button is off', !(await enabled(t.page)));
    await fill(t.page, 'x');
    await t.page.press('[name=email]', 'Enter');
    await t.page.waitForTimeout(400);
    await t.stayed();
    equal('requests', t.requests.length, 0);
    await t.context.close();
  },
  async 'inline scripts blocked, osf.js in a script tag: works'(b) {
    const t = await open(b, `${plain.code}<script src="${OSF}/embed/osf.js?v=1" defer></script>`,
      { head: `<meta http-equiv="Content-Security-Policy" content="script-src ${OSF}">` });
    const text = unique('csp');
    await until('the button is on', () => enabled(t.page));
    ok('the line is hidden', !(await t.page.getByText('This form needs JavaScript').isVisible()));
    await fill(t.page, text);
    await button(t.page).click();
    await sent(t.page);
    equal('stored', stored(text).length, 1);
    await t.stayed();
    await t.context.close();
  },
  async 'working form: quiet, sends once, and again after "Send another"'(b) {
    const t = await open(b, plain.code);
    const text = unique('happy');
    ok('no JavaScript line', !(await t.page.getByText('needs JavaScript').count()));
    await connected(t);
    equal('no panel', await panel(t.page).count(), 0);
    await fill(t.page, text);
    await button(t.page).dblclick();
    await sent(t.page);
    await t.page.keyboard.press('Enter');
    await press(t.page, 'Send another');
    equal('empty form', await t.page.inputValue('[name=message]'), '');
    await fill(t.page, `${text}2`);
    await button(t.page).click();
    await sent(t.page);
    equal('submits', t.count('submit'), 2);
    equal('stored', stored(text).length, 2);
    equal('scripts', t.count('script'), 1);
    equal('no warnings', t.warnings, []);
    await t.stayed();
    await t.context.close();
  },
  async 'default loading: nothing until the form is about one screen away'(b) {
    const t = await open(b, `<div style="height:3000px">Long page</div>${plain.code}`);
    await t.page.waitForTimeout(500);
    equal('requests far away', t.requests.length, 0);
    await t.page.evaluate(() => scrollTo(0, 1700));
    await connected(t);
    ok('the form is still off screen', await t.page.evaluate(() => document.querySelector('form').getBoundingClientRect().top > innerHeight));
    await t.context.close();
  },
  async 'data-osf-load=focus: nothing before the form is used'(b) {
    const t = await open(b, focusMode(plain));
    await t.page.mouse.wheel(0, 200);
    await t.page.mouse.move(100, 100);
    await t.page.waitForTimeout(700);
    equal('requests before focus', t.requests.length, 0);
    await t.page.focus('[name=email]');
    await connected(t);
    equal('requests', [t.count('script'), t.count('token')], [1, 1]);
    await t.context.close();
  },
  async 'data-osf-load=focus: starts at once if the form has focus'(b) {
    const t = await open(b, focusMode(plain).replace('name="email"', 'name="email" autofocus')
      .replace('<script>', '<script>document.querySelector("[name=email]").focus()</script><script>'));
    await connected(t);
    await t.context.close();
  },
  async 'autofilled and sent at once: says Connecting, stored once'(b) {
    const t = await open(b, focusMode(plain), { fault: { script: async (route) => {
      await new Promise((r) => setTimeout(r, 600));
      t.fault.script = null;
      await route.fulfill({ response: await route.fetch({ url: `${LOCAL}/embed/osf.js` }) });
    } } });
    const text = unique('autofill');
    await t.page.evaluate(([email, message]) => {
      document.querySelector('[name=email]').value = email;
      document.querySelector('[name=message]').value = message;
      document.querySelector('form [type=submit]').click();
      document.querySelector('form [type=submit]').click();
    }, [EMAIL, text]);
    equal('button', await button(t.page).innerText(), 'Connecting');
    await button(t.page).click();
    await sent(t.page);
    equal('button again', await t.page.evaluate(() => document.querySelector('form [type=submit]').textContent), 'Send');
    equal('submits', t.count('submit'), 1);
    equal('stored', stored(text).length, 1);
    const age = t.requests.find((r) => r.kind === 'submit').at - t.requests.find((r) => r.kind === 'token').at;
    ok(`the token was ${age} ms old`, age >= 4000);
    await t.context.close();
  },
  async 'typing goes on while the form is wrapped'(b) {
    for (const field of ['email', 'message']) {
      const t = await open(b, focusMode(plain));
      const typed = 'someone.with.a.rather.long.name.to.type@example.com';
      await t.page.focus(`[name=${field}]`);
      await t.page.keyboard.type(typed, { delay: 25 });
      await connected(t);
      ok('wrapped', await t.page.locator('.osf-root > form').count());
      equal('typed text', await t.page.inputValue(`[name=${field}]`), typed);
      await t.context.close();
    }
  },
  async 'selection survives wrapping, with and without moveBefore'(b) {
    for (const old of [false, true]) {
      const later = held(html(200));
      const t = await open(b, focusMode(plain), { init: old ? () => { delete Element.prototype.moveBefore; } : undefined,
        fault: { script: later } });
      await t.page.fill('[name=message]', 'hello world');
      later.release();
      await shows(t.page, TEXT.early, BUTTONS);
      t.fault = {};
      await leave(t.page);
      await t.page.evaluate(() => document.querySelector('[name=message]').setSelectionRange(2, 5));
      await t.page.evaluate(() => window.dispatchEvent(new Event('online')));
      await connected(t);
      equal('focus and selection', await t.page.evaluate(() => {
        const a = document.activeElement;
        return [a.name, a.selectionStart, a.selectionEnd, a.value];
      }), ['message', 2, 5, 'hello world']);
      await t.context.close();
    }
  },
  async 'other JSON is not success'(b) {
    for (const reply of [{}, { ok: 'true' }, { message: 'Access denied by bot protection' }, { ok: false }, null, true]) {
      const t = await open(b, silent(plain), { fault: { submit: json(reply) } });
      await fill(t.page, 'x');
      await button(t.page).click();
      await until('an error', async () => (await t.events()).includes('error:network_error'));
      await t.noSuccess();
      await t.context.close();
    }
  },
  async 'server errors keep the form usable'(b) {
    const t = await open(b, plain.code, { fault: { submit: json({ ok: false, error: { code: 'invalid_email', message: 'Bad address.' } }, 400) } });
    const text = unique('field-error');
    await fill(t.page, text);
    await button(t.page).focus();
    await t.page.keyboard.press('Enter');
    await t.page.getByText('Bad address.').last().waitFor();
    equal('no panel', await panel(t.page).count(), 0);
    equal('focus on the field', await t.page.evaluate(() => document.activeElement.name), 'email');
    equal('text kept', await t.page.inputValue('[name=message]'), text);
    t.fault = {};
    await button(t.page).click();
    await sent(t.page);
    await t.context.close();
  },
  async 'token_expired is retried once, invisibly'(b) {
    let refused = 0;
    const t = await open(b, plain.code, { fault: { submit: (route) => {
      t.fault.submit = null;
      refused++;
      return json({ ok: false, error: { code: 'token_expired', message: 'Expired.' } }, 400)(route);
    } } });
    const text = unique('expired');
    await fill(t.page, text);
    await button(t.page).click();
    await sent(t.page);
    equal('refused, submits, tokens', [refused, t.count('submit'), t.count('token')], [1, 2, 2]);
    ok('no error shown', !(await t.events()).some((e) => e.startsWith('error')));
    equal('stored', stored(text).length, 1);
    await t.context.close();
  },
  async 'maintenance: the same panels without the VPN sentence'(b) {
    const t = await open(b, plain.code, { fault: { token: MAINTENANCE } });
    await shows(t.page, [TEXT.b[0], 'It could not connect.'], EMPTY);
    t.fault = { submit: MAINTENANCE };
    await press(t.page, 'Try again');
    await until('the form is back', async () => !(await panel(t.page).count()));
    const text = unique('maintenance');
    await fill(t.page, text);
    await button(t.page).click();
    await shows(t.page, TEXT.c, BUTTONS);
    t.fault = {};
    await press(t.page, 'Try again');
    await sent(t.page);
    equal('stored', stored(text).length, 1);
    await t.context.close();
  },
  async 'quiet recovery never sends: online, visible and timer'(b) {
    for (const wake of ['online', 'visible', 'timer']) {
      const t = await open(b, plain.code, { fast: wake === 'timer' ? { retry: 3000 } : false, fault: { submit: html(200) } });
      const text = unique(`quiet-${wake}`);
      await fill(t.page, text);
      await button(t.page).click();
      await shows(t.page, TEXT.d, BUTTONS);
      t.fault = {};
      if (wake === 'online') await t.page.evaluate(() => window.dispatchEvent(new Event('online')));
      if (wake === 'visible') await t.page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
      await panel(t.page).waitFor({ state: 'detached', timeout: 6000 });
      equal('text kept', await t.page.inputValue('[name=message]'), text);
      await cameBack(t, LINE.doubt);
      await t.page.waitForTimeout(500);
      equal('submits', t.count('submit'), 1);
      equal('stored', stored(text).length, 0);
      await t.noSuccess();
      await t.context.close();
    }
  },
  async 'retries: 15, 30 and 60 seconds, then each minute, 10 at most, fresh addresses'(b) {
    const t = await open(b, plain.code, { fast: { retry: 30 }, fault: { script: html(403) } });
    await until('eleven tries', () => t.count('script') === 11);
    await t.page.waitForTimeout(500);
    equal('tries', t.count('script'), 11);
    equal('waits', (await t.page.evaluate(() => window.waits)).filter((ms) => ms > 8000).slice(0, 10).map((ms) => ms / 1000),
      [15, 15, 30, 60, 60, 60, 60, 60, 60, 60]);
    equal('different addresses', new Set(t.requests.map((r) => r.url)).size, 11);
    equal('one warning', t.warnings.length, 1);
    await t.context.close();
  },
  async 'no retries while the tab is hidden'(b) {
    const t = await open(b, plain.code, { fast: { retry: 100 }, fault: { script: html(403) }, init: () => {
      Object.defineProperty(document, 'hidden', { get: () => window.away ?? true });
    } });
    await panel(t.page).waitFor();
    await t.page.waitForTimeout(600);
    equal('tries while hidden', t.count('script'), 1);
    t.fault = {};
    await t.page.evaluate(() => { window.away = false; document.dispatchEvent(new Event('visibilitychange')); });
    await connected(t);
    await t.context.close();
  },
  async 'Copy message: the labelled values, nothing hidden, and copying can fail'(b) {
    const code = plain.code.replace('<p data-osf-note>', `<label>Topic <select name="topic"><option>Sales</option><option>Help</option></select></label>
      <label><input type="checkbox" name="news" value="yes"> Newsletter</label><label><input type="checkbox" name="other" value="yes"> Other</label>
      <input type="hidden" name="campaign" value="SECRET1"><input name="trap" value="SECRET2" style="display:none"><p data-osf-note>`);
    const t = await open(b, code, { fault: { submit: html(200) }, init: () => {
      Object.defineProperty(navigator, 'clipboard', { value: { writeText: async (text) => {
        if (window.refuse) throw new Error('no');
        window.copied = text;
      } } });
    } });
    const long = 'Hello & goodbye\n' + 'word '.repeat(500).trim();
    await fill(t.page, long);
    await t.page.selectOption('select', 'Help');
    await t.page.check('[name=news]');
    await button(t.page).click();
    await shows(t.page, TEXT.d, BUTTONS);
    await press(t.page, 'Copy message');
    await t.page.getByText('Message copied.').waitFor();
    equal('copied', await t.page.evaluate(() => window.copied), `Your email: ${EMAIL}\nMessage: ${long}\nTopic: Help\nnews: yes`);
    await t.page.evaluate(() => { window.refuse = true; });
    await press(t.page, 'Copy message');
    await t.page.getByText('Could not copy your message.').waitFor();
    equal('text kept', await t.page.inputValue('[name=message]'), long);
    await t.stayed();
    await t.context.close();
  },
  async 'code with a contact email: older starters keep their email button, the new one has none'(b) {
    for (const file of ['starter-v0.6.0.js', 'starter-v0.7.0.js', 'starter-v0.10.0.js', null]) {
      const old = readFileSync(join(ROOT, file ? `tests/browser/fixtures/${file}` : 'templates/embed/starter.js'), 'utf8');
      const code = plain.code.replace(' data-osf-load=', ' data-osf-contact="hello@shop.example.net" data-osf-load=')
        .replace(/<script>[^]*<\/script>/, () => `<script>\n${old}</script>`);
      const t = await open(b, code, { fault: { submit: html(200) } });
      await fill(t.page, 'hello');
      await button(t.page).click();
      await shows(t.page, TEXT.d, file ? ['Try again', 'Send by email', 'Copy message'] : NEW);
      if (file) {
        await t.page.evaluate(() => document.addEventListener('click', (e) => {
          if (e.target.href) { window.clicked = e.target.href; e.preventDefault(); }
        }));
        await t.page.getByRole('link', { name: 'Send by email' }).click();
        ok(`${file}: address`, (await t.page.evaluate(() => window.clicked)).startsWith('mailto:hello@shop.example.net?'));
      }
      t.fault = {};
      await press(t.page, 'Try again');
      await sent(t.page);
      await t.context.close();
    }
  },
  async 'Turnstile: a widget that does not load is a failure'(b) {
    const t = await open(b, plain.code, { turnstile: true, fault: { turnstile: html(200) } });
    await shows(t.page, TEXT.b, EMPTY);
    ok('its own code', (await t.events()).includes('error:turnstile_failed_to_load'));
    t.fault = {};
    await press(t.page, 'Try again');
    await connected(t);
    ok('widget', await t.page.getByText('widget').isVisible());
    await fill(t.page, 'x');
    await button(t.page).click();
    await sent(t.page);
    equal('response sent', new URLSearchParams(t.requests.find((r) => r.kind === 'submit').data).get('_osf_cf'), 'response-0');
    await t.context.close();
  },
  async 'Turnstile: waits for the response, then asks for it'(b) {
    const t = await open(b, plain.code, { turnstile: true, init: () => { window.cfManual = true; } });
    await connected(t);
    await fill(t.page, 'keep me');
    await button(t.page).click();
    await t.page.locator('.osf-form-error').getByText('Please complete the security check, then send again.').waitFor({ timeout: 16000 });
    equal('submits', t.count('submit'), 0);
    equal('text kept', await t.page.inputValue('[name=message]'), 'keep me');
    await t.noSuccess();
    await button(t.page).click();
    await t.page.waitForTimeout(1000);
    await t.page.evaluate(() => window.cf.callback('late'));
    await sent(t.page);
    equal('submits', t.count('submit'), 1);
    await t.context.close();
  },
  async 'Turnstile: an error after loading is left to the server'(b) {
    const t = await open(b, plain.code, { turnstile: true, init: () => { window.cfManual = true; },
      fault: { submit: json({ ok: false, error: { code: 'turnstile_required', message: 'The Turnstile challenge response is missing.' } }, 400) } });
    await connected(t);
    await t.page.evaluate(() => window.cf['error-callback']('300010'));
    await fill(t.page, 'x');
    await button(t.page).click();
    await t.page.locator('.osf-form-error').getByText('response is missing').waitFor({ timeout: 7000 });
    await t.noSuccess();
    await t.context.close();
  },
  async 'data-osf-ui=none: no panels, a code per case, osf:ready'(b) {
    const cases = {
      script_failed: { script: html(200) }, token_failed: { token: html(200) },
      turnstile_failed_to_load: { turnstile: html(403) }, maintenance: { token: MAINTENANCE },
    };
    for (const [code, fault] of Object.entries(cases)) {
      const t = await open(b, silent(plain), { fault, turnstile: true });
      await until(code, async () => (await t.events()).includes(`error:${code}`));
      equal('no panel', await panel(t.page).count(), 0);
      ok('the form is there', await button(t.page).isVisible() && await enabled(t.page));
      t.fault = {};
      await fill(t.page, 'x');
      await button(t.page).click();
      equal('button text', await button(t.page).innerText(), 'Send');
      await until('success', async () => (await t.events()).includes('success'));
      equal('events', await t.events(), [`error:${code}`, 'ready', 'submit', 'success']);
      await t.context.close();
    }
  },
  async 'forms added later: init() and astro:page-load, safe to repeat'(b) {
    const t = await open(b, plain.code);
    await connected(t);
    const text = unique('later');
    await t.page.evaluate((code) => { document.body.innerHTML = `<main>${code}</main>`; }, second.code);
    ok('off until init', !(await enabled(t.page)));
    await t.page.evaluate(() => {
      document.dispatchEvent(new Event('astro:page-load'));
      window.openSendForm.init();
      window.openSendForm.init();
    });
    await until('token for the new form', () => t.count('token') === 2);
    await fill(t.page, text);
    await button(t.page).click();
    await sent(t.page);
    await t.page.waitForTimeout(300);
    equal('requests', [t.count('script'), t.count('token'), t.count('submit')], [1, 2, 1]);
    equal('stored for the second form', stored(text).map((r) => r.form_id), [second.id]);
    await t.context.close();
  },
  async 'several forms, and an old one, on one page'(b) {
    const t = await open(b, `<div id="a">${plain.code}</div><div id="b" style="margin:300px 0">${second.code}</div><div id="c">${oldCode(third)}</div>`);
    await until('three tokens', () => t.count('token') === 3);
    const texts = ['a', 'b', 'c'].map((id) => unique(`multi-${id}`));
    for (const [i, id] of ['a', 'b', 'c'].entries()) {
      await t.page.fill(`#${id} [name=email]`, EMAIL);
      await t.page.fill(`#${id} [name=message]`, texts[i]);
    }
    // After all the filling: a dialog that opens takes the focus.
    for (const id of ['a', 'b', 'c']) await t.page.click(`#${id} [type=submit]`);
    await until('three successes', async () => (await t.events()).filter((e) => e === 'success').length === 3);
    equal('stored', texts.map((text) => stored(text).map((r) => r.form_id)), [[plain.id], [second.id], [third.id]]);
    equal('submits', t.count('submit'), 3);
    await t.stayed();
    await t.context.close();
  },
  async 'old embed code: sends, and fails in place with the same words'(b) {
    const t = await open(b, oldCode(plain), { fault: { token: html(200) } });
    const message = t.page.locator('.osf-form-error');
    await message.getByText(`${TEXT.b[0]}. ${TEXT.b[1]}`).waitFor();
    const text = unique('old');
    await fill(t.page, text);
    await button(t.page).click();
    await message.getByText(`${TEXT.c[0]}. ${TEXT.c[1]}`).waitFor();
    t.fault = { submit: html(200) };
    await button(t.page).click();
    await until('a submit', () => t.count('submit') === 1);
    await message.getByText(`${TEXT.d[0]}. ${TEXT.d[1]}`).waitFor();
    equal('text kept', await t.page.inputValue('[name=message]'), text);
    await t.stayed();
    await t.noSuccess();
    t.fault = {};
    await t.page.evaluate(() => window.dispatchEvent(new Event('online')));
    await cameBack(t, LINE.doubt);
    equal('not sent by itself', stored(text).length, 0);
    await button(t.page).click();
    await sent(t.page);
    equal('stored once', stored(text).length, 1);
    equal('one warning for each fault', t.warnings.length, 2);
    await t.context.close();
  },
  async 'diagnostics: one warning, and the local hint only on local names'(b) {
    for (const [url, local] of [[`${SITE}/`, false], ['http://localhost:4321/', true], ['http://127.0.0.1:4321/', true],
      ['http://[::1]:4321/', true], ['http://shop.localhost/', true], ['https://shop.test/', true], ['https://test.example.net/', false]]) {
      const { origin } = new URL(url);
      const t = await open(b, plain.code, { url, fault: { token: html(403) } });
      await panel(t.page).waitFor();
      const hint = await panel(t.page).locator('p').innerText();
      equal(`hint on ${origin}`, hint.includes(`This form is not connected. Add ${origin} to ${ADDRESSES} in openSendForm.`), local);
      ok('no other hint', local || !hint.includes(ADDRESSES));
      await press(t.page, 'Try again');
      await until('a second try', () => t.count('token') === 2);
      equal('warnings', t.warnings.length, 1);
      ok('origin and guide', t.warnings[0].includes(origin) && /https:\/\/opensendform\.com\/guides\/(install|local-testing)$/.test(t.warnings[0]));
      await t.context.close();
    }
  },
  async 'panels: 280px wide, site font and colours, no shadow, keyboard'(b) {
    const t = await open(b, plain.code, {
      context: { viewport: { width: 280, height: 700 }, reducedMotion: 'reduce' }, fault: { submit: html(200) },
      head: '<style>body{margin:8px;font:18px Georgia;color:rgb(10,60,90);--osf-border:rgb(1,2,3);--osf-radius:9px}input,textarea{width:100%;box-sizing:border-box}</style>',
    });
    await fill(t.page, 'hello');
    await button(t.page).focus();
    await t.page.keyboard.press('Enter');
    await shows(t.page, TEXT.d, BUTTONS);
    ok('nothing wider than the screen', await t.page.evaluate(() => document.documentElement.scrollWidth <= 280));
    equal('look', await panel(t.page).evaluate((p) => {
      const s = getComputedStyle(p), c = getComputedStyle(p.querySelector('button'));
      return [s.fontFamily, s.color, s.borderTopColor, s.borderTopLeftRadius, s.boxShadow, c.fontFamily, c.fontSize, c.color, c.boxShadow, s.position];
    }), ['Georgia', 'rgb(10, 60, 90)', 'rgb(1, 2, 3)', '9px', 'none', 'Georgia', '18px', 'rgb(10, 60, 90)', 'none', 'static']);
    equal('focus stays on Send', await t.page.evaluate(() => document.activeElement.textContent), 'Send');
    ok('announced', await t.page.locator('[role=status]').getByText(TEXT.d[0]).count());
    await t.page.keyboard.press('Tab');
    equal('next in line', await t.page.evaluate(() => document.activeElement.textContent), 'Try again');
    await t.page.keyboard.press('Enter');
    await until('a second try', () => t.count('submit') === 2);
    await panel(t.page).waitFor();
    equal('focus is not lost', await t.page.evaluate(() => document.activeElement === document.body), false);
    t.fault = {};
    await t.page.keyboard.press('Enter');
    await sent(t.page);
    await t.context.close();
  },
  async 'focus moves into the panel that replaces the fields, and back'(b) {
    const t = await open(b, focusMode(plain), { fault: { token: html(200) } });
    await t.page.focus('[name=message]');
    await shows(t.page, TEXT.b, EMPTY);
    ok('the fields are gone', !(await t.page.isVisible('[name=message]')));
    equal('focus', await t.page.evaluate(() => document.activeElement.textContent), 'Try again');
    await t.page.keyboard.press('Enter');
    await until('a second try', () => t.count('token') === 2);
    await until('ready again', async () => (await panel(t.page).innerText()).includes('Try again'));
    equal('focus after another failure', await t.page.evaluate(() => document.activeElement.textContent), 'Try again');
    t.fault = {};
    await t.page.keyboard.press('Enter');
    await t.page.waitForSelector('[name=message]', { state: 'visible' });
    equal('focus is back', await t.page.evaluate(() => document.activeElement.name), 'message');
    await t.stayed();
    await t.context.close();
  },
  async 'the manual test page, over a real connection'(b) {
    const context = await b.newContext();
    const page = await context.newPage();
    await page.goto(`${LOCAL}/embed/manual.html?key=${plain.key}`);
    await panel(page).getByText(`Add ${LOCAL} to Website addresses`).waitFor();
    equal('buttons', await panel(page).locator('button,a').allInnerTexts(), NEW);
    await page.getByText('osf:error').first().waitFor();
    await page.goto(`${LOCAL}/embed/manual.html`);
    ok('without a key the form stays off', !(await page.locator('#osf-manual [type=submit]').isEnabled()));
    await context.close();
  },
};

// Every request, with every fault: nothing typed, typed, and sent.
for (const kind of ['script', 'token']) {
  for (const [name, fault] of Object.entries(FAULTS)) {
    tests[`${kind} answered with ${name}: untouched form`] = async (b) => {
      const t = await open(b, plain.code, { fast: true, fault: { [kind]: fault } });
      await shows(t.page, TEXT.b, EMPTY);
      equal('the fields are replaced by a panel, not by the overlay', await t.page.isVisible('[name=message]'), OVERLAY);
      await t.stayed();
      t.fault = {};
      await press(t.page, 'Try again');
      await t.page.waitForSelector('[name=message]', { state: 'visible' });
      await until('the panel is gone', async () => !(await panel(t.page).count()));
      await t.stayed();
      await t.context.close();
    };
    tests[`${kind} answered with ${name}: typed, then sent`] = async (b) => {
      const later = held(fault);
      const t = await open(b, focusMode(plain), { fast: true, fault: { [kind]: later } });
      const text = unique(`${kind}-${name.replace(' ', '')}`);
      await fill(t.page, text);
      later.release();
      await shows(t.page, TEXT.early, BUTTONS);
      await leave(t.page);
      await button(t.page).click();
      await shows(t.page, TEXT.c, BUTTONS);
      equal('text kept', await t.page.inputValue('[name=message]'), text);
      equal('button', await button(t.page).innerText(), 'Send');
      await t.stayed();
      await t.noSuccess();
      equal('nothing sent', t.count('submit'), 0);
      t.fault = {};
      await press(t.page, 'Try again');
      await sent(t.page);
      await t.stayed();
      equal('stored once', stored(text).length, 1);
      await t.context.close();
    };
  }
}
for (const [name, fault] of Object.entries(FAULTS)) {
  tests[`submit answered with ${name}`] = async (b) => {
    const t = await open(b, plain.code, { fast: true, fault: { submit: fault } });
    const text = unique(`submit-${name.replace(' ', '')}`);
    await fill(t.page, text);
    await button(t.page).click();
    await shows(t.page, TEXT.d, BUTTONS);
    equal('text kept', await t.page.inputValue('[name=message]'), text);
    await t.stayed();
    await t.noSuccess();
    t.fault = {};
    await press(t.page, 'Try again');
    await sent(t.page);
    await t.stayed();
    equal('submits', t.count('submit'), 2);
    equal('stored once', stored(text).length, 1);
    await t.context.close();
  };
}

// --- Coming back by itself, for the starter and for old embed code -------------------

const FORMS = {
  starter: { code: () => focusMode(plain), shown: (page, text) => shows(page, text, BUTTONS) },
  'old code': {
    code: () => oldCode(plain),
    shown: (page, [heading, text]) => page.locator('.osf-form-error').getByText(`${heading}. ${text}`).waitFor({ timeout: 12000 }),
  },
};
for (const [kind, form] of Object.entries(FORMS)) {
  /** A form that could not connect, with something typed. */
  const unconnected = async (b, name) => {
    const later = held(html(200));
    const t = await open(b, form.code(), { fault: { token: later } });
    const text = unique(`${name}-${kind.replace(' ', '')}`);
    await fill(t.page, text);
    later.release();
    return [t, text];
  };
  tests[`${kind}: back after a send that never left, says so until the next send`] = async (b) => {
    const [t, text] = await unconnected(b, 'unsent');
    await button(t.page).click();
    await form.shown(t.page, TEXT.c);
    t.fault = {};
    await online(t.page);
    await cameBack(t, LINE.unsent);
    equal('nothing sent', [t.count('submit'), stored(text).length], [0, 0]);
    await button(t.page).click();
    equal('line gone', await line(t.page).count(), 0);
    await sent(t.page);
    equal('stored once', stored(text).length, 1);
    await t.stayed();
    await t.context.close();
  };
  tests[`${kind}: back after an unconfirmed send, and the line goes on a new failure`] = async (b) => {
    const [t, text] = await unconnected(b, 'doubt');
    t.fault = { submit: html(200) };
    await button(t.page).click();
    await form.shown(t.page, TEXT.d);
    // A later retry that cannot connect must not claim that nothing was sent.
    t.fault = { token: html(200) };
    await online(t.page);
    await until('a failed retry', async () => (await t.events()).filter((e) => e.startsWith('error')).at(-1) === 'error:token_failed');
    await form.shown(t.page, TEXT.d);
    t.fault = {};
    await online(t.page);
    await cameBack(t, LINE.doubt);
    t.fault = { submit: html(200) };
    await button(t.page).click();
    await form.shown(t.page, TEXT.d);
    equal('line gone', await line(t.page).count(), 0);
    t.fault = {};
    await online(t.page);
    await cameBack(t, LINE.doubt);
    await button(t.page).click();
    await sent(t.page);
    equal('line gone', await line(t.page).count(), 0);
    equal('stored once', stored(text).length, 1);
    await t.context.close();
  };
  tests[`${kind}: back after another failure, says that it works`] = async (b) => {
    const [t] = await unconnected(b, 'works');
    await until('a failure', async () => (await t.events()).includes('error:token_failed'));
    t.fault = {};
    await online(t.page);
    if (OVERLAY && kind === 'starter') {
      // It came back while the visitor was typing, so they never knew.
      await connected(t);
      await t.page.waitForTimeout(2500);
      equal('nothing shown or said', [await panel(t.page).count(), await line(t.page).count(), await said(t.page)], [0, 0, []]);
    } else await cameBack(t, LINE.works);
    await button(t.page).click();
    equal('line gone', await line(t.page).count(), 0);
    await sent(t.page);
    await t.context.close();
  };
  tests[`${kind}: a maintenance reply keeps the old wording`] = async (b) => {
    const t = await open(b, form.code(), { fault: { submit: MAINTENANCE } });
    await fill(t.page, 'x');
    await button(t.page).click();
    await form.shown(t.page, TEXT.c);
    t.fault = {};
    await online(t.page);
    await cameBack(t, LINE.unsent);
    await t.context.close();
  };
  tests[`${kind}: a reconnection that the visitor started, then sent: no line`] = async (b) => {
    const [t, text] = await unconnected(b, 'pressed');
    await until('a failure', async () => (await t.events()).includes('error:token_failed'));
    t.fault = {};
    await button(t.page).click();
    await sent(t.page);
    equal('no line', await line(t.page).count(), 0);
    ok('never announced', !(await t.page.evaluate(() => window.said)).some((s) => s.startsWith('Connected again')));
    equal('stored once', stored(text).length, 1);
    await t.context.close();
  };
}

Object.assign(tests, {
  async 'Try again that connects and sends: no line'(b) {
    const t = await open(b, plain.code, { fault: { submit: html(200) } });
    await fill(t.page, unique('again'));
    await button(t.page).click();
    await shows(t.page, TEXT.d, BUTTONS);
    t.fault = {};
    await press(t.page, 'Try again');
    await sent(t.page);
    equal('no line', await line(t.page).count(), 0);
    ok('never announced', !(await t.page.evaluate(() => window.said)).some((s) => s.startsWith('Connected again')));
    await t.context.close();
  },
  async 'Try again with nothing to send: no line'(b) {
    const later = held(html(200));
    const t = await open(b, focusMode(plain), { fault: { token: later } });
    await fill(t.page, 'x');
    later.release();
    await panel(t.page).waitFor();
    t.fault = {};
    await press(t.page, 'Try again');
    await connected(t);
    equal('no line, no panel', [await line(t.page).count(), await panel(t.page).count()], [0, 0]);
    await t.context.close();
  },
  async 'Send pressed while it reconnects by itself: no line'(b) {
    const t = await open(b, plain.code, { fault: { submit: html(200) } });
    const text = unique('during');
    await fill(t.page, text);
    await button(t.page).click();
    await shows(t.page, TEXT.d, BUTTONS);
    await leave(t.page);
    t.fault = { token: async (route) => {
      await new Promise((r) => setTimeout(r, 800));
      await route.fulfill({ response: await route.fetch({ url: LOCAL + new URL(route.request().url()).pathname }) });
    } };
    await online(t.page);
    await button(t.page).click();
    await sent(t.page);
    equal('no line', await line(t.page).count(), 0);
    equal('stored once', stored(text).length, 1);
    await t.context.close();
  },
  async 'data-osf-ui=none: no line after coming back'(b) {
    const t = await open(b, silent(plain), { fault: { submit: html(200) } });
    await fill(t.page, 'x');
    await button(t.page).click();
    await until('a failure', async () => (await t.events()).includes('error:network_error'));
    t.fault = {};
    await online(t.page);
    await connected(t);
    await t.page.waitForTimeout(300);
    equal('no line', await line(t.page).count(), 0);
    await t.context.close();
  },
  async 'min_seconds: waits one second longer, at least four'(b) {
    await Promise.all([[6, 7000], [2, 4000], [undefined, 4000], ['6', 4000], [-1, 4000], [6.5, 4000]].map(async ([min, age]) => {
      const t = await open(b, plain.code, { fault: {
        token: json({ ok: true, token: 'stub', ...(min === undefined ? {} : { min_seconds: min }) }), submit: json({ ok: true }),
      }, init: () => {
        // By the clock of the page, as a busy computer delays what this script sees.
        const real = window.fetch, timer = window.setTimeout;
        window.clock = {};
        window.fetch = (address, ...rest) => {
          if (/submit$/.test(address)) window.clock.sent = performance.now();
          return real(address, ...rest).then((r) => { if (/token$/.test(address)) window.clock.token = performance.now(); return r; });
        };
        document.addEventListener('submit', () => { window.clock.pressed = performance.now(); window.clock.asked = []; }, true);
        window.setTimeout = (run, ms, ...rest) => { window.clock.asked?.push(ms); return timer(run, ms, ...rest); };
      } });
      await connected(t);
      await fill(t.page, 'x');
      await button(t.page).click();
      await sent(t.page);
      const { token, pressed, sent: left, asked } = await t.page.evaluate(() => window.clock);
      const waited = left - token, rest = Math.max(0, token + age - pressed);
      ok(`min_seconds ${JSON.stringify(min)}: sent after ${waited} ms`, waited >= age - 50);
      ok(`min_seconds ${JSON.stringify(min)}: no longer than needed, ${rest} ms, asked for ${asked}`, asked.some((ms) => Math.abs(ms - rest) < 500));
      await t.context.close();
    }));
  },
  async 'MIN_SUBMIT_SECONDS above 4: the message is stored'(b) {
    for (const code of [plain.code, oldCode(plain)]) {
      const t = await open(b, code, { local: SLOW });
      const text = unique('slow');
      await connected(t);
      await fill(t.page, text);
      await button(t.page).click();
      await sent(t.page);
      equal('stored', stored(text).length, 1);
      await t.context.close();
    }
  },
  async 'allow_nojs with Turnstile: the default code'(b) {
    const off = await open(b, nojsTurnstile.code, { context: { javaScriptEnabled: false } });
    ok('the line is visible', await off.page.getByText('This form needs JavaScript').isVisible());
    ok('the button is off', !(await enabled(off.page)));
    equal('no action', await off.page.locator('form').getAttribute('action'), null);
    await off.context.close();
    const t = await open(b, nojsTurnstile.code, { turnstile: true });
    await connected(t);
    await fill(t.page, 'x');
    await button(t.page).click();
    await sent(t.page);
    await t.stayed();
    await t.context.close();
  },
  async 'a starter from before this change works with the new osf.js'(b) {
    const old = readFileSync(join(ROOT, 'tests/browser/fixtures/starter-3d52d87.js'), 'utf8');
    const code = plain.code.replace(/data-osf-embed="\d"/, 'data-osf-v="0.5.4"').replace(/<script>[^]*<\/script>/, () => `<script>${old}</script>`);
    const t = await open(b, code, { fault: { submit: html(200) } });
    const text = unique('old-starter');
    await fill(t.page, text);
    await button(t.page).click();
    await shows(t.page, TEXT.c, ['Try again', 'Copy message']);
    t.fault = {};
    await online(t.page);
    await panel(t.page).waitFor({ state: 'detached' });
    equal('not sent by itself', stored(text).length, 0);
    await button(t.page).click();
    await sent(t.page);
    equal('stored once', stored(text).length, 1);
    await t.stayed();
    await t.context.close();
  },
});

// --- Typing while the form connects ---------------------------------------------------

/**
 * Someone types while osf.js wraps the form, and while the button moves into the
 * Turnstile row. Each try types until both have happened, and then a little more, so
 * that every one is typed through the move. Nothing may be lost, repeated or put
 * elsewhere, and the caret must stay where it was. "Paste" inserts six characters at
 * once, as pasting and filling in do: with moveBefore, Firefox dropped such a piece.
 */
const TRIES = 60;
const SPEEDS = [['fast', 0], ['quick', 15], ['normal', 60], ['paste', 5]];
const STARTERS = {
  'the current starter': readFileSync(join(ROOT, 'templates/embed/starter.js'), 'utf8'),
  'the current starter with its box': readFileSync(join(ROOT, 'templates/embed/starter.js'), 'utf8'),
  'the 0.12.0 starter with its box': readFileSync(join(ROOT, 'tests/browser/fixtures/starter-v0.12.0.js'), 'utf8'),
  'the 0.11.0 starter with its box': readFileSync(join(ROOT, 'tests/browser/fixtures/starter-v0.11.0.js'), 'utf8'),
  'the 0.10.0 starter': readFileSync(join(ROOT, 'tests/browser/fixtures/starter-v0.10.0.js'), 'utf8'),
  'the 0.9.0 starter': readFileSync(join(ROOT, 'tests/browser/fixtures/starter-v0.9.0.js'), 'utf8'),
  'the 0.6.0 starter': readFileSync(join(ROOT, 'tests/browser/fixtures/starter-v0.6.0.js'), 'utf8'),
  'code without a starter': null,
};
async function typeThrough(b, code, field, middle) {
  const t = await open(b, code, { go: false, head: SHOP, context: at(1280), turnstile: true });
  t.body = t.body.replace('<label>Message', '<label>Subject <input name="subject"></label><label>Message');
  const { page } = t;
  for (let n = 0; n < TRIES; n++) {
    const [speed, delay] = SPEEDS[n % SPEEDS.length];
    const script = held((route) => route.fulfill({ contentType: 'text/javascript', body: readFileSync(join(ROOT, 'public/embed/osf.js'), 'utf8') }));
    const token = held(json({ ok: true, token: 'stub', turnstile: { sitekey: 'site' } }));
    t.fault = { script, token };
    // The script tag of old code holds up DOMContentLoaded.
    await page.goto(`${SITE}/`, { waitUntil: 'commit' });
    const input = page.locator(`[name=${field}]`);
    await input.waitFor();
    await button(page).waitFor();
    await input.focus();
    const [before, after] = middle ? ['start', 'end'] : ['', ''];
    if (middle) {
      await page.keyboard.insertText(before + after);
      for (const _ of after) await page.keyboard.press('ArrowLeft');
    }
    let typed = '';
    const type = async (length) => {
      const next = Array.from({ length }, (_, i) => String.fromCharCode(97 + ((typed.length + i) * 7) % 26)).join('');
      await (speed === 'paste' ? page.keyboard.insertText(next) : page.keyboard.type(next, { delay }));
      typed += next;
    };
    const size = { fast: 12, quick: 5, normal: 2, paste: 6 }[speed];
    await type(size);
    ok('nothing has moved yet', !(await page.locator('.osf-root').count()));
    setTimeout(script.release, Math.random() * 40);
    const until = async (selector) => {
      for (const end = Date.now() + 25000; !(await page.locator(selector).count());) {
        await type(size);
        if (Date.now() > end) throw new Error(`waited in vain: ${selector}`);
      }
    };
    await until('.osf-root > form');
    setTimeout(token.release, Math.random() * 40);
    await until(':is(.osf-bar,.osf-row) > .osf-cf > div > div');
    await type(size);
    const what = `try ${n + 1}, ${speed}`;
    equal(what, await input.inputValue(), before + typed + after);
    ok(`${what}: focus`, await input.evaluate((f) => f === document.activeElement));
    // An email field does not tell where its caret is.
    const caret = await input.evaluate((f) => [f.selectionStart, f.selectionEnd]);
    if (field !== 'email') equal(`${what}: caret`, caret, Array(2).fill((before + typed).length));
    await page.keyboard.press('Backspace');
    equal(`${what}: Backspace at the caret`, await input.inputValue(), before + typed.slice(0, -1) + after);
  }
  await t.context.close();
}
for (const [name, starter] of Object.entries(STARTERS)) {
  const code = starter ? (name.endsWith('box') ? shield : plain).code.replace(/<script>[^]*<\/script>/, () => `<script>\n${starter}</script>`) : oldCode(plain);
  for (const field of ['email', 'subject', 'message']) {
    for (const middle of [false, true]) {
      tests[`typing while it connects: ${name}, ${field}, caret ${middle ? 'in the middle' : 'at the end'}`] = (b) => typeThrough(b, code, field, middle);
    }
  }
}
Object.assign(tests, {
  async 'an answer to one form does not take the focus from someone typing in another'(b) {
    const search = '<input name="search">';
    const bad = json({ ok: false, error: { code: 'invalid_email', message: 'Bad address.' } }, 400);
    for (const [target, answer] of [['#b [name=message]', null], ['#b [name=email]', bad], ['[name=search]', null], ['[name=search]', bad]]) {
      const submit = held(answer ?? json({ ok: true }));
      const t = await open(b, `${search}<div id="a">${plain.code}</div><div id="b">${second.code}</div>`, { fault: { submit } });
      await t.page.fill('#a [name=email]', EMAIL);
      await t.page.fill('#a [name=message]', 'x');
      await t.page.click('#a [type=submit]');
      await until('the message on its way', () => t.count('submit') === 1);
      await t.page.focus(target);
      setTimeout(submit.release, 60);
      const typed = 'typed while the other form is answered.';
      const shown = async () => (await t.events()).some((e) => /success|error/.test(e));
      let text = '';
      for (const end = Date.now() + 25000; !(await shown());) {
        await t.page.keyboard.type(typed, { delay: 5 });
        text += typed;
        ok('an answer in time', Date.now() < end);
      }
      await t.page.keyboard.type(typed);
      equal(`${target}: the text`, await t.page.inputValue(target), text + typed);
      if (!answer) await sent(t.page);
      await t.context.close();
    }
  },
  async 'keys on the button while it moves into the Turnstile row send once'(b) {
    await Promise.all(['Space', 'Enter'].flatMap((key) => Array(6).fill(key)).map(async (key, i) => {
      const token = held(json({ ok: true, token: 'stub', turnstile: { sitekey: 'site' } }));
      const t = await open(b, plain.code, { head: SHOP, context: at(1280), turnstile: true, fault: { token } });
      await fill(t.page, 'x');
      await until('a token request', () => t.count('token') === 1);
      await button(t.page).focus();
      setTimeout(token.release, i * 8);
      await t.page.keyboard.press(key, { delay: 40 });
      await sent(t.page);
      equal(`${key}: submits`, t.count('submit'), 1);
      equal(`${key}: message`, new URLSearchParams(t.requests.find((r) => r.kind === 'submit').data).get('message'), 'x');
      await t.context.close();
    }));
  },
});

// --- The addresses of the scripts ---------------------------------------------------

Object.assign(tests, {
  async 'osf.js: the same address for every version, a fresh one on retries'(b) {
    const t = await open(b, plain.code, { fault: { script: html(403) } });
    await panel(t.page).waitFor();
    t.fault = {};
    await press(t.page, 'Try again');
    await connected(t);
    const [first, retry] = t.requests.filter((r) => r.kind === 'script').map((r) => r.url);
    equal('first', first, `${OSF}/embed/osf.js`);
    ok(`retry: ${retry}`, /\/embed\/osf\.js\?retry=\d+$/.test(retry));
    await t.context.close();
  },
  async 'caching: an hour and a 304, a year for ?v='() {
    for (const script of ['osf.js', 'confetti.js']) {
      const plainAddress = await fetch(`${LOCAL}/embed/${script}`);
      equal('one hour', plainAddress.headers.get('cache-control'), 'public, max-age=3600');
      const again = await fetch(`${LOCAL}/embed/${script}`, { headers: { 'if-none-match': plainAddress.headers.get('etag') } });
      equal('not modified', again.status, 304);
    }
    equal('a year', (await fetch(`${LOCAL}/embed/osf.js?v=0.5.3`)).headers.get('cache-control'), 'public, max-age=31536000, immutable');
  },
});

// --- The Turnstile row --------------------------------------------------------------

const WIDTHS = [280, 375, 480, 768, 1280];
const SHOP = `<style>body{margin:12px;font:16px/1.5 sans-serif}label{display:block;margin:0 0 16px}
  input,textarea{display:block;width:100%;box-sizing:border-box}
  form [type=submit]{margin:10px 0 20px;padding:10px 24px;border:3px solid rgb(9,8,7);border-radius:11px;background:rgb(20,90,60);color:rgb(250,250,240);font:700 17px serif}</style>`;
const at = (width) => ({ viewport: { width, height: 900 } });
/**
 * The width that the button has by itself, measured on a copy. Fonts differ between
 * systems, so a fixed number of pixels would not do. Runs in the page.
 */
const ownWidth = () => {
  const send = document.querySelector('form [type=submit]');
  const copy = send.cloneNode(true);
  for (const [name, value] of [['position', 'absolute'], ['width', 'max-content'], ['min-width', '0'], ['max-width', 'none']]) copy.style.setProperty(name, value, 'important');
  send.parentNode.append(copy);
  const { width } = copy.getBoundingClientRect();
  copy.remove();
  return width;
};
/** Where things are, in whole pixels, and how the button looks. */
const layout = async (page) => ({ own: await page.evaluate(ownWidth), ...await page.evaluate(() => {
  const box = (node) => {
    if (!node) return null;
    const { left, right, top, bottom } = node.getBoundingClientRect();
    return { left: Math.round(left), right: Math.round(right), top: Math.round(top), bottom: Math.round(bottom), middle: Math.round((top + bottom) / 2) };
  };
  const find = (selector) => document.querySelector(selector);
  const send = find('form [type=submit]'), look = getComputedStyle(send);
  return {
    form: box(find('form')), send: box(send), widget: box(find('.osf-cf > div > div')), box: box(find('.osf-cf')), row: box(find('.osf-bar,.osf-row')),
    note: box(find('.osf-panel,.osf-line')), overflow: document.documentElement.scrollWidth > innerWidth,
    height: document.documentElement.scrollHeight,
    look: [look.backgroundColor, look.color, look.font, look.padding, look.borderTopWidth, look.borderTopLeftRadius],
  };
}) });
const close = (what, a, b2, by = 1) => ok(`${what}: ${a} and ${b2}`, Math.abs(a - b2) <= by);
/** The place of the widget: the widget itself, or the empty box. */
const place = (l) => l.widget ?? l.box;
/** The current layout: the box at the left edge, Send at the right edge, their bottom edges in line. */
function sideBySide(l) {
  equal('widget on the left edge', place(l).left, l.form.left);
  equal('button on the right edge', l.send.right, l.form.right);
  ok('the button keeps its own width', l.send.right - l.send.left <= l.own + 1);
  equal('bottom edges', place(l).bottom, l.send.bottom);
}
/** What a starter of format 2 made, which must stay: the button left, the widget right. */
function sideBySideTwo(l) {
  equal('button on the left edge', l.send.left, l.form.left);
  equal('widget on the right edge', place(l).right, l.form.right);
  ok('the button keeps its own width', l.send.right - l.send.left <= l.own + 1);
  close('vertically centred', place(l).middle, l.send.middle);
}
/** For code with a box from its starter. */
const boxed = FORMAT_TWO.includes(process.env.STARTER) ? sideBySideTwo : sideBySide;
function stacked(l) {
  equal('widget on the left edge', place(l).left, l.form.left);
  ok('button below the widget', l.send.top >= place(l).bottom);
  equal('button full width', [l.send.left, l.send.right], [l.form.left, l.form.right]);
}
const boxSize = (l) => [l.box.right - l.box.left, l.box.bottom - l.box.top];

for (const width of WIDTHS) {
  tests[`Turnstile row: ${width}px wide, with a panel and a line below it`] = async (b) => {
    const before = await open(b, focusMode(plain), { head: SHOP, context: at(width) });
    const { look } = await layout(before.page);
    await before.context.close();

    const t = await open(b, plain.code, { head: SHOP, context: at(width), turnstile: true, fault: { submit: html(200) } });
    await connected(t);
    const check = width <= 480 ? stacked : sideBySide;
    let l = await layout(t.page);
    check(l);
    ok('no sideways scrolling', !l.overflow);
    equal('the look of the button', l.look, look);
    equal('compact only where the normal widget does not fit', await t.page.evaluate(() => window.cf.size), width === 280 ? 'compact' : 'normal');

    await fill(t.page, 'x');
    await button(t.page).click();
    await shows(t.page, TEXT.d, BUTTONS);
    const form = l.form, send = l.send;
    const under = async () => {
      l = await layout(t.page);
      check(l);
      ok('below the row', l.note.top >= Math.max(l.send.bottom, l.widget.bottom));
      equal('full width', [l.note.left, l.note.right], [l.form.left, l.form.right]);
      ok('no sideways scrolling', !l.overflow);
    };
    if (OVERLAY) {
      l = await layout(t.page);
      equal('nothing moved', [l.form, l.send], [form, send]);
    } else await under();
    t.fault = {};
    await online(t.page);
    await cameBack(t, LINE.doubt);
    await under();
    await button(t.page).click();
    await sent(t.page);
    await t.context.close();
  };
  tests[`Turnstile row: ${width}px wide, nothing moves when the widget appears`] = async (b) => {
    let release;
    const waiting = new Promise((r) => { release = r; });
    const t = await open(b, `${plain.code}<p id="after">After</p>`, { head: SHOP, context: at(width), turnstile: true, fault: {
      turnstile: async (route) => { await waiting; await route.fulfill({ contentType: 'text/javascript', body: TURNSTILE }); },
    } });
    await t.page.locator('.osf-cf').waitFor();
    const places = async () => { const l = await layout(t.page); return [l.send, l.row, l.height]; };
    const reserved = await places();
    release();
    await connected(t);
    equal('the same places', await places(), reserved);
    await t.context.close();
  };
  tests[`no Turnstile: ${width}px wide, the button stays where the starter put it`] = async (b) => {
    const t = await open(b, focusMode(plain), { head: SHOP, context: at(width) });
    const before = await layout(t.page);
    if (process.env.STARTER && process.env.STARTER !== LAST) equal('at the left edge', before.send.left, before.form.left);
    else equal('at the right edge', before.send.right, before.form.right);
    await t.page.focus('[name=email]');
    await connected(t);
    equal('nothing moved', await layout(t.page), before);
    equal('no box', await t.page.locator('.osf-cf').count(), 0);
    await t.context.close();
  };
}

Object.assign(tests, {
  async 'Turnstile row: the width of the form decides, not the window'(b) {
    const t = await open(b, `<div id="column" style="width:340px">${plain.code}</div>`, { head: SHOP, context: at(1280), turnstile: true });
    await connected(t);
    stacked(await layout(t.page));
    await t.page.evaluate(() => { document.getElementById('column').style.width = '600px'; });
    sideBySide(await layout(t.page));
    await t.context.close();

    const small = await open(b, plain.code.replace('>Send<', '>Send your message<'), { head: SHOP, context: at(280), turnstile: true });
    await connected(small);
    const l = await layout(small.page);
    stacked(l);
    ok('no sideways scrolling', !l.overflow);
    await small.context.close();
  },
  async 'Turnstile row: a full-width button, a flex parent and a grid form'(b) {
    for (const [css, wrap] of [
      ['form [type=submit]{width:100%}', (c) => c],
      ['.actions{display:flex;justify-content:center}', (c) => c.replace(/<button[^]*?<\/button>/, (x) => `<div class="actions">${x}</div>`)],
      ['form{display:grid;grid-template-columns:1fr 1fr;gap:10px}', (c) => c],
    ]) {
      const t = await open(b, wrap(plain.code), { head: `${SHOP}<style>${css}</style>`, context: at(1280), turnstile: true });
      await connected(t);
      sideBySide(await layout(t.page));
      await t.page.setViewportSize({ width: 375, height: 900 });
      stacked(await layout(t.page));
      await t.context.close();
    }
  },
  async 'Turnstile row: data-osf-layout=none and data-osf-ui=none leave the button alone'(b) {
    for (const code of [plain.code.replace('data-osf-embed=', 'data-osf-layout="none" data-osf-embed='), silent(plain)]) {
      const t = await open(b, code, { head: SHOP, context: at(1280), turnstile: true });
      await connected(t);
      const l = await layout(t.page);
      equal('no row', l.row, null);
      ok('widget above the button', l.widget.bottom <= l.send.top && l.widget.left === l.form.left && l.send.left === l.form.left);
      equal('parent', await button(t.page).evaluate((n) => n.parentNode.tagName), 'FORM');
      await t.context.close();
    }
  },
  async 'Turnstile row: an invisible widget leaves no gap'(b) {
    const t = await open(b, focusMode(plain), { head: SHOP, context: at(768), turnstile: true, init: () => { window.cfInvisible = true; } });
    const before = await layout(t.page);
    await t.page.focus('[name=email]');
    await connected(t);
    await until('the box is gone', async () => !(await layout(t.page)).box);
    const l = await layout(t.page);
    equal('button', l.send, before.send);
    await fill(t.page, 'x');
    await button(t.page).click();
    await sent(t.page);
    await t.context.close();
  },
  async 'Turnstile row: keeps the focus, and a click that is under way'(b) {
    const t = await open(b, focusMode(plain), { head: SHOP, context: at(1280), turnstile: true });
    await button(t.page).focus();
    await connected(t);
    equal('focus', await t.page.evaluate(() => document.activeElement.textContent), 'Send');
    await t.context.close();

    for (const quirks of [false, true]) {
      const later = held(json({ ok: true, token: 'stub', turnstile: { sitekey: 'site' } }));
      const slow = await open(b, plain.code, { quirks, head: SHOP, context: at(1280), turnstile: true, fault: {
        token: later,
      } });
      await fill(slow.page, 'x');
      await until('a token request', () => slow.count('token') === 1);
      await button(slow.page).hover();
      await slow.page.mouse.down();
      later.release();
      await slow.page.waitForTimeout(1500);
      equal('not moved while pressed', await slow.page.locator('.osf-cf').count(), 0);
      await slow.page.mouse.up();
      await sent(slow.page);
      await slow.context.close();
    }
  },
  async 'Turnstile row: right after coming back from the "not available" panel'(b) {
    const t = await open(b, plain.code, { head: SHOP, context: at(1280), turnstile: true, fault: { token: html(200) } });
    await shows(t.page, TEXT.b, EMPTY);
    t.fault = {};
    await press(t.page, 'Try again');
    await connected(t);
    sideBySide(await layout(t.page));
    equal('normal size', await t.page.evaluate(() => window.cf.size), 'normal');
    await t.context.close();
  },
});

// --- The reserved box: generated code for a form with Turnstile ------------------------

/** Two frames, so that a move would be seen. */
const settle = (page) => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
const stub = (route) => route.fulfill({ contentType: 'text/javascript', body: TURNSTILE });
const LIGHT = 'rgb(248, 248, 248)', DARK = 'rgb(49, 49, 49)', CLEAR = 'rgba(0, 0, 0, 0)';
const background = (page) => page.locator('.osf-cf').first().evaluate((n) => getComputedStyle(n).backgroundColor);
const attribute = (code, extra) => code.replace('data-osf-turnstile', `data-osf-turnstile ${extra}`);
const OLD_OSF = readFileSync(join(ROOT, 'tests/browser/fixtures/osf-v0.9.0.js'), 'utf8');
const LAST_OSF = readFileSync(join(ROOT, 'tests/browser/fixtures/osf-v0.11.0.js'), 'utf8');

for (const width of WIDTHS) {
  tests[`box: ${width}px wide, there at once, no request, and the button never moves`] = async (b) => {
    const turnstile = held(stub);
    const t = await open(b, `${shield.generated}<p id="after">After</p>`, { head: SHOP, context: at(width), turnstile: true, fault: { turnstile },
      // Where the button is at the first frame, and every place it has afterwards.
      init: () => {
        window.places = new Set();
        const look = () => {
          const send = document.querySelector('form [type=submit]');
          if (send) { const { left, top, width: w, height } = send.getBoundingClientRect(); window.places.add([left, top + scrollY, w, height].map(Math.round).join()); }
          requestAnimationFrame(look);
        };
        requestAnimationFrame(look);
      } });
    const check = width <= 480 ? stacked : boxed;
    await t.page.waitForTimeout(500);
    equal('requests before use', t.requests.length, 0);
    const before = await layout(t.page);
    check(before);
    equal('size', boxSize(before), width === 280 ? [150, 140] : [300, 65]);
    ok('hidden from screen readers', await t.page.locator('.osf-cf').getAttribute('aria-hidden') === 'true');
    equal('no rounding', await t.page.locator('.osf-cf').evaluate((n) => getComputedStyle(n).borderTopLeftRadius), '0px');
    await t.page.focus('[name=email]');
    await until('Turnstile asked for', () => t.count('turnstile') === 1);
    turnstile.release();
    await connected(t);
    await settle(t.page);
    const after = await layout(t.page);
    check(after);
    equal('the box is the widget', after.box, after.widget);
    equal('nothing moved', [after.send, after.row, after.box, after.height], [before.send, before.row, before.box, before.height]);
    equal('one place in all frames', (await t.page.evaluate(() => [...window.places])).length, 1);
    equal('no longer hidden', await t.page.locator('.osf-cf').getAttribute('aria-hidden'), null);
    equal('one row, one box', [await t.page.locator('.osf-bar,.osf-row').count(), await t.page.locator('.osf-cf').count()], [1, 1]);
    equal('size asked for', await t.page.evaluate(() => window.cf.size), width === 280 ? 'compact' : 'normal');
    await fill(t.page, 'x');
    await button(t.page).click();
    await sent(t.page);
    await t.context.close();
  };
}
Object.assign(tests, {
  async 'box: the form\'s width decides, before and after it connects'(b) {
    const t = await open(b, `<div id="column" style="width:340px">${shield.generated}</div>`, { head: SHOP, context: at(1280), turnstile: true });
    const size = async (width) => { await t.page.evaluate((w) => { document.getElementById('column').style.width = w; }, `${width}px`); return layout(t.page); };
    for (let round = 0; round < 2; round++) {
      stacked(await size(340));
      stacked(await size(479));
      boxed(await size(480));
      boxed(await size(900));
      if (round) break;
      equal('compact below 300', boxSize(await size(299)), [150, 140]);
      equal('normal from 300', boxSize(await size(300)), [300, 65]);
      await t.page.focus('[name=email]');
      await connected(t);
    }
    // Once there, the widget keeps its size, and so does the box.
    equal('box after rendering', boxSize(await size(299)), [300, 65]);
    await t.context.close();
  },
  async 'box: a long or full-width button'(b) {
    for (const [css, label, narrow, wide] of [['', 'Send your message to our team', 560, 760], ['form [type=submit]{width:100%}', 'Send', 440, 520]]) {
      const t = await open(b, `<div id="column">${shield.generated.replace('>Send<', `>${label}<`)}</div>`, { head: `${SHOP}<style>${css}</style>`, context: at(1280), turnstile: true });
      for (const [width, check] of [[narrow, stacked], [wide, boxed]]) {
        await t.page.evaluate((w) => { document.getElementById('column').style.width = `${w}px`; }, width);
        check(await layout(t.page));
      }
      await t.context.close();
    }
  },
  async 'box: Tab reaches the check before the button in both layouts'(b) {
    for (const width of [375, 1280]) {
      const t = await open(b, shield.generated, { head: SHOP, context: at(width), turnstile: true });
      await t.page.focus('[name=message]');
      await connected(t);
      await t.page.locator('.osf-cf > div > div').evaluate((n) => { n.tabIndex = 0; n.id = 'check'; });
      await t.page.keyboard.press('Tab');
      equal('first the check', await t.page.evaluate(() => document.activeElement.id), 'check');
      await t.page.keyboard.press('Tab');
      equal('then the button', await t.page.evaluate(() => document.activeElement.type), 'submit');
      await t.context.close();
    }
  },
  async 'box: every theme, and what Turnstile is told'(b) {
    for (const colorScheme of ['light', 'dark']) {
      const system = colorScheme === 'dark' ? DARK : LIGHT;
      for (const [theme, colour, asked] of [[null, system, 'auto'], ['light', LIGHT, 'light'], ['dark', DARK, 'dark'], ['system', system, 'auto'], ['purple', system, 'auto'], ['', system, 'auto']]) {
        const code = theme === null ? shield.generated : attribute(shield.generated, `data-osf-theme="${theme}"`);
        const t = await open(b, code, { head: SHOP, context: { ...at(1280), colorScheme }, turnstile: true });
        equal(`${theme}, ${colorScheme}: empty`, await background(t.page), OVERLAY ? CLEAR : colour);
        await t.page.focus('[name=email]');
        await connected(t);
        equal(`${theme}, ${colorScheme}: filled`, await background(t.page), OVERLAY ? CLEAR : colour);
        equal('theme option', await t.page.evaluate(() => window.cf.theme), asked);
        await t.context.close();
      }
    }
  },
  async 'box: the theme also works in code without a box'(b) {
    const t = await open(b, plain.code.replace('data-osf-embed', 'data-osf-theme="dark" data-osf-embed'), { head: SHOP, turnstile: true });
    await connected(t);
    equal('theme and background', [await t.page.evaluate(() => window.cf.theme), await background(t.page)], ['dark', DARK]);
    await t.context.close();
  },
  async 'box: fades in, ends visible, and not with reduced motion'(b) {
    for (const reducedMotion of ['no-preference', 'reduce']) {
      const t = await open(b, shield.generated, { context: { reducedMotion }, turnstile: true, init: () => {
        window.fades = [];
        for (const type of ['animationstart', 'animationend']) document.addEventListener(type, (e) => { if (e.animationName === 'osf-in') window.fades.push(type); });
      } });
      await t.page.focus('[name=email]');
      await connected(t);
      await t.page.waitForTimeout(2200);
      equal('fades', await t.page.evaluate(() => window.fades), reducedMotion === 'reduce' ? [] : ['animationstart', 'animationend']);
      equal('visible', await t.page.locator('.osf-cf > div').evaluate((n) => getComputedStyle(n).opacity), '1');
      await t.context.close();
    }
  },
  async 'box: a click, a tap, Tab and Send each start the form, scrolling and hovering do not'(b) {
    const uses = {
      click: (page) => page.click('[name=message]'),
      'a click beside the fields': (page) => page.locator('form').click({ position: { x: 2, y: 2 } }),
      tap: (page) => page.tap('[name=email]'),
      Tab: (page) => page.keyboard.press('Tab'),
      Send: (page) => page.evaluate((email) => {
        document.querySelector('[name=email]').value = email;
        document.querySelector('[name=message]').value = 'x';
        document.querySelector('form [type=submit]').click();
      }, EMAIL),
    };
    for (const [name, use] of Object.entries(uses)) {
      const t = await open(b, `${shield.generated}<div style="height:3000px"></div>`, { head: SHOP, turnstile: true, context: { viewport: { width: 1000, height: 700 }, hasTouch: name === 'tap' } });
      await t.page.mouse.move(200, 100);
      await t.page.mouse.wheel(0, 300);
      await t.page.mouse.wheel(0, -300);
      await t.page.waitForTimeout(400);
      equal(`${name}: requests before`, t.requests.length, 0);
      await use(t.page);
      await until(`${name}: all three requests`, () => t.count('script') === 1 && t.count('token') === 1 && t.count('turnstile') === 1);
      if (name === 'Send') await sent(t.page);
      await t.context.close();
    }
  },
  async 'box: without the attribute, and with near, the form connects by itself'(b) {
    for (const code of [shield.generated.replace(' data-osf-load="focus"', ''), shield.code]) {
      const t = await open(b, code, { turnstile: true });
      await connected(t);
      await t.context.close();
    }
  },
  async 'box: a failure leaves no empty box, keeps text and focus, and comes back'(b) {
    for (const width of [375, 1280]) {
      for (const kind of ['script', 'token', 'turnstile']) {
        const later = held(html(403));
        const t = await open(b, shield.generated, { head: SHOP, context: at(width), turnstile: true, fault: { [kind]: later } });
        const check = width <= 480 ? stacked : boxed;
        await t.page.focus('[name=message]');
        await t.page.keyboard.type('hello');
        later.release();
        await shows(t.page, TEXT.early, BUTTONS);
        ok(`${kind}: no box`, !(await t.page.locator('.osf-cf').isVisible()));
        await t.page.keyboard.type(' world');
        equal('text and focus', await t.page.evaluate(() => [document.activeElement.name, document.activeElement.value]), ['message', 'hello world']);
        const l = await layout(t.page);
        ok('panel below the button, full width', l.note.top >= l.send.bottom && l.note.left === l.form.left && l.note.right === l.form.right);
        // A retry that fails again does not bring the box back for a moment.
        await t.page.evaluate(() => {
          window.seen = 0;
          const look = () => { if (document.querySelector('.osf-cf').offsetHeight && !document.querySelector('.osf-cf > div')) window.seen++; requestAnimationFrame(look); };
          look();
        });
        await online(t.page);
        await until('a second try', () => t.count(kind) === 2);
        await t.page.waitForTimeout(300);
        equal('empty box seen', await t.page.evaluate(() => window.seen), 0);
        t.fault = {};
        await online(t.page);
        await cameBack(t, LINE.works);
        check(await layout(t.page));
        equal('text and focus after coming back', await t.page.evaluate(() => [document.activeElement.name, document.activeElement.value]), ['message', 'hello world']);
        await t.page.fill('[name=email]', EMAIL);
        await button(t.page).click();
        await sent(t.page);
        await t.context.close();
      }
    }
  },
  async 'box: an untouched form that fails shows only the panel'(b) {
    const t = await open(b, shield.generated, { head: SHOP, turnstile: true, fault: { token: html(200) } });
    await t.page.focus('[name=email]');
    await shows(t.page, TEXT.b, EMPTY);
    ok('no box', !(await t.page.locator('.osf-cf').isVisible()));
    t.fault = {};
    await press(t.page, 'Try again');
    await connected(t);
    boxed(await layout(t.page));
    await t.context.close();
  },
  async 'box: a click is not lost when the failure comes while the button is pressed'(b) {
    for (const quirks of [false, true]) {
      const later = held(html(403));
      const t = await open(b, shield.generated, { quirks, head: SHOP, context: at(375), turnstile: true, fault: { script: later } });
      await fill(t.page, 'x');
      await button(t.page).hover();
      await t.page.mouse.down();
      later.release();
      await t.page.waitForTimeout(500);
      await t.page.mouse.up();
      await shows(t.page, TEXT.c, BUTTONS);
      await t.context.close();
    }
  },
  async 'box: Turnstile turned off since the code was copied: no box, and it sends'(b) {
    const t = await open(b, shield.generated, { head: SHOP, context: at(1280), fault: { token: json({ ok: true, token: 'stub' }), submit: json({ ok: true }) } });
    await t.page.focus('[name=email]');
    await connected(t);
    equal('no box, no row', await t.page.locator('.osf-cf,.osf-row').count(), 0);
    equal('nothing from Cloudflare', t.count('turnstile'), 0);
    await fill(t.page, 'x');
    await button(t.page).click();
    await sent(t.page);
    await t.context.close();
  },
  async 'box: layout none keeps the button in its place under the box, ui none has no box'(b) {
    for (const width of [280, 1280]) {
      const t = await open(b, attribute(shield.generated, 'data-osf-layout="none"'), { head: SHOP, context: at(width), turnstile: true });
      const before = await layout(t.page);
      equal('parent', await button(t.page).evaluate((n) => n.parentNode.tagName), 'FORM');
      equal('size', boxSize(before), width === 280 ? [150, 140] : [300, 65]);
      ok('above the button', before.box.bottom <= before.send.top && before.box.left === before.form.left);
      await t.page.focus('[name=email]');
      await connected(t);
      const after = await layout(t.page);
      equal('nothing moved', [after.send, after.box], [before.send, before.box]);
      equal('the box is the widget', after.box, after.widget);
      await t.context.close();
    }
    const t = await open(b, attribute(shield.generated, 'data-osf-ui="none"'), { head: SHOP, turnstile: true });
    equal('nothing added', await t.page.locator('.osf-cf,.osf-row,.osf-bar').count(), 0);
    await t.page.focus('[name=email]');
    await connected(t);
    ok('widget', await t.page.getByText('widget').isVisible());
    await t.context.close();
  },
  async 'box: an osf.js from a browser\'s cache works with the new starter'(b) {
    for (const [body, extra] of [OLD_OSF, LAST_OSF].flatMap((o) => ['', 'data-osf-layout="none"', 'data-osf-ui="none"'].map((e) => [o, e]))) {
      const t = await open(b, attribute(shield.generated, extra), { head: SHOP, context: at(1280), turnstile: true,
        fault: { script: (route) => route.fulfill({ contentType: 'text/javascript', body }), submit: html(200) } });
      await t.page.focus('[name=message]');
      await t.page.keyboard.type('hello');
      await connected(t);
      await until('no label', async () => !(await t.page.locator('.osf-wait').count()), 3000);
      equal('one widget, no box left', [await t.page.getByText('widget').count(), await t.page.locator('.osf-cf:empty,.osf-wait').count()], [1, 0]);
      equal('text and focus', await t.page.evaluate(() => [document.activeElement.name, document.activeElement.value]), ['message', 'hello']);
      await t.page.fill('[name=email]', EMAIL);
      await button(t.page).click();
      if (!extra.includes('ui')) {
        await shows(t.page, TEXT.d, BUTTONS);
        await leave(t.page);
      } else await until('a failure', async () => (await t.events()).includes('error:network_error'));
      t.fault.submit = null;
      await button(t.page).click();
      await until('success', async () => (await t.events()).includes('success'));
      await t.context.close();
    }
  },
  async 'box: old starters work with the new attributes and the new osf.js'(b) {
    for (const file of ['starter-3d52d87.js', 'starter-v0.6.0.js', 'starter-v0.9.0.js', 'starter-v0.10.0.js', 'starter-v0.11.0.js', 'starter-v0.12.0.js']) {
      const old = readFileSync(join(ROOT, 'tests/browser/fixtures', file), 'utf8');
      const code = attribute(shield.generated, 'data-osf-theme="dark" data-osf-v="0.5.4"').replace(/<script>[^]*<\/script>/, () => `<script>\n${old}</script>`);
      for (const width of [280, 375, 1280]) {
        const t = await open(b, code, { head: SHOP, context: at(width), turnstile: true, fault: { submit: html(200) } });
        await t.page.waitForTimeout(200);
        equal(`${file}: waits for use`, t.requests.length, 0);
        await fill(t.page, 'x');
        await connected(t);
        const l = await layout(t.page);
        (width <= 480 ? stacked : FORMAT_TWO.some((v) => file.includes(v)) ? sideBySideTwo : sideBySide)(l);
        equal('the box is the widget', l.box, l.widget);
        await button(t.page).click();
        await panel(t.page).waitFor();
        const under = await layout(t.page);
        ok('panel below the row, full width', under.note.top >= Math.max(under.send.bottom, under.widget.bottom) && under.note.left === under.form.left && under.note.right === under.form.right);
        await t.context.close();
      }
    }
  },
  async 'box: in a dialog that opens later'(b) {
    for (const [width, size] of [[800, [300, 65]], [280, [150, 140]]]) {
      const t = await open(b, `<button id="open" onclick="document.querySelector('dialog').showModal()">Open</button>
        <dialog style="width:${width}px;max-width:none;box-sizing:border-box;padding:10px">${shield.generated}</dialog>`, { head: SHOP, context: at(1280), turnstile: true });
      await t.page.waitForTimeout(200);
      equal('requests while closed', t.requests.length, 0);
      await t.page.click('#open');
      // Opening the dialog focuses its first field, which counts as use.
      await t.page.locator('.osf-cf').waitFor();
      const before = await layout(t.page);
      equal('size', boxSize(before), size);
      (width === 280 ? stacked : boxed)(before);
      await connected(t);
      const after = await layout(t.page);
      equal('nothing moved', [after.send, after.box, after.widget], [before.send, before.box, before.box]);
      await t.context.close();
    }
  },
  async 'box: two forms on one page, each on its own'(b) {
    const t = await open(b, `<div id="a">${shield.generated}</div><div id="b" style="width:340px">${shield.generated}</div>`, { head: SHOP, context: at(1280), turnstile: true });
    equal('two boxes', await t.page.locator('.osf-cf:not(:has(.osf-in))').count(), 2);
    await t.page.focus('#b [name=email]');
    await connected(t);
    equal('only the one in use', [await t.page.locator('#a .osf-cf:not(:has(.osf-in))').count(), await t.page.locator('#b .osf-cf > .osf-in').count(), t.count('token')], [1, 1, 1]);
    await t.page.focus('#a [name=email]');
    await until('the other one', async () => (await t.events()).filter((e) => e === 'ready').length === 2);
    equal('one script each', [t.count('script'), t.count('turnstile'), t.count('token')], [1, 1, 2]);
    await t.context.close();
  },
  async 'box: page transitions and forms added later'(b) {
    const t = await open(b, shield.generated, { head: SHOP, context: at(1280), turnstile: true });
    await t.page.focus('[name=email]');
    await connected(t);
    for (const event of [true, false]) {
      // As Astro does: a new body, and none of the styles that scripts added to the head.
      await t.page.evaluate(([code, astro]) => {
        document.getElementById('osf-embed-styles').remove();
        document.body.innerHTML = `<main>${code}</main>`;
        if (astro) document.dispatchEvent(new Event('astro:page-load')); else window.openSendForm.init();
        window.openSendForm.init();
        window.events = [];
      }, [shield.generated, event]);
      const before = await layout(t.page);
      boxed(before);
      equal('one box', await t.page.locator('.osf-cf:not(:has(.osf-in))').count(), 1);
      const tokens = t.count('token');
      await t.page.waitForTimeout(200);
      equal('no request yet', t.count('token'), tokens);
      await t.page.focus('[name=email]');
      await connected(t);
      equal('nothing moved', (await layout(t.page)).send, before.send);
    }
    await t.context.close();
  },
  async 'box: JavaScript off: no box, no request'(b) {
    const t = await open(b, shield.generated, { head: SHOP, context: { javaScriptEnabled: false } });
    ok('the line is visible', await t.page.getByText('This form needs JavaScript').isVisible());
    ok('the button is off', !(await enabled(t.page)));
    equal('no box, no request', [await t.page.locator('.osf-cf,.osf-row').count(), t.requests.length], [0, 0]);
    await t.context.close();
  },
  async 'box: an invisible widget leaves no box'(b) {
    const t = await open(b, shield.generated, { head: SHOP, context: at(1280), turnstile: true, init: () => { window.cfInvisible = true; } });
    await t.page.focus('[name=email]');
    await connected(t);
    await until('the box is gone', async () => !(await t.page.locator('.osf-cf,.osf-row').count()));
    await fill(t.page, 'x');
    await button(t.page).click();
    await sent(t.page);
    await t.context.close();
  },
});

Object.assign(tests, {
  async 'a click is not lost when osf.js arrives while the button is pressed'(b) {
    for (const quirks of [false, true]) {
      const later = held(async (route) => route.fulfill({ response: await route.fetch({ url: `${LOCAL}/embed/osf.js` }) }));
      const t = await open(b, plain.code, { quirks, fault: { script: later } });
      const text = unique('pressed-early');
      await fill(t.page, text);
      await button(t.page).hover();
      await t.page.mouse.down();
      later.release();
      await t.page.waitForTimeout(700);
      await t.page.mouse.up();
      await sent(t.page);
      equal('stored once', stored(text).length, 1);
      await t.stayed();
      await t.context.close();
    }
  },
});

// --- Confetti -------------------------------------------------------------------------

const confetti = (page) => page.locator('.osf-confetti');
/** Counts bursts, however short. */
const countBursts = () => {
  window.bursts = 0;
  // The place that the pieces come from, and what is there: the first piece moves the pen there.
  const move = CanvasRenderingContext2D.prototype.translate;
  CanvasRenderingContext2D.prototype.translate = function (x, y) {
    if (!window.from) {
      const { left, top, width, height } = document.querySelector('.osf-sent button').getBoundingClientRect();
      window.from = Math.hypot(x - left - width / 2, y - top - height / 2) < 60 ? 'Send another' : [x, y, left, top];
    }
    return move.call(this, x, y);
  };
  // Seen and timed in the page: on a busy computer the canvas can be gone before this script looks.
  const look = (c) => requestAnimationFrame(() => {
    if (!c.isConnected) return;
    if (!c.width || !c.getContext('2d').getImageData(0, 0, c.width, c.height).data.some((v) => v)) { look(c); return; }
    const s = getComputedStyle(c), send = document.querySelector('.osf-sent button').getBoundingClientRect();
    window.confetti = {
      top: !c.showPopover || c.matches(':popover-open'), z: s.zIndex, events: s.pointerEvents, position: s.position,
      hidden: c.getAttribute('aria-hidden'), size: [c.clientWidth, c.clientHeight],
      under: document.elementFromPoint(send.left + send.width / 2, send.top + send.height / 2).textContent,
      focus: document.activeElement.className, from: window.from, wide: document.documentElement.scrollWidth > innerWidth,
    };
  });
  let began;
  new MutationObserver((changes) => changes.forEach((c) => {
    c.addedNodes.forEach((n) => { if (n.className === 'osf-confetti') { window.bursts++; began = performance.now(); look(n); } });
    c.removedNodes.forEach((n) => { if (n.className === 'osf-confetti') window.lasted = performance.now() - began; });
  })).observe(document, { subtree: true, childList: true });
};
for (const width of WIDTHS) {
  tests[`confetti: ${width}px wide, one burst from Send another that blocks nothing`] = async (b) => {
    const t = await open(b, party.code, { head: SHOP, context: at(width), init: countBursts });
    await connected(t);
    equal('not loaded before Send', t.count('confetti'), 0);
    await fill(t.page, unique('party'));
    await button(t.page).click();
    await until('something is drawn', () => t.page.evaluate(() => window.confetti));
    equal('canvas', await t.page.evaluate(() => window.confetti), { top: true, z: '2147483647', events: 'none', position: 'fixed', hidden: 'true', size: [width, 900], under: 'Send another', focus: 'osf-sent', from: 'Send another', wide: false });
    await press(t.page, 'Send another');
    equal('the form is back', await t.page.evaluate(() => document.activeElement.name), 'email');
    await until('the end of the confetti', () => t.page.evaluate(() => window.lasted));
    const lasted = await t.page.evaluate(() => window.lasted);
    ok(`lasted ${lasted} ms`, lasted > 1000 && lasted < 2600);
    equal('bursts', await t.page.evaluate(() => window.bursts), 1);
    equal('address', t.requests.filter((r) => r.kind === 'confetti').map((r) => r.url), [`${OSF}/embed/confetti.js`]);
    await t.context.close();
  };
}
Object.assign(tests, {
  async 'confetti: never without a confirmed success'(b) {
    const t = await open(b, party.code, { init: countBursts, fault: { submit: html(200) } });
    await fill(t.page, unique('party-lost'));
    await button(t.page).click();
    await panel(t.page).waitFor();
    t.fault = { submit: json({ ok: false, error: { code: 'invalid_email', message: 'Bad address.' } }, 400) };
    await press(t.page, 'Try again');
    await t.page.getByText('Bad address.').last().waitFor({ timeout: 12000 });
    await t.page.waitForTimeout(500);
    equal('bursts', await t.page.evaluate(() => window.bursts), 0);
    t.fault = {};
    await button(t.page).click();
    await sent(t.page);
    await until('one burst', async () => await t.page.evaluate(() => window.bursts) === 1);
    equal('loaded once', t.count('confetti'), 1);
    await t.context.close();
  },
  async 'confetti: not for other forms, reduced motion, data-osf-ui=none or a hidden tab'(b) {
    for (const [name, code, options, loads] of [
      ['off', plain.code, {}, 0],
      ['reduced motion', party.code, { context: { reducedMotion: 'reduce' } }, 0],
      ['ui none', silent(party), {}, 0],
      ['hidden tab', party.code, { init: () => Object.defineProperty(document, 'hidden', { get: () => window.away ?? false }) }, 1],
    ]) {
      const t = await open(b, code, options);
      await t.page.evaluate(countBursts);
      await connected(t);
      await fill(t.page, unique('no-party'));
      if (name === 'hidden tab') await t.page.evaluate(() => { window.away = true; });
      await button(t.page).click();
      await until('success', async () => (await t.events()).includes('success'));
      await t.page.waitForTimeout(600);
      equal(`${name}: requests and bursts`, [t.count('confetti'), await t.page.evaluate(() => window.bursts)], [loads, 0]);
      await t.context.close();
    }
  },
  async 'confetti: a file that does not load changes nothing'(b) {
    for (const fault of [html(403), html(200), (route) => route.abort(), () => {}]) {
      const errors = [];
      const t = await open(b, party.code, { fault: { confetti: fault }, init: countBursts });
      t.page.on('pageerror', (e) => { if (!/syntax|unexpected|expected expression/i.test(e.message)) errors.push(e.message); });
      const text = unique('party-blocked');
      await fill(t.page, text);
      await button(t.page).click();
      await sent(t.page);
      await t.page.waitForTimeout(400);
      equal('stored, bursts, errors', [stored(text).length, await t.page.evaluate(() => window.bursts), errors], [1, 0, []]);
      equal('events', (await t.events()).filter((e) => e.startsWith('error')), []);
      await t.context.close();
    }
  },
  async 'confetti: the accent of the website is among the colours'(b) {
    const t = await open(b, party.code, { head: '<style>:root{--osf-accent:rgb(1,2,3)}</style>', init: () => {
      window.colours = new Set();
      const { set, get } = Object.getOwnPropertyDescriptor(CanvasRenderingContext2D.prototype, 'fillStyle');
      Object.defineProperty(CanvasRenderingContext2D.prototype, 'fillStyle', { get, set(v) { window.colours.add(v); set.call(this, v); } });
    } });
    await fill(t.page, unique('accent'));
    await button(t.page).click();
    await confetti(t.page).waitFor({ timeout: 12000 });
    await until('colours', () => t.page.evaluate(() => window.colours.has('rgb(1,2,3)') && window.colours.size === 6), 1500);
    await t.context.close();
  },
});

// --- The last row, and nothing that moves -----------------------------------------------

/** Every place that these have had, frame by frame, in pixels that are not rounded. */
const watch = () => {
  window.moves = {};
  const names = { email: '[name=email]', message: '[name=message]', notice: '[data-osf-notice]', send: 'form [type=submit]', box: '.osf-cf', after: '#after' };
  const look = () => {
    for (const [name, selector] of Object.entries(names)) {
      const node = document.querySelector(selector);
      if (!node) continue;
      const r = node.getBoundingClientRect(), y = r.top + scrollY;
      (window.moves[name] ??= new Set()).add([r.left, y, r.width, r.height].map((v) => Math.round(v * 100) / 100).join());
    }
    requestAnimationFrame(look);
  };
  requestAnimationFrame(look);
};
const places = (page) => page.evaluate(() => Object.fromEntries(Object.entries(window.moves).map(([name, set]) => [name, [...set]])));
const TALL = '<style>form [type=submit]{height:120px}</style>';
const LONG = 'Send your message to our team';
for (const width of WIDTHS) {
  tests[`last row: ${width}px wide, short, long and tall buttons, with and without Turnstile`] = async (b) => {
    for (const [css, label] of [['', 'Send'], ['', LONG], [TALL, 'Send'], [TALL, LONG]]) {
      for (const form of [toldShield, told]) {
        const code = form.generated.replace('>Send<', `>${label}<`);
        const t = await open(b, `${code}<p id="after">After</p>`, { head: `${SHOP}${css}<style>[type=checkbox]{display:inline;width:auto}</style>`, context: at(width), turnstile: form === toldShield, init: watch,
          fault: form === told ? { token: json({ ok: true, token: 'stub' }), submit: json({ ok: true }) } : {} });
        const what = `${label}${css && ', tall'}, ${form === told ? 'no ' : ''}Turnstile`;
        const see = async () => ({ own: await t.page.evaluate(ownWidth), ...await t.page.evaluate(() => {
          const r = (s) => { const n = document.querySelector(s); if (!n) return null; const { left, right, top, bottom } = n.getBoundingClientRect(); return { left, right, top, bottom }; };
          return { form: r('form'), send: r('form [type=submit]'), box: r('.osf-cf'), notice: r('[data-osf-notice]'), consent: r('[name=consent]'), field: r('[name=message]'), wide: document.documentElement.scrollWidth > innerWidth };
        }) });
        const check = (l) => {
          ok(`${what}: consent, notice, row`, l.field.bottom <= l.consent.top && l.consent.bottom <= l.notice.top && l.notice.bottom <= l.send.top);
          equal(`${what}: the notice has the full width`, [l.notice.left, l.notice.right], [l.form.left, l.form.right]);
          close(`${what}: Send ends at the right edge`, l.send.right, l.form.right, 0.02);
          ok(`${what}: no sideways scrolling`, !l.wide);
          if (form === told) return equal(`${what}: no box`, l.box, null);
          equal(`${what}: the box starts at the left edge`, l.box.left, l.form.left);
          ok(`${what}: the notice is above the box`, l.notice.bottom <= l.box.top);
          const room = l.form.right - l.form.left;
          if (room < Math.max(480, l.send.right - l.send.left + 340)) {
            ok(`${what}: below the box`, l.send.top >= l.box.bottom);
            close(`${what}: full width`, l.send.left, l.form.left, 0.02);
          } else {
            close(`${what}: bottom edges`, l.send.bottom, l.box.bottom, 0.01);
            ok(`${what}: own width`, l.send.right - l.send.left <= l.own + 1);
          }
        };
        check(await see());
        await t.page.focus('[name=email]');
        await connected(t);
        await settle(t.page);
        check(await see());
        for (const [name, all] of Object.entries(await places(t.page))) equal(`${what}: ${name} stays in one place`, all.length, 1);
        await t.context.close();
      }
    }
  };
}
Object.assign(tests, {
  async 'nothing moves on connecting: code of format 1, 2 and 3, and without a starter'(b) {
    const wrapped = (code) => `${code}<p id="after">After</p>`;
    for (const width of [280, 375, 1280]) {
      for (const version of [null, LAST, 'v0.11.0', 'v0.10.0', 'v0.9.0', 'v0.7.0', 'v0.6.0', 'none']) {
        for (const guarded of [false, true]) {
          const form = guarded ? shield : plain;
          const code = version === 'none' ? oldCode(form) : version ? aged(form.generated, version) : form.generated;
          const boxes = version === null || version === LAST || FORMAT_TWO.includes(version);
          const what = `${version ?? 'current'}, ${width}px, ${guarded ? '' : 'no '}Turnstile`;
          const turnstile = held(stub);
          const t = await open(b, wrapped(code), { head: SHOP, context: at(width), turnstile: guarded, init: watch, fault: { turnstile } });
          if (version !== 'none') await t.page.focus('[name=email]');
          if (guarded) {
            await until('Turnstile asked for', () => t.count('turnstile') === 1);
            // Code that made no room for the box gets it here, once.
            if (!boxes) {
              await settle(t.page);
              const all = await places(t.page);
              equal(`${what}: the fields stay`, [all.email.length, all.message.length], [1, 1]);
              await t.page.evaluate(() => { window.moves = {}; });
              await settle(t.page);
            }
            turnstile.release();
          }
          await connected(t);
          await settle(t.page);
          for (const [name, all] of Object.entries(await places(t.page))) equal(`${what}: ${name}`, all.length, 1);
          const l = await layout(t.page);
          if (guarded) (width <= 480 ? stacked : FORMAT_TWO.includes(version) ? sideBySideTwo : sideBySide)(l);
          else if (version && version !== LAST) equal(`${what}: the button stays left`, l.send.left, l.form.left);
          else equal(`${what}: the button is right`, l.send.right, l.form.right);
          await t.context.close();
        }
      }
    }
  },
  async 'last row: format 3 with only osf.js, as inline scripts are blocked'(b) {
    for (const guarded of [true, false]) {
      const t = await open(b, `${(guarded ? shield : plain).generated}<script src="${OSF}/embed/osf.js" defer></script>`, { turnstile: guarded, context: at(1280),
        head: `<meta http-equiv="Content-Security-Policy" content="script-src ${OSF} https://challenges.cloudflare.com">${SHOP}` });
      await connected(t);
      const l = await layout(t.page);
      if (guarded) sideBySide(l); else equal('right', l.send.right, l.form.right);
      equal('one row', await t.page.locator('.osf-bar').count(), 1);
      await t.context.close();
    }
  },
  async 'last row: Turnstile turned on since the code was copied'(b) {
    const t = await open(b, plain.generated, { head: SHOP, context: at(1280), turnstile: true });
    await t.page.focus('[name=email]');
    await connected(t);
    sideBySide(await layout(t.page));
    await t.page.setViewportSize({ width: 375, height: 900 });
    stacked(await layout(t.page));
    await t.context.close();
  },
  async 'last row: the button keeps the look and the width of the website, and layout none leaves it alone'(b) {
    const bare = await open(b, silent(plain), { head: SHOP, context: at(768) });
    const { look } = await layout(bare.page);
    await bare.context.close();
    const t = await open(b, plain.generated, { head: SHOP, context: at(768) });
    equal('look', (await layout(t.page)).look, look);
    await t.context.close();
    const wide = await open(b, plain.generated, { head: `${SHOP}<style>form [type=submit]{width:100%}</style>`, context: at(768) });
    const l = await layout(wide.page);
    equal('full width', [l.send.left, l.send.right], [l.form.left, l.form.right]);
    await wide.context.close();
    for (const extra of ['data-osf-layout="none"', 'data-osf-ui="none"']) {
      const none = await open(b, plain.generated.replace('data-osf-load', `${extra} data-osf-load`), { head: SHOP, context: at(768) });
      const n = await layout(none.page);
      equal(`${extra}: left, no row`, [n.send.left, n.row], [n.form.left, null]);
      await none.context.close();
    }
  },
  async 'box: square, whatever the website sets for it'(b) {
    const t = await open(b, shield.generated, { head: `${SHOP}<style>.osf-cf{border-radius:12px;overflow:hidden}</style>`, turnstile: true });
    const radius = () => t.page.locator('.osf-cf').evaluate((n) => getComputedStyle(n).borderRadius);
    equal('before', await radius(), '0px');
    await t.page.focus('[name=email]');
    await connected(t);
    equal('after', await radius(), '0px');
    await t.context.close();
  },
  async 'notice: smaller, readable, in the colour of the website, and easy to restyle'(b) {
    for (const javaScriptEnabled of [true, false]) {
      const t = await open(b, told.generated, { context: { javaScriptEnabled }, head: '<style>body{font:16px sans-serif;color:rgb(1,2,3)}</style>' });
      const small = t.page.locator('[data-osf-notice] > small');
      const [size, colour, whole] = await small.evaluate((n) => [parseFloat(getComputedStyle(n).fontSize), getComputedStyle(n).color, n.textContent === n.parentNode.textContent]);
      ok(`size ${size}`, size >= 12 && size < 16);
      equal('colour, all of the text', [colour, whole], ['rgb(1, 2, 3)', true]);
      await t.context.close();
    }
  },
});

// --- The success message -------------------------------------------------------------

const THANKS = 'Thanks - your message has been sent.';
/** All that a screen reader is told since Send, without the empty and repeated ones. */
const said = (page) => page.evaluate(() => window.said.filter((s, i, all) => s && s !== all[i - 1] && !/^Sending/.test(s)));
const instant = { submit: json({ ok: true }) };
for (const width of [280, 375, 1280]) {
  tests[`success: ${width}px wide, one message in the place of the form, nothing below moves`] = async (b) => {
    const cases = { current: plain.generated, Turnstile: shield.generated, 'format 2': aged(shield.generated, 'v0.11.0'), 'format 1': aged(plain.generated, 'v0.6.0'), 'no starter': oldCode(plain) };
    for (const [name, code] of Object.entries(cases)) {
      const guarded = code.includes('data-osf-turnstile');
      const t = await open(b, `<h1>Contact</h1>${code}<p id="after">After</p>`, { context: at(width), turnstile: guarded, fault: guarded ? {} : instant,
        head: `${SHOP}<style>body{color:rgb(1,2,3)}form{margin:7px 0 13px;color:rgb(4,5,6);font:18px/1.4 monospace}</style>` });
      if (name !== 'no starter') await t.page.focus('[name=email]');
      await connected(t);
      await fill(t.page, 'x');
      await settle(t.page);
      const before = await layout(t.page);
      await t.page.evaluate(watch);
      await settle(t.page);
      await button(t.page).click();
      await sent(t.page);
      await settle(t.page);
      equal(`${name}: what is below stays in one place`, (await places(t.page)).after.length, 1);
      const l = await layout(t.page);
      equal(`${name}: height of the page`, l.height, before.height);
      ok(`${name}: no sideways scrolling`, !l.overflow);
      const m = await message(t.page).evaluate((n) => {
        const r = n.getBoundingClientRect(), s = getComputedStyle(n), h = getComputedStyle(n.querySelector('h2')), a = getComputedStyle(n.querySelector('button'));
        return { box: [r.left, r.right, r.top].map(Math.round), height: r.height, colour: [s.color, h.color, a.color, a.fontFamily, s.fontSize], focus: document.activeElement === n,
          label: document.getElementById(n.getAttribute('aria-labelledby')).textContent, described: document.getElementById(n.getAttribute('aria-describedby')).textContent, children: [...n.firstChild.children].map((c) => c.textContent) };
      });
      equal(`${name}: over the form`, m.box, [before.form.left, before.form.right, before.form.top]);
      ok(`${name}: at least as high as the form`, m.height >= before.form.bottom - before.form.top - 1);
      equal(`${name}: font and colours of the website`, m.colour, ['rgb(4, 5, 6)', 'rgb(4, 5, 6)', 'rgb(4, 5, 6)', 'monospace', '18px']);
      equal(`${name}: heading, text, button`, m.children, ['Message sent', THANKS, 'Send another']);
      equal(`${name}: has the focus, which reads it`, [m.focus, m.label, m.described], [true, 'Message sent', THANKS]);
      equal(`${name}: so nothing else says it`, (await said(t.page)).filter((s) => /sent/i.test(s)), []);
      equal(`${name}: no dialog`, await t.page.locator('[role=dialog],.osf-overlay,.osf-dialog').count(), 0);
      equal(`${name}: the form is hidden`, await t.page.locator('form :is(input,textarea,button)').filter({ visible: true }).count(), 0);
      await t.page.keyboard.press('Tab');
      equal(`${name}: Tab goes to the button`, await t.page.evaluate(() => document.activeElement.textContent), 'Send another');
      await t.page.keyboard.press('Enter');
      equal(`${name}: an empty form`, await t.page.evaluate(() => [document.activeElement.name, ...[...document.querySelectorAll('[name=email],[name=message]')].map((f) => f.value)]), ['email', '', '']);
      equal(`${name}: the message is gone`, await message(t.page).count(), 0);
      await settle(t.page);
      equal(`${name}: the form is where it was`, (await layout(t.page)).form, before.form);
      equal(`${name}: and still nothing moved`, (await places(t.page)).after.length, 1);
      await fill(t.page, 'y');
      await button(t.page).click();
      await sent(t.page);
      equal(`${name}: sent twice`, t.count('submit'), 2);
      await t.context.close();
    }
  };
}
Object.assign(tests, {
  async 'success: someone typing elsewhere keeps the focus and their place, and it is announced once'(b) {
    const submit = held(json({ ok: true }));
    const t = await open(b, `${plain.generated}<div style="height:1500px"></div><input name="other">`, { head: SHOP, fault: { submit } });
    await fill(t.page, 'x');
    await button(t.page).click();
    await until('on its way', () => t.count('submit') === 1);
    await t.page.focus('[name=other]');
    const scrolled = await t.page.evaluate(() => scrollY);
    ok('the form is out of the window', scrolled > 500);
    submit.release();
    await sent(t.page);
    await t.page.waitForTimeout(500);
    equal('focus and place', await t.page.evaluate(() => [document.activeElement.name, scrollY]), ['other', scrolled]);
    equal('announced once', (await said(t.page)).filter((s) => /sent/i.test(s)), [`Message sent. ${THANKS}`]);
    await t.context.close();
  },
  async 'success: scrolled into view when it is outside the window, at once with reduced motion'(b) {
    for (const reducedMotion of ['no-preference', 'reduce']) {
      const submit = held(json({ ok: true }));
      const t = await open(b, `<div style="height:1200px"></div>${plain.generated}<div style="height:2500px"></div>`, { context: { reducedMotion }, fault: { submit }, init: () => {
        const real = Element.prototype.scrollIntoView;
        Element.prototype.scrollIntoView = function (options) { window.scrolling = options.behavior; return real.call(this, options); };
      } });
      await fill(t.page, 'x');
      await button(t.page).click();
      await until('on its way', () => t.count('submit') === 1);
      await t.page.evaluate(() => scrollTo({ top: 3000, behavior: 'instant' }));
      submit.release();
      await sent(t.page);
      const inside = () => t.page.evaluate(() => { const r = document.querySelector('.osf-sent > div').getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight; });
      if (reducedMotion === 'reduce') ok('there at once', await inside());
      await until('in the window', inside, 3000);
      equal('how', await t.page.evaluate(() => window.scrolling), reducedMotion === 'reduce' ? 'auto' : 'smooth');
      await t.context.close();
    }
    // Already in the window: the page stays.
    const t = await open(b, `<div style="height:200px"></div>${plain.generated}<div style="height:2500px"></div>`, { fault: instant });
    await fill(t.page, 'x');
    await t.page.evaluate(() => scrollTo({ top: 60, behavior: 'instant' }));
    await button(t.page).click();
    await sent(t.page);
    await t.page.waitForTimeout(300);
    equal('not scrolled', await t.page.evaluate(() => scrollY), 60);
    await t.context.close();
  },
  async 'success: data-osf-ui=none shows nothing, leaves the form and announces it'(b) {
    const t = await open(b, silent(plain), { fault: instant });
    await connected(t);
    await fill(t.page, 'x');
    const before = await layout(t.page);
    await button(t.page).click();
    await until('success', async () => (await t.events()).includes('success'));
    await t.page.waitForTimeout(200);
    equal('no message', await t.page.locator('.osf-sent').count(), 0);
    // Without its look: the pointer is on the button.
    equal('the form as it was', { ...await layout(t.page), look: 0 }, { ...before, look: 0 });
    equal('its text is the business of the website', await t.page.inputValue('[name=message]'), 'x');
    equal('announced once', (await said(t.page)).filter((s) => /sent/i.test(s)), ['Message sent.']);
    await t.context.close();
  },
  async 'success: the variables of the website, also old ones, and a very small form'(b) {
    const small = plain.generated.replace(/ *<label>Message\n[^]*?<\/label>\n/, '').replace(/ *<p data-osf-notice>.*\n/, '');
    const t = await open(b, `${small}<p id="after">After</p>`, { fault: instant, context: at(280),
      head: '<style>form{--osf-accent:rgb(10,60,20);--osf-radius:3px;--osf-surface:red;--osf-overlay-bg:blue}</style>' });
    await t.page.fill('[name=email]', EMAIL);
    await button(t.page).click();
    await sent(t.page);
    const [look, over] = await message(t.page).evaluate((n) => {
      const a = getComputedStyle(n.querySelector('button')), after = document.getElementById('after').getBoundingClientRect();
      return [[a.backgroundColor, a.color, a.borderTopLeftRadius, getComputedStyle(n).backgroundColor], n.getBoundingClientRect().bottom <= after.top + 1];
    });
    equal('button and background', look, ['rgb(10, 60, 20)', 'rgb(255, 255, 255)', '3px', 'rgba(0, 0, 0, 0)']);
    ok('nothing lies over what is below', over);
    await t.context.close();
  },
  async 'success: follows the form when the window changes'(b) {
    const t = await open(b, `<div style="max-width:500px;margin:auto">${plain.generated}</div>`, { fault: instant, context: at(1280), head: `${SHOP}<style>form{padding:20px;max-width:400px}</style>` });
    await fill(t.page, 'x');
    await button(t.page).click();
    await sent(t.page);
    for (const width of [1280, 320]) {
      await t.page.setViewportSize({ width, height: 900 });
      await settle(t.page);
      await settle(t.page);
      const [m, f] = await t.page.evaluate(() => ['.osf-sent', 'form'].map((s) => { const r = document.querySelector(s).getBoundingClientRect(); return [r.left, r.width, r.top].map(Math.round); }));
      equal(`${width}px`, m, f);
    }
    await t.context.close();
  },
  async 'confetti: from Send another after the page has scrolled to it'(b) {
    const submit = held(json({ ok: true }));
    const t = await open(b, `<div style="height:1200px"></div>${party.generated}<div style="height:2500px"></div>`, { fault: { submit }, init: countBursts });
    await fill(t.page, unique('far'));
    await button(t.page).click();
    await until('on its way', () => t.count('submit') === 1);
    await t.page.evaluate(() => scrollTo({ top: 2600, behavior: 'instant' }));
    submit.release();
    await until('a burst', () => t.page.evaluate(() => window.confetti));
    equal('from', await t.page.evaluate(() => [window.from, window.bursts]), ['Send another', 1]);
    await t.context.close();
  },
});

// --- Screenshots of the states ------------------------------------------------------

async function screenshots(folder) {
  mkdirSync(folder, { recursive: true });
  const b = await playwright.chromium.launch();
  const head = `<style>:root{color-scheme:light dark;--osf-border:light-dark(#c9c4ba,#4a4742)}
    body{font:1rem/1.5 system-ui,sans-serif;max-width:36rem;margin:0 auto;padding:1.5rem;background:light-dark(#fbfaf7,#1b1a18);color:light-dark(#26241f,#e9e6df)}
    label{display:block;margin:0 0 1rem}input,textarea{display:block;width:100%;box-sizing:border-box;margin-top:.25rem;padding:.5rem;font:inherit}
    textarea{min-height:7rem}form [type=submit]{padding:.6rem 1.4rem;font:inherit}</style>`;
  const jobs = [];
  for (const colorScheme of ['light', 'dark']) {
    for (const [device, viewport] of [['desktop', { width: 1000, height: 640 }], ['phone', { width: 360, height: 700 }]]) {
      // D to F: back by itself, after an unsent, an unconfirmed and no message.
      for (const state of ['A', 'B', 'C', 'D', 'E', 'F']) {
        jobs.push(async () => {
          const code = 'DF'.includes(state) ? focusMode(plain) : plain.code;
          const fault = state === 'A' ? { token: () => {} } : 'CE'.includes(state) ? { submit: html(200) } : { token: html(200) };
          const t = await open(b, `<h1>Contact us</h1>${code}`, { head, context: { viewport, colorScheme, deviceScaleFactor: 2 }, fault });
          if (state !== 'B') {
            await fill(t.page, 'Hello, do you have this lamp in green?');
            if (state !== 'F') await button(t.page).click();
          }
          if (state === 'A') await t.page.getByRole('button', { name: 'Connecting' }).waitFor();
          else await panel(t.page).waitFor();
          if ('DEF'.includes(state)) {
            t.fault = {};
            await online(t.page);
            await line(t.page).waitFor();
          }
          await t.page.screenshot({ path: join(folder, `${state}-${colorScheme}-${device}.png`), fullPage: true });
          await t.context.close();
        });
      }
    }
  }
  // G: the Turnstile row (stacked on a phone), H: a panel below it, I: confetti part way through.
  for (const colorScheme of ['light', 'dark']) {
    for (const [device, viewport] of [['desktop', { width: 1000, height: 640 }], ['phone', { width: 360, height: 700 }]]) {
      for (const state of ['G', 'H', 'I']) {
        jobs.push(async () => {
          const t = await open(b, `<h1>Contact us</h1>${state === 'I' ? party.code : plain.code}`, {
            head: `${head}<style>:root{--osf-accent:#b5452c;}form [type=submit]{background:#b5452c;color:#fff;border:0;border-radius:8px}</style>`,
            context: { viewport, colorScheme, deviceScaleFactor: 2 }, turnstile: state === 'I' ? 'party' : true, fault: state === 'H' ? { submit: html(200) } : {},
          });
          await connected(t);
          await fill(t.page, 'Hello, do you have this lamp in green?');
          if (state === 'H') { await button(t.page).click(); await panel(t.page).waitFor(); }
          if (state === 'I') { await button(t.page).click(); await t.page.locator('.osf-confetti').waitFor({ timeout: 12000 }); await t.page.waitForTimeout(250); }
          await t.page.screenshot({ path: join(folder, `${state}-${colorScheme}-${device}.png`), fullPage: state !== 'I' });
          await t.context.close();
        });
      }
    }
  }
  for (let running = jobs.splice(0, 6); running.length; running = jobs.splice(0, 6)) await Promise.all(running.map((job) => job()));
  await b.close();
  console.log(`Screenshots are in ${folder}`);
}

// --- The notice and the consent tick box -------------------------------------------

const NOTICE = 'Example Ltd will use your details to respond to your message. Our form system normally deletes its copy once the message has been delivered. Privacy policy';
for (const width of WIDTHS) {
  tests[`notice: ${width}px wide, light and dark, with and without JavaScript`] = async (b) => {
    for (const colorScheme of ['light', 'dark']) {
      for (const javaScriptEnabled of [false, true]) {
        const t = await open(b, toldShield.generated, { turnstile: true, context: { ...at(width), colorScheme, javaScriptEnabled },
          head: `${SHOP}<style>[type=checkbox]{display:inline;width:auto}:root{color-scheme:light dark}</style>` });
        const notice = t.page.locator('[data-osf-notice]');
        const what = `${colorScheme}, JavaScript ${javaScriptEnabled}`;
        ok(`${what}: visible`, await notice.isVisible() && await notice.getByRole('link').isVisible());
        equal(what, await notice.innerText(), NOTICE);
        equal(`${what}: not ticked`, await t.page.isChecked('[name=consent]'), false);
        if (javaScriptEnabled) {
          await t.page.focus('[name=message]');
          await connected(t);
          await t.page.getByText('widget').waitFor();
        }
        const l = await layout(t.page);
        ok(`${what}: no sideways scrolling`, !l.overflow);
        const [above, inside, colours] = await notice.evaluate((n) => {
          const r = n.getBoundingClientRect(), f = n.closest('form').getBoundingClientRect(), s = getComputedStyle(n);
          return [r.bottom, r.left >= f.left && r.right <= f.right, [s.color, getComputedStyle(document.body).color, s.opacity]];
        });
        ok(`${what}: above the row`, above <= (l.row ?? l.send).top && above <= l.send.top);
        ok(`${what}: inside the form`, inside);
        equal(`${what}: the website's own colour`, [colours[0], colours[2]], [colours[1], '1']);
        await t.context.close();
      }
    }
  };
}
Object.assign(tests, {
  async 'consent: nothing is sent without the tick, and the tick is in the message'(b) {
    const t = await open(b, told.generated);
    const text = unique('consent');
    await fill(t.page, text);
    await connected(t);
    await button(t.page).click();
    await t.page.waitForTimeout(500);
    equal('the browser asks for it', [t.count('submit'), await t.page.evaluate(() => document.activeElement.name)], [0, 'consent']);
    await t.page.getByLabel('I agree that Example Ltd may use my details to respond to my message.').check();
    await button(t.page).click();
    await sent(t.page);
    equal('stored', stored(text).map((r) => JSON.parse(r.content).consent), ['yes']);
    await press(t.page, 'Send another');
    equal('not ticked for the next message', await t.page.isChecked('[name=consent]'), false);
    await t.context.close();
  },
  async 'consent: older code without the tick box still sends'(b) {
    const before = told.generated.replace(/ *<label><input type="checkbox".*\n/, '').replace(/ *<p data-osf-notice>.*\n/, '');
    ok('neither is there', !/consent|data-osf-notice/.test(before));
    for (const code of [before, oldCode(told)]) {
      const t = await open(b, code);
      const text = unique('no-consent');
      await fill(t.page, text);
      await button(t.page).click();
      await sent(t.page);
      equal('stored', stored(text).map((r) => 'consent' in JSON.parse(r.content)), [false]);
      await t.context.close();
    }
  },
  // Older starters connect on any click in the form.
  async 'box: opening the privacy policy contacts nobody and keeps the text'(b) {
    const t = await open(b, toldShield.generated, { turnstile: true });
    for (const typed of [false, true]) {
      if (typed) await fill(t.page, 'keep me');
      const count = t.requests.length;
      const [tab] = await Promise.all([t.context.waitForEvent('page'), t.page.getByRole('link', { name: 'Privacy policy' }).click()]);
      await tab.waitForURL(`${SITE}/privacy`);
      await tab.close();
      await t.page.waitForTimeout(500);
      if (!typed) equal('requests', [count, t.requests.length], [0, 0]);
      equal('text', await t.page.inputValue('[name=message]'), typed ? 'keep me' : '');
    }
    await connected(t);
    await t.stayed();
    await t.context.close();
  },
});

// --- The overlay over a form that cannot connect or send (0.13.0) ----------------------

const overlay = (page) => page.locator('.osf-over:not([inert])');
const focused = (page) => page.evaluate(() => document.activeElement.name || document.activeElement.className || document.activeElement.textContent);
const typing = '<style>textarea{height:90px}</style>';
/** Press as a slow hand does: a click only counts if nothing covers or moves the target meanwhile. */
const slowly = async (page, target) => {
  await target.scrollIntoViewIfNeeded();
  const r = await target.boundingBox();
  await page.mouse.move(r.x + Math.min(8, r.width / 2), r.y + r.height / 2);
  await page.mouse.down();
  await page.waitForTimeout(300);
  await page.mouse.up();
};
for (const width of WIDTHS) {
  tests[`overlay: ${width}px wide, exactly over the form, and nothing on the page moves`] = async (b) => {
    for (const [kind, form] of [['script', told], ['token', toldShield], ['turnstile', toldShield], ['submit', toldShield]]) {
      const later = held(html(200));
      const t = await open(b, `<h1>Contact</h1>${form.generated}<p id="after">After</p>`, { head: `${SHOP}<style>[type=checkbox]{display:inline;width:auto}form{border:3px solid;padding:9px}</style>`,
        context: at(width), turnstile: form === toldShield, init: watch, fault: { [kind]: later } });
      await t.page.check('[name=consent]');
      await fill(t.page, 'keep me');
      await settle(t.page);
      await t.page.evaluate(() => { window.moves = {}; });
      const before = await layout(t.page);
      later.release();
      if (kind === 'submit') await button(t.page).click();
      await shows(t.page, kind === 'submit' ? TEXT.d : TEXT.early, NEW);
      const cover = await t.page.evaluate(() => {
        const r = (s) => { const n = document.querySelector(s).getBoundingClientRect(); return [n.left, n.top, n.width, n.height].map((v) => Math.round(v * 10) / 10); };
        const f = r('form'), d = r('.osf-over > div');
        return { same: String(f) === String(r('.osf-over')), inside: d[0] >= f[0] && d[0] + d[2] <= f[0] + f[2] + 0.2 && d[1] >= f[1] && d[1] + d[3] <= f[1] + f[3] + 0.2, middle: Math.abs(d[0] + d[2] / 2 - f[0] - f[2] / 2) };
      });
      ok(`${kind}: over the form ${JSON.stringify(cover)}`, cover.same && cover.inside && cover.middle <= 1);
      await press(t.page, 'Back to form');
      await until('the overlay is gone', async () => !(await t.page.locator('.osf-over').count()));
      const after = await layout(t.page);
      ok(`${kind}: no sideways scrolling`, !after.overflow);
      equal(`${kind}: height of the page`, after.height, before.height);
      const all = await places(t.page);
      for (const name of ['email', 'message', 'notice', 'after', ...(kind === 'submit' ? [] : ['send']), ...(form === toldShield ? ['box'] : [])]) equal(`${kind}: ${name} stays in one place`, all[name].length, 1);
      equal(`${kind}: the text`, await t.page.inputValue('[name=message]'), 'keep me');
      await t.context.close();
    }
  };
}
Object.assign(tests, {
  async 'overlay: never while someone types, then two seconds after the last key'(b) {
    const t = await open(b, plain.generated, { head: typing, fault: { script: html(200) } });
    await t.page.focus('[name=message]');
    await t.page.evaluate(() => {
      window.seen = 0;
      const look = () => { if (document.querySelector('.osf-over') && !window.seen) window.seen = performance.now(); requestAnimationFrame(look); };
      look();
      document.addEventListener('keydown', () => { window.key = performance.now(); }, true);
    });
    const typed = 'someone types for quite a while, and slowly';
    await t.page.keyboard.type(typed, { delay: 90 });
    ok('it failed long ago', (await t.events()).includes('error:script_failed'));
    equal('no overlay, nothing said', [await overlay(t.page).count(), await said(t.page)], [0, []]);
    await shows(t.page, TEXT.early, NEW);
    const waited = await t.page.evaluate(() => window.seen - window.key);
    ok(`after ${waited} ms`, waited >= 1950 && waited < 4000);
    equal('all of the text', await t.page.inputValue('[name=message]'), typed);
    await t.stayed();
    await t.context.close();
  },
  async 'overlay: leaving the field shows it, and a slow click there still counts'(b) {
    const code = plain.generated.replace('<p data-osf-notice>', '<label><input type="checkbox" name="news" value="yes" style="width:20px;height:20px"> News</label><p data-osf-notice>');
    const t = await open(b, code, { head: typing, fault: { script: html(200) } });
    await t.page.focus('[name=message]');
    await t.page.keyboard.type('hello there', { delay: 50 });
    await until('a failure', async () => (await t.events()).includes('error:script_failed'));
    await t.page.keyboard.type('!');
    await slowly(t.page, t.page.locator('[name=news]'));
    await overlay(t.page).waitFor({ timeout: 1000 });
    ok('ticked', await t.page.isChecked('[name=news]'));
    await t.context.close();
  },
  async 'overlay: Send pressed slowly while it waits still sends'(b) {
    const later = held(html(200));
    const t = await open(b, plain.generated, { head: typing, fault: { script: later } });
    const text = unique('slow-send');
    await t.page.fill('[name=email]', EMAIL);
    await t.page.fill('[name=message]', text);
    later.release();
    await until('a failure', async () => (await t.events()).includes('error:script_failed'));
    t.fault = {};
    await t.page.press('[name=message]', 'End');
    await slowly(t.page, button(t.page));
    await sent(t.page);
    equal('stored once', stored(text).length, 1);
    await t.context.close();
  },
  async 'overlay: the connection returns while someone types: nothing is shown or said'(b) {
    const t = await open(b, plain.generated, { head: typing, fault: { script: html(200) } });
    await t.page.focus('[name=message]');
    await t.page.keyboard.type('hello', { delay: 50 });
    await until('a failure', async () => (await t.events()).includes('error:script_failed'));
    t.fault = {};
    await online(t.page);
    await t.page.keyboard.type(' world', { delay: 50 });
    await connected(t);
    await t.page.waitForTimeout(2300);
    equal('nothing', [await t.page.locator('.osf-over,.osf-line').count(), await said(t.page)], [0, []]);
    equal('text and focus', [await t.page.inputValue('[name=message]'), await focused(t.page)], ['hello world', 'message']);
    await t.context.close();
  },
  async 'overlay: Back to form, more text, then Send'(b) {
    for (const leaveBy of ['button', 'Escape']) {
      const t = await open(b, plain.generated, { head: typing, fault: { submit: html(200) } });
      const text = unique('back');
      await t.page.fill('[name=email]', EMAIL);
      await t.page.fill('[name=message]', text);
      await button(t.page).click();
      await shows(t.page, TEXT.d, NEW);
      if (leaveBy === 'Escape') await t.page.keyboard.press('Escape'); else await press(t.page, 'Back to form');
      equal('focus in the field used last', await focused(t.page), 'message');
      await t.page.keyboard.press('ControlOrMeta+End');
      await t.page.keyboard.type(' and more');
      // A quiet retry that fails too does not bring it back.
      t.fault = { token: html(200) };
      await online(t.page);
      await until('a failed retry', async () => (await t.events()).at(-1) === 'error:token_failed');
      await t.page.waitForTimeout(2300);
      equal('it stays away', await overlay(t.page).count(), 0);
      t.fault = {};
      await button(t.page).click();
      await sent(t.page);
      equal('stored once, with all of the text', stored(text).map((r) => JSON.parse(r.content).message), [`${text} and more`]);
      await t.context.close();
    }
  },
  async 'overlay: Back to form while it connects cancels the send'(b) {
    const later = held(html(200));
    const t = await open(b, plain.generated, { fault: { token: later } });
    const text = unique('cancel');
    await fill(t.page, text);
    await button(t.page).click();
    later.release();
    await shows(t.page, TEXT.c, NEW);
    const token = held(async (route) => route.fulfill({ response: await route.fetch({ url: LOCAL + new URL(route.request().url()).pathname }) }));
    t.fault = { token };
    const tokens = t.count('token');
    await press(t.page, 'Try again');
    await until('a new try', () => t.count('token') > tokens);
    await press(t.page, 'Back to form');
    token.release();
    await cameBack(t, LINE.unsent);
    await t.page.waitForTimeout(500);
    equal('nothing sent', [t.count('submit'), stored(text).length], [0, 0]);
    equal('the button', await button(t.page).innerText(), 'Send');
    await button(t.page).click();
    await sent(t.page);
    await t.context.close();
  },
  async 'overlay: fades out by itself when the connection returns, at once with reduced motion'(b) {
    for (const reducedMotion of ['no-preference', 'reduce']) {
      const t = await open(b, plain.generated, { context: { reducedMotion }, fault: { token: html(200) } });
      await t.page.focus('[name=email]');
      await shows(t.page, TEXT.b, NEW);
      equal('no focus in the form behind it', await t.page.evaluate(() => [...document.querySelectorAll('form > :not(.osf-over)')].every((n) => n.inert)), true);
      await t.page.evaluate(() => {
        window.faded = new Set();
        const look = () => { const n = document.querySelector('.osf-over'); if (n) window.faded.add(getComputedStyle(n).opacity); requestAnimationFrame(look); };
        look();
      });
      t.fault = {};
      await online(t.page);
      await until('gone', async () => !(await t.page.locator('.osf-over').count()));
      const steps = await t.page.evaluate(() => [...window.faded].filter((v) => v > 0 && v < 1).length);
      ok(`${reducedMotion}: ${steps} steps`, reducedMotion === 'reduce' ? !steps : steps > 1);
      equal('focus is back, no line', [await focused(t.page), await line(t.page).count()], ['email', 0]);
      equal('usable again', await t.page.evaluate(() => [...document.querySelectorAll('form > *')].some((n) => n.inert)), false);
      await t.context.close();
    }
  },
  async 'overlay: keyboard, and announced once'(b) {
    const t = await open(b, `${plain.generated}<button id="next">Next</button>`, { fault: { submit: html(200) } });
    await fill(t.page, 'x');
    await button(t.page).focus();
    await t.page.keyboard.press('Enter');
    await shows(t.page, TEXT.d, NEW);
    const [label, role] = await overlay(t.page).evaluate((n) => [n.ariaLabel, n.getAttribute('role')]);
    equal('the focus reads it', [await focused(t.page), role, label], ['osf-over', 'group', TEXT.d.join('. ')]);
    equal('so nothing else says it', (await said(t.page)).filter((s) => s.includes('confirm')), []);
    const order = [];
    for (let i = 0; i < 3; i++) { await t.page.keyboard.press('Tab'); order.push(await t.page.evaluate(() => document.activeElement.textContent)); }
    equal('Tab', order, [...NEW, 'Next']);
    await t.page.keyboard.press('Shift+Tab');
    await t.page.keyboard.press('Shift+Tab');
    await t.page.keyboard.press('Enter');
    await until('a second try', () => t.count('submit') === 2);
    await shows(t.page, TEXT.d, NEW);
    equal('focus after another failure', await focused(t.page), 'osf-over');
    t.fault = {};
    await t.page.keyboard.press('Tab');
    await t.page.keyboard.press('Enter');
    await sent(t.page);
    await t.context.close();
  },
  async 'overlay: someone who is elsewhere on the page keeps the focus, and it is announced once'(b) {
    const submit = held(html(200));
    const t = await open(b, `${plain.generated}<input name="other">`, { fault: { submit } });
    await fill(t.page, 'x');
    await button(t.page).click();
    await until('on its way', () => t.count('submit') === 1);
    await t.page.focus('[name=other]');
    submit.release();
    await shows(t.page, TEXT.d, NEW);
    await t.page.keyboard.type('still here');
    equal('focus and text', [await focused(t.page), await t.page.inputValue('[name=other]')], ['other', 'still here']);
    equal('announced once', (await said(t.page)).filter((s) => s.includes('confirm')), [TEXT.d.join('. ')]);
    await t.context.close();
  },
  async 'overlay: Try again with a field that is no longer right points at that field'(b) {
    const t = await open(b, plain.generated, { fault: { submit: html(200) } });
    await fill(t.page, 'x');
    await button(t.page).click();
    await shows(t.page, TEXT.d, NEW);
    await t.page.evaluate(() => { document.querySelector('[name=email]').value = ''; });
    await press(t.page, 'Try again');
    await until('the empty field', async () => await focused(t.page) === 'email');
    equal('no overlay, nothing sent', [await overlay(t.page).count(), t.count('submit')], [0, 1]);
    await t.context.close();
  },
  async 'overlay: the look of the website, on a plain, a dark and a picture background'(b) {
    for (const [css, colour] of [
      ['body{background:rgb(250,240,230);color:rgb(10,60,90)}', 'rgb(250, 240, 230)'],
      ['body{background:rgb(20,20,30);color:rgb(240,240,240)}', 'rgb(20, 20, 30)'],
      ['body{background:#fff;color:#000}form{background:linear-gradient(#123,#234);color:rgb(255,255,255)}', 'rgb(34, 34, 34)'],
      ['body{background:#fff;color:#000}form{background:rgba(0,0,0,.05)}', 'rgb(255, 255, 255)'],
    ]) {
      const t = await open(b, plain.generated, { fault: { submit: html(200) }, head: `<style>body{font:18px Georgia;--osf-border:rgb(1,2,3);--osf-radius:9px}${css}</style>` });
      await fill(t.page, 'x');
      await button(t.page).click();
      await shows(t.page, TEXT.d, NEW);
      const [look, own, blur] = await overlay(t.page).evaluate((n) => {
        const d = getComputedStyle(n.firstChild), c = getComputedStyle(n.querySelector('button'));
        return [[d.backgroundColor, d.fontFamily, d.color, d.borderTopColor, d.borderTopWidth, d.borderTopLeftRadius, d.boxShadow, c.fontFamily, c.fontSize, c.color], getComputedStyle(n.closest('form')).color, getComputedStyle(n).backdropFilter];
      });
      equal(css, look, [colour, 'Georgia', own, 'rgb(1, 2, 3)', '1px', '9px', 'none', 'Georgia', '18px', own]);
      equal('blur', blur, 'blur(2px)');
      await t.context.close();
    }
  },
  async 'overlay: a very small form grows just enough, and a form longer than the window shows it in view'(b) {
    const small = plain.generated.replace(/ *<label>Message\n[^]*?<\/label>\n/, '').replace(/ *<p data-osf-notice>.*\n/, '');
    const t = await open(b, `${small}<p id="after">After</p>`, { head: '<style>form{padding:4px 4px 6px}</style>', context: at(280), fault: { token: html(200) } });
    const before = await layout(t.page);
    await t.page.focus('[name=email]');
    await shows(t.page, TEXT.b, NEW);
    const [over, dialog, after] = await t.page.evaluate(() => ['.osf-over', '.osf-over > div', '#after'].map((s) => { const r = document.querySelector(s).getBoundingClientRect(); return [r.top, r.bottom, r.height]; }));
    close('just enough', over[2], dialog[2], 1);
    ok('nothing lies over what is below', over[1] <= after[0] + 1);
    await press(t.page, 'Back to form');
    await until('the old size', async () => (await layout(t.page)).form.bottom === before.form.bottom);
    await t.context.close();

    const long = await open(b, plain.generated, { head: '<style>textarea{display:block;height:1800px}</style>', fault: { submit: html(200) } });
    await fill(long.page, 'x');
    await button(long.page).click();
    const place = await long.page.evaluate(() => scrollY);
    await shows(long.page, TEXT.d, NEW);
    const [top, bottom, y] = await long.page.evaluate(() => { const r = document.querySelector('.osf-over > div').getBoundingClientRect(); return [r.top, r.bottom, scrollY]; });
    ok(`in the window: ${top} to ${bottom}`, top >= 0 && bottom <= 700);
    equal('the page did not scroll', y, place);
    await long.context.close();
  },

  // --- The placeholder -----------------------------------------------------------------

  async 'placeholder: size, text and look, in both sizes and colour schemes'(b) {
    for (const width of [280, 1280]) {
      for (const colorScheme of ['light', 'dark']) {
        const t = await open(b, shield.generated, { context: { ...at(width), colorScheme }, turnstile: true, head: `${SHOP}<style>:root{color-scheme:light dark}form{color:rgb(100,50,0)}</style>` });
        const see = await t.page.locator('.osf-cf').evaluate((n) => {
          const p = n.querySelector('.osf-wait'), span = p.querySelector('span'), s = getComputedStyle(p), r = (x) => { const v = x.getBoundingClientRect(); return [v.left, v.top, v.width, v.height]; };
          const o = r(p), i = r(span), v = r(p.querySelector('svg'));
          return { box: r(n), own: o, span: i, icon: v, text: span.textContent, fits: i[0] + i[2] <= o[0] + o[2] && i[1] >= o[1] && i[1] + i[3] <= o[1] + o[3] && v[2] === 20, lines: Math.round(i[3] / parseFloat(getComputedStyle(span).lineHeight)),
            border: [s.borderTopStyle, s.borderTopWidth, s.color, getComputedStyle(span).opacity, s.backgroundColor, getComputedStyle(n).backgroundColor], mixed: s.borderTopColor, hidden: p.getAttribute('aria-hidden'), padding: [getComputedStyle(n).padding, getComputedStyle(n).borderTopWidth] };
        });
        equal('size', see.box.slice(2), width === 280 ? [150, 140] : [300, 65]);
        equal('exactly on the box', see.own, see.box);
        equal(`text ${JSON.stringify(see)}`, [see.text, see.hidden, see.fits, see.lines > 1], ['Security check starts when you use the form', 'true', true, true]);
        equal('look', see.border, ['dashed', '1px', 'rgb(100, 50, 0)', '0.6', CLEAR, CLEAR]);
        ok(`30 percent: ${see.mixed}`, /0\.3\)$/.test(see.mixed));
        equal('the box has no padding or border', see.padding, ['0px', '0px']);
        await t.context.close();
      }
    }
  },
  async 'placeholder: stays until the widget is there, fades out, and only then the widget fades in'(b) {
    for (const reducedMotion of ['no-preference', 'reduce']) {
      const turnstile = held(stub);
      const t = await open(b, shield.generated, { head: SHOP, context: { ...at(1280), reducedMotion }, turnstile: true, fault: { turnstile }, init: () => {
        window.frames = [];
        const look = () => {
          const n = document.querySelector('.osf-wait'), w = document.querySelector('.osf-in');
          window.frames.push([performance.now(), n && Number(getComputedStyle(n).opacity), w && w.offsetHeight ? Number(getComputedStyle(w).opacity) : null]);
          requestAnimationFrame(look);
        };
        look();
      } });
      await t.page.focus('[name=email]');
      await until('Turnstile asked for', () => t.count('turnstile') === 1);
      await t.page.waitForTimeout(300);
      equal('still there', await t.page.locator('.osf-wait').evaluate((n) => getComputedStyle(n).opacity), '1');
      turnstile.release();
      await until('the widget is there', () => t.page.locator('.osf-in').evaluate((n) => getComputedStyle(n).opacity === '1').catch(() => false));
      await t.page.waitForTimeout(100);
      equal('gone', await t.page.locator('.osf-wait').count(), 0);
      const frames = await t.page.evaluate(() => window.frames);
      const both = frames.filter(([, label, widget]) => label > 0.02 && widget > 0.02).length;
      const first = frames.find(([, , widget]) => widget !== null)[0], seen = frames.find(([, , widget]) => widget > 0)[0], full = frames.find(([, , widget]) => widget === 1)[0];
      if (reducedMotion === 'reduce') {
        ok(`replaced at once: ${full - first} ms`, full - first < 100);
        ok(`never both for long: ${both}`, both <= 2);
      } else {
        equal('never both', both, 0);
        ok(`starts after ${seen - first} ms`, seen - first > 200);
        ok(`takes ${full - seen} ms`, full - seen > 900 && full - seen < 1900);
      }
      await t.context.close();
    }
  },
  async 'placeholder: a failure keeps its room, and Turnstile that fails takes the label away'(b) {
    for (const width of [280, 1280]) {
      for (const kind of ['script', 'token', 'turnstile']) {
        const t = await open(b, shield.generated, { head: SHOP, context: at(width), turnstile: true, fault: { [kind]: html(403) } });
        const before = await layout(t.page);
        await t.page.focus('[name=message]');
        await shows(t.page, TEXT.b, NEW);
        await press(t.page, 'Back to form');
        const l = await layout(t.page);
        equal(`${kind}: the box`, [l.box, l.send], [before.box, before.send]);
        equal(`${kind}: the label`, await t.page.locator('.osf-wait').count(), kind === 'turnstile' ? 0 : 1);
        t.fault = {};
        await online(t.page);
        await connected(t);
        await t.page.getByText('widget').waitFor();
        await until('no label', async () => !(await t.page.locator('.osf-wait').count()));
        equal(`${kind}: nothing moved`, (await layout(t.page)).send, before.send);
        await t.context.close();
      }
    }
  },
  async 'widget border: a mask on our wrapper, for current and older code, that takes no room'(b) {
    for (const code of [shield.generated, ...[LAST, 'v0.11.0', 'v0.6.0'].map((v) => aged(shield.generated, v)), oldCode(shield)]) {
      const t = await open(b, code, { head: SHOP, context: at(1280), turnstile: true });
      if (code.includes('data-osf-load')) await t.page.focus('[name=email]');
      await connected(t);
      const see = await t.page.locator('.osf-in').evaluate((n) => {
        const s = getComputedStyle(n), w = n.firstElementChild;
        return [s.maskImage.split('linear-gradient').length - 1, s.maskRepeat.includes('no-repeat'), s.padding, s.borderTopWidth, n.offsetWidth, n.offsetHeight, getComputedStyle(w).maskImage];
      });
      equal('two layers, no room, the widget itself has none', see, [2, true, '0px', '0px', 300, 65, 'none']);
      await t.context.close();
    }
  },
});

// What only a panel does. The overlay has its own checks: "overlay:".
const PANELS = /^(Copy message|panels: 280px|focus moves into the panel|box: a failure leaves no empty box|box: an untouched form that fails)/;

// --- Runner -------------------------------------------------------------------------

/** What a failing check leaves behind: a Playwright trace, and what the page looked like. */
async function report(contexts, path, error) {
  const pages = [];
  for (const [i, context] of contexts.entries()) {
    for (const page of context.pages()) {
      pages.push(await Promise.race([page.evaluate(() => ({
        now: Math.round(performance.now()), events: window.events, said: window.said, focus: document.activeElement?.name || document.activeElement?.tagName,
        fields: [...document.querySelectorAll('input,textarea')].map((f) => [f.name, f.value]),
        forms: [...document.forms].map((f) => [f.parentNode.className, f.style.display, f.checkValidity()]),
        input: window.input,
      })), new Promise((r) => { setTimeout(r, 3000, 'no answer from the page'); })]).catch((e) => String(e)));
    }
    await context.tracing.stop({ path: `${path}-${i}.zip` }).catch(() => {});
  }
  writeFileSync(`${path}.json`, JSON.stringify({ error: error.message, pages }, null, 1));
}

let failed = 0;
try {
  if (process.argv[2] === '--screenshots') {
    await screenshots(process.argv[3]);
  } else {
    const [part, parts] = (process.env.PART ?? '1/1').split('/').map(Number);
    const wanted = Object.entries(tests).filter(([name]) => name.includes(process.argv[2] ?? ''))
      // Older starters make no box. That they work without one is checked in the normal run.
      .filter(([name]) => !OVERLAY || !PANELS.test(name))
      .filter(([name]) => !OLD_BOX || !name.startsWith('box:'))
      // About the current code. What older code does in the same places is in 'nothing moves on connecting', in the normal run.
      .filter(([name]) => !process.env.STARTER || !/^(overlay|placeholder|widget border|last row|nothing moves on connecting|notice: smaller|box: square)/.test(name)).filter((_, i) => i % parts === part - 1);
    const { BROWSER, TRACE } = process.env;
    await Promise.all((BROWSER ?? 'firefox,chromium').split(',').map(async (name) => {
      const engine = playwright[name];
      // Many pages in one Firefox ran slow at random, and tests timed out. With a
      // browser for each page they did not.
      const shared = name === 'firefox' ? null : await engine.launch();
      const queue = [...wanted];
      let passed = 0, version;
      await Promise.all(Array.from({ length: Math.min(PARALLEL, wanted.length) }, async () => {
        const browser = shared ?? await engine.launch();
        version = browser.version();
        for (let next; (next = queue.shift());) {
          const [title, run] = next;
          const contexts = [];
          const own = {
            async newContext(options) {
              const context = await browser.newContext(options);
              contexts.push(context);
              if (TRACE) await context.tracing.start({ snapshots: true, screenshots: true });
              return context;
            },
          };
          let timer;
          const limit = new Promise((_, no) => { timer = setTimeout(() => no(new Error('took over 10 minutes')), 600000); });
          await Promise.race([run(own), limit]).then(() => { passed++; }, async (e) => {
            failed++;
            console.log(`FAILED ${name}: ${title}\n  ${e.message.slice(0, 600)}`);
            if (TRACE) await report(contexts, join(TRACE, `${name}-${title.replace(/\W+/g, '-')}-${Date.now()}`), e);
          });
          await Promise.all(contexts.map((context) => context.close().catch(() => {})));
          clearTimeout(timer);
        }
        if (!shared) await browser.close();
      }));
      console.log(`${name} ${version}: ${passed} of ${wanted.length} passed`);
      await shared?.close();
    }));
  }
} catch (error) {
  console.error(error);
  failed++;
}
process.exit(failed ? 1 : 0);
