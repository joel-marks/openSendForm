/*
 * OpenSendForm — admin progressive enhancements.
 *
 * Every feature here is optional: each screen is fully usable with JavaScript
 * disabled (plain inputs, normal form posts, selectable text). This file only
 * upgrades the experience when it runs. No inline handlers, no inline styles,
 * and no network calls but one (data-copied-form, to this installation) — served
 * self-hosted so the admin Content-Security-Policy passes untouched.
 *
 * Enhancements, each guarded by the presence of its target:
 *   [data-copy]                  — copy the given text to the clipboard.
 *   [data-copied-form]           — after a copy, send the form with that id, so that
 *                                  the server remembers which embed code was copied first, or
 *                                  say what to do next if the page has [data-form-bar] with
 *                                  new code. On a <code>: when all of it is copied by hand.
 *   [data-code-box]              — show only the first lines of long code, with
 *                                  [data-code-toggle] to show the rest.
 *   [data-nojs-field]            — sending without JavaScript is off while Turnstile is on.
 *   [data-shown-with]            — show fields only while the box with that id is ticked.
 *   [data-website]               — the first website address, before the privacy policy.
 *   [data-form-bar]              — the bar on a form's page: unsaved changes of
 *                                  [data-form-settings], new code for the website, Saved.
 *   [data-confirm-password]      — show the password field once one of the named
 *                                  settings is edited.
 *   [data-totp-code]             — replace a plain 6-digit input with six boxes.
 *   [data-totp-recovery-toggle]  — also add a link that swaps the boxes for
 *                                  the plain input, for a recovery code.
 *   [data-submit-once]           — ignore a second submit while the first is sent.
 *   [data-qr]                    — render an otpauth URI as an SVG QR (needs qrcode.js).
 *   [data-recovery-codes]        — copy-all / download-as-txt / "saved" gate.
 *   [data-theme-toggle]          — cycle the colour theme (dark/light/auto).
 *   [data-password-toggle]       — show/hide a password field (id in the value).
 *   [data-encryption-select]     — auto-fill [data-smtp-port] with the chosen
 *                                  transport's default port.
 *   [data-smtp-host]             — suggest a From address for [data-from-address]
 *                                  from the host's domain (never overwrites input).
 */
(function () {
    'use strict';

    // --- Colour theme toggle ------------------------------------------
    // theme-init.js (blocking, first in <head>) applies the stored theme
    // before paint. Here we only wire the toggle: it cycles the CHOICE
    // dark -> light -> auto, persists it, and re-applies both attributes.
    // The visible icon (sun/moon/monitor) is driven by data-theme-mode in CSS.
    var THEME_KEY = 'osf-theme';
    var THEME_ORDER = ['dark', 'light', 'auto'];

    function readMode() {
        try {
            var value = window.localStorage.getItem(THEME_KEY);
        } catch (e) {
            value = null;
        }
        return THEME_ORDER.indexOf(value) === -1 ? 'dark' : value;
    }

    function resolveScheme(mode) {
        if (mode === 'auto') {
            return (window.matchMedia &&
                window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
        }
        return mode;
    }

    function applyMode(mode) {
        var root = document.documentElement;
        root.setAttribute('data-theme', resolveScheme(mode));
        root.setAttribute('data-theme-mode', mode);
        try {
            window.localStorage.setItem(THEME_KEY, mode);
        } catch (e) {
            /* Private mode / storage disabled — session-only, no persistence. */
        }
        labelToggles(mode);
    }

    function labelToggles(mode) {
        var next = THEME_ORDER[(THEME_ORDER.indexOf(mode) + 1) % THEME_ORDER.length];
        var label = 'Theme: ' + mode + '. Switch to ' + next + '.';
        var buttons = document.querySelectorAll('[data-theme-toggle]');
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].setAttribute('aria-label', label);
            buttons[i].setAttribute('title', label);
        }
    }

    function initThemeToggle() {
        var buttons = document.querySelectorAll('[data-theme-toggle]');
        if (buttons.length === 0) {
            return;
        }
        labelToggles(readMode());
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].addEventListener('click', function () {
                var mode = readMode();
                applyMode(THEME_ORDER[(THEME_ORDER.indexOf(mode) + 1) % THEME_ORDER.length]);
            });
        }
    }

    // --- Clipboard copy ------------------------------------------------
    var announcer = null;

    function announce(text) {
        if (announcer) {
            announcer.textContent = text;
        }
    }

    function writeClipboard(text, button, onCopied) {
        var done = function (ok) {
            if (ok && onCopied) {
                onCopied();
            }
            if (!button) {
                return;
            }
            // The label with its icon, also when the button is pressed twice.
            var label = button.osfLabel = button.osfLabel || Array.prototype.slice.call(button.childNodes);
            window.clearTimeout(button.osfTimer);
            var code = ok ? null : document.querySelector('[data-code-box] code');
            if (code && button.closest('[data-code-box]')) {
                window.getSelection().selectAllChildren(code);
            }
            button.textContent = ok ? 'Copied' : 'Press Ctrl+C';
            announce(button.textContent);
            button.osfTimer = window.setTimeout(function () {
                button.textContent = '';
                label.forEach(function (node) {
                    button.appendChild(node);
                });
                announce('');
            }, 1500);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () {
                done(true);
            }, function () {
                done(false);
            });
            return;
        }

        // Fallback, also for an installation without HTTPS: a temporary textarea +
        // execCommand. It stands beside the button so that the page does not scroll.
        try {
            var focused = document.activeElement;
            var area = document.createElement('textarea');
            area.className = 'osf-visually-hidden';
            area.value = text;
            (button ? button.parentNode : document.body).appendChild(area);
            area.select();
            var ok = document.execCommand('copy');
            area.parentNode.removeChild(area);
            if (focused && focused.focus) {
                focused.focus({ preventScroll: true });
            }
            done(ok);
        } catch (e) {
            done(false);
        }
    }

    function initCopyButtons() {
        var buttons = document.querySelectorAll('[data-copy]');
        if (buttons.length === 0) {
            return;
        }
        announcer = document.createElement('div');
        announcer.className = 'osf-visually-hidden';
        announcer.setAttribute('role', 'status');
        document.body.appendChild(announcer);
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].hidden = false;
            buttons[i].addEventListener('click', function (event) {
                event.preventDefault();
                var button = this;
                writeClipboard(button.getAttribute('data-copy'), button, function () {
                    rememberCopied(button);
                });
            });
        }
    }

    // --- Embed code: remember what was copied -------------------------
    // Sends one of the page's own forms. While the bar asks for new code, a copy
    // records nothing: Mark as done does, for the code that was copied last.
    function rememberCopied(copied) {
        var fingerprint = copied.getAttribute('data-fingerprint');
        var form = document.getElementById(copied.getAttribute('data-copied-form') || '');
        if (!form || !fingerprint) {
            return;
        }
        var done = document.getElementById('embed-done');
        if (done) {
            done.elements.fingerprint.value = fingerprint;
            document.querySelector('[data-bar-text]').textContent =
                'Copied. Update your website, then press Mark as done.';
            return;
        }
        if (!window.fetch) {
            return;
        }
        form.elements.fingerprint.value = fingerprint;
        fetch(form.action, {
            method: 'POST',
            headers: { 'Accept': 'application/json' },
            body: new URLSearchParams(new FormData(form))
        }).then(function (response) {
            if (response.status === 204) {
                document.dispatchEvent(new CustomEvent('osf:recorded'));
                embedStatus('This page will tell you when your website needs new code.');
            } else if (response.status === 409) {
                embedStatus('The code has changed since you opened this page. Reload the page and copy it again.');
            }
        }, function () {
            /* Not recorded: the next copy is. */
        });
    }

    function embedStatus(text) {
        document.querySelector('[data-embed-status]').textContent = text;
    }

    // Copied by hand: only if the selection holds all of the code.
    function initCopyByHand() {
        var code = document.querySelector('code[data-copied-form]');
        if (!code) {
            return;
        }
        document.addEventListener('copy', function (event) {
            // The text of a field, or the textarea of the fallback above.
            if (event.target.closest && event.target.closest('input, textarea')) {
                return;
            }
            var all = document.createRange();
            // The colours put the code in many pieces. Blank space at the end does not count.
            var pieces = document.createTreeWalker(code, NodeFilter.SHOW_TEXT);
            var first = pieces.nextNode();
            var last = first;
            while (pieces.nextNode()) {
                last = pieces.currentNode.data.trim() !== '' ? pieces.currentNode : last;
            }
            all.setStart(first, 0);
            all.setEnd(last, last.data.replace(/\s+$/, '').length);
            var selection = window.getSelection();
            for (var i = 0; i < selection.rangeCount; i++) {
                var range = selection.getRangeAt(i);
                if (range.compareBoundaryPoints(Range.START_TO_START, all) <= 0 &&
                    range.compareBoundaryPoints(Range.END_TO_END, all) >= 0) {
                    rememberCopied(code);
                    return;
                }
            }
        });
    }

    // --- Long code: the first lines, and a button for the rest --------
    function initCodeBox() {
        var box = document.querySelector('[data-code-box]');
        var toggle = document.querySelector('[data-code-toggle]');
        if (!box || !toggle) {
            return;
        }
        var pre = box.querySelector('pre');

        function show(all) {
            box.classList.toggle('osf-code--short', !all);
            // Half hidden code is no stop for the Tab key.
            pre.tabIndex = all ? 0 : -1;
            pre.scrollTop = 0;
            toggle.setAttribute('aria-expanded', all ? 'true' : 'false');
            toggle.textContent = all ? 'Show less' : 'Show all code';
        }

        toggle.addEventListener('click', function () {
            var all = toggle.getAttribute('aria-expanded') !== 'true';
            show(all);
            if (!all) {
                toggle.scrollIntoView({ block: 'nearest' });
            }
        });
        toggle.hidden = false;
        show(false);
    }

    // --- Fields that matter only while a box is ticked ----------------
    function initShownWith() {
        var parts = document.querySelectorAll('[data-shown-with]');
        Array.prototype.forEach.call(parts, function (part) {
            var box = document.getElementById(part.getAttribute('data-shown-with'));
            function update() {
                part.hidden = !box.checked;
            }
            box.addEventListener('change', update);
            // Going back to a page may tick the box again without an event.
            window.addEventListener('pageshow', update);
            update();
        });
    }

    // The same rule as FormRepository::withScheme(): http for this computer, https for the rest.
    function withScheme(address) {
        if (address.indexOf('://') !== -1 || address.indexOf('//') === 0) {
            return address;
        }
        var local = /^(?:localhost|127\.0\.0\.1|\[::1\]|[^\/?#@:\s]+\.localhost)(?=[:\/?#]|$)/i;
        return (local.test(address) ? 'http://' : 'https://') + address;
    }

    // --- The first website address, in front of the privacy policy -----
    function initWebsitePrefix() {
        var prefix = document.querySelector('[data-website]');
        if (!prefix) {
            return;
        }
        var policy = document.getElementById('privacy_url');
        var origins = document.getElementById('origins');
        function update() {
            var first = origins.value.trim().split(/\s*\n/)[0];
            prefix.textContent = first === '' ? '' : withScheme(first);
            prefix.hidden = first === '' || policy.value.indexOf('://') !== -1;
        }
        policy.form.addEventListener('input', update);
        window.addEventListener('pageshow', update);
        update();
    }

    // --- Sending without JavaScript is off while Turnstile is on ------
    function initNojsField() {
        var field = document.querySelector('[data-nojs-field]');
        if (!field) {
            return;
        }
        var box = document.getElementById('allow_nojs');
        var kept = document.getElementById('allow_nojs_kept');
        var turnstile = document.getElementById('turnstile_on');

        function update() {
            var off = turnstile.checked;
            box.disabled = off;
            // A greyed out box is not sent, so this sends its value instead.
            kept.disabled = !(off && box.checked);
            field.classList.toggle('osf-field--off', off);
            field.querySelector('[data-nojs-help]').hidden = off;
            field.querySelector('[data-nojs-off]').hidden = !off;
        }

        box.form.addEventListener('input', update);
        box.form.addEventListener('change', update);
        update();
    }

    // --- The bar on a form's page -------------------------------------
    // One thing at a time: unsaved changes, or what the server put in the bar.
    // Setting everything back to the saved values ends the unsaved state.
    function initFormBar() {
        var bar = document.querySelector('[data-form-bar]');
        var form = document.querySelector('form[data-form-settings]');
        if (!bar || !form) {
            return;
        }
        var root = document.documentElement;
        var saved = JSON.parse(form.getAttribute('data-form-settings'));
        var unsavedRow = bar.querySelector('[data-bar-unsaved]');
        var savedRow = bar.querySelector('[data-bar-saved]');
        var codeLine = bar.querySelector('[data-bar-code]');
        var changes = document.getElementById('bar-changes');
        var toggle = bar.querySelector('[data-bar-toggle]');
        var tone = bar.getAttribute('data-saved-tone');
        // Saved goes by itself; new code for the website stays.
        var goes = savedRow.hasAttribute('data-bar-goes');
        var gone = goes && savedRow.textContent.trim() === '';
        var open = !!toggle && toggle.getAttribute('aria-expanded') === 'true';
        var dirty = false;
        var leaving = false;

        function field(name) {
            // The days are radio buttons, without a field that has their name as its id.
            return document.getElementById(name) || form.elements[name];
        }

        // As the server cleans it: spaces do not count, and lines end in \n.
        function clean(text) {
            return text.trim().replace(/[ \t]*\r?\n\s*/g, '\n');
        }

        function isDirty() {
            return Object.keys(saved.fields).some(function (name) {
                var value = saved.fields[name];
                var now = field(name);
                return typeof value === 'boolean' ? now.checked !== value : clean(now.value) !== clean(value);
            });
        }

        // The privacy policy as it will be saved, near enough to compare.
        function policy() {
            var value = field('privacy_url').value.trim();
            if (value === '' || value === saved.fields.privacy_url) {
                return value;
            }
            clean(field('origins').value).split('\n').forEach(function (origin) {
                origin = withScheme(origin);
                if (value.toLowerCase().indexOf(origin.toLowerCase() + '/') === 0) {
                    value = value.slice(origin.length);
                }
            });
            return /^\/|:/.test(value) ? value : '/' + value;
        }

        // The same rule as EmbedCode::settings(), in the same order.
        function changesCode() {
            var turnstile = field('turnstile_on').checked;
            var owner = field('website_owner').value.trim().replace(/\s+/g, ' ');
            var consent = field('consent_label').value.trim().replace(/\s+/g, ' ');
            var now = JSON.stringify([
                field('allow_nojs').checked && !turnstile,
                turnstile,
                owner,
                policy(),
                !field('consent').checked ? '' : consent || saved.consentText.split('%owner%').join(owner || 'you')
            ]);
            // Without a copy there is no code on a website yet.
            return saved.website.length > 0 && now !== JSON.stringify(saved.code) &&
                now !== JSON.stringify(saved.website);
        }

        // Shows or hides, and keeps what the visitor is looking at in its place.
        function change(keepPlace, apply) {
            var title = document.querySelector('.osf-title-row');
            var before = title.getBoundingClientRect().top;
            apply();
            var moved = title.getBoundingClientRect().top - before;
            if (keepPlace && moved !== 0) {
                window.scrollBy(0, moved);
            }
            measure();
        }

        function measure() {
            root.style.setProperty('--osf-bar-height', bar.offsetHeight + 'px');
        }

        function show() {
            unsavedRow.hidden = !dirty;
            savedRow.hidden = dirty || gone;
            bar.hidden = !dirty && gone;
            bar.setAttribute('data-tone', dirty ? 'info' : tone);
            if (changes) {
                changes.hidden = dirty || !open;
            }
        }

        function update() {
            var was = dirty;
            dirty = isDirty();
            var code = dirty && changesCode();
            if (dirty === was && codeLine.hidden === !code) {
                return;
            }
            // Saved is not worth coming back to.
            gone = gone || (goes && dirty);
            change(true, function () {
                codeLine.hidden = !code;
                show();
            });
            if (dirty) {
                announce('Unsaved changes.' + (code ? ' ' + codeLine.textContent : ''));
            }
        }

        // The bar replaces the buttons at the bottom.
        form.querySelector('[data-form-actions]').hidden = true;
        // This file keeps the place itself, also in browsers that cannot.
        root.style.overflowAnchor = 'none';

        if (toggle) {
            toggle.addEventListener('click', function (event) {
                event.preventDefault();
                open = !open;
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                change(bar.getBoundingClientRect().top < 0, show);
            });
        }
        form.addEventListener('input', update);
        form.addEventListener('change', update);
        form.addEventListener('submit', function () {
            leaving = true;
        });
        bar.querySelector('[data-discard]').addEventListener('click', function (event) {
            // In a new tab, this page stays as it is.
            leaving = !(event.ctrlKey || event.metaKey || event.shiftKey);
        });
        window.addEventListener('beforeunload', function (event) {
            if (dirty && !leaving) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
        // The browser may have filled in the fields as they were left.
        window.addEventListener('pageshow', function () {
            leaving = false;
            update();
        });
        window.addEventListener('resize', measure);
        // The first copy: from now on a website has the code as it is saved.
        document.addEventListener('osf:recorded', function () {
            saved.website = saved.code;
            update();
        });
        // Firefox does not always bring a field in from behind the bar.
        document.addEventListener('focusin', function (event) {
            window.requestAnimationFrame(function () {
                var place = event.target.getBoundingClientRect();
                var hidden = bar.getBoundingClientRect().bottom - place.top;
                if (!bar.contains(event.target) && form.contains(event.target) &&
                    hidden > 0 && place.bottom > 0 && !bar.hidden) {
                    window.scrollBy(0, -hidden - 8);
                }
            });
        });
        if (window.ResizeObserver) {
            new ResizeObserver(measure).observe(bar);
        }

        // After a refused save the server shows the unsaved state itself.
        dirty = !unsavedRow.hidden;
        update();
        measure();
        if (goes && !gone) {
            window.setTimeout(function () {
                if (!gone) {
                    gone = true;
                    change(true, show);
                }
            }, 4000);
        }
    }

    // --- Password for certain settings --------------------------------
    // Hidden until needed. The server decides; this only saves a second press of
    // Save. A field that the server already shows is left alone.
    function initConfirmPassword() {
        var field = document.querySelector('[data-confirm-password][hidden]');
        if (!field) {
            return;
        }
        var password = field.querySelector('input');
        var form = password.form;
        var names = field.getAttribute('data-confirm-password').split(' ');

        function edited(input) {
            if (input.options) {
                return !input.options[input.selectedIndex].defaultSelected;
            }
            return input.value.trim() !== input.defaultValue.trim();
        }

        function update() {
            var needed = names.some(function (name) {
                return edited(form.elements[name]);
            });
            field.hidden = !needed;
            password.disabled = !needed;
        }

        // A click may fill in fields, which sends no input event.
        ['input', 'change', 'click'].forEach(function (type) {
            form.addEventListener(type, update);
        });
        update();
    }

    // --- One submit per form ------------------------------------------
    // The six code boxes send the form on the last digit. Someone who also
    // presses the button would send it again: the browser then shows only the
    // second answer, "already used", and the page with the new recovery codes
    // is lost. So a form being sent takes no second submit.
    function initSubmitOnce() {
        var forms = document.querySelectorAll('form[data-submit-once]');
        for (var i = 0; i < forms.length; i++) {
            forms[i].addEventListener('submit', function (event) {
                if (this.hasAttribute('data-submitting')) {
                    event.preventDefault();
                    return;
                }
                this.setAttribute('data-submitting', '');
            });
        }
        // Coming back with the Back button may restore the page as it was left.
        window.addEventListener('pageshow', function (event) {
            if (!event.persisted) {
                return;
            }
            for (var j = 0; j < forms.length; j++) {
                forms[j].removeAttribute('data-submitting');
            }
        });
    }

    // --- Segmented TOTP inputs ----------------------------------------
    function initTotpBoxes() {
        var fields = document.querySelectorAll('[data-totp-code]');
        for (var i = 0; i < fields.length; i++) {
            buildBoxes(fields[i]);
        }
    }

    function buildBoxes(input) {
        var length = 6;
        var form = input.form;

        // Hide the original input but keep it in the DOM as the value carrier
        // and the field that is actually submitted.
        input.setAttribute('type', 'hidden');

        var wrap = document.createElement('div');
        wrap.className = 'osf-code-boxes';

        var boxes = [];
        for (var i = 0; i < length; i++) {
            var box = document.createElement('input');
            box.type = 'text';
            box.inputMode = 'numeric';
            box.autocomplete = i === 0 ? 'one-time-code' : 'off';
            box.setAttribute('maxlength', '1');
            box.setAttribute('aria-label', 'Digit ' + (i + 1));
            boxes.push(box);
            wrap.appendChild(box);
        }

        var fieldP = input.parentNode;
        fieldP.insertBefore(wrap, input);

        function sync() {
            var value = '';
            for (var j = 0; j < length; j++) {
                value += boxes[j].value;
            }
            input.value = value;
            return value;
        }

        function maybeSubmit(value) {
            if (value.length === length && form) {
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit();
                } else {
                    // Not form.submit(): that would get past [data-submit-once].
                    form.querySelector('button[type="submit"]').click();
                }
            }
        }

        var attach = function (index) {
            var box = boxes[index];

            box.addEventListener('input', function () {
                // Keep digits only; a paste of many digits spreads rightwards.
                var digits = box.value.replace(/\D/g, '');
                if (digits.length <= 1) {
                    box.value = digits;
                    if (digits.length === 1 && index < length - 1) {
                        boxes[index + 1].focus();
                    }
                } else {
                    distribute(index, digits);
                }
                maybeSubmit(sync());
            });

            box.addEventListener('keydown', function (event) {
                if (event.key === 'Backspace' && box.value === '' && index > 0) {
                    boxes[index - 1].focus();
                    boxes[index - 1].value = '';
                    sync();
                } else if (event.key === 'ArrowLeft' && index > 0) {
                    boxes[index - 1].focus();
                } else if (event.key === 'ArrowRight' && index < length - 1) {
                    boxes[index + 1].focus();
                }
            });

            box.addEventListener('paste', function (event) {
                event.preventDefault();
                var text = (event.clipboardData || window.clipboardData).getData('text');
                distribute(index, text.replace(/\D/g, ''));
                maybeSubmit(sync());
            });
        };

        function distribute(start, digits) {
            for (var k = 0; k < digits.length && (start + k) < length; k++) {
                boxes[start + k].value = digits.charAt(k);
            }
            var last = Math.min(start + digits.length, length) - 1;
            if (last >= 0 && last < length) {
                boxes[Math.min(last + 1, length - 1)].focus();
            }
        }

        for (var b = 0; b < length; b++) {
            attach(b);
        }

        // Recovery-code fallback: the digit boxes only take one numeral each,
        // so a 10-character alphanumeric recovery code cannot be typed into
        // them. Swap them for the plain input itself (same name="code") on
        // request, rather than adding a second field or form.
        if (input.hasAttribute('data-totp-recovery-toggle')) {
            var label = fieldP.querySelector('label');
            var codeLabelText = label ? label.textContent : '';
            var toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'osf-link-button';
            toggle.textContent = 'Use a recovery code instead';
            fieldP.parentNode.insertBefore(toggle, fieldP.nextSibling);

            toggle.addEventListener('click', function (event) {
                event.preventDefault();
                var inRecoveryMode = input.getAttribute('type') === 'text';
                if (inRecoveryMode) {
                    input.setAttribute('type', 'hidden');
                    input.value = '';
                    for (var k = 0; k < length; k++) {
                        boxes[k].value = '';
                    }
                    wrap.hidden = false;
                    toggle.textContent = 'Use a recovery code instead';
                    if (label) {
                        label.textContent = codeLabelText;
                    }
                    boxes[0].focus();
                } else {
                    wrap.hidden = true;
                    input.value = '';
                    input.setAttribute('type', 'text');
                    toggle.textContent = 'Use authenticator code instead';
                    if (label) {
                        label.textContent = 'Recovery code';
                    }
                    input.focus();
                }
            });
        }

        // Carry any server-preserved value into the boxes.
        if (input.value) {
            distribute(0, input.value.replace(/\D/g, ''));
            sync();
        }

        boxes[0].focus();
    }

    // --- QR rendering --------------------------------------------------
    function initQr() {
        var targets = document.querySelectorAll('[data-qr]');
        if (targets.length === 0 || typeof window.qrcode !== 'function') {
            return;
        }
        for (var i = 0; i < targets.length; i++) {
            var uri = targets[i].getAttribute('data-qr');
            if (!uri) {
                continue;
            }
            var qr = window.qrcode(0, 'M');
            qr.addData(uri);
            qr.make();
            targets[i].innerHTML = qr.createSvgTag({
                cellSize: 4,
                margin: 2,
                scalable: true,
                alt: 'Two-factor authentication QR code'
            });
        }
    }

    // --- Recovery codes: copy-all, download, saved-gate ---------------
    function initRecovery() {
        var container = document.querySelector('[data-recovery-codes]');
        if (!container) {
            return;
        }

        var codes = [];
        var items = container.querySelectorAll('[data-recovery-code]');
        for (var i = 0; i < items.length; i++) {
            codes.push(items[i].textContent.trim());
        }
        var text = codes.join('\n') + '\n';

        var copyButton = document.querySelector('[data-recovery-copy]');
        if (copyButton) {
            copyButton.hidden = false;
            copyButton.addEventListener('click', function (event) {
                event.preventDefault();
                writeClipboard(text, copyButton);
            });
        }

        var downloadButton = document.querySelector('[data-recovery-download]');
        if (downloadButton) {
            downloadButton.hidden = false;
            downloadButton.addEventListener('click', function (event) {
                event.preventDefault();
                var blob = new Blob([text], { type: 'text/plain' });
                var url = URL.createObjectURL(blob);
                var link = document.createElement('a');
                link.href = url;
                link.download = 'opensendform-recovery-codes.txt';
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);
                window.setTimeout(function () {
                    URL.revokeObjectURL(url);
                }, 1000);
            });
        }

        // Gate the continue link behind an explicit "I have saved these"
        // acknowledgement. The gate is JS-only enhancement: with no JS the
        // link is a normal, working link.
        var gate = document.querySelector('[data-recovery-gate]');
        var link = document.querySelector('[data-recovery-continue]');
        if (gate && link) {
            gate.hidden = false;
            var checkbox = gate.querySelector('input[type="checkbox"]');
            var setState = function () {
                if (checkbox.checked) {
                    link.removeAttribute('aria-disabled');
                    link.classList.remove('osf-disabled-link');
                } else {
                    link.setAttribute('aria-disabled', 'true');
                    link.classList.add('osf-disabled-link');
                }
            };
            link.addEventListener('click', function (event) {
                if (!checkbox.checked) {
                    event.preventDefault();
                }
            });
            checkbox.addEventListener('change', setState);
            setState();
        }
    }

    // --- Password show/hide -------------------------------------------
    function initPasswordToggles() {
        var buttons = document.querySelectorAll('[data-password-toggle]');
        for (var i = 0; i < buttons.length; i++) {
            (function (button) {
                var input = document.getElementById(button.getAttribute('data-password-toggle'));
                if (!input) {
                    return;
                }
                button.addEventListener('click', function (event) {
                    event.preventDefault();
                    var reveal = input.getAttribute('type') === 'password';
                    input.setAttribute('type', reveal ? 'text' : 'password');
                    button.classList.toggle('osf-password-visible', reveal);
                    button.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
                });
            })(buttons[i]);
        }
    }

    // --- SMTP encryption -> default port ------------------------------
    function initEncryptionPort() {
        var select = document.querySelector('[data-encryption-select]');
        var port = document.querySelector('[data-smtp-port]');
        if (!select || !port) {
            return;
        }
        select.addEventListener('change', function () {
            var option = select.options[select.selectedIndex];
            var def = option && option.getAttribute('data-default-port');
            if (def) {
                port.value = def;
            }
        });
    }

    // --- From-address suggestion from the SMTP host -------------------
    // Strips a leading mail./smtp./mx. label off the host, then offers
    // "noreply@<domain>" as a From address. Only ever replaces our own prior
    // suggestion or an empty field, so a value the operator typed is untouched.
    function initFromSuggestion() {
        var host = document.querySelector('[data-smtp-host]');
        var from = document.querySelector('[data-from-address]');
        if (!host || !from) {
            return;
        }
        var lastSuggestion = '';
        host.addEventListener('input', function () {
            var domain = host.value.trim().toLowerCase().replace(/^(mail|smtp|mx)\./, '');
            if (domain.indexOf('.') === -1) {
                return;
            }
            var suggestion = 'noreply@' + domain;
            if (from.value === '' || from.value === lastSuggestion) {
                from.value = suggestion;
            }
            lastSuggestion = suggestion;
        });
    }

    // --- Dev-only Mailpit prefill -------------------------------------
    // Fills the mail form with the local Mailpit test settings in one click.
    // Nothing is locked: every value stays editable. The link is only present
    // in non-production builds (the template gates it), so this is a no-op in
    // production where the element is absent.
    function initMailpitPrefill() {
        var link = document.querySelector('[data-mailpit-prefill]');
        if (!link) {
            return;
        }
        link.addEventListener('click', function (event) {
            event.preventDefault();
            var set = function (id, value) {
                var el = document.getElementById(id);
                if (el) {
                    el.value = value;
                }
            };
            set('smtp_host', 'localhost');
            set('smtp_port', '1025');
            set('smtp_encryption', 'none');
            set('smtp_user', '');
            set('smtp_pass', '');
            set('mail_from_address', 'noreply@example.test');
            set('mail_from_name', 'Test');
        });
    }

    function onReady() {
        initThemeToggle();
        initCopyButtons();
        initCopyByHand();
        initCodeBox();
        initNojsField();
        initShownWith();
        initWebsitePrefix();
        initFormBar();
        initConfirmPassword();
        initSubmitOnce();
        initTotpBoxes();
        initQr();
        initRecovery();
        initPasswordToggles();
        initEncryptionPort();
        initFromSuggestion();
        initMailpitPrefill();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', onReady);
    } else {
        onReady();
    }
})();
