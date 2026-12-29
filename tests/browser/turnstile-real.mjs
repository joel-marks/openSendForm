/*
 * OpenSendForm — the Turnstile box with the REAL widget (Firefox and Chromium).
 *
 * WHY THIS EXISTS
 * ---------------
 * The other checks use a stub. The size of the empty box, the colours, the border and the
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
 *   OSF=<file> node tests/browser/turnstile-real.mjs    with another osf.js, to compare the fade
 *   ONLY=fade node tests/browser/turnstile-real.mjs     one check, by a part of its name
 *
 * About a minute; not beside other heavy work, or the fade is not seen. EXIT CODE: 0 iff every check passed in both browsers.
 */

import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { join } from 'node:path';
import * as playwright from 'playwright';

const ROOT = join(import.meta.dirname, '../..');
const PASSES = '1x00000000000000000000AA', INTERACTIVE = '3x00000000000000000000FF', INVISIBLE = '1x00000000000000000000BB';
const COLOURS = { light: [248, 248, 248], dark: [49, 49, 49] };
/** The page itself: the empty box has no background since 0.13.0. */
const GROUND = { light: [255, 255, 255], dark: [21, 23, 26] };
const folder = process.argv[2];
if (folder) mkdirSync(folder, { recursive: true });

// Every page has its own address, so that checks can run side by side.
const pages = [];
const server = createServer((request, response) => {
  const { pathname, searchParams } = new URL(request.url, 'http://localhost');
  if (pathname === '/embed/osf.js') return response.setHeader('content-type', 'text/javascript').end(readFileSync(process.env.OSF ?? join(ROOT, 'public/embed/osf.js')));
  if (pathname.endsWith('/token')) return response.setHeader('content-type', 'application/json').end(JSON.stringify({ ok: true, token: 'stub', turnstile: { sitekey: pathname.split('/')[3] } }));
  return response.setHeader('content-type', 'text/html').end(pages[searchParams.get('page')]);
});
await new Promise((ready) => { server.listen(0, '127.0.0.1', ready); });
const SITE = `http://localhost:${server.address().port}`;
const code = execFileSync('php', ['-r', `require '${ROOT}/vendor/autoload.php';
  echo OpenSendForm\\Embed\\EmbedCode::build($argv[1], 'osf_test', false, true);`, '--', SITE], { encoding: 'utf8' });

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
        ok(`${layout}, ${theme}: empty ${empty}`, near(empty, GROUND[theme]));
        await shot('empty');
        await use(page);
        await passed(page);
        await page.waitForTimeout(2000);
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
        await page.waitForTimeout(2000);
        const [filled] = await pixels(reader, await page.screenshot(), inside);
        ok(`visitor ${scheme}, website "${pageScheme}": empty ${empty}, widget ${filled}`, near(empty, GROUND[scheme]) && near(filled, COLOURS[scheme]));
        await context.close();
      }
    }));
  },
  /**
   * Seen as a visitor sees it: how much of the logo is there in each frame. Clearly visible is
   * three or more different steps between 10% and 90%. Nine of ten times is the least (Joel, 0.12.0).
   */
  async 'the fade: clearly visible, no flash, ends visible, and the check still passes'(browser, reader, name) {
    const runs = [];
    for (const key of [...Array(10).fill(PASSES), INTERACTIVE]) {
      const { page, context } = await open(browser, { theme: 'light', key });
      const box = await rect(page, '.osf-cf');
      const clip = { x: box[0] + 270, y: box[1] + 10, width: 20, height: 20 };
      await page.click('[name=email]');
      const shots = [];
      for (let end = Date.now() + 8000, over = 0; Date.now() < end && !over;) {
        shots.push([Date.now(), await page.screenshot({ clip })]);
        if (shots.length % 5 === 0) over = await page.evaluate(() => window.log.some(([what, at]) => what === 'animationend' && performance.now() - at > 250));
      }
      const steps = [];
      for (const [at, shot] of shots) {
        // The orange of the logo: blue 248 when empty, about 31 when there.
        const [[, , blue]] = await pixels(reader, shot, [[10, 10]]);
        steps.push([at - shots[0][0], Math.round((248 - blue) / 2.17)]);
      }
      const seen = steps.map(([, v]) => v), between = [...new Set(seen.filter((v) => v > 10 && v < 90))];
      ok(`it only gets more visible: ${seen}`, seen.every((v, i) => !i || v >= seen[i - 1] - 2));
      ok(`visible at the end: ${seen.at(-1)}`, seen.at(-1) > 93);
      ok('full opacity', await page.locator('.osf-cf > div').evaluate((n) => getComputedStyle(n).opacity) === '1');
      if (key === PASSES) {
        await passed(page);
        runs.push(between.length);
      }
      const log = Object.fromEntries(await page.evaluate(() => window.log));
      console.log(`  ${name}, ${key.slice(-2)}: ${steps.filter(([, v], i) => v !== seen[i - 1]).map(([at, v]) => `${v}%@${at}`).join(' ')} | ${JSON.stringify(log)}`);
      await context.close();
    }
    const clear = runs.filter((n) => n >= 3).length;
    console.log(`  ${name}: clearly visible in ${clear} of ${runs.length}, steps ${runs}`);
    ok(`clearly visible in ${clear} of ${runs.length}`, clear >= 9);
    const { page, context } = await open(browser, { extra: { reducedMotion: 'reduce' } });
    await use(page);
    await passed(page);
    ok('no fade with reduced motion', !(await page.evaluate(() => window.log)).some(([what]) => what.startsWith('animation')));
    await context.close();
  },
  async 'the border: 40 percent of the widget\'s own, and all else as it was'(browser, reader) {
    for (const theme of ['light', 'dark']) {
      const { page, context } = await open(browser, { theme, dark: theme === 'dark' });
      await use(page);
      await passed(page);
      await page.waitForTimeout(2000);
      await page.evaluate(() => document.activeElement.blur());
      const [x, y, w, h] = (await rect(page, '.osf-cf')).map(Math.round);
      // The middle of each side, then just inside.
      const places = [[x + 140, y], [x + 140, y + h - 1], [x, y + 30], [x + w - 1, y + 30], [x + 140, y + 1], [x + 1, y + 30]];
      const soft = await pixels(reader, await page.screenshot(), places);
      await page.addStyleTag({ content: '.osf-in{mask:none!important}' });
      const own = await pixels(reader, await page.screenshot(), places);
      own.forEach((colour, i) => {
        const wanted = i < 4 ? colour.map((v, c) => Math.round(v * 0.4 + GROUND[theme][c] * 0.6)) : colour;
        ok(`${theme}, place ${i}: ${soft[i]}, own ${colour}, wanted ${wanted}`, soft[i].every((v, c) => Math.abs(v - wanted[c]) <= 4));
      });
      ok(`${theme}: there is a border to soften ${own[0]}`, !near(own[0], own[4]));
      await context.close();
    }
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
const wanted = Object.keys(checks).filter((title) => title.includes(process.env.ONLY ?? ''));
const others = wanted.filter((title) => !title.startsWith('the fade'));
if (others.length < wanted.length) await Promise.all(browsers.map((one) => run(...one, wanted.find((title) => title.startsWith('the fade')))));
await Promise.all(browsers.flatMap((one) => others.map((title) => run(...one, title))));
await Promise.all(browsers.map(([browser]) => browser.close()));
server.close();
process.exit(failed ? 1 : 0);
