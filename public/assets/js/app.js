(function () {
    'use strict';

    // Narrow header: below 40rem the links and the account actions sit behind a
    // single button. The class is added here rather than in the markup so that a
    // page whose script fails keeps the visible link bar instead of a closed
    // panel with no control that opens it.
    var navToggle = document.querySelector('.nav-toggle');
    var navPanel = document.getElementById('site-nav-panel');

    if (navToggle && navPanel) {
        document.documentElement.classList.add('nav-collapsible');

        var setNavOpen = function (open) {
            navPanel.classList.toggle('is-open', open);
            navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        };

        navToggle.addEventListener('click', function () {
            setNavOpen(navToggle.getAttribute('aria-expanded') !== 'true');
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && navPanel.classList.contains('is-open')) {
                setNavOpen(false);
                navToggle.focus();
            }
        });

        // Widening past the breakpoint must not leave an open state behind for
        // the next time the window narrows.
        var narrow = window.matchMedia('(max-width: 40rem)');

        if (typeof narrow.addEventListener === 'function') {
            narrow.addEventListener('change', function (event) {
                if (!event.matches) {
                    setNavOpen(false);
                }
            });
        }
    }

    var status = document.getElementById('net-status');
    var statusText = document.getElementById('net-status-text');

    function renderConnectivity() {
        var offline = navigator.onLine === false;

        // Clearing comes before the early return: the notice is about the connection,
        // so it must not depend on the presence of the status element. Tying the two
        // together meant a page without that element kept an offline warning after
        // the connection came back — a page asserting something untrue.
        if (!offline) {
            clearOfflineNotice();
        }

        if (!status || !statusText) {
            return;
        }

        status.hidden = !offline;
        statusText.textContent = offline ? 'Offline — submissions are disabled' : 'Online';
    }

    window.addEventListener('online', renderConnectivity);
    window.addEventListener('offline', renderConnectivity);
    renderConnectivity();

    // Disable submit while offline: the browser cannot reach the server, and the
    // UI must never imply a request was accepted.
    //
    // The refusal is an inline alert rather than `window.alert`. A modal blocks the
    // page, is not announced in document order, and leaves a screen-reader user
    // with a dialog separated from the form it is about. This one sits directly
    // above the form it refuses and takes focus so it is read when it appears.
    var offlineNotice = null;

    function clearOfflineNotice() {
        if (offlineNotice && offlineNotice.parentNode) {
            offlineNotice.parentNode.removeChild(offlineNotice);
        }
        offlineNotice = null;
    }

    function showOfflineNotice(form) {
        // One message however many times the button is pressed: a stack of identical
        // alerts pushes the form off a phone screen and reads as several failures.
        if (offlineNotice) {
            return;
        }

        offlineNotice = document.createElement('div');
        offlineNotice.id = 'offline-submit-notice';
        offlineNotice.className = 'alert alert-error';
        offlineNotice.setAttribute('role', 'alert');
        offlineNotice.setAttribute('tabindex', '-1');
        offlineNotice.textContent = 'You are offline. Reconnect before sending this form.';

        form.parentNode.insertBefore(offlineNotice, form);
        offlineNotice.focus();
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;

        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        if (navigator.onLine === false) {
            event.preventDefault();
            showOfflineNotice(form);
            return;
        }

        // A second submission of a form that is already leaving is the duplicate
        // referral, the double-booked slot, the request sent twice. The flag is set
        // synchronously, so even a second press in the same tick is refused.
        if (form.getAttribute('aria-busy') === 'true') {
            event.preventDefault();
            return;
        }

        form.setAttribute('aria-busy', 'true');

        // Deferring the disable by one task is load-bearing, not cosmetic. The
        // referral page carries its intent on the button itself (`name="action"`,
        // `value="approve"`), and a button disabled before the browser builds the
        // form data set is a button whose value is never sent. When this timer runs
        // the data set exists and the navigation has begun, so the only thing lost
        // is the second press.
        window.setTimeout(function () {
            var buttons = form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]');

            for (var i = 0; i < buttons.length; i += 1) {
                buttons[i].disabled = true;
            }
        }, 0);
    });

    // A page restored from the back/forward cache keeps the DOM it had when it was
    // left, including the busy flag and the disabled buttons above. Without this,
    // pressing Back onto a form leaves it dead — the button cannot be pressed and
    // the page gives no reason why.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) {
            return;
        }

        clearOfflineNotice();

        var busy = document.querySelectorAll('form[aria-busy="true"]');

        for (var i = 0; i < busy.length; i += 1) {
            busy[i].removeAttribute('aria-busy');

            var buttons = busy[i].querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]');

            for (var j = 0; j < buttons.length; j += 1) {
                buttons[j].disabled = false;
            }
        }

        renderConnectivity();
    });

    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(function () {
                // Registration failure must not break the page; the app works without it.
            });
        });
    }
})();
