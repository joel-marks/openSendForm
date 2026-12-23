import type { APIRoute } from 'astro';
import tokens from '../../../public/assets/tokens.css?raw';

// The app has no favicon, so the site draws a paper plane (Lucide "send", ISC). An SVG file cannot read CSS variables from the
// page, so the accent colour is taken from tokens.css when the site is built.
const accent = tokens.match(/--osf-accent:\s*([^;]+);/)?.[1];
if (!accent) {
	throw new Error('--osf-accent not found in tokens.css');
}

export const GET: APIRoute = () =>
	new Response(
		`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="${accent}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z"/><path d="m21.854 2.147-10.94 10.939"/></svg>`,
		{ headers: { 'Content-Type': 'image/svg+xml' } }
	);
