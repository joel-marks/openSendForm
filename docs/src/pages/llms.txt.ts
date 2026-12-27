import type { APIRoute } from 'astro';
import { getCollection } from 'astro:content';

// A list of the documentation for AI tools (https://llmstxt.org), made from the guides themselves.
export const GET: APIRoute = async ({ site }) => {
	const guides = (await getCollection('docs', ({ id }) => id.startsWith('guides/')))
		.sort((a, b) => a.data.title.localeCompare(b.data.title))
		.map(({ id, data }) => `- [${data.title}](${new URL(`/${id}/`, site)}): ${data.description}`);

	return new Response(
		`# openSendForm

> openSendForm is a free, open-source, self-hosted form-to-email service for cPanel shared hosting. Every installation has its own address. opensendform.com is only the documentation.

## Instructions for AI coding tools

- [Add an openSendForm form to a website](${new URL('/osf-integration.md', site)}): Read this before you add or change a form. The embed code itself comes from the user's admin panel.

## Guides

${guides.join('\n')}
`,
		{ headers: { 'Content-Type': 'text/plain; charset=utf-8' } }
	);
};
