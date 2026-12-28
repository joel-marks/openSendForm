/*
 * OpenSendForm — embed script (public/embed/osf.js).
 *
 * ONE static, dependency-free file. Vanilla ES2017, no build step. It sends
 * forms marked with data-osf-key + data-osf-url to the installation.
 *
 * Current embed code contains a small inline starter (templates/embed/starter.js)
 * that loads this file and owns connecting, failing and recovering. It calls
 *   openSendForm.attach(form, host) -> { connect(), send() }
 * where host is { say(text), connect(), fail(code, sent) }. Starters stay on
 * websites for years, so THIS CONTRACT MUST NOT CHANGE. sent (older starters
 * ignore it): the message left and no answer came back.
 *
 * Forms without a starter (old code, or inline scripts blocked) get the simpler
 * host at the end of this file.
 *
 * A form is never sent natively, and success is shown only when the server
 * answered {"ok":true}. Reserved wire fields: _osf_token, _osf_hp (honeypot),
 * _osf_cf (Turnstile). See the README.
 * Its size is limited.
 */
(function () {
  'use strict';

  if (typeof window === 'undefined' || !window.fetch || !window.Promise) {
    return;
  }

  var api = window.openSendForm = window.openSendForm || {};
  // For the starter: its box is used.
  api.box = !api.attach || api.box;
  if (api.attach) {
    // Loaded again: only look for new forms.
    if (document.readyState !== 'loading') { api.init(); }
    return;
  }

  var CONNECT_MS = 8000;
  // The server may look up DNS and send the email first.
  var SUBMIT_MS = 30000;
  // The server silently drops a message whose token is under MIN_SUBMIT_SECONDS old.
  var TOKEN_AGE_MS = 4000;
  var CHECK_MS = 10000;

  var STYLE_ID = 'osf-embed-styles';
  var uid = 0;
  var CSS = [
    '.osf-root{position:relative}',
    '.osf-hp{position:absolute!important;left:-9999px!important;width:1px;height:1px;overflow:hidden;opacity:0}',
    '.osf-vh{position:absolute!important;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0}',
    '.osf-field-error{color:var(--osf-error,#b00020);font-size:.875em;margin:.3em 0 0}',
    '.osf-invalid{outline:2px solid var(--osf-error,#b00020);outline-offset:1px}',
    '.osf-form-error{color:var(--osf-error,#b00020);border:1px solid currentColor;border-radius:var(--osf-radius,6px);padding:.6em .8em;margin:0 0 1em}',
    '.osf-spinner{display:inline-block;width:1em;height:1em;border:2px solid currentColor;border-right-color:transparent;border-radius:50%;vertical-align:-.15em;margin-right:.45em;animation:osf-spin .6s linear infinite}',
    '@keyframes osf-spin{to{transform:rotate(360deg)}}',
    // The same as in the starter. The box is first, so that Tab reaches the check before
    // Send. Under --_osf it is above the button. Never style the widget itself.
    // Its sizes and colours, measured with Cloudflare's test keys on 2026-12-27: 300 x 65,
    // compact 150 x 140, #f8f8f8, dark #313131. Without color-scheme:normal, "auto" follows
    // the website instead of the visitor's system in Firefox.
    '.osf-row{display:flex;flex-flow:row-reverse wrap;justify-content:start;gap:1em;flex:1 100%;width:100%;grid-column:1/-1;container-type:inline-size}',
    '.osf-row>*{flex:0 0 100%;box-sizing:border-box;margin:0!important;align-self:center!important}',
    '.osf-row>:is(button,[type]){flex:1;min-width:clamp(0px,(var(--_osf) - 100%)*999,100%);max-width:max-content;margin-inline-end:auto!important}',
    '.osf-cf{flex:none;width:300px;min-height:65px;margin:0 0 1em;line-height:0;color-scheme:normal;background:#f8f8f8}',
    '@container(max-width:299.9px){.osf-cf{width:150px;min-height:140px}}',
    '@media(prefers-color-scheme:dark){form:not([data-osf-theme=light]) .osf-cf{background:#313131}}',
    '[data-osf-theme=dark] .osf-cf{background:#313131}',
    '@media(prefers-reduced-motion:no-preference){.osf-in{animation:osf-in .3s}}',
    '@keyframes osf-in{from{opacity:0}}',
    '.osf-overlay{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;padding:1em;background:var(--osf-overlay-bg,rgba(255,255,255,.92));z-index:20}',
    '.osf-dialog{max-width:22rem;width:100%;text-align:center;padding:1.5em;border-radius:var(--osf-radius,6px);background:var(--osf-surface,#fff);box-shadow:0 6px 30px rgba(0,0,0,.18)}',
    '.osf-dialog h2,.osf-submitted h2{margin:0 0 .4em}',
    '.osf-dialog p,.osf-submitted p{margin:0 0 1.1em}',
    '.osf-btn{font:inherit;cursor:pointer;color:var(--osf-on-accent,#fff);background:var(--osf-accent,#2563eb);border:0;border-radius:var(--osf-radius,6px);padding:.55em 1.2em}',
    '.osf-submitted{text-align:center;padding:1.5em;border:1px solid var(--osf-border,#d7d7d7);border-radius:var(--osf-radius,6px)}',
    '@media (prefers-reduced-motion:reduce){.osf-spinner{animation:none}}'
  ].join('');

  function el(tag, props, text) {
    var node = document.createElement(tag);
    if (props) {
      for (var k in props) {
        if (props.hasOwnProperty(k)) { node.setAttribute(k, props[k]); }
      }
    }
    if (text != null) { node.textContent = text; }
    return node;
  }

  function injectStyles() {
    if (document.getElementById(STYLE_ID)) { return; }
    var style = el('style', { id: STYLE_ID });
    style.textContent = CSS;
    (document.head || document.documentElement).appendChild(style);
  }

  var turnstilePromise = null;
  function loadTurnstile() {
    if (window.turnstile) { return Promise.resolve(); }
    if (turnstilePromise) { return turnstilePromise; }
    turnstilePromise = new Promise(function (resolve, reject) {
      var s = el('script', {
        src: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'
      });
      s.async = true;
      s.defer = true;
      s.onload = s.onerror = function () {
        if (window.turnstile) { resolve(); return; }
        turnstilePromise = null; // the next try loads it again
        reject(new Error('turnstile'));
      };
      (document.head || document.documentElement).appendChild(s);
    });
    return turnstilePromise;
  }

  function dispatch(form, name, detail) {
    form.dispatchEvent(new CustomEvent(name, { detail: detail, bubbles: true }));
  }

  /** Fetch JSON from the installation. Rejects on anything else, or after ms. */
  function request(url, options, ms) {
    var stop = window.AbortController ? new AbortController() : null;
    if (stop) { options.signal = stop.signal; }
    options.credentials = 'omit';
    options.cache = 'no-store';
    options.headers = { 'Accept': 'application/json' };
    return within(ms, fetch(url, options).then(function (r) { return r.json(); }), function () {
      if (stop) { stop.abort(); }
    });
  }

  function within(ms, promise, onTimeout) {
    return new Promise(function (resolve, reject) {
      var timer = setTimeout(function () {
        reject(new Error('timeout'));
        onTimeout();
      }, ms);
      promise.then(resolve, reject).then(function () { clearTimeout(timer); });
    });
  }

  function pause(ms) {
    return new Promise(function (resolve) { setTimeout(resolve, ms); });
  }

  /** Put the form or its button in a wrapper without disturbing someone who is using it. */
  function wrap(form, name) {
    var root = el('div', { 'class': name });
    var active = document.activeElement;
    var inside = form.contains(active);
    var start = inside ? active.selectionStart : null, end = inside ? active.selectionEnd : null;
    form.parentNode.insertBefore(root, form);
    // Not in Firefox (the only one with mozInnerScreenX): after its moveBefore, a field
    // in use loses the next text typed or pasted, and the page can even crash.
    if (root.moveBefore && root.isConnected && !('mozInnerScreenX' in window)) {
      root.moveBefore(form, null); // keeps focus and the on-screen keyboard
    } else {
      root.appendChild(form);
    }
    if (inside && document.activeElement !== active) {
      active.focus({ preventScroll: true });
      if (typeof start === 'number') { active.setSelectionRange(start, end); }
    }
    return root;
  }

  function findSubmit(form) {
    return form.querySelector('button[type=submit],input[type=submit],button:not([type])');
  }

  function attach(form, host) {
    var key = (form.getAttribute('data-osf-key') || '').trim();
    var base = (form.getAttribute('data-osf-url') || '').trim().replace(/\/+$/, '');
    var ui = form.getAttribute('data-osf-ui') !== 'none';
    var formUrl = base + '/v1/form/' + encodeURIComponent(key);

    form.setAttribute('data-osf-init', '1');
    if (ui) { injectStyles(); }

    var root = null;
    var announce = host.say;
    var formError = null;
    var state = {
      token: null, tokenAt: 0, tokenAge: TOKEN_AGE_MS, submitting: false, lastFocus: null,
      cell: form.querySelector('.osf-cf'), box: null, widget: null, cfToken: null, cfError: false, confetti: false, party: null
    };
    state.row = state.cell && state.cell.parentNode;

    // The embed code's own field.
    var honeypot = form.querySelector('[name="_osf_hp"]');
    if (!honeypot) {
      honeypot = el('input', {
        type: 'text', name: '_osf_hp', 'class': 'osf-hp',
        tabindex: '-1', autocomplete: 'off', 'aria-hidden': 'true'
      });
      if (!ui) { honeypot.style.cssText = 'position:absolute;left:-9999px;width:1px;height:1px;opacity:0'; }
      form.appendChild(honeypot);
    }

    /** Moving a pressed button loses the click. (:active alone fails without a doctype.) */
    function released() {
      var submit = findSubmit(form);
      return submit && submit.matches('button:active,input:active')
        ? pause(50).then(released) : Promise.resolve();
    }

    function connect() {
      return released().then(function () {
        root = root || wrap(form, 'osf-root');
        return probe();
      });
    }

    /**
     * A fresh token and, if the form uses Turnstile, its widget. Rejects with a
     * code: token_failed, turnstile_failed_to_load or maintenance.
     */
    function probe() {
      var code = 'token_failed';
      var reply = request(formUrl + '/token', { method: 'GET' }, CONNECT_MS).then(function (data) {
        if (!data || data.ok !== true || !data.token) {
          if (data && data.error && data.error.code === 'maintenance') { code = 'maintenance'; }
          throw new Error(code);
        }
        state.token = data.token;
        state.tokenAt = performance.now();
        // A second more than the server asks for, as it counts whole seconds.
        var min = data.min_seconds;
        state.tokenAge = Number.isInteger(min) && min >= 0 ? Math.max(TOKEN_AGE_MS, (min + 1) * 1000) : TOKEN_AGE_MS;
        state.confetti = data.confetti === true;
        code = 'turnstile_failed_to_load';
        if (state.widget !== null) { return; }
        if (data.turnstile && data.turnstile.sitekey) { return setupTurnstile(data.turnstile.sitekey); }
        // Turned off since the embed code was copied: no box.
        if (state.cell) { return released().then(dissolve); }
      });
      return within(CONNECT_MS, reply.then(function () { code = 'ok'; }), function () {
        if (!window.turnstile) { turnstilePromise = null; } // may hang for good
      }).catch(released).then(function () {
        if (code === 'ok') { return; }
        // No empty box without an explanation.
        if (state.cell && state.widget === null) {
          state.cell.textContent = '';
          state.cell.style.display = 'none';
        }
        throw { code: code };
      });
    }

    function setupTurnstile(sitekey) {
      return released().then(function () {
        if (!state.cell) { shown(function () { placeBox(findSubmit(form)); }); }
        return loadTurnstile();
      }).then(released).then(function () {
        if (state.widget !== null) { return; }
        var theme = form.getAttribute('data-osf-theme');
        state.cell.style.display = '';
        var small = shown(fit);
        state.cell.removeAttribute('aria-hidden');
        var box = state.box = state.cell.appendChild(el('div'));
        // Fade in when the widget gets its size. Without the animation it is just visible.
        if (window.ResizeObserver) {
          new ResizeObserver(function (_, observer) {
            if (box.offsetHeight) { box.className = 'osf-in'; observer.disconnect(); }
          }).observe(box);
        }
        state.widget = window.turnstile.render(box, {
          sitekey: sitekey,
          size: small ? 'compact' : 'normal',
          theme: theme === 'light' || theme === 'dark' ? theme : 'auto',
          callback: function (t) { state.cfToken = t; state.cfError = false; tidy(); },
          'expired-callback': function () { state.cfToken = null; },
          'error-callback': function () { state.cfToken = null; state.cfError = true; }
        });
      });
    }

    /** The box, if the starter made none. */
    function placeBox(submit) {
      var cell = state.cell = el('div', { 'class': 'osf-cf', 'aria-hidden': 'true' });
      if (!submit) {
        form.appendChild(cell);
      } else if (!ui || form.getAttribute('data-osf-layout') === 'none') {
        submit.parentNode.insertBefore(cell, submit);
      } else {
        var margin = getComputedStyle(submit).marginBlock;
        state.row = wrap(submit, 'osf-row');
        state.row.insertBefore(cell, submit);
        state.row.style.cssText = 'margin-block:' + margin + ';--_osf:' + Math.max(480, submit.offsetWidth + 340) + 'px';
      }
      fit();
    }

    /** Give the box the size of the widget that fits now. True for the compact one. */
    function fit() {
      var style = state.cell.style;
      style.width = '100%';
      var space = state.cell.clientWidth, small = space > 0 && space < 300;
      style.width = small ? '150px' : '300px';
      style.minHeight = small ? '140px' : '65px';
      return small;
    }

    /** Measure with the form visible: a panel may stand in for it. */
    function shown(measure) {
      var hidden = form.style.display;
      form.style.display = '';
      try { return measure(); } finally { form.style.display = hidden; }
    }

    /** An invisible widget needs no room and no row. */
    function tidy() {
      if (form.offsetHeight && !state.box.offsetHeight) { plain(state.cell); plain(state.row); }
    }

    function plain(node) {
      if (node) { node.className = node.style.cssText = ''; }
    }

    function dissolve() {
      plain(state.row);
      state.cell.parentNode.removeChild(state.cell);
      state.cell = state.row = null;
    }

    function resetTurnstile() {
      state.cfToken = null;
      state.cfError = false;
      if (window.turnstile && state.widget !== null) {
        try { window.turnstile.reset(state.widget); } catch (e) { /* ignore */ }
      }
    }

    /** Send once, for one press of the button. Call only when connected. */
    function send() {
      if (state.submitting) { return; }
      clearErrors();
      dispatch(form, 'osf:submit', {});
      setSubmitting(true);
      announce('Sending…');
      loadConfetti();
      attempt(false);
    }

    function attempt(isRetry) {
      (state.token ? Promise.resolve() : connect()).then(function () {
        return pause(Math.max(0, state.tokenAt + state.tokenAge - performance.now()));
      }).then(function () {
        return waitForCheck(performance.now() + CHECK_MS);
      }).then(function (checked) {
        if (!checked) {
          fail('turnstile_incomplete', 'Please complete the security check, then send again.');
          return;
        }
        return request(formUrl + '/submit', { method: 'POST', body: serialize() }, SUBMIT_MS)
          .then(function (data) {
            // Valid JSON can still come from something other than openSendForm.
            if (!data || (data.ok !== true && !(data.error && data.error.code))) {
              throw new Error('reply');
            }
            return data;
          })
          .then(function (data) { handleResult(data, isRetry); }, function (error) { lost(error, true); });
      }).catch(lost);
    }

    /** False when a widget the visitor can see is still waiting for them. */
    function waitForCheck(deadline) {
      if (state.widget === null || state.cfToken || state.cfError) { return true; }
      if (performance.now() >= deadline) { return state.box.offsetHeight === 0; }
      return pause(200).then(function () { return waitForCheck(deadline); });
    }

    /** Not connected, or no answer. sent: the submit request was started. */
    function lost(error, sent) {
      if (!state.submitting) { return; } // already answered
      state.token = null;
      resetTurnstile(); // its response may have been used
      setSubmitting(false);
      host.fail((error && error.code) || 'network_error', sent === true);
    }

    function serialize() {
      var params = new URLSearchParams();
      new FormData(form).forEach(function (value, name) {
        params.append(name, typeof value === 'string' ? value : '');
      });
      params.set('_osf_token', state.token || '');
      params.set('_osf_hp', honeypot.value || '');
      if (state.cfToken) { params.set('_osf_cf', state.cfToken); }
      return params;
    }

    function handleResult(data, isRetry) {
      if (data && data.ok === true) {
        setSubmitting(false);
        if (!ui) { resetTurnstile(); } // its response is used up
        dispatch(form, 'osf:success', { data: data });
        announce('Message sent.');
        if (ui) { showSuccess(); }
        celebrate();
        return;
      }

      var error = (data && data.error) || {};
      var code = error.code || 'error';
      var message = error.message || 'Something went wrong. Please try again.';

      // token_expired is handled INVISIBLY: refresh + one retry first.
      if (code === 'token_expired' && !isRetry) {
        state.token = null;
        attempt(true);
        return;
      }

      if (code === 'maintenance') {
        lost({ code: code });
        return;
      }

      // Every check from Turnstile onwards uses up its response.
      if (/^turnstile_/.test(code) || FIELD_FOR_CODE[code]) { resetTurnstile(); }
      fail(code, message);
    }

    // Confetti is decoration: if it fails, nothing happens.
    function loadConfetti() {
      state.party = null;
      if (!state.confetti || !ui || matchMedia('(prefers-reduced-motion:reduce)').matches) { return; }
      state.party = api.confetti ? Promise.resolve() : new Promise(function (resolve, reject) {
        var s = el('script', { src: base + '/embed/confetti.js' });
        s.onload = resolve;
        s.onerror = reject;
        document.head.appendChild(s);
      });
      state.party.catch(function () {});
    }

    function celebrate() {
      var at = performance.now();
      if (!state.party) { return; }
      state.party.then(function () {
        if (!document.hidden && performance.now() - at < 1000) { api.confetti(findSubmit(form) || form); }
      }).catch(function () {});
    }

    /** The server (or the security check) said no; the form stays usable. */
    function fail(code, message) {
      setSubmitting(false);
      dispatch(form, 'osf:error', { code: code, message: message });
      announce(message);
      if (ui) { showError(code, message); }
    }

    function setSubmitting(on) {
      state.submitting = on;
      var submit = findSubmit(form);
      if (!submit) { return; }
      if (on) {
        state.hadFocus = document.activeElement === submit;
        submit.disabled = true;
        submit.setAttribute('aria-busy', 'true');
        if (ui && !submit.querySelector('.osf-spinner')) {
          submit.insertBefore(el('span', { 'class': 'osf-spinner', 'aria-hidden': 'true' }), submit.firstChild);
        }
      } else {
        submit.disabled = false;
        submit.removeAttribute('aria-busy');
        var spin = submit.querySelector('.osf-spinner');
        if (spin) { spin.parentNode.removeChild(spin); }
        // Disabling a button takes its focus away.
        if (state.hadFocus && document.activeElement === document.body) { submit.focus(); }
      }
    }

    function clearErrors() {
      if (formError) { formError.parentNode.removeChild(formError); formError = null; }
      each(form.querySelectorAll('.osf-invalid'), function (node) {
        node.classList.remove('osf-invalid');
        node.removeAttribute('aria-invalid');
      });
      each(form.querySelectorAll('.osf-field-error'), function (node) {
        node.parentNode.removeChild(node);
      });
    }

    // Codes that belong to a field. Others, or a missing field, give a message above the form.
    var FIELD_FOR_CODE = { invalid_email: 'email', email_domain_invalid: 'email' };

    function showError(code, message) {
      var fieldName = FIELD_FOR_CODE[code];
      if (fieldName) {
        var field = form.querySelector('[name="' + fieldName + '"]');
        if (field) { showFieldError(field, message); return; }
      }
      showFormError(message);
    }

    function showFieldError(field, message) {
      field.classList.add('osf-invalid');
      field.setAttribute('aria-invalid', 'true');
      var note = el('p', { 'class': 'osf-field-error' }, message);
      if (field.parentNode) { field.parentNode.insertBefore(note, field.nextSibling); }
      if (!elsewhere()) { try { field.focus(); } catch (e) { /* ignore */ } }
    }

    /** Someone who went on to type outside this form keeps the focus: keys would go astray. */
    function elsewhere() {
      var at = document.activeElement;
      return at && !root.contains(at) && at.matches('input,textarea,select,[contenteditable]');
    }

    function showFormError(message) {
      formError = el('div', { 'class': 'osf-form-error', role: 'alert' }, message);
      form.insertBefore(formError, form.firstChild);
    }

    function showSuccess() {
      state.lastFocus = document.activeElement;
      var titleId = 'osf-dlg-' + (++uid);

      var dialog = el('div', { 'class': 'osf-dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': titleId });
      dialog.appendChild(el('h2', { id: titleId }, 'Message sent'));
      dialog.appendChild(el('p', null, 'Thanks - your message has been sent.'));
      var ok = el('button', { type: 'button', 'class': 'osf-btn' }, 'OK');
      dialog.appendChild(ok);

      var overlay = el('div', { 'class': 'osf-overlay' });
      overlay.appendChild(dialog);
      root.appendChild(overlay);

      var release = trapFocus(dialog);
      if (!elsewhere()) { ok.focus(); }

      function close() {
        release();
        if (overlay.parentNode) { overlay.parentNode.removeChild(overlay); }
        showSubmittedPanel();
      }
      ok.addEventListener('click', close);
      dialog.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' || e.keyCode === 27) { e.preventDefault(); close(); }
      });
    }

    function showSubmittedPanel() {
      form.style.display = 'none';
      var panel = el('div', { 'class': 'osf-submitted' });
      panel.appendChild(el('h2', null, 'Thanks!'));
      panel.appendChild(el('p', null, 'Your message has been sent.'));
      var again = el('button', { type: 'button', 'class': 'osf-btn' }, 'Send another');
      panel.appendChild(again);
      root.appendChild(panel);
      again.focus();

      again.addEventListener('click', function () {
        if (panel.parentNode) { panel.parentNode.removeChild(panel); }
        clearErrors();
        try { form.reset(); } catch (e) { /* ignore */ }
        form.style.display = '';
        resetTurnstile();
        host.connect();
        var first = form.querySelector('input,textarea,select');
        if (first) { try { first.focus(); } catch (e2) { /* ignore */ } }
      });
    }

    function trapFocus(container) {
      function onKey(e) {
        if (e.key !== 'Tab' && e.keyCode !== 9) { return; }
        var f = container.querySelectorAll(
          'a[href],button:not([disabled]),input:not([disabled]),select,textarea,[tabindex]:not([tabindex="-1"])'
        );
        if (!f.length) { return; }
        var first = f[0], last = f[f.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
      }
      container.addEventListener('keydown', onKey);
      return function () {
        container.removeEventListener('keydown', onKey);
        var target = (state.lastFocus && state.lastFocus.focus) ? state.lastFocus
          : form.querySelector('input,textarea,select');
        if (target && target.focus) { try { target.focus(); } catch (e) { /* ignore */ } }
      };
    }

    return { connect: connect, send: send, busy: setSubmitting, clear: clearErrors, show: showFormError };
  }

  /**
   * The host for a form without a starter: the same rules and wording, but a
   * message in the form instead of panels. Keep the texts equal to the starter's.
   */
  function standalone(form) {
    var ui = form.getAttribute('data-osf-ui') !== 'none';
    var live = el('div', { 'class': 'osf-vh', 'aria-live': 'polite', role: 'status' });
    if (!ui) { live.style.cssText = 'position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)'; }
    var state = '', fault = '', pending = false, tried = false, unsure = false, tries = 0, timer = null, line = null;
    var osf = attach(form, { say: say, connect: connect, fail: fail });

    form.parentNode.appendChild(live);
    // Current embed code starts switched off, for visitors without JavaScript.
    each(form.querySelectorAll('[data-osf-note]'), function (node) { node.style.display = 'none'; });
    var submit = findSubmit(form);
    if (submit) { submit.disabled = false; }

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (pending) { return; }
      drop();
      tried = true;
      if (state === 'ready') { osf.send(); return; }
      pending = true;
      osf.busy(true);
      say('Connecting');
      connect();
    });
    form.addEventListener('osf:success', function () { tried = unsure = false; });
    window.addEventListener('online', retry);
    document.addEventListener('visibilitychange', retry);
    connect();

    function say(text) { live.textContent = text; }

    function connect() {
      if (state === 'connecting') { return; }
      state = 'connecting';
      clearTimeout(timer);
      osf.connect().then(function () {
        var send = pending;
        state = 'ready';
        if (fault) { recovered(!send); }
        fault = '';
        tries = 0;
        pending = false;
        if (send) { osf.busy(false); }
        dispatch(form, 'osf:ready', null);
        if (send) { osf.send(); }
      }, function (error) { fail(error.code); });
    }

    function retry() {
      if (state === 'failed' && !document.hidden && form.isConnected) { connect(); }
    }

    /** own: it came back by itself, so a line by the button says where things are. */
    function recovered(own) {
      var text = own && tried ? 'Connected again. ' + (unsure && fault !== 'maintenance'
        ? 'We could not confirm your last message. Press Send to send it again.'
        : 'Your message has not been sent yet. Press Send to try again.') : 'This form is working again.';
      osf.clear();
      say(text);
      if (!own || !ui) { return; }
      line = el('p', { 'class': 'osf-line' }, text);
      var button = findSubmit(form);
      if (button) { button.parentNode.insertBefore(line, button.nextSibling); } else { form.appendChild(line); }
    }

    function drop() {
      if (line) { line.parentNode.removeChild(line); line = null; }
    }

    function fail(code, sent) {
      if (sent) { unsure = true; }
      var isNew = code !== fault || pending;
      if (code !== fault) {
        console.warn('openSendForm: ' + code + ' on ' + location.origin
          + '. Help: https://opensendform.com/guides/' + (isLocal() ? 'local-testing' : 'install'));
      }
      state = 'failed';
      fault = code;
      if (pending) { osf.busy(false); }
      pending = false;
      if (tries < 10) { timer = setTimeout(retry, ([15, 15, 30][tries++] || 60) * 1000); }
      if (!isNew) { return; }
      var message = explain(code);
      drop();
      osf.clear();
      say(message);
      dispatch(form, 'osf:error', { code: code, message: message });
      if (ui) { osf.show(message); }
    }

    function explain(code) {
      var text;
      if (unsure && code !== 'maintenance') {
        text = 'We could not confirm that your message was sent'
          + '. It may not have arrived.' + ' Everything you typed is still here.';
      } else if (tried || typed()) {
        text = (tried ? 'Your message has not been sent' : 'This form cannot send right now')
          + '. The form lost its connection.' + ' Everything you typed is still here.';
      } else {
        text = 'This form is not available right now. It could not connect.'
          + (code === 'maintenance' ? '' : ' If you use a VPN or privacy tool, that may be why.');
      }
      return code === 'token_failed' && isLocal()
        ? text + ' This form is not connected. Add ' + location.origin + ' to Website addresses in openSendForm.'
        : text;
    }

    function typed() {
      var found = false;
      each(form.querySelectorAll('input:not([type=hidden]),textarea'), function (field) {
        if (field.value !== field.defaultValue || field.checked !== field.defaultChecked) { found = true; }
      });
      return found;
    }
  }

  function isLocal() {
    return /^(localhost|127\.0\.0\.1|\[::1\])$|\.(localhost|test)$/.test(location.hostname);
  }

  function each(list, fn) {
    for (var i = 0; i < list.length; i++) { fn(list[i]); }
  }

  /** Take on the forms that no starter has taken. Safe to repeat. */
  function enhance() {
    each(document.querySelectorAll('form[data-osf-key][data-osf-url]:not([data-osf-init])'), function (form) {
      if (!form.getAttribute('data-osf-key').trim() || !form.getAttribute('data-osf-url').trim()) { return; }
      try {
        standalone(form);
      } catch (e) {
        console.error(e); // one broken form must not stop the others
      }
    });
  }

  api.attach = attach;
  // For forms added to the page later. The starter looks for its own first.
  api.init = function () {
    if (api.start) { api.start(); }
    enhance();
  };
  document.addEventListener('astro:page-load', function () { api.init(); });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { api.init(); });
  } else {
    api.init();
  }
})();
