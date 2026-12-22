import type { APIRoute } from 'astro';
import tokens from '../../../public/assets/tokens.css?raw';

// The app has no favicon, so the site draws an envelope (Lucide "mail", ISC, the
// same icon the admin panel uses). An SVG file cannot read CSS variables from the
// page, so the accent colour is taken from tokens.css when the site is built.
const accent = tokens.match(/--osf-accent:\s*([^;]+);/)?.[1];
if (!accent) {
	throw new Error('--osf-accent not found in tokens.css');
}

export const GET: APIRoute = () =>
	new Response(
		`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="${accent}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>`,
		{ headers: { 'Content-Type': 'image/svg+xml' } }
	);
