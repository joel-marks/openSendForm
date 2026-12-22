import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { test } from 'node:test';
import { checkDist } from './check-dist.mjs';

function check(site) {
	const dist = mkdtempSync(join(tmpdir(), 'check-dist-'));
	try {
		for (const [name, contents] of Object.entries(site)) {
			mkdirSync(dirname(join(dist, name)), { recursive: true });
			writeFileSync(join(dist, name), contents);
		}
		return checkDist(dist);
	} finally {
		rmSync(dist, { recursive: true });
	}
}

test('accepts working links, own assets and outbound links', () => {
	assert.deepEqual(
		check({
			'index.html': `<link rel="canonical" href="https://opensendform.com/"><link rel="stylesheet" href="/a.css">
				<a href="/guides/x">x</a><a href="guides/x/#part">x</a><a href="#here" id="here">x</a>
				<a href="https://github.com/">out</a><a href="mailto:a@example.com">mail</a>
				<code>&lt;script src="https://cdn.example/x.js"&gt;</code>`,
			'guides/x/index.html': '<h2 id="part">Part</h2><a href="../../">home</a>',
			'a.css': 'a{background:url(data:image/png;base64,AA)}',
		}),
		[]
	);
});

const broken = {
	'a missing page': '<a href="/nope/">x</a>',
	'a missing page by full address': '<a href="https://opensendform.com/nope">x</a>',
	'a missing anchor': '<a href="#nope">x</a>',
	'a missing file': '<img src="/nope.png">',
	'a script': '<script src="https://cdn.example/x.js"></script>',
	'a protocol-relative script': '<script src="//cdn.example/x.js"></script>',
	'a stylesheet': '<link rel="stylesheet" href="https://cdn.example/x.css">',
	'a preconnect': '<link rel="preconnect" href="https://cdn.example">',
	'an image': '<img src="https://cdn.example/x.png">',
	'a srcset': '<img srcset="/index.html 1x, https://cdn.example/x.png 2x">',
	'a frame': '<iframe src="https://cdn.example/"></iframe>',
	'a font': '<style>@font-face{src:url("https://cdn.example/x.woff2")}</style>',
	'a style attribute': '<p style="background:url(https://cdn.example/x.png)">x</p>',
	'an inline fetch': '<script>fetch("https://cdn.example/x")</script>',
};
for (const [what, html] of Object.entries(broken)) {
	test(`refuses ${what}`, () => assert.equal(check({ 'index.html': html }).length, 1));
}

test('refuses other hosts in css and js files', () => {
	const problems = check({
		'index.html': '',
		'a.css': '@import "https://cdn.example/x.css";',
		'a.js': 'import("https://cdn.example/x.js")',
	});
	assert.equal(problems.length, 2);
});

test('refuses a folder without a build', () => assert.equal(check({}).length, 1));
