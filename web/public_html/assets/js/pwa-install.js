/**
 * PWA "Install app" prompt (#141 residual)
 *
 * Captures `beforeinstallprompt`, suppresses the browser's own mini-infobar
 * (`event.preventDefault()`), and reveals the bottom-sheet markup
 * footer.php already renders (`#portal-install-prompt`, hidden via the
 * `d-none` class until this file removes it). Chromium-based browsers
 * only — Safari/iOS never fire this event, so the banner simply never
 * appears there; iOS's own "Add to Home Screen" flow is covered instead by
 * the apple-mobile-web-app-* meta tags header.php already emits.
 *
 * Dismissal is remembered in localStorage for DISMISS_DAYS (#141's
 * acceptance criteria: 30 days). A successful install is remembered
 * permanently via the `appinstalled` event so the banner never returns on
 * that device. Both reads/writes are try/catched — private browsing or a
 * disabled storage API just means the prompt won't remember state across
 * page loads, never a thrown error.
 *
 * Single vanilla JS file, no build step, self-hosted (CSP-safe — no new
 * external origin). Boots automatically on DOMContentLoaded.
 *
 * @package   Portal
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.1
 * @see       https://github.com/MWBMPartners/WebMS-Intra/issues/141
 */
(function () {
    'use strict';

    var DISMISS_KEY   = 'portal-pwa-install-dismissed-at';
    var INSTALLED_KEY = 'portal-pwa-installed';
    var DISMISS_DAYS  = 30;
    // Kept for this device once it has loaded the portal at all, and for this
    // browser session while that first visit lasts.
    var SEEN_KEY          = 'portal-pwa-first-seen';
    var FIRST_SESSION_KEY = 'portal-pwa-first-session';

    // 🔄 The event Chromium fires ~asks us to hold onto so we can trigger
    // its native `.prompt()` later, from our OWN "Install" button click
    // (must happen inside a user-gesture handler — see wireBanner() below).
    var deferredPrompt = null;

    function readStorage(key) {
        try {
            return window.localStorage.getItem(key);
        } catch (err) {
            return null;
        }
    }

    function writeStorage(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch (err) {
            // 📋 Non-fatal — see file header.
        }
    }

    function isDismissed() {
        // A page can ask not to be interrupted (the calendar does).
        if (document.querySelector('[data-portal-no-prompts]') !== null) {
            return true;
        }
        var raw = readStorage(DISMISS_KEY);
        if (!raw) {
            return false;
        }
        var dismissedAt = parseInt(raw, 10);
        if (isNaN(dismissedAt)) {
            return false;
        }
        var elapsedDays = (Date.now() - dismissedAt) / (1000 * 60 * 60 * 24);
        return elapsedDays < DISMISS_DAYS;
    }

    /** Already running as an installed app — standalone display-mode (most
     *  browsers) or the legacy `navigator.standalone` flag (iOS Safari). */
    function isStandalone() {
        return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches === true)
            || window.navigator.standalone === true;
    }

    /** True for the whole of the browser session in which this device first
     *  opened the portal: nobody is asked to install something they have only
     *  just met. Where storage is unavailable the answer is false. */
    function isFirstVisit() {
        try {
            if (window.localStorage.getItem(SEEN_KEY) === null) {
                window.localStorage.setItem(SEEN_KEY, '1');
                window.sessionStorage.setItem(FIRST_SESSION_KEY, '1');
            }
            return window.sessionStorage.getItem(FIRST_SESSION_KEY) === '1';
        } catch (err) {
            return false;
        }
    }

    /** Something else already has the person's attention: the cookie notice,
     *  or a guided tour that is showing or about to. */
    function somethingElseIsShowing() {
        return document.getElementById('portal-cookie-banner') !== null
            || document.querySelector('.portal-tour-overlay') !== null
            || document.body.hasAttribute('data-portal-tour-pending');
    }

    function showWhenFree(banner) {
        if (deferredPrompt === null) {
            return;
        }
        if (somethingElseIsShowing() === true) {
            window.setTimeout(function () { showWhenFree(banner); }, 500);
            return;
        }
        showBanner(banner);
    }

    function hideBanner(banner) {
        banner.classList.add('d-none');
    }

    function showBanner(banner) {
        // 📚 Nothing to move out of the way (#822). This used to lift the
        // banner above the cookie banner by setting `style.bottom`, and it
        // never worked: both boxes carried Bootstrap's `bottom-0`, which is
        // `bottom: 0 !important`, so the inline value lost and the two sat
        // on exactly the same pixels whenever both showed (measured in Edge,
        // 7 November 2026, at every width). Both now sit in one stacking
        // column in footer.php (`.portal-bottom-notices` in portal.css), so
        // showing this one is all there is to do.
        banner.classList.remove('d-none');
    }

    function wireBanner(banner) {
        var buttons = banner.querySelectorAll('[data-portal-install]');
        buttons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                var action = btn.getAttribute('data-portal-install');

                if (action === 'accept' && deferredPrompt) {
                    // 🚀 Trigger the browser's real native install prompt.
                    deferredPrompt.prompt();
                    deferredPrompt.userChoice.finally(function () {
                        // Whether accepted or dismissed, our banner's job
                        // is done — the browser owns the rest of the flow.
                        // `appinstalled` (below) records a permanent
                        // suppression if the user actually installs.
                        deferredPrompt = null;
                        hideBanner(banner);
                    });
                } else {
                    writeStorage(DISMISS_KEY, String(Date.now()));
                    hideBanner(banner);
                }
            });
        });
    }

    function boot() {
        var banner = document.getElementById('portal-install-prompt');
        if (!banner) {
            return;
        }

        // 📋 Already installed (this device) or already running standalone
        // — never worth showing the banner at all.
        if (readStorage(INSTALLED_KEY) === '1' || isStandalone() === true) {
            return;
        }

        wireBanner(banner);
        var firstVisit = isFirstVisit();

        window.addEventListener('beforeinstallprompt', function (event) {
            // 🛡️ Suppress the browser's own mini-infobar/UI (#141) — we
            // show our own tasteful, dismissible banner instead.
            event.preventDefault();
            deferredPrompt = event;

            if (isDismissed() === false && firstVisit === false) {
                showWhenFree(banner);
            }
        });

        window.addEventListener('appinstalled', function () {
            writeStorage(INSTALLED_KEY, '1');
            deferredPrompt = null;
            hideBanner(banner);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
