/**
 * Checks the built site in dist/ (npm run check). Fails when:
 *   - an internal link or anchor has no target, also in text and Markdown files,
 *   - a page, stylesheet or script would load something from another host, or
 *   - a file for AI tools is missing, is a web page, or differs from its source.
 * Ordinary links to other websites are allowed.
 */
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, extname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const SITE = 'https://opensendform.com';

/** Files for AI tools. A source is the one master that the file must be equal to. */
const TEXT_FILES = {
	'osf-integration.md': new URL('../../templates/embed/osf-integration.md', import.meta.url),
	'llms.txt': null,
};

// <link> types that point somewhere without the browser loading anything.
const PASSIVE_RELS = new Set(['canonical', 'alternate', 'author', 'license', 'next', 'prev', 'me', 'sitemap']);

const decode = (text) =>
	text
		.replace(/&#x([0-9a-f]+);/gi, (_, code) => String.fromCodePoint(parseInt(code, 16)))
		.replace(/&#(\d+);/g, (_, code) => String.fromCodePoint(Number(code)))
		.replace(/&quot;/g, '"')
		.replace(/&apos;/g, "'")
		.replace(/&lt;/g, '<')
		.replace(/&gt;/g, '>')
		.replace(/&amp;/g, '&');

function files(dir) {
	return readdirSync(dir, { withFileTypes: true }).flatMap((entry) =>
		entry.isDirectory() ? files(join(dir, entry.name)) : [join(dir, entry.name)]
	);
}

function attributes(source) {
	const found = {};
	for (const [, name, double, single, bare] of source.matchAll(
		/([^\s"'<>/=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'<>`]+)))?/g
	)) {
		found[name.toLowerCase()] ??= decode(double ?? single ?? bare ?? '');
	}
	return found;
}

const srcset = (value) => value.split(/,\s+/).map((part) => part.trim().split(/\s+/)[0]).filter(Boolean);

/** Another host than the site's own? Relative, data: and blob: addresses are not. */
function isThirdParty(url) {
	if (!/^(?:(?:https?|wss?):)?\/\//i.test(url.trim())) return false;
	return new URL(url.trim(), SITE).host !== new URL(SITE).host;
}

const cssUrls = (css) => [
	...[...css.matchAll(/url\(\s*(?:"([^"]*)"|'([^']*)'|([^)\s]*))\s*\)/gi)].map((m) => m[1] ?? m[2] ?? m[3]),
	...[...css.matchAll(/@import\s+["']([^"']+)["']/gi)].map((m) => m[1]),
];

/** Addresses that a script passes straight to something that loads them. */
const scriptUrls = (js) =>
	[
		/\b(?:fetch|import|importScripts|sendBeacon|Worker|SharedWorker|EventSource|WebSocket)\s*\(\s*["'`]([^"'`]+)/g,
		/\.open\s*\(\s*["'`][A-Z]+["'`]\s*,\s*["'`]([^"'`]+)/g,
		/\.(?:src|srcset)\s*=\s*["'`]([^"'`]+)/g,
		/\b(?:from|import)\s*["']([^"']+)["']/g,
	].flatMap((pattern) => [...js.matchAll(pattern)].map((m) => m[1]));

export function checkDist(dist, textFiles = {}) {
	const problems = [];
	if (!existsSync(join(dist, 'index.html'))) {
		return [`${dist} has no index.html. Run "npm run build" first.`];
	}

	const all = files(dist);
	const pages = new Map();
	for (const file of all.filter((name) => extname(name) === '.html')) {
		const html = readFileSync(file, 'utf8').replace(/<!--[\s\S]*?-->/g, '');
		const scripts = [];
		const styles = [];
		// Script and style bodies are not markup; take them out before reading tags.
		const markup = html
			.replace(/(<script\b[^>]*>)([\s\S]*?)<\/script\s*>/gi, (_, open, body) => (scripts.push(body), open))
			.replace(/(<style\b[^>]*>)([\s\S]*?)<\/style\s*>/gi, (_, open, body) => (styles.push(body), open));
		const tags = [...markup.matchAll(/<([a-z][\w-]*)((?:"[^"]*"|'[^']*'|[^"'>])*)>/gi)].map((m) => ({
			name: m[1].toLowerCase(),
			attrs: attributes(m[2]),
		}));
		const ids = new Set(tags.flatMap(({ name, attrs }) => [attrs.id, name === 'a' ? attrs.name : undefined]));
		pages.set(file, { tags, ids, scripts, styles });
	}

	/** The file that a path is served from, as GitHub Pages does it. */
	const target = (pathname) => {
		const path = join(dist, decodeURIComponent(pathname));
		const candidates = [path, join(path, 'index.html'), `${path.replace(/\/$/, '')}.html`];
		return candidates.find((name) => existsSync(name) && statSync(name).isFile());
	};

	for (const [name, source] of Object.entries(textFiles)) {
		const file = join(dist, name);
		if (!existsSync(file) || !statSync(file).isFile()) {
			problems.push(`${name}: missing`);
		} else if (source && !readFileSync(file).equals(readFileSync(source))) {
			problems.push(`${name}: differs from ${fileURLToPath(source)}`);
		}
	}

	// Text and Markdown are served as they are, so their links are full addresses.
	for (const file of all.filter((name) => ['.txt', '.md'].includes(extname(name)))) {
		const text = readFileSync(file, 'utf8');
		const where = relative(dist, file);
		if (/^\s*(?:<!doctype|<html)/i.test(text) || !text.trim()) problems.push(`${where}: is not plain text`);
		for (const [url] of text.matchAll(/https:\/\/opensendform\.com[^\s<>()"'`]*/g)) {
			const to = new URL(url.replace(/[.,;:]+$/, ''));
			const found = target(to.pathname);
			const anchor = decodeURIComponent(to.hash.slice(1));
			if (!found) problems.push(`${where}: broken link: ${url}`);
			else if (anchor && pages.has(found) && !pages.get(found).ids.has(anchor)) problems.push(`${where}: broken anchor: ${url}`);
		}
	}

	for (const [file, page] of pages) {
		const where = relative(dist, file);
		const base = new URL(where.replace(/(^|\/)index\.html$/, '$1'), `${SITE}/`);
		const loads = (what, url) => {
			if (isThirdParty(url)) problems.push(`${where}: ${what} loads from another host: ${url}`);
		};
		const links = (url) => {
			if (/^(?:mailto|tel|data|blob|javascript):/i.test(url)) return;
			let to;
			try {
				to = new URL(url, base);
			} catch {
				problems.push(`${where}: invalid address: ${url}`);
				return;
			}
			if (to.origin !== SITE) return;
			const found = target(to.pathname);
			if (!found) {
				problems.push(`${where}: broken link: ${url}`);
				return;
			}
			const anchor = decodeURIComponent(to.hash.slice(1));
			if (anchor && anchor !== 'top' && pages.has(found) && !pages.get(found).ids.has(anchor)) {
				problems.push(`${where}: broken anchor: ${url}`);
			}
		};

		for (const { name, attrs } of page.tags) {
			if (attrs.style) cssUrls(attrs.style).forEach((url) => loads('a style attribute', url));

			if (name === 'a' || name === 'area') {
				if (attrs.href !== undefined) links(attrs.href);
				continue;
			}
			if (name === 'link') {
				const passive = (attrs.rel ?? '').toLowerCase().split(/\s+/).some((rel) => PASSIVE_RELS.has(rel));
				if (attrs.href !== undefined) {
					if (!passive) loads(`<link rel="${attrs.rel}">`, attrs.href);
					links(attrs.href);
				}
				continue;
			}
			const urls = [attrs.src, attrs.poster, attrs.data, attrs.action, attrs.formaction].filter(Boolean);
			if (name === 'image' || name === 'use') urls.push(...[attrs.href, attrs['xlink:href']].filter(Boolean));
			urls.push(...srcset(attrs.srcset ?? ''), ...srcset(attrs.imagesrcset ?? ''));
			for (const url of urls) {
				loads(`<${name}>`, url);
				links(url);
			}
		}
		page.styles.flatMap(cssUrls).forEach((url) => loads('a <style> block', url));
		page.scripts.flatMap(scriptUrls).forEach((url) => loads('an inline script', url));
	}

	for (const file of all) {
		const find = { '.css': cssUrls, '.svg': cssUrls, '.js': scriptUrls, '.mjs': scriptUrls }[extname(file)];
		for (const url of find ? find(readFileSync(file, 'utf8')) : []) {
			if (isThirdParty(url)) problems.push(`${relative(dist, file)}: loads from another host: ${url}`);
		}
	}

	return [...new Set(problems)];
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
	const dist = resolve(process.argv[2] ?? join(dirname(fileURLToPath(import.meta.url)), '../dist'));
	const problems = checkDist(dist, TEXT_FILES);
	if (problems.length > 0) {
		problems.forEach((problem) => console.error(`FAIL: ${problem}`));
		console.error(`${problems.length} problem(s) in ${dist}`);
		process.exit(1);
	}
	console.log('OK: all internal links and anchors work, nothing loads from another host, and the files for AI tools are right.');
}
