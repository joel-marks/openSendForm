/*
 * composer preview - openSendForm and a small sample website, to look at a change.
 *
 * openSendForm runs at http://localhost:8080 on a scratch database, the sample
 * website at http://localhost:8081. Email goes to Mailpit if it is running, else
 * nothing is sent. Sign-in is the normal one, with an administrator made for this
 * run. Buttons at the bottom of the sample website make the connection fail and come
 * back, in that browser tab only. Ctrl+C stops both servers and deletes all of the data.
 *
 * Settings from your environment and your own var/ are not used.
 */

import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { mkdirSync, writeFileSync } from 'node:fs';
import { connect, createServer } from 'node:net';
import { join } from 'node:path';
import { scratch, serveApp, servePhp } from '../browser/server.mjs';

const ROOT = join(import.meta.dirname, '../..');
const APP_PORT = 8080;
const SITE_PORT = 8081;
const APP = `http://localhost:${APP_PORT}`;
const SITE = `http://localhost:${SITE_PORT}`;
const EMAIL = 'preview@example.com';
const PASSWORD = randomBytes(12).toString('base64url');
// Cloudflare's published test keys: the widget always passes.
const SITE_KEY = '1x00000000000000000000AA';
const SECRET_KEY = '1x0000000000000000000000000000000AA';

/** localhost is both addresses, so both must be free. */
const free = (port, host) => new Promise((resolve) => {
  const probe = createServer().once('error', (e) => resolve(e.code !== 'EADDRINUSE')).listen(port, host, () => probe.close(() => resolve(true)));
});
for (const port of [APP_PORT, SITE_PORT]) {
  if (!(await free(port, '127.0.0.1')) || !(await free(port, '::1'))) {
    console.error(`Port ${port} is in use. Stop what uses it (composer serve?) and run composer preview again.`);
    process.exit(1);
  }
}
const mailpit = await new Promise((resolve) => {
  const socket = connect(1025, '127.0.0.1', () => { socket.end(); resolve(true); }).on('error', () => resolve(false));
});

const base = scratch('osf-preview-');
const site = join(base, 'site');
for (const folder of [`${base}/var/data`, site]) mkdirSync(folder, { recursive: true });
writeFileSync(`${base}/var/install.lock`, '');

// The environment wins over the settings file, so no setting of yours may stay in it.
const env = { ...process.env, XDEBUG_MODE: 'off', PHP_CLI_SERVER_WORKERS: '4' };
const names = execFileSync('php', ['-r', `require '${ROOT}/vendor/autoload.php'; echo json_encode(array_keys(OpenSendForm\\Config::defaults()));`], { env, encoding: 'utf8' });
for (const name of JSON.parse(names)) delete env[name];
env.OSF_BASE_DIR = base;

const settings = {
  APP_ENV: 'dev', APP_SECRET: randomBytes(32).toString('hex'), DB_DSN: `sqlite:${base}/var/data/preview.sqlite`,
  UPDATE_CHECK_ENABLED: '0', RATE_IP_PER_MINUTE: '100', RATE_FORM_PER_HOUR: '1000',
  MAIL_ENABLED: mailpit ? '1' : '0', SMTP_HOST: mailpit ? '127.0.0.1' : '', SMTP_PORT: '1025', SMTP_ENCRYPTION: 'none',
  MAIL_FROM_ADDRESS: 'forms@example.com', MAIL_FROM_NAME: 'openSendForm preview',
};
writeFileSync(`${base}/var/config.php`, `<?php return [\n${Object.entries(settings).map(([k, v]) => `  '${k}' => '${v}',\n`).join('')}];\n`);

const codes = JSON.parse(execFileSync('php', ['-r', `require '${ROOT}/vendor/autoload.php';
  use OpenSendForm\\Auth\\{AdminRepository, PasswordHasher, RecoveryCodes};
  use OpenSendForm\\Embed\\EmbedCode; use OpenSendForm\\Form\\{FormRepository, PrivacySettings};
  use OpenSendForm\\Storage\\{Database, MigrationRunner};
  [, $dsn, $email, $password, $app, $site, $sitekey, $secret] = $argv;
  $db = Database::connect($dsn); (new MigrationRunner($db, '${ROOT}/migrations'))->migrate();
  $hasher = new PasswordHasher();
  (new AdminRepository($db, $hasher, new RecoveryCodes($hasher)))->createAdmin($email, 'Preview', $password);
  $repo = new FormRepository($db); $origins = [$site, str_replace('localhost', '127.0.0.1', $site)];
  $plain = $repo->createForm('Contact', 'owner@example.com', $origins);
  $checked = $repo->createForm('Contact with Turnstile', 'owner@example.com', $origins);
  $repo->setTurnstile($checked['id'], $sitekey, $secret);
  $repo->setPrivacy($checked['id'], PrivacySettings::fromInput('Example Ltd', '/privacy.html', true, ''));
  echo json_encode([EmbedCode::forForm($repo->findById($plain['id']), $app), EmbedCode::forForm($repo->findById($checked['id']), $app)]);`,
  '--', settings.DB_DSN, EMAIL, PASSWORD, APP, SITE, SITE_KEY, SECRET_KEY], { env, encoding: 'utf8' }));

const page = (title, body) => `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width">
<title>${title}</title>
<style>
  body { max-width: 36rem; margin: 2rem auto; padding: 0 1rem; font: 16px/1.5 system-ui, sans-serif; }
  form { margin: 0 0 3rem; }
  label { display: block; margin: 0 0 1rem; }
  input:not([type=checkbox]), textarea { display: block; box-sizing: border-box; width: 100%; font: inherit; padding: .4rem; }
</style>
</head>
<body>
${body}
</body>
</html>
`;
// Runs before the embed code. A failure takes a second, as on a slow network.
const FAULTS = `<style>
  body { padding-bottom: 6rem; }
  #faults { position: fixed; inset: auto 0 0; z-index: 100; padding: .6rem 1rem; background: #222; color: #fff; font-size: 14px; }
  #faults button { font: inherit; margin: .2rem .4rem .2rem 0; }
</style>
<div id="faults">
  <button type="button" data-fault="connect">Fail the next connection (reloads)</button>
  <button type="button" data-fault="send">Fail while sending</button>
  <button type="button" data-fault="">Connection comes back</button>
  <span role="status"></span>
</div>
<script>
(() => {
  const bar = document.getElementById('faults');
  const texts = { connect: 'Now: no connection.', send: 'Now: it connects, but sending fails.', '': 'Now: all works.' };
  let fault = sessionStorage.getItem('fault') || '';
  const show = () => { bar.querySelector('span').textContent = texts[fault]; };
  const wait = () => new Promise((go) => setTimeout(go, 1000));
  const real = window.fetch;
  window.fetch = async (url, options) => {
    if (fault === 'connect' || (fault === 'send' && String(url).endsWith('/submit'))) {
      await wait();
      throw new TypeError('A fault of the preview');
    }
    return real(url, options);
  };
  const append = document.head.append;
  document.head.append = function (node) {
    if (fault === 'connect' && /osf\\.js/.test(node.src)) { wait().then(() => node.onerror()); return; }
    append.call(this, node);
  };
  bar.addEventListener('click', (event) => {
    if (!event.target.dataset || event.target.dataset.fault === undefined) return;
    fault = event.target.dataset.fault;
    sessionStorage.setItem('fault', fault);
    show();
    if (fault === 'connect') location.reload();
    if (!fault) window.dispatchEvent(new Event('online')); // the quiet retry, without the wait
  });
  show();
})();
</script>`;
writeFileSync(`${site}/index.html`, page('Sample website', `${FAULTS}
<h1>Sample website</h1>
<h2>A form without Turnstile</h2>
${codes[0]}
<h2>A form with Turnstile</h2>
${codes[1]}`));
writeFileSync(`${site}/privacy.html`, page('Privacy policy', '<h1>Privacy policy</h1>\n<p>A sample page.</p>'));

await serveApp(APP_PORT, env);
await servePhp(SITE_PORT, ['-t', site], env, '/index.html');

console.log(`
openSendForm    ${APP}/admin
Sample website  ${SITE}
Sign in with    ${EMAIL}
Password        ${PASSWORD}
Email           ${mailpit ? 'goes to Mailpit: http://localhost:8025' : 'is not sent. Start mailpit first to see it.'}

Press Ctrl+C to stop. All data of this preview is then deleted.`);
// Stay until stopped. The servers are detached and do not keep the script alive.
setInterval(() => {}, 1 << 30);
