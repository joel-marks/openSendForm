/*
 * OpenSendForm — "Keep me signed in on this device" (REAL Firefox and Chromium).
 *
 * Sign in with two-factor authentication and the box ticked, drop the session, open
 * the panel again: still signed in. Also the tick through the six code boxes, which
 * send the form by themselves, several tabs opening together, the Account page, and
 * the password field that appears when a form's recipient or a mail setting is edited.
 *
 * The script starts its own PHP server with a scratch database in a temporary
 * folder; your installation is not touched. Not part of `composer test` or CI.
 *
 *   npx playwright install firefox chromium
 *   node tests/browser/remember-device.mjs [--screenshots <folder>]
 *
 * EXIT CODE: 0 iff every check passed in both browsers.
 */

import { execFileSync, spawn } from 'node:child_process';
import { mkdirSync, mkdtempSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium, firefox } from 'playwright';

const ROOT = join(import.meta.dirname, '../..');
const PASSWORD = 'correct-horse-battery-staple';
const shots = process.argv[2] === '--screenshots' ? process.argv[3] : null;
if (shots) mkdirSync(shots, { recursive: true });

const base = mkdtempSync(join(tmpdir(), 'osf-remember-'));
const port = await new Promise((resolve) => {
  const probe = createServer().listen(0, '127.0.0.1', () => {
    const { port: free } = probe.address();
    probe.close(() => resolve(free));
  });
});
const HOST = `http://127.0.0.1:${port}`;
const env = {
  ...process.env, OSF_BASE_DIR: base, DB_DSN: `sqlite:${base}/var/data/test.sqlite`, APP_ENV: 'dev', APP_SECRET: 'browser-test',
  RATE_LOGIN_PER_IP: '9999', RATE_LOGIN_PER_EMAIL: '9999', RATE_TOTP_PER_ADMIN: '9999', RATE_TOTP_PER_IP: '9999',
  UPDATE_CHECK_ENABLED: '0', PHP_CLI_SERVER_WORKERS: '8', XDEBUG_MODE: 'off',
};
const php = (code, ...args) => execFileSync('php', ['-r', `require '${ROOT}/vendor/autoload.php';
  use OpenSendForm\\Storage\\{Database, MigrationRunner}; use OpenSendForm\\Auth\\{AdminRepository, PasswordHasher, RecoveryCodes, Totp};
  $db = Database::connect(getenv('DB_DSN')); $hasher = new PasswordHasher(PASSWORD_BCRYPT);
  $admins = new AdminRepository($db, $hasher, new RecoveryCodes($hasher)); ${code}`, '--', ...args], { env, encoding: 'utf8' });
mkdirSync(`${base}/var/data`, { recursive: true });
writeFileSync(`${base}/var/config.php`, `<?php return ['MAIL_ENABLED' => '0', 'SMTP_HOST' => 'mail.example.com', 'SMTP_PORT' => '465',
  'SMTP_ENCRYPTION' => 'smtps', 'SMTP_USER' => 'user', 'MAIL_FROM_ADDRESS' => 'forms@example.com', 'MAIL_FROM_NAME' => 'Forms'];`);
writeFileSync(`${base}/var/install.lock`, '');
php(`(new MigrationRunner($db, '${ROOT}/migrations'))->migrate();
  (new OpenSendForm\\Form\\FormRepository($db))->createForm('Contact', 'owner@example.com', ['https://example.com']);`);
const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'public/dev-router.php'], { cwd: ROOT, env, stdio: 'ignore', detached: true });
for (let i = 0; !(await fetch(`${HOST}/health`).then((r) => r.ok, () => false)); i++) {
  if (i > 50) throw new Error('The PHP server did not start.');
  await new Promise((r) => setTimeout(r, 100));
}

const equal = (what, actual, expected) => {
  if (JSON.stringify(actual) !== JSON.stringify(expected)) throw new Error(`${what}: expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`);
};

async function check(engine) {
  // An administrator of its own, so that no code is used twice.
  const email = `${engine.name()}@example.com`;
  php(`$id = $admins->createAdmin($argv[1], 'Admin', '${PASSWORD}')['id'];
    $admins->setTotp($id, 'JBSWY3DPEHPK3PXP'); $admins->enableTotp($id);`, email);
  const code = () => php(`echo (new Totp())->codeAt('JBSWY3DPEHPK3PXP', time());`).trim();

  const browser = await engine.launch();
  try {
    // Without a window, Chromium calls itself HeadlessChrome.
    const probe = await browser.newPage();
    const userAgent = (await probe.evaluate(() => navigator.userAgent)).replace('HeadlessChrome', 'Chrome');
    await probe.close();
    const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, userAgent });
    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    const shot = async (name) => { if (shots) await page.screenshot({ path: join(shots, `${name}-${engine.name()}.png`), fullPage: true }); };
    const problems = [];
    page.on('console', (message) => { if (message.type() === 'error') problems.push(message.text()); });

    await page.goto(`${HOST}/admin/login`);
    equal('box on the login page', await page.locator('#remember').isChecked(), false);
    await shot('login');
    await page.fill('#email', email);
    await page.fill('#password', PASSWORD);
    await page.click('form[action="/admin/login"] button[type=submit]');
    await page.waitForURL(`${HOST}/admin/totp`);
    equal('box on the code page', await page.locator('#remember').isChecked(), false);
    await page.getByLabel('Keep me signed in on this device for 30 days').check();
    await shot('code');
    await page.locator('.osf-code-boxes input').first().focus();
    await page.keyboard.type(code()); // sends itself on the last digit
    await page.waitForURL(`${HOST}/admin`);

    const device = async () => (await context.cookies()).find((c) => c.name === 'osf_device');
    const first = await device();
    equal('cookie', [first.httpOnly, first.sameSite, first.domain, first.path], [true, 'Strict', '127.0.0.1', '/']);
    const days = (first.expires - Date.now() / 1000) / 86400;
    equal('ends in 30 days', days > 29.99 && days < 30.01, true);

    // Drop the session, as closing the browser does, and open the panel again.
    await context.clearCookies({ name: 'PHPSESSID' });
    await page.goto(`${HOST}/admin`);
    equal('still signed in', page.url(), `${HOST}/admin`);
    equal('validator replaced', (await device()).value === first.value, false);

    // Four tabs at once, after the browser was restarted.
    await context.clearCookies({ name: 'PHPSESSID' });
    const tabs = await Promise.all([1, 2, 3, 4].map(() => context.newPage()));
    await Promise.all(tabs.map((tab) => tab.goto(`${HOST}/admin/account`)));
    equal('all tabs signed in', tabs.map((tab) => tab.url()), tabs.map(() => `${HOST}/admin/account`));
    await context.clearCookies({ name: 'PHPSESSID' });
    await page.goto(`${HOST}/admin/account`);
    equal('and again after the tabs', page.url(), `${HOST}/admin/account`);
    await Promise.all(tabs.map((tab) => tab.close()));

    const row = page.locator('#devices tbody tr');
    equal('one device', await row.count(), 1);
    equal('its name', /^(Firefox|Chrome) on macOS|^(Firefox|Chrome) on (Linux|Windows)/.test((await row.innerText()).trim()), true);
    equal('this device', await row.getByText('this device').isVisible(), true);
    await shot('account');
    await page.setViewportSize({ width: 375, height: 800 });
    equal('no sideways scrolling', await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true);
    await shot('account-narrow');
    await page.setViewportSize({ width: 1280, height: 900 });

    // The password field comes and goes with the settings that need it.
    const field = page.locator('[data-confirm-password]');
    await page.goto(`${HOST}/admin/forms/1/edit`);
    equal('form: hidden', await field.isVisible(), false);
    await page.fill('#name', 'Renamed');
    equal('form: name does not ask', await field.isVisible(), false);
    await page.fill('#recipient', `${engine.name()}@example.org`);
    equal('form: recipient asks', await field.isVisible(), true);
    await shot('recipient');
    await page.fill('#current_password', 'wrong');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page.getByText('That is not your current password.').waitFor();
    equal('form: kept', [await page.inputValue('#name'), await page.inputValue('#recipient')], ['Renamed', `${engine.name()}@example.org`]);
    await page.fill('#current_password', PASSWORD);
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page.getByText('That is not your current password.').waitFor({ state: 'detached' });
    await page.goto(`${HOST}/admin/forms/1/edit`);
    equal('form: saved', await page.inputValue('#recipient'), `${engine.name()}@example.org`);
    await page.fill('#recipient', 'x@example.org');
    await page.fill('#recipient', `${engine.name()}@example.org`);
    equal('form: put back, does not ask', await field.isVisible(), false);

    await page.goto(`${HOST}/admin/email/settings`);
    equal('mail: hidden', await field.isVisible(), false);
    await page.selectOption('#smtp_encryption', 'starttls'); // also changes the port
    equal('mail: asks', await field.isVisible(), true);
    await page.selectOption('#smtp_encryption', 'smtps');
    equal('mail: put back, does not ask', await field.isVisible(), false);

    await page.goto(`${HOST}/admin/account`);
    await page.getByRole('button', { name: 'Remove all' }).click();
    await page.getByText('All devices removed.').waitFor();
    equal('device cookie gone', await device(), undefined);
    await context.clearCookies({ name: 'PHPSESSID' });
    await page.goto(`${HOST}/admin`);
    equal('signed out', page.url(), `${HOST}/admin/login`);

    // The 401 of the wrong password is expected.
    equal('console', problems.filter((p) => !p.includes('401')), []);
    equal('sessions are in var/', readdirSync(`${base}/var/sessions`).some((f) => f.startsWith('sess_')), true);
  } finally {
    await browser.close();
  }
}

let failed = false;
try {
  await Promise.all([firefox, chromium].map(async (engine) => {
    const error = await check(engine).then(() => null, (e) => e);
    failed ||= error !== null;
    console.log(`${engine.name()}: ${error === null ? 'OK' : `FAILED\n  ${error.message}`}`);
  }));
} finally {
  process.kill(-server.pid);
  rmSync(base, { recursive: true, force: true });
}
process.exit(failed ? 1 : 0);
