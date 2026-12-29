// openSendForm starter: loads osf.js, and helps when it can't.
// WordPress alters ampersands and tags: use none.
(() => {
const api = window.openSendForm = window.openSendForm || {};
if (api.start) return api.start();
const doc = document, style = getComputedStyle;
const make = (tag, textContent, props) => Object.assign(doc.createElement(tag), { textContent }, props);
const load = (src) => new Promise((resolve, reject) => {
	const done = () => api.attach ? resolve() : reject({});
	if (api.attach) return done();
	setTimeout(done, 8000);
	doc.head.append(make('script', '', { src, onload: done, onerror: done }));
});
const adopt = (form) => {
const { osfUrl, osfLoad, osfUi, osfLayout } = form.dataset, bare = osfUi === 'none', css = form.style;
const button = form.querySelector('[type=submit],button:not([type])') || make('button'), live = make('div'),
	local = /^(localhost|127\.0\.0\.1|\[::1\])$|\.(localhost|test)$/.test(location.hostname);
const field = (node) => node.matches('input,textarea,select') ? node !== button : 0;
let state, tries = 0, osf, timer, panel, again, last, kept, fault, pending, asked, tried, unsure, line, row, cell, note, due, told, used, idle, pad;
const say = (text) => { live.textContent = text; };
const emit = (type, detail) => form.dispatchEvent(new CustomEvent(type, { detail, bubbles: true }));
const on = (types, run, node = form) => types.split(' ').forEach((type) => node.addEventListener(type, run));
const inside = () => form.contains(doc.activeElement);
const typed = () => [...form.elements].some((f) => f.selectedIndex > 0
	|| f.checked !== f.defaultChecked || f.value !== (f.defaultValue ?? f.value));
const released = async () => { while (doc.querySelector(':is(form,button,input):active')) await new Promise((go) => setTimeout(go, 50)); };
const label = (text) => {
	if (bare) return;
	const content = button.matches('input') ? 'value' : 'innerHTML';
	kept ||= button[content];
	button[content] = text || kept;
	if (!text) kept = '';
	if (again) again.textContent = text || 'Try again';
};
const fade = (node) => {
	node.inert = true;
	node.animate({ opacity: 0 }, matchMedia('(prefers-reduced-motion)').matches ? 0 : 200).onfinish = () => node.remove();
};
const cover = (inert) => [...form.children].forEach((node) => { if (node !== panel) node.inert = inert; });
const hide = (preventScroll) => {
	if (!panel) return;
	const old = panel, focused = inside();
	panel = again = 0;
	cover(0);
	css.paddingBottom = pad;
	if (focused) (pending ? button : last || [...form.elements].find((f) => field(f) ? f.offsetHeight : 0) || button).focus({ preventScroll });
	fade(old);
};
const explain = () => {
	const down = fault === 'maintenance', doubt = down ? 0 : unsure, empty = tried ? 0 : !typed();
	return [empty ? 'This form is not available right now'
		: doubt ? 'We could not confirm that your message was sent'
		: tried ? 'Your message has not been sent' : 'This form cannot send right now',
	(empty ? 'It could not connect.' + (down ? '' : ' If you use a VPN or privacy tool, that may be why.')
		: (doubt ? 'It may not have arrived.' : 'The form lost its connection.') + ' Everything you typed is still here.')
		+ (local ? fault === 'token_failed' ? `\n\nThis form is not connected. Add ${origin} to Website addresses in openSendForm.` : '' : '')];
};
const ground = (at, color) => {
	const { backgroundColor: fill, backgroundImage: image } = style(at);
	return image !== 'none' ? color.split(',')[1] > 127 ? '#222' : '#fff'
		: /^rgba|^tr|\//.test(fill) ? (at = at.parentElement) ? ground(at, color) : 'Canvas' : fill;
};
const press = () => {
	tries = 0;
	if (tried) {
		if (!form.checkValidity()) back();
		return button.click();
	}
	asked = 1;
	again.textContent = 'Connecting';
	connect();
};
const grow = () => {
	if (!panel) return;
	css.paddingBottom = pad;
	const more = panel.firstChild.offsetHeight - panel.offsetHeight;
	if (more > 0) css.paddingBottom = `calc(${style(form).paddingBottom} + ${more}px)`;
};
const show = () => {
	const words = explain(), all = words.join('. '), focused = inside();
	due = 0;
	told = 1;
	line?.remove();
	if (!panel) {
		const look = style(form);
		pad = css.paddingBottom;
		panel = make('div', '', { className: 'osf-over', tabIndex: -1, role: 'group', onkeydown: ({ key }) => { if (key === 'Escape') back(); } });
		panel.style = `--_b:${ground(form, look.color)};inset:-${look.borderWidth.replaceAll(' ', ' -')}`;
		form.lastElementChild.before(panel);
		new ResizeObserver(grow).observe(form);
	}
	const key = (text, onclick) => make('button', text, { type: 'button', onclick });
	panel.textContent = '';
	panel.appendChild(make('div')).append(make('strong', words[0]), make('p', words[1]), again = key('Try again', press), key('Back to form', back));
	panel.ariaLabel = all;
	grow();
	say(focused ? '' : all);
	if (focused) panel.focus({ preventScroll: 1 });
	cover(1);
};
const offer = async () => {
	clearTimeout(idle);
	if (!due) return;
	const left = inside() ? used + 2000 - Date.now() : 0;
	if (left > 0) return idle = setTimeout(offer, left);
	await released();
	if (due) show();
};
const back = () => {
	pending = asked = 0;
	label();
	hide();
};
const fail = (code, sent) => {
	if (sent) unsure = 1;
	if (cell) if (!cell.querySelector('.osf-in')) {
		cell.style.display = '';
		if (code !== 'turnstile_failed_to_load') cell.append(note);
	}
	const mine = pending || asked, fresh = code !== fault;
	if (fresh) console.warn(`openSendForm: ${code} on ${origin}. Help: https://opensendform.com/guides/${local ? 'local-testing' : 'install'}`);
	state = 'failed';
	fault = code;
	pending = asked = 0;
	label();
	if (10 > tries) timer = setTimeout(retry, [15e3, 15e3, 3e4][tries++] || 6e4);
	if (!fresh) if (!mine) return;
	const message = explain().join('. ');
	emit('osf:error', { code, message });
	if (bare) return say(message);
	if (told) if (!panel) if (!mine) return;
	due = 1;
	offer();
};
const connect = async () => {
	if (state === 'connecting') return;
	state = 'connecting';
	clearTimeout(timer);
	try {
		await load(`${osfUrl}/embed/osf.js${fault ? '?retry=' + Date.now() : ''}`);
		if (cell) if (!api.box) {
			await released();
			cell.remove();
			row.className = row.style = '';
			cell = 0;
		}
		osf ||= api.attach(form, { say, connect, fail });
		await osf.connect();
	} catch ({ code }) {
		return fail(code || 'script_failed');
	}
	state = 'ready';
	const own = !(!fault || asked || pending);
	const news = !own || !tried ? 'This form is working again.' : 'Connected again. ' + (!unsure || fault === 'maintenance'
		? 'Your message has not been sent yet. Press Send to try again.'
		: 'We could not confirm your last message. Press Send to send it again.');
	if (fault) if (told || tried || bare) say(news);
	fault = asked = tries = due = told = 0;
	hide(own);
	label();
	const box = cell?.querySelector('.osf-in');
	if (box) new ResizeObserver(() => { if (box.offsetHeight) fade(note); }).observe(box);
	if (own) if (tried) if (!bare) {
		line = make('p', news, { className: 'osf-line' });
		(button.isConnected ? button : form).after(line);
	}
	emit('osf:ready');
	if (pending) osf.send();
	pending = 0;
};
const retry = () => { if (state === 'failed') if (!doc.hidden) if (form.isConnected) connect(); };
const begin = (e) => { if (!state) if (!e?.target.closest('a')) connect(); };
on('submit', (e) => {
	e.preventDefault();
	tried = 1;
	used = due = 0;
	line?.remove();
	if (state === 'ready') return osf.send();
	pending = 1;
	label('Connecting');
	say('Connecting');
	connect();
});
on('osf:success', () => { tried = unsure = 0; });
on('focusin click', begin);
on('keydown input focusin', ({ target, type }) => {
	if (panel || !field(target)) return;
	last = target;
	if (!due || type !== 'focusin') used = Date.now();
});
on('focusout', () => {
	used = 0;
	setTimeout(offer);
});
on('online', retry, window);
on('visibilitychange', retry, doc);
form.dataset.osfInit = 1;
live.setAttribute('role', 'status');
live.style = 'position:fixed;clip-path:inset(50%)';
if (!bare) form.after(make('style', `.osf-bar{display:flex;flex-wrap:wrap;gap:1em;flex:1 100%;width:100%;grid-column:1/-1;container-type:inline-size}
.osf-bar>*{flex:0 0 100%;box-sizing:border-box;margin:0!important;align-self:flex-end!important}
.osf-bar>:is(button,[type]){flex:0 1 auto;margin-inline-start:auto!important}
.osf-bar>.osf-cf~:is(button,[type]){flex:1;min-width:clamp(0px,(var(--_osf) - 100%)*999,100%);max-width:max-content}
.osf-cf{flex:none;width:300px;min-height:65px;margin:0 0 1em;line-height:0;color-scheme:normal;border-radius:0!important}
@container(max-width:299.9px){.osf-cf{width:150px;min-height:140px}}
.osf-cf .osf-in{animation-duration:1.2s}
.osf-wait{display:none}
.osf-cf>.osf-wait{position:absolute;inset:0;display:flex;align-items:center;gap:.6em;padding:0 .8em;font-size:13px;line-height:1.3;border:1px dashed color-mix(in srgb,currentColor 30%,transparent)}
.osf-wait>*{opacity:.6}
.osf-wait>svg{width:20px;fill:none;stroke:currentColor;stroke-width:2}
:where([data-osf-embed]){position:relative}
.osf-over{position:absolute;z-index:9;display:grid;place-items:center;max-width:none;margin:0!important;border-radius:inherit;outline:0;backdrop-filter:blur(2px);background:color-mix(in srgb,var(--_b) 60%,transparent)}
.osf-over>div{position:sticky;top:1em;bottom:1em;max-width:25em;padding:1em 1em .5em;background:var(--_b);white-space:pre-line;overflow-wrap:anywhere}
.osf-over>div,.osf-over button{border:1px solid var(--osf-border,currentColor);border-radius:var(--osf-radius,6px)}
.osf-over p{margin:.5em 0 1em}
.osf-over button{width:auto;margin:0 .5em .5em 0;padding:.5em 1em;font:inherit;color:inherit;background:none}`));
form.after(live);
form.querySelector('[data-osf-note]')?.remove();
button.disabled = false;
const free = osfLayout !== 'none', check = 'osfTurnstile' in form.dataset;
if (button.isConnected) if (!bare) if (free || check) {
	const { marginBlock } = style(button);
	row = make('div', '', { className: 'osf-bar' });
	if (check) {
		const [icon, path] = ['svg', 'path'].map((tag) => doc.createElementNS('http://www.w3.org/2000/svg', tag));
		icon.setAttribute('viewBox', '0 0 24 24');
		path.setAttribute('d', 'M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1zM9 12l2 2 4-4');
		icon.append(path);
		note = make('div', '', { className: 'osf-wait', ariaHidden: 'true' });
		note.append(icon, make('span', 'Security check starts when you use the form'));
		row.append(cell = make('div', '', { className: 'osf-cf', ariaHidden: 'true' }));
		cell.style = 'background:none;position:relative';
		cell.append(note);
	}
	button.before(row);
	if (free) row.append(button);
	row.style = free ? `margin-block:${marginBlock};--_osf:${Math.max(480, button.offsetWidth + 340)}px` : 'margin-bottom:1em';
}
if (inside()) begin();
else if (osfLoad !== 'focus') new IntersectionObserver((seen) => { if (seen.pop().isIntersecting) begin(); },
	{ rootMargin: '100% 0px' }).observe(form);
};
api.start = () => doc.querySelectorAll('form[data-osf-embed]:not([data-osf-init])').forEach(adopt);
api.init = api.init || api.start;
doc.addEventListener('astro:page-load', () => api.init());
api.start();
})();
