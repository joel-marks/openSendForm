import { fileURLToPath } from 'node:url';
import starlight from '@astrojs/starlight';
import { defineConfig } from 'astro/config';

export default defineConfig({
	site: 'https://opensendform.com',
	output: 'static',
	build: { format: 'directory' },
	integrations: [
		starlight({
			title: 'openSendForm',
			description: 'A free, open-source form-to-email service for cPanel shared hosting.',
			locales: { root: { label: 'English', lang: 'en-GB' } },
			favicon: '/favicon.svg',
			social: [
				{ icon: 'github', label: 'GitHub', href: 'https://github.com/joel-marks/openSendForm' },
			],
			editLink: { baseUrl: 'https://github.com/joel-marks/openSendForm/edit/main/docs/' },
			// The landing page's hero gets the illustration.
			components: { Hero: './src/components/Hero.astro' },
			// tokens.css is the app's own file: the one place colours are defined.
			customCss: ['../public/assets/tokens.css', './src/styles/bridge.css'],
			expressiveCode: {
				themes: ['github-dark', 'github-light'],
				styleOverrides: { borderRadius: 'var(--osf-radius)' },
			},
			// Only pages that exist.
			sidebar: [
				{
					label: 'Guides',
					items: [
						{ label: 'Overview', slug: 'guides' },
						'guides/install',
						'guides/embed',
						'guides/build-with-ai',
						'guides/turnstile',
						'guides/data-protection',
						'guides/local-testing',
						'guides/reinstall',
					],
				},
			],
		}),
	],
	vite: {
		server: {
			fs: {
				// The dev server may read this folder, the app's stylesheets and its embed
				// templates, and nothing else in the repository (var/ holds settings and data).
				allow: [
					fileURLToPath(new URL('.', import.meta.url)),
					fileURLToPath(new URL('../public/assets', import.meta.url)),
					fileURLToPath(new URL('../templates/embed', import.meta.url)),
				],
			},
		},
	},
});
