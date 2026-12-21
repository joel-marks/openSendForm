/*
 * Runs an upgrade: posts one step after another and ticks them off.
 *
 * The server keeps the real progress, so this can be reloaded at any time. After
 * the files are swapped the server may be briefly unreachable or still running
 * the old code; both are simply tried again.
 */
(function () {
    'use strict';

    var list = document.querySelector('[data-upgrade]');
    if (!list || !window.fetch) { return; }

    var WORDS = { pending: 'Waiting', running: 'Working', done: 'Done', failed: 'Failed' };
    var TONES = { pending: 'muted', running: 'info', done: 'ok', failed: 'danger' };
    var MAX_TRIES = 90;
    // The address from before 0.5.0. Newer versions redirect it, so it works
    // whichever version answers after an upgrade or a rollback.
    var LANDING = '/admin/upgrade/progress';

    var problem = document.querySelector('[data-upgrade-problem]');
    var next = list.getAttribute('data-next');
    var tries = 0;

    function show(step, state) {
        var badge = list.querySelector('[data-step="' + step + '"] .osf-badge');
        if (badge) {
            badge.textContent = WORDS[state] || state;
            badge.className = 'osf-badge osf-badge--' + (TONES[state] || 'muted');
        }
    }

    function stop(message) {
        problem.textContent = message;
        problem.hidden = false;
    }

    function again() {
        tries += 1;
        if (tries > MAX_TRIES) {
            stop('The server has stopped answering. Reload this page to carry on. If that does not work, '
                + 'your forms switch themselves back on 15 minutes after the last step; see "If an upgrade gets stuck" in README.md.');
            return;
        }
        window.setTimeout(run, 1000);
    }

    function run() {
        var rollingBack = list.getAttribute('data-upgrade') === 'rolling_back';
        if (!rollingBack) { show(next, 'running'); }

        var body = new URLSearchParams();
        body.set('_csrf', list.getAttribute('data-csrf'));
        if (!rollingBack && next) { body.set('step', next); }

        fetch('/admin/status/upgrade/step', {
            method: 'POST',
            headers: { 'Accept': 'application/json' },
            body: body,
            credentials: 'same-origin'
        }).then(function (response) {
            // Signed out, a stale CSRF token, or an older version that does not
            // know this address: the page itself sorts it out.
            if (response.redirected || response.status === 403 || response.status === 404) {
                window.location.assign(LANDING);
                return;
            }
            return response.json().then(function (data) {
                if (!data.ok) {
                    stop(data.message || 'The upgrade could not continue. Reload this page.');
                    return;
                }
                if (data.wait) {
                    again();
                    return;
                }
                tries = 0;
                Object.keys(data.steps).forEach(function (step) { show(step, data.steps[step]); });
                if (data.status !== 'running') {
                    window.location.assign(LANDING);
                    return;
                }
                next = data.next;
                run();
            });
        }).catch(again);
    }

    run();
})();
