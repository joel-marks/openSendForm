/*
 * OpenSendForm — the Turnstile box with the REAL widget (Firefox and Chromium).
 *
 * WHY THIS EXISTS
 * ---------------
 * The other checks use a stub. The size and the colours of the empty box, and the
 * fade, are only right if they match what Cloudflare really shows. This measures
 * them, with Cloudflare's official test keys. Run it now and then, and after any
 * change to the box: Cloudflare can change the widget at any time.
 *
 * It is the only check that contacts the internet: challenges.cloudflare.com, from
 * a page on localhost. Nothing of an installation is used; the token is a stub.
 *
 * HOW TO RUN
 * ----------
 *   node tests/browser/turnstile-real.mjs [folder for screenshots]
 *
 * About half a minute; not beside other heavy work, or the fade is not seen. EXIT CODE: 0 iff every check passed in both browsers.
 */

import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { join } from 'node:path';
import * as playwright from 'playwright';

const ROOT = join(import.meta.dirname, '../..');
const PASSES = '1x00000000000000000000AA', INTERACTIVE = '3x00000000000000000000FF', INVISIBLE = '1x00000000000000000000BB';
const COLOURS = { light: [248, 248, 248], dark: [49, 49, 49] };
const folder = process.argv[2];
if (folder) mkdirSync(folder, { recursive: true });

// Every page has its own address, so that checks can run side by side.
const pages = [];
const server = createServer((request, response) => {
  const { pathname, searchParams } = new URL(request.url, 'http://localhost');
  if (pathname === '/embed/osf.js') return response.setHeader('content-type', 'text/javascript').end(readFileSync(join(ROOT, 'public/embed/osf.js')));
  if (pathname.endsWith('/token')) return response.setHeader('content-type', 'application/json').end(JSON.stringify({ ok: true, token: 'stub', turnstile: { sitekey: pathname.split('/')[3] } }));
  return response.setHeader('content-type', 'text/html').end(pages[searchParams.get('page')]);
});
await new Promise((ready) => { server.listen(0, '127.0.0.1', ready); });
const SITE = `http://localhost:${server.address().port}`;
const code = execFileSync('php', ['-r', `require '${ROOT}/vendor/autoload.php';
  echo OpenSendForm\\Embed\\EmbedCode::build($argv[1], 'osf_test', '', false, true);`, '--', SITE], { encoding: 'utf8' });

const ok = (what, value) => { if (!value) throw new Error(what); };
const near = (a, b) => a.every((v, i) => Math.abs(v - b[i]) <= 2);

/** The colours of a screenshot at these places, read in a page of its own. */
async function pixels(reader, shot, places) {
  return reader.evaluate(async ([data, at]) => {
    const image = new Image();
    image.src = `data:image/png;base64,${data}`;
    await image.decode();
    const canvas = Object.assign(document.createElement('canvas'), { width: image.width, height: image.height });
    const context = canvas.getContext('2d');
    context.drawImage(image, 0, 0);
    return at.map(([x, y]) => [...context.getImageData(x, y, 1, 1).data].slice(0, 3));
  }, [shot.toString('base64'), places]);
}

async function open(browser, { theme = '', key = PASSES, width = 700, scheme = 'light', page: pageScheme = '', extra = {}, dark = scheme === 'dark' } = {}) {
  const html = `<!DOCTYPE html><html lang="en" style="${pageScheme && `color-scheme:${pageScheme}`}"><head><title>Contact</title><style>
    body{margin:0;padding:24px;font:16px/1.5 sans-serif;background:${dark ? '#15171a' : '#fff'};color:${dark ? '#eee' : '#222'}}
    label{display:block;margin:0 0 16px}input,textarea{display:block;width:100%;box-sizing:border-box;font:inherit}
    form [type=submit]{padding:10px 24px;font:inherit;border:0;border-radius:6px;background:#2563eb;color:#fff}</style></head>
    <body>${code.replace('osf_test', key).replace('data-osf-turnstile', `data-osf-turnstile ${theme && `data-osf-theme="${theme}"`}`)}</body></html>`;
  const context = await browser.newContext({ viewport: { width, height: 460 }, colorScheme: scheme, ...extra });
  const page = await context.newPage();
  await page.addInitScript(() => {
    window.log = [];
    const note = (what) => window.log.push([what, Math.round(performance.now())]);
    for (const type of ['animationstart', 'animationend']) document.addEventListener(type, (e) => { if (e.animationName === 'osf-in') note(type); });
    document.addEventListener('osf:ready', () => note('ready'));
    const done = setInterval(() => {
      if (document.querySelector('[name=cf-turnstile-response]')?.value) { note('passed'); clearInterval(done); }
    }, 20);
  });
  await page.goto(`${SITE}/?page=${pages.push(html) - 1}`);
  return { page, context };
}
const use = async (page) => { await page.click('[name=email]'); await page.waitForFunction(() => window.log.some(([what]) => what === 'ready')); };
const passed = (page) => page.waitForFunction(() => window.log.some(([what]) => what === 'passed'), null, { timeout: 15000 });
const rect = (page, selector) => page.locator(selector).evaluate((n) => { const r = n.getBoundingClientRect(); return [r.x, r.y, r.width, r.height]; });

const checks = {
  async 'size, colour and place, in each layout and theme'(browser, reader, name) {
    await Promise.all([['wide', 700, [300, 65]], ['narrow', 375, [300, 65]], ['compact', 300, [150, 140]]].map(async ([layout, width, size]) => {
      for (const theme of ['light', 'dark']) {
        const { page, context } = await open(browser, { theme, width, dark: theme === 'dark' });
        const shot = async (state) => folder && page.screenshot({ path: join(folder, `${state}-${theme}-${layout}-${name}.png`) });
        const box = await rect(page, '.osf-cf'), send = await rect(page, 'form [type=submit]');
        ok(`${layout}: size of the empty box ${box}`, box[2] === size[0] && box[3] === size[1]);
        const inside = [[Math.round(box[0]) + 140, Math.round(box[1]) + 8]];
        const [empty] = await pixels(reader, await page.screenshot(), inside);
        ok(`${layout}, ${theme}: empty ${empty}`, near(empty, COLOURS[theme]));
        await shot('empty');
        await use(page);
        await passed(page);
        await page.waitForTimeout(500);
        // The cursor would be in the picture at random.
        await page.evaluate(() => document.activeElement.blur());
        const [filled] = await pixels(reader, await page.screenshot(), inside);
        ok(`${layout}, ${theme}: the widget is ${filled}, the box ${COLOURS[theme]}`, near(filled, COLOURS[theme]));
        ok(`${layout}: the box did not change: ${await rect(page, '.osf-cf')}`, String(await rect(page, '.osf-cf')) === String(box));
        ok(`${layout}: the widget fills the box: ${await rect(page, '.osf-cf > div')}`, String(await rect(page, '.osf-cf > div')) === String(box));
        ok(`${layout}: the button did not move`, String(await rect(page, 'form [type=submit]')) === String(send));
        await shot('filled');
        await context.close();
      }
    }));
  },
  async 'system follows the visitor, whatever color-scheme the website has'(browser, reader) {
    await Promise.all(['light', 'dark'].map(async (scheme) => {
      for (const pageScheme of ['', 'light', 'dark', 'light dark']) {
        const { page, context } = await open(browser, { scheme, page: pageScheme });
        const box = await rect(page, '.osf-cf'), inside = [[Math.round(box[0]) + 140, Math.round(box[1]) + 8]];
        const [empty] = await pixels(reader, await page.screenshot(), inside);
        await use(page);
        await passed(page);
        const [filled] = await pixels(reader, await page.screenshot(), inside);
        ok(`visitor ${scheme}, website "${pageScheme}": empty ${empty}, widget ${filled}`, near(empty, COLOURS[scheme]) && near(filled, COLOURS[scheme]));
        await context.close();
      }
    }));
  },
  async 'the fade: smooth, no flash, ends visible, and the check still passes'(browser, reader, name) {
    for (const key of [PASSES, INTERACTIVE]) {
      const { page, context } = await open(browser, { theme: 'light', key });
      const box = await rect(page, '.osf-cf');
      // The orange of the logo: blue 248 when empty, about 31 when there.
      const logo = [[Math.round(box[0]) + 280, Math.round(box[1]) + 20]];
      await page.click('[name=email]');
      const shots = [];
      for (let end = Date.now() + 2500; Date.now() < end;) shots.push(await page.screenshot());
      const blue = [];
      for (const shot of shots) blue.push((await pixels(reader, shot, logo))[0][2]);
      ok(`it only gets more visible: ${blue}`, blue.every((v, i) => !i || v <= blue[i - 1] + 2));
      ok(`parts of the way were seen: ${blue}`, blue.some((v) => v > 45 && v < 235));
      ok(`visible at the end: ${blue.at(-1)}`, blue.at(-1) < 45);
      const log = Object.fromEntries(await page.evaluate(() => window.log));
      ok(`started and ended: ${JSON.stringify(log)}`, log.animationend - log.animationstart < 600);
      ok('full opacity', await page.locator('.osf-cf > div').evaluate((n) => getComputedStyle(n).opacity) === '1');
      if (key === PASSES) await passed(page);
      console.log(`  ${name}, ${key.slice(-2)}: ${blue.filter((v, i) => v !== blue[i - 1]).join(' ')}`);
      await context.close();
    }
    const { page, context } = await open(browser, { extra: { reducedMotion: 'reduce' } });
    await use(page);
    await passed(page);
    ok('no fade with reduced motion', !(await page.evaluate(() => window.log)).some(([what]) => what.startsWith('animation')));
    await context.close();
  },
  async 'an invisible widget leaves no box'(browser) {
    const { page, context } = await open(browser, { key: INVISIBLE });
    await use(page);
    await passed(page);
    await page.waitForFunction(() => !document.querySelector('.osf-cf,.osf-row'));
    await context.close();
  },
};

let failed = 0;
const run = (browser, reader, name, title) => checks[title](browser, reader, name).then(() => console.log(`ok ${name}: ${title}`), (error) => {
  failed++;
  console.log(`FAILED ${name}: ${title}\n  ${error.message.slice(0, 500)}`);
});
const browsers = await Promise.all(['chromium', 'firefox'].map(async (name) => {
  const browser = await playwright[name].launch();
  return [browser, await browser.newPage(), name];
}));
// The fade alone, as a busy computer drops the frames that it looks for.
const [fade, ...others] = Object.keys(checks).sort((a, b) => b.startsWith('the fade') - a.startsWith('the fade'));
for (const one of browsers) await run(...one, fade);
await Promise.all(browsers.flatMap((one) => others.map((title) => run(...one, title))));
await Promise.all(browsers.map(([browser]) => browser.close()));
server.close();
process.exit(failed ? 1 : 0);
