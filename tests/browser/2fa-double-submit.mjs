/*
 * OpenSendForm — two-factor forms are sent once (REAL Firefox, Chromium, WebKit).
 *
 * WHY THIS EXISTS
 * ---------------
 * The six code boxes send the form on the last digit. Until 0.5.2, pressing the
 * button as well sent it a second time on a server slow enough to still be busy.
 * The browser dropped the first answer (the new recovery codes) and showed the
 * second (the code refused as a replay). PHPUnit cannot see this: it needs a real
 * browser. Firefox ignored the second submit by itself; Chromium and WebKit did not.
 *
 * Not part of `composer test` or CI, like the other checks here.
 *
 * HOW TO RUN
 * ----------
 *   1. npx playwright install firefox chromium webkit
 *   2. Serve the app with an admin who has two-factor authentication OFF, and
 *      with the sign-in limits raised. Each browser signs in and re-authenticates
 *      three times, so the default of 5 per 15 minutes stops the second one:
 *        RATE_LOGIN_PER_EMAIL=100 RATE_LOGIN_PER_IP=100 \
 *        RATE_TOTP_PER_ADMIN=100 RATE_TOTP_PER_IP=100 composer serve
 *   3. node tests/browser/2fa-double-submit.mjs
 *
 * Environment overrides: OSF_BASE_URL, OSF_ADMIN_EMAIL, OSF_ADMIN_PASSWORD, as in
 * rhythm-check.mjs. The admin ends with two-factor authentication off again.
 *
 * Each browser starts in a 30-second TOTP window that no earlier one (or an
 * earlier run) has used, so a run can take up to two minutes.
 *
 * EXIT CODE: 0 iff every check passed in every browser.
 */

import { createHmac } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { chromium, firefox, webkit } from 'playwright';

const BASE = process.env.OSF_BASE_URL || 'http://127.0.0.1:8080';
const EMAIL = process.env.OSF_ADMIN_EMAIL || 'diag@example.com';
const PASSWORD = process.env.OSF_ADMIN_PASSWORD || 'diagnostic-pass-123';
// Without a pause the browser merges both submits into one and hides the fault.
const HUMAN_PAUSE_MS = 200;
const SETUP = `${BASE}/admin/totp/setup`;

function codeAt(secret, step) {
  const bits = [...secret].map((c) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0')).join('');
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(step));
  const hash = createHmac('sha1', key).update(counter).digest();
  const at = hash[19] & 15;
  return String((hash.readUInt32BE(at) & 0x7fffffff) % 1e6).padStart(6, '0');
}

const currentStep = () => Math.floor(Date.now() / 30000);

// The window at start-up counts as used: a run just before may have used it.
let usedStep = currentStep();

async function freshStep() {
  while (currentStep() <= usedStep) await new Promise((r) => setTimeout(r, 250));
  usedStep = currentStep();
  return usedStep;
}

async function check(engine) {
  const browser = await engine.launch();
  const page = await (await browser.newContext({ acceptDownloads: true })).newPage();
  const failures = [];
  const expect = (what, ok) => { if (!ok) failures.push(what); };

  await page.goto(`${BASE}/admin/login`);
  await page.fill('#email', EMAIL);
  await page.fill('#password', PASSWORD);
  await page.click('form[action="/admin/login"] button[type="submit"]');
  await page.waitForURL(`${BASE}/admin`);

  // A slow host: the server does its work, but the answer takes a while.
  let posts = 0;
  let pending = 0;
  await page.route('**/admin/totp/**', async (route) => {
    if (route.request().method() !== 'POST') return route.continue();
    posts += 1;
    pending += 1;
    const response = await route.fetch({ maxRedirects: 0 });
    await new Promise((r) => setTimeout(r, 1200));
    await route.fulfill({ response }).catch(() => {});
    pending -= 1;
  });
  const settle = async (what) => {
    // Done when no form is being sent any more; leave room for a late second one.
    while (pending > 0 || posts === 0) await page.waitForTimeout(100);
    await page.waitForTimeout(500);
    await page.waitForLoadState('load');
    expect(`${what}: sent ${posts} times`, posts === 1);
    posts = 0;
  };

  // Three codes from the +/-1 step window, so that nothing has to wait.
  const first = (await freshStep()) - 1;

  await page.goto(SETUP);
  const secret = (await page.locator('.osf-copy code').innerText()).trim();
  const enrol = page.locator('form[action="/admin/totp/setup"]');
  let button = await enrol.locator('button[type="submit"]').boundingBox();
  await enrol.locator('.osf-code-boxes input').first().focus();
  await page.keyboard.type(codeAt(secret, first));
  await page.waitForTimeout(HUMAN_PAUSE_MS);
  await page.mouse.click(button.x + 20, button.y + 10);
  await settle('enrol, digits then button');
  const codes = await page.locator('[data-recovery-code]').allInnerTexts();
  expect('enrol: the recovery codes are on screen', codes.length === 10);

  if (codes.length === 10) {
    const [download] = await Promise.all([page.waitForEvent('download'), page.click('[data-recovery-download]')]);
    expect('download holds every code', (await readFile(await download.path(), 'utf8')) === `${codes.join('\n')}\n`);
    await page.evaluate(() => {
      Object.defineProperty(navigator, 'clipboard', { value: { writeText: async (t) => { window.copied = t; } } });
    });
    await page.click('[data-recovery-copy]');
    expect('copy all holds every code', (await page.evaluate(() => window.copied)) === `${codes.join('\n')}\n`);
  }

  await page.goto(SETUP);
  const regenerate = page.locator('form[action$="/regenerate"]');
  await regenerate.locator('[name="current_password"]').fill(PASSWORD);
  await regenerate.locator('[name="code"]').fill(codeAt(secret, first + 1));
  button = await regenerate.locator('button[type="submit"]').boundingBox();
  await page.mouse.click(button.x + 20, button.y + 10);
  await page.waitForTimeout(HUMAN_PAUSE_MS);
  await page.mouse.click(button.x + 20, button.y + 10);
  await settle('regenerate, button twice');
  expect('regenerate: the new codes are on screen', (await page.locator('[data-recovery-code]').count()) === 10);

  await page.goto(SETUP);
  const disable = page.locator('form[action$="/disable"]');
  await disable.locator('[name="current_password"]').fill(PASSWORD);
  await disable.locator('[name="code"]').fill(codeAt(secret, first + 2));
  // Not slowed down: Playwright cannot replay a redirect in WebKit.
  await page.unroute('**/admin/totp/**');
  await disable.locator('button[type="submit"]').click();
  await page.waitForLoadState('load');
  expect('disable: back to enrolment', (await page.locator('form[action="/admin/totp/setup"]').count()) === 1);

  await browser.close();
  return failures;
}

let failed = false;
for (const engine of [firefox, chromium, webkit]) {
  const failures = await check(engine).catch((e) => [e.message]);
  failed ||= failures.length > 0;
  console.log(`${engine.name()}: ${failures.length === 0 ? 'OK' : `FAILED\n  ${failures.join('\n  ')}`}`);
}
process.exit(failed ? 1 : 0);
