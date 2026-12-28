// openSendForm starter: loads osf.js, and helps when it can't.
// WordPress alters ampersands and tags: use none.
(() => {
const api = window.openSendForm = window.openSendForm || {};
if (api.start) return api.start();
const doc = document;
const make = (tag, props) => Object.assign(doc.createElement(tag), props);
const load = (src) => new Promise((resolve, reject) => {
	const done = () => api.attach ? resolve() : reject({});
	if (api.attach) return done();
	setTimeout(done, 8000);
	doc.head.append(make('script', { src, onload: done, onerror: done }));
});
const adopt = (form) => {
	const { osfUrl, osfLoad, osfUi, osfContact, osfLayout } = form.dataset;
	const button = form.querySelector('[type=submit],button:not([type])') || make('button');
	const live = make('div');
	let state, tries = 0, osf, timer, panel, again, back, kept, fault, pending, asked, tried, unsure, line, row, cell;
	const say = (text) => { live.textContent = text; };
	const emit = (type, detail) => form.dispatchEvent(new CustomEvent(type, { detail, bubbles: true }));
	const typed = () => [...form.elements].some((f) => f.type === 'hidden' ? 0 : f.selectedIndex > 0
		|| f.checked !== f.defaultChecked || f.value !== (f.defaultValue ?? f.value));
	// The visible fields as "Label: value" lines.
	const message = () => [...new FormData(form)].flatMap(([name, value]) => {
		const found = form.elements[name], f = found.type ? found : found[0];
		const box = /checkbox|radio/.test(f.type);
		if (/^_osf_/.test(name) || /hidden|password|file/.test(f.type)
			|| !(box || f.offsetHeight) || !value.trim()) return [];
		return (box || !f.labels[0] ? name : f.labels[0].innerText.trim().split(/\s*\n/)[0]) + ': ' + value;
	}).join('\n');
	const copy = async () => {
		const ok = await navigator.clipboard?.writeText(message()).then(() => 1, () => 0);
		panel.lastChild.textContent = ok ? 'Message copied.' : 'Could not copy your message.';
		return ok;
	};
	const mail = async (event) => {
		const link = (body) => `mailto:${osfContact}?subject=Message%20from%20${location.hostname}\x26body=${encodeURIComponent(body)}`;
		const href = event.target.href = link(message().replace(/\r?\n/g, '\r\n'));
		if (1800 >= href.length) return;
		event.preventDefault();
		if (await copy()) location.href = link('Your message is copied. Paste it here.');
	};
	// Moving a pressed button loses the click.
	const released = async () => { while (button.matches('button:active,input:active')) await new Promise((go) => setTimeout(go, 50)); };
	const label = (text) => {
		if (osfUi === 'none') return;
		const content = button.matches('input') ? 'value' : 'innerHTML';
		kept = kept || button[content];
		button[content] = text || kept;
		if (!text) kept = '';
		if (again) again.textContent = text || 'Try again';
	};
	const hide = () => {
		if (!panel) return;
		const focused = panel.contains(doc.activeElement);
		panel.remove();
		panel = again = 0;
		form.style.display = '';
		if (focused) (back || button).focus();
	};
	const fail = (code, sent) => {
		if (sent) unsure = 1;
		if (cell?.matches(':empty')) cell.style.display = 'none';
		const doubt = code === 'maintenance' ? 0 : unsure;
		const empty = tried ? 0 : panel ? !form.offsetHeight : !typed();
		const heading = empty ? 'This form is not available right now'
			: doubt ? 'We could not confirm that your message was sent'
			: tried ? 'Your message has not been sent' : 'This form cannot send right now';
		const { hostname, origin } = location;
		const local = /^(localhost|127\.0\.0\.1|\[::1\])$|\.(localhost|test)$/.test(hostname);
		let text = empty ? 'It could not connect.' : (doubt ? 'It may not have arrived.' : 'The form lost its connection.')
			+ ' Everything you typed is still here.';
		if (empty ? code !== 'maintenance' : 0) text += ' If you use a VPN or privacy tool, that may be why.';
		if (local ? code === 'token_failed' : 0) {
			text += `\n\nThis form is not connected. Add ${origin} to Allowed origins in openSendForm.`;
		}
		const news = code !== fault || pending || asked;
		if (code !== fault) console.warn(`openSendForm: ${code} on ${origin}. Help: https://opensendform.com/guides/${
			local ? 'local-testing' : 'install'}`);
		state = 'failed';
		fault = code;
		pending = asked = 0;
		label();
		if (10 > tries) timer = setTimeout(retry, ([15, 15, 30][tries++] || 60) * 1000);
		if (!news) return;
		say(`${heading}. ${text}`);
		emit('osf:error', { code, message: live.textContent });
		if (osfUi === 'none') return;
		const at = doc.activeElement, focused = panel ? panel.contains(at) : empty ? form.contains(at) : 0;
		if (!panel) back = focused ? at : 0;
		hide();
		line?.remove();
		panel = make('div', { className: 'osf-panel' });
		const add = (tag, text, name, value) => {
			const node = make(tag, { textContent: text });
			if (name) node.setAttribute(name, value);
			panel.append(node);
			return node;
		};
		add('style', `.osf-panel{margin:1em 0;padding:1em;white-space:pre-line;overflow-wrap:anywhere}
.osf-panel,.osf-panel :is(button,a){border:1px solid var(--osf-border,currentColor);border-radius:var(--osf-radius,6px)}
.osf-panel :is(button,a){display:inline-block;margin:0 .5em .5em 0;padding:.5em 1em;font:inherit;color:inherit;background:none}`);
		add('strong', heading);
		add('p', text);
		again = add('button', 'Try again', 'type', 'button');
		if (osfContact) add('a', empty ? 'Email us instead' : 'Send by email', 'href', 'mailto:');
		if (!empty) add('button', 'Copy message', 'type', 'button');
		add('div', '', 'role', 'status');
		panel.onclick = (event) => {
			const { href, type } = event.target;
			if (event.target !== again) return href ? mail(event) : type ? copy() : 0;
			tries = 0;
			if (tried) return button.click();
			asked = 1;
			label('Connecting');
			connect();
		};
		(empty || !button.isConnected ? form : button).after(panel);
		if (empty) form.style.display = 'none';
		if (focused) again.focus();
	};
	const connect = async () => {
		if (state === 'connecting') return;
		state = 'connecting';
		clearTimeout(timer);
		try {
			await load(`${osfUrl}/embed/osf.js${fault ? '?retry=' + Date.now() : ''}`);
			if (row) if (!api.box) {
				// An older osf.js makes its own.
				await released();
				row.firstChild.remove();
				cell.remove();
				row.className = row.style = '';
				row = cell = null;
			}
			osf = osf || api.attach(form, { say, connect, fail });
			await osf.connect();
		} catch (error) {
			if (cell) await released();
			return fail(error.code || 'script_failed');
		}
		state = 'ready';
		const own = !(!fault || asked || pending);
		const news = !own || !tried ? 'This form is working again.' : 'Connected again. ' + (!unsure || fault === 'maintenance'
			? 'Your message has not been sent yet. Press Send to try again.'
			: 'We could not confirm your last message. Press Send to send it again.');
		if (fault) say(news);
		const seen = own ? panel : 0;
		fault = asked = tries = 0;
		hide();
		label();
		if (seen) {
			line = make('p', { className: 'osf-line', textContent: news });
			(button.isConnected ? button : form).after(line);
		}
		emit('osf:ready');
		if (pending) osf.send();
		pending = 0;
	};
	const retry = () => { if (state !== 'failed' || doc.hidden || !form.isConnected) return; connect(); };
	const begin = () => { if (!state) connect(); };
	form.addEventListener('submit', (event) => {
		event.preventDefault();
		tried = 1;
		line?.remove();
		if (state === 'ready') return osf.send();
		pending = 1;
		label('Connecting');
		say('Connecting');
		connect();
	});
	form.addEventListener('osf:success', () => { tried = unsure = 0; });
	['focusin', 'click'].forEach((type) => form.addEventListener(type, begin));
	addEventListener('online', retry);
	doc.addEventListener('visibilitychange', retry);
	form.dataset.osfInit = 1;
	live.setAttribute('role', 'status');
	live.style = 'position:fixed;clip-path:inset(50%)';
	form.after(live);
	form.querySelectorAll('[data-osf-note]').forEach((n) => n.remove());
	button.disabled = false;
	// A row with an empty box for Turnstile. osf.js has the same CSS.
	if (button.isConnected) if (form.matches('[data-osf-turnstile]:not([data-osf-ui=none])')) {
		const { marginBlock } = getComputedStyle(button);
		cell = make('div', { className: 'osf-cf', ariaHidden: 'true' });
		row = make('div', { className: 'osf-row' });
		row.append(make('style', { textContent: `.osf-row{display:flex;flex-flow:row-reverse wrap;justify-content:start;gap:1em;flex:1 100%;width:100%;grid-column:1/-1;container-type:inline-size}
.osf-row>*{flex:0 0 100%;box-sizing:border-box;margin:0!important;align-self:center!important}
.osf-row>:is(button,[type]){flex:1;min-width:clamp(0px,(var(--_osf) - 100%)*999,100%);max-width:max-content;margin-inline-end:auto!important}
.osf-cf{flex:none;width:300px;min-height:65px;margin:0 0 1em;line-height:0;color-scheme:normal;background:#f8f8f8}
@container(max-width:299.9px){.osf-cf{width:150px;min-height:140px}}
@media(prefers-color-scheme:dark){form:not([data-osf-theme=light]) .osf-cf{background:#313131}}
[data-osf-theme=dark] .osf-cf{background:#313131}` }), cell);
		button.before(row);
		row.style.marginBottom = '1em';
		if (osfLayout !== 'none') {
			row.append(button);
			row.style = `margin-block:${marginBlock};--_osf:${Math.max(480, button.offsetWidth + 340)}px`;
		}
	}
	if (form.contains(doc.activeElement)) begin();
	else if (osfLoad !== 'focus') new IntersectionObserver((seen) => { if (seen.pop().isIntersecting) begin(); },
		{ rootMargin: '100% 0px' }).observe(form);
};
api.start = () => doc.querySelectorAll('form[data-osf-embed]:not([data-osf-init])').forEach(adopt);
api.init = api.init || api.start;
doc.addEventListener('astro:page-load', () => api.init());
api.start();
})();
