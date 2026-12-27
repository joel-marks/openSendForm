import type { APIRoute } from 'astro';
// The app's own file, which the admin panel copies too. Never make a second copy.
import instructions from '../../../templates/embed/osf-integration.md?raw';

export const GET: APIRoute = () =>
	new Response(instructions, { headers: { 'Content-Type': 'text/markdown; charset=utf-8' } });
