/**
 * =============================================================================
 * Portal Shared JavaScript - portal.js
 * =============================================================================
 * Shared client-side utilities for the WebMS Intra portal. Loaded on every
 * page via the footer template with the `defer` attribute.
 *
 * Features:
 *   - Dark mode toggle with localStorage persistence
 *   - Portal.url(): the address of a portal page, inside the organisation
 *     being looked at (#536)
 *   - AJAX helper for JSON API requests with CSRF token
 *   - File upload dropzone interactivity
 *   - Toast notification display
 *
 * @package   Portal
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @version   0.1.0
 * =============================================================================
 */

/* ============================================================================
   1. Dark Mode Toggle
   ============================================================================ */

(function () {
    'use strict';

    /**
     * 🧩 Say "the top bar's menus work here" (#822).
     *
     * portal.css opens the top bar's menus on hover and on keyboard focus ONLY
     * while `data-portal-menus` is missing from <html>. That is the fallback,
     * and the only way into those menus when their buttons cannot open them.
     * Where the buttons DO work, the fallback does harm: focusing a button
     * showed its menu while it said aria-expanded="false", and Escape could
     * not dismiss it (WCAG 1.4.13 and 4.1.2).
     *
     * ⚠️ So the mark means "Bootstrap's dropdown code is here", and is set
     *    only once `bootstrap.Dropdown` exists. Round 1 set it from the head
     *    script, which proves only that inline scripts run: with Bootstrap
     *    blocked every menu on the bar was dead (#822 round 2, measured).
     *    Bootstrap's own tag comes before this deferred file, so it is
     *    normally here already; when the CDN fails, the local copy is added
     *    afterwards by Asset's fallback listener and may arrive later, and a
     *    script added before the page's `load` event delays that event, so
     *    looking once more at `load` covers it. If neither copy ever arrives
     *    the mark is never set and the menus open on hover and focus.
     *
     * @returns {boolean} whether the mark was set
     */
    function markMenusWork() {
        if (window.bootstrap && typeof window.bootstrap.Dropdown === 'function') {
            document.documentElement.setAttribute('data-portal-menus', 'on');
            return true;
        }
        return false;
    }
    if (markMenusWork() === false) {
        window.addEventListener('load', markMenusWork);
    }

    /**
     * Initialise the theme toggle button(s).
     *
     * Three-state cycle: light → dark → auto → light. The actual data-bs-theme
     * value applied to <html> is always 'light' or 'dark' — when the saved
     * preference is 'auto' the script resolves via prefers-color-scheme and
     * listens for system theme changes.
     *
     * The FOUC script in header.php applies the initial value before this
     * runs; this function attaches click handlers and updates the icon state.
     */
    function initThemeToggle() {
        var html = document.documentElement;
        var mediaQuery = window.matchMedia
            ? window.matchMedia('(prefers-color-scheme: dark)')
            : null;

        function savedPreference() {
            var v = localStorage.getItem('portal-theme');
            return (v === 'light' || v === 'dark' || v === 'auto') ? v : 'auto';
        }
        function applyAuto() {
            var prefersDark = mediaQuery && mediaQuery.matches;
            html.setAttribute('data-bs-theme', prefersDark ? 'dark' : 'light');
        }

        // When in 'auto' mode, keep the resolved theme in sync with system pref.
        if (mediaQuery && typeof mediaQuery.addEventListener === 'function') {
            mediaQuery.addEventListener('change', function () {
                if (savedPreference() === 'auto') {
                    applyAuto();
                    updateToggleIcons(savedPreference());
                }
            });
        }

        var toggleButtons = document.querySelectorAll('.portal-theme-toggle');
        for (var i = 0; i < toggleButtons.length; i++) {
            toggleButtons[i].addEventListener('click', function () {
                var current = savedPreference();
                var next = (current === 'light')
                    ? 'dark'
                    : (current === 'dark' ? 'auto' : 'light');

                localStorage.setItem('portal-theme', next);
                if (next === 'auto') {
                    applyAuto();
                } else {
                    html.setAttribute('data-bs-theme', next);
                }
                updateToggleIcons(next);
            });
        }

        // Set initial icon state to reflect the saved preference (not resolved)
        updateToggleIcons(savedPreference());
    }

    /**
     * Initialise the colour-blind-safe palette toggle button(s).
     * Two states (on / off). Persists in localStorage as 'portal-cb'.
     * The FOUC script in header.php applies the attribute before paint.
     */
    function initCbToggle() {
        var html = document.documentElement;
        function savedCb() {
            return localStorage.getItem('portal-cb') === 'on';
        }
        function apply(on) {
            if (on) {
                html.setAttribute('data-portal-cb', 'on');
            } else {
                html.removeAttribute('data-portal-cb');
            }
        }

        var buttons = document.querySelectorAll('.portal-cb-toggle');
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].addEventListener('click', function () {
                var next = !savedCb();
                if (next) {
                    localStorage.setItem('portal-cb', 'on');
                } else {
                    localStorage.removeItem('portal-cb');
                }
                apply(next);
                updateCbIcons(next);
            });
        }
        updateCbIcons(savedCb());
    }

    /**
     * Initialise the dyslexia-friendly reading-mode toggle button(s).
     * Two states (on / off). Persists in localStorage as 'portal-read'.
     * The FOUC script in header.php applies the attribute before paint.
     */
    function initReadToggle() {
        var html = document.documentElement;
        function savedRead() {
            return localStorage.getItem('portal-read') === 'on';
        }
        function apply(on) {
            if (on) {
                html.setAttribute('data-portal-read', 'on');
            } else {
                html.removeAttribute('data-portal-read');
            }
        }

        var buttons = document.querySelectorAll('.portal-read-toggle');
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].addEventListener('click', function () {
                var next = !savedRead();
                if (next) {
                    localStorage.setItem('portal-read', 'on');
                } else {
                    localStorage.removeItem('portal-read');
                }
                apply(next);
                updateReadIcons(next);
            });
        }
        updateReadIcons(savedRead());
    }

    /**
     * Write a Display-menu item's visible words, e.g. "Dark mode: Auto" (#1238).
     * The words ARE the button's accessible name, so a screen reader hears the
     * same thing a sighted person reads; there is no separate title or label.
     *
     * @param {string} selector - The toggle's class selector
     * @param {string} label    - The words to show
     */
    function setToggleLabel(selector, label) {
        var spans = document.querySelectorAll(selector + ' [data-portal-label]');
        for (var i = 0; i < spans.length; i++) {
            spans[i].textContent = label;
        }
    }

    /**
     * Build a Display-menu item's words in the page's own language (#1263 F11).
     * The server prints the item's name and its state words as data attributes
     * on the label span (data-label-name, data-label-on, -off, -auto); where a
     * page does not carry them the English words are used, as before.
     *
     * @param {string} selector - The toggle's class selector
     * @param {string} fallbackName - English name when the page printed none
     * @param {string} state - One of 'on', 'off', 'auto'
     * @param {string} fallbackState - English state word when none was printed
     * @returns {string}
     */
    function displayWords(selector, fallbackName, state, fallbackState) {
        var span = document.querySelector(selector + ' [data-portal-label]');
        var name = (span && span.getAttribute('data-label-name')) || fallbackName;
        var word = (span && span.getAttribute('data-label-' + state)) || fallbackState;
        return name + ': ' + word;
    }

    /**
     * Update the theme item's icon and words to reflect the saved preference.
     * Saved preference is one of: 'light', 'dark', 'auto'.
     *
     * @param {string} preference - Saved theme preference (not the resolved value)
     */
    function updateToggleIcons(preference) {
        var icons = { dark: 'fa-solid fa-moon', auto: 'fa-solid fa-circle-half-stroke', light: 'fa-solid fa-sun' };
        var words = { dark: 'On', auto: 'Auto', light: 'Off' };
        var toggleButtons = document.querySelectorAll('.portal-theme-toggle');
        for (var i = 0; i < toggleButtons.length; i++) {
            var icon = toggleButtons[i].querySelector('i');
            if (icon) {
                icon.className = icons[preference] || icons.light;
            }
        }
        var themeState = { dark: 'on', auto: 'auto', light: 'off' }[preference] || 'off';
        setToggleLabel('.portal-theme-toggle', displayWords('.portal-theme-toggle', 'Dark mode', themeState, words[preference] || words.light));
    }

    /**
     * Update the colour-blind item's state and words.
     *
     * @param {boolean} on - Whether CB-safe mode is enabled
     */
    function updateCbIcons(on) {
        var buttons = document.querySelectorAll('.portal-cb-toggle');
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].setAttribute('aria-pressed', on ? 'true' : 'false');
        }
        setToggleLabel('.portal-cb-toggle', displayWords('.portal-cb-toggle', 'Colour-blind colours', on ? 'on' : 'off', on ? 'On' : 'Off'));
    }

    /**
     * Update the reading-mode item's state and words.
     *
     * @param {boolean} on - Whether dyslexia-friendly reading mode is enabled
     */
    function updateReadIcons(on) {
        var buttons = document.querySelectorAll('.portal-read-toggle');
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].setAttribute('aria-pressed', on ? 'true' : 'false');
        }
        setToggleLabel('.portal-read-toggle', displayWords('.portal-read-toggle', 'Easy-read text', on ? 'on' : 'off', on ? 'On' : 'Off'));
    }

    /* ========================================================================
       2. AJAX Helper
       ======================================================================== */

    /**
     * Send a JSON API request with CSRF token support.
     *
     * @param {string}   url      - The API endpoint URL
     * @param {Object}   options  - Request options:
     *   @param {string}  [options.method='GET']  - HTTP method
     *   @param {Object}  [options.body]           - Request body (will be JSON-encoded)
     *   @param {string}  [options.csrfToken]      - CSRF token (auto-read from meta tag if not provided)
     * @param {Function} onSuccess - Callback with parsed JSON response
     * @param {Function} [onError] - Error callback with error message string
     */
    function portalFetch(url, options, onSuccess, onError) {
        options = options || {};
        var method = options.method || 'GET';
        var body = options.body || null;

        var xhr = new XMLHttpRequest();
        xhr.open(method, url, true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        // Add CSRF token header for state-changing requests
        if (method !== 'GET' && method !== 'HEAD') {
            var csrfToken = options.csrfToken || getMetaCsrf();
            if (csrfToken) {
                xhr.setRequestHeader('X-CSRF-Token', csrfToken);
            }

            if (body !== null) {
                xhr.setRequestHeader('Content-Type', 'application/json');
            }
        }

        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) {
                return;
            }

            var response;
            try {
                response = JSON.parse(xhr.responseText);
            } catch (e) {
                if (onError) {
                    onError('Invalid JSON response');
                }
                return;
            }

            // 🔄 Keep the page's anti-forgery token current. The server REPLACES
            //    the token every time it accepts one, so a page that posts more
            //    than once without reloading is left holding a spent one and is
            //    refused on its second post — silently, because the refusal is a
            //    403 most scripts ignore. It runs for a REFUSAL as well as a
            //    success, because a request refused for some other reason after
            //    the check has still spent the token. See #634; the same shape
            //    was live on the live-chat moderation page and the Host Console.
            //
            //    WHAT THIS DOES **NOT** COVER, said plainly because an earlier
            //    version of this comment got it wrong: this runs only for posts
            //    made through portalFetch, and the only caller of that in the
            //    portal is web/_apps/documents/index.php. portal-tour.js,
            //    push-subscribe.js and report-builder.js all use plain fetch(),
            //    so they are NOT corrected by this and must call
            //    Portal.rememberCsrf() on their own answers.
            rememberCsrf(response);

            if (xhr.status >= 200 && xhr.status < 300) {
                if (onSuccess) {
                    onSuccess(response);
                }
            } else {
                if (onError) {
                    onError(response.message || ('HTTP ' + xhr.status));
                }
            }
        };

        if (body !== null && typeof body === 'object') {
            xhr.send(JSON.stringify(body));
        } else {
            xhr.send();
        }
    }

    /**
     * Read the page's current anti-forgery token, from whichever carrier it has.
     *
     * ⚠️ IT ASKS ALL THREE CARRIERS, AND READING ONLY THE META TAG WAS A REAL
     *    FAULT (#768, found by the independent check). The three carriers are
     *    the ones writeCsrf() writes, and a page need not have all of them.
     *
     *    What went wrong when this read the meta tag alone: ONE page —
     *    `admin/host-console/event.php` — takes the shape
     *    `if (rememberCsrf(answer) === true) { csrf = Portal.csrf() || csrf;
     *    return; }` with a fallback below that reads the token straight out of
     *    the answer. On a page with form fields but NO meta tag,
     *    rememberCsrf() reported success (rightly — it had written the fields),
     *    this function then answered empty, `|| csrf` kept the SPENT token, and
     *    the `return` meant the fallback that would have got it right was never
     *    reached. Measured in a real browser on a no-meta fixture: SPENT where
     *    the older code gave FRESH.
     *
     *    ⚠️ BE EXACT ABOUT HOW LIVE THAT IS — a first version of this comment
     *       was not, and overstating harm to justify a change is a fault this
     *       same package corrected once already. **Neither of the two pages
     *       that branch on this answer can actually be in that state**: both
     *       `require` header.php (event.php:97, chat.php:92) and header.php
     *       writes `<meta name="csrf-token">` unconditionally. So the trap is
     *       LATENT, not a live fault — it bites the first page that posts
     *       without that template. And `admin/live/chat.php` is NOT the second
     *       example: it has no `return` and no fallback, it simply carries on
     *       and reloads on a refusal, so an unconditional true could not have
     *       had this effect there at all.
     *
     * ⚠️ THE ORDER IS DELIBERATE, AND IT IS WHAT MAKES THIS WIDENING UNABLE TO
     *    REGRESS ANYTHING. The meta tag is asked FIRST, so **every page that
     *    has one gets exactly the answer it got before**; only pages that used
     *    to get `null` can behave differently. A widening that cannot change
     *    an existing reader is a widening nobody has to audit.
     *
     *    If the carriers ever DISAGREE, the meta tag wins (measured in a
     *    browser). They cannot diverge through this file — writeCsrf() sets
     *    all three in one call — and `check_one_csrf_writer.py` forbids anyone
     *    else writing one, so a disagreement means something outside the rule
     *    wrote a carrier. Preferring the meta tag is then the conservative
     *    answer: it keeps the old behaviour rather than guessing which copy is
     *    fresher, and guessing wrong would hand out a spent token.
     *
     * @returns {string|null} The current token, or null if the page carries none
     */
    function getMetaCsrf() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.getAttribute('content')) {
            return meta.getAttribute('content');
        }
        var field = document.querySelector('input[name="csrf_token"]');
        if (field && field.value) {
            return field.value;
        }
        var carrier = document.querySelector('[data-csrf]');
        if (carrier && carrier.getAttribute('data-csrf')) {
            return carrier.getAttribute('data-csrf');
        }
        return null;
    }

    /**
     * Write a replacement anti-forgery token into EVERY carrier on the page.
     *
     * ⚠️ THE PAGE CARRIES THE TOKEN IN THREE PLACES, AND WRITING ONLY ONE OF
     *    THEM IS THE FAULT THIS FUNCTION EXISTS TO END (#768).
     *
     *    1. `<meta name="csrf-token">`, written by `header.php` on every page.
     *       `Portal.apiRequest`, `portal-tour.js`, `push-subscribe.js`,
     *       `report-builder.js` and `event-hub-upload.js` all read it.
     *    2. Every `input[name="csrf_token"]` — the hidden field in each
     *       ordinary `<form>`. This is the one a person actually loses work
     *       through: the form looks fine and Save is refused.
     *    3. Every `[data-csrf]` element — at present the Translate control
     *       drawn by `_core/templates/translate-control.php`, which keeps its
     *       own copy on the element because one page may carry many controls.
     *
     *    `Auth::verifyCsrf()` REPLACES the token on every acceptance and
     *    `Auth::csrfToken()` is ONE token per session, so after any accepted
     *    post every carrier on the page is stale together. Updating the meta
     *    tag alone left the forms holding a spent token, and the measured cost
     *    was real: on the Host Console, publishing a chat prompt (which goes
     *    through `ApiAuth::requireWrite()` and rotates) then pressing "Send
     *    'We're live'" (#612) was refused and the press was lost.
     *
     *    **FIVE copies of this rule used to exist, not two** — and a first
     *    version of this docblock said two, naming only `event-hub-upload.js`
     *    and `portal-translate.js` while the check eight files away correctly
     *    listed five. A list named after a number is the shape that goes
     *    stale, in the package whose whole subject is copies drifting apart.
     *    The five: `rememberCsrf()` here (the meta tag only), `syncCsrf()` in
     *    `event-hub-upload.js` and again in `report-builder.js` (tag and
     *    fields), `storeToken()` in `api-docs/index.php` (the tag), and
     *    `shareToken()` in `portal-translate.js` (all three, one answer shape).
     *    Each was written because this function was incomplete rather than
     *    because sharing was wrong. **Do not write a sixth: extend this one.**
     *
     * Nothing is written when there is no token. An answer carrying none must
     * never blank a carrier, or the next post would send nothing at all; a
     * token is only ever replaced by another token.
     *
     * @param {string} token - The replacement token
     * @returns {boolean} True when a token was written somewhere
     */
    function writeCsrf(token) {
        if (typeof token !== 'string' || token === '') {
            return false;
        }

        var written = false;
        var index;

        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            meta.setAttribute('content', token);
            written = true;
        }

        var fields = document.querySelectorAll('input[name="csrf_token"]');
        for (index = 0; index < fields.length; index += 1) {
            fields[index].value = token;
            written = true;
        }

        var carriers = document.querySelectorAll('[data-csrf]');
        for (index = 0; index < carriers.length; index += 1) {
            carriers[index].setAttribute('data-csrf', token);
            written = true;
        }

        return written;
    }

    /**
     * Store a replacement anti-forgery token from an answer, if it carries one.
     *
     * THREE shapes are accepted, because the portal really does answer in three
     * ways: the `meta.csrfToken` of an ApiResponse envelope; a plain top-level
     * `csrfToken` from a handler that answers with bare JSON; and a top-level
     * `csrf_token`, the older spelling, which is what the two push handlers
     * (push/api/subscribe.php and unsubscribe.php) send. The third was missed
     * at first and those two handlers' replacement tokens were being thrown
     * away. Anything else is left alone.
     *
     * ⚠️ THE ANSWER MEANS "A TOKEN WAS FOUND **AND WRITTEN SOMEWHERE**", AND
     *    BOTH HALVES MATTER. It used to answer false whenever the page had no
     *    meta tag, even though a token had been found — so a page carrying only
     *    forms stored nothing and reported nothing to store. It now hands back
     *    writeCsrf()'s own answer, so a page with NO carrier at all still gets
     *    false, which is the truth and is what the two callers below need.
     *
     *    **A first version of this returned true unconditionally once a token
     *    was found, and that was wrong in a way worth recording.** ONE page —
     *    `admin/host-console/event.php` — takes the shape
     *    `if (rememberCsrf(answer) === true) { csrf = Portal.csrf() || csrf;
     *    return; }` with a fallback beneath that reads the token out of the
     *    answer itself. An unconditional true sent it down the first branch on
     *    a page that had stored nothing, so it kept a SPENT token and the
     *    `return` stopped the fallback ever running. **The trap is LATENT, not
     *    live** — that page requires header.php, which writes the meta tag
     *    unconditionally, so it cannot reach the state; it would bite the
     *    first page that posts without that template. And `admin/live/chat.php`
     *    is NOT a second example: it has no `return` and no fallback, it
     *    carries on and reloads on a refusal.
     *
     *    (All of that was corrected in `getMetaCsrf()`'s docblock a round
     *    earlier and left wrong HERE, 120 lines away — the instance fixed, the
     *    class left open. A document asserting a fix while still stating the
     *    thing it fixed is worse than one that says nothing, because the next
     *    reader stops looking.) The comment beside it
     *    claimed the wider answer was "strictly better"; measured in a real
     *    browser it was strictly worse on exactly the edge the change created.
     *    Two things fix it together: this honest answer, and `Portal.csrf()`
     *    now reading every carrier rather than the meta tag alone.
     *
     * @param {Object} response - Parsed JSON answer from the portal
     * @returns {boolean} True when a token was found AND written to a carrier
     */
    function rememberCsrf(response) {
        if (!response || typeof response !== 'object') {
            return false;
        }

        // Checked in order, and each one only when the one before it yielded
        // nothing — so an envelope whose meta carries no token can still be
        // read for a top-level one, rather than stopping at the envelope.
        var token = null;
        if (response.meta && typeof response.meta.csrfToken === 'string' && response.meta.csrfToken !== '') {
            token = response.meta.csrfToken;
        }
        if (!token && typeof response.csrfToken === 'string') {
            token = response.csrfToken;
        }
        if (!token && typeof response.csrf_token === 'string') {
            token = response.csrf_token;
        }

        // An empty string is not a token. Treat it as nothing rather than
        // writing it into a carrier.
        if (!token) {
            return false;
        }

        // Hand back whether it was really stored, not merely whether it was
        // found. See the warning above for what an unconditional true cost.
        return writeCsrf(token);
    }

    /* ========================================================================
       3. File Dropzone
       ======================================================================== */

    /**
     * Initialise all file dropzones on the page.
     * Adds drag-and-drop visual feedback (the .dragover class).
     */
    function initDropzones() {
        var dropzones = document.querySelectorAll('.portal-dropzone');

        for (var i = 0; i < dropzones.length; i++) {
            (function (zone) {
                zone.addEventListener('dragenter', function (e) {
                    e.preventDefault();
                    zone.classList.add('dragover');
                });

                zone.addEventListener('dragover', function (e) {
                    e.preventDefault();
                    zone.classList.add('dragover');
                });

                zone.addEventListener('dragleave', function () {
                    zone.classList.remove('dragover');
                });

                zone.addEventListener('drop', function () {
                    zone.classList.remove('dragover');
                });
            })(dropzones[i]);
        }
    }

    /* ========================================================================
       4. Toast Notifications
       ======================================================================== */

    /**
     * Display a Bootstrap toast notification.
     *
     * @param {string} message - The message to display
     * @param {string} [type='info'] - Type: 'success', 'danger', 'warning', 'info'
     * @param {number} [duration=4000] - Auto-hide delay in milliseconds
     */
    function showToast(message, type, duration) {
        type = type || 'info';
        duration = duration || 4000;

        // Create the toast container if it doesn't exist
        var container = document.getElementById('portal-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'portal-toast-container';
            container.className = 'toast-container position-fixed bottom-0 end-0 p-3';
            container.style.zIndex = '9999';
            document.body.appendChild(container);
        }

        // Build the toast element
        var toast = document.createElement('div');
        toast.className = 'toast align-items-center text-bg-' + type + ' border-0';
        // M22 (#1263): a success or a note is announced politely; only a problem or a warning
        // interrupts. It said "alert" / "assertive" for everything, so "Saved" cut across
        // whatever a screen reader was reading.
        var urgent = (type === 'danger' || type === 'warning');
        toast.setAttribute('role', urgent === true ? 'alert' : 'status');
        toast.setAttribute('aria-live', urgent === true ? 'assertive' : 'polite');
        toast.setAttribute('aria-atomic', 'true');

        toast.innerHTML =
            '<div class="d-flex">' +
                '<div class="toast-body">' + escapeHtml(message) + '</div>' +
                '<button type="button" class="btn-close btn-close-white me-2 m-auto" ' +
                    'data-bs-dismiss="toast" aria-label="Close"></button>' +
            '</div>';

        container.appendChild(toast);

        // Show via Bootstrap Toast API (if available) or simple timeout
        if (typeof bootstrap !== 'undefined' && bootstrap.Toast) {
            var bsToast = new bootstrap.Toast(toast, { delay: duration });
            bsToast.show();

            toast.addEventListener('hidden.bs.toast', function () {
                toast.remove();
            });
        } else {
            toast.style.display = 'block';
            toast.style.opacity = '1';
            setTimeout(function () {
                toast.remove();
            }, duration);
        }
    }

    /**
     * Escape HTML entities to prevent XSS in dynamic content.
     *
     * @param {string} text - Raw text to escape
     * @returns {string} HTML-safe string
     */
    function escapeHtml(text) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(text));
        return div.innerHTML;
    }

    /* ========================================================================
       4b. Password Strength Meter
       ------------------------------------------------------------------------
       Attaches to any <input type="password" data-portal-password-input>.
       A sibling [data-portal-password-meter] element receives the live
       strength score (0-5) as a Bootstrap progress bar + label.

       Scoring (mirrors Auth::passwordPolicy on the server):
         +1 length >= minLength (from input minlength, fallback 12)
         +1 contains lowercase
         +1 contains uppercase
         +1 contains digit
         +1 contains symbol
       Range 0-5 -> mapped to {0,20,40,60,80,100}% bar.
       ======================================================================== */
    function scorePassword(value, minLength) {
        if (!value) {
            return 0;
        }
        var s = 0;
        if (value.length >= minLength) { s += 1; }
        if (/[a-z]/.test(value))        { s += 1; }
        if (/[A-Z]/.test(value))        { s += 1; }
        if (/[0-9]/.test(value))        { s += 1; }
        if (/[^a-zA-Z0-9]/.test(value)) { s += 1; }
        return s;
    }

    function strengthClassAndLabel(score) {
        if (score <= 1) { return ['bg-danger',  'Very weak']; }
        if (score === 2) { return ['bg-danger',  'Weak']; }
        if (score === 3) { return ['bg-warning', 'Fair']; }
        if (score === 4) { return ['bg-info',    'Strong']; }
        return ['bg-success', 'Very strong'];
    }

    function initPasswordMeters() {
        var inputs = document.querySelectorAll('input[data-portal-password-input]');
        inputs.forEach(function (input) {
            // Find the closest container that also holds the meter element
            var meter = null;
            var scope = input.closest('.mb-3, .col-md-6, form') || input.parentNode;
            if (scope) {
                meter = scope.querySelector('[data-portal-password-meter]');
            }
            if (!meter) {
                return;
            }
            var bar = meter.querySelector('.progress-bar');
            var lbl = meter.querySelector('[data-portal-password-meter-label]');
            if (!bar) { return; }

            var minLength = parseInt(input.getAttribute('minlength'), 10);
            if (!minLength || minLength < 1) { minLength = 12; }

            input.addEventListener('input', function () {
                var value = input.value || '';
                if (value === '') {
                    meter.hidden = true;
                    bar.style.width = '0%';
                    bar.className = 'progress-bar';
                    if (lbl) { lbl.textContent = 'Password strength'; }
                    return;
                }
                meter.hidden = false;
                var score = scorePassword(value, minLength);
                var pct = Math.round((score / 5) * 100);
                var sl = strengthClassAndLabel(score);
                bar.style.width = pct + '%';
                bar.className = 'progress-bar ' + sl[0];
                bar.setAttribute('aria-valuenow', String(pct));
                if (lbl) { lbl.textContent = 'Password strength: ' + sl[1]; }
            });
        });
    }

    /**
     * Small member-shell behaviours (#1263 F14, F16).
     *  - The welcome card's "Hide this" is remembered in THIS browser only (localStorage, like
     *    the theme); nothing is stored on the server, so an erasure has nothing to reach.
     *  - The error pages' "Go back" button is drawn hidden and shown only when there is
     *    somewhere to go back to. It uses history, never a Referer or a javascript: address.
     */
    function initMemberShell() {
        var welcome = document.querySelector('[data-portal-welcome]');
        if (welcome) {
            try {
                if (localStorage.getItem('portal-welcome-hidden') === '1') {
                    welcome.hidden = true;
                }
            } catch (e) { /* storage blocked: the card simply stays */ }
            var hide = welcome.querySelector('[data-portal-welcome-hide]');
            if (hide) {
                hide.addEventListener('click', function () {
                    welcome.hidden = true;
                    try { localStorage.setItem('portal-welcome-hidden', '1'); } catch (e) { /* ignore */ }
                });
            }
        }
        var back = document.querySelector('[data-portal-go-back]');
        if (back && window.history.length > 1) {
            back.hidden = false;
            back.addEventListener('click', function () { window.history.back(); });
        }
    }

    /* ========================================================================
       5. Initialisation
       ======================================================================== */

    // Run on DOMContentLoaded
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            initThemeToggle();
            initCbToggle();
            initReadToggle();
            initDropzones();
            initPasswordMeters();
            initMemberShell();
        });
    } else {
        initThemeToggle();
        initCbToggle();
        initReadToggle();
        initDropzones();
        initPasswordMeters();
        initMemberShell();
    }

    /* ========================================================================
       5a. Portal.url() — an address inside the organisation being looked at
       ======================================================================== */

    /**
     * The address of a portal page, for a script FILE to ask for.
     *
     *     fetch(Portal.url('api/tours/active'))
     *
     * WHY IT EXISTS (#536). One installation can serve several
     * organisations, told apart by the first part of the address:
     * "/north/calendar" is the North organisation's calendar. A script file
     * is the same file for every organisation and has no PHP in it, so it
     * cannot know that part. An address written out bare in a script
     * ("/api/tours/active") therefore asked the DEFAULT organisation,
     * whichever one the person was looking at.
     *
     * HOW IT KNOWS. The page header prints the organisation's front address
     * once, as <meta name="portal-base" content="/north/">. This puts the
     * page's name after it. On an ordinary installation the tag is not
     * printed at all, and a missing tag means "/", so the answer there is
     * the plain address, exactly as before.
     *
     * The tag is read each time, not once when this file loads: it costs
     * nothing, and a script that runs before the header has been read in
     * full cannot be left holding the wrong answer.
     *
     * WHAT IT CANNOT DO
     *   - It does not check that the page exists.
     *   - On a page that prints its own <head> without the shared header
     *     there is no tag, so it gives the plain address. Such a page must
     *     print the tag itself.
     *   - It is for the portal's own pages only. Do not use it for a file
     *     under /assets/, or any other real file in the web folder: the web
     *     server answers those itself and an organisation's part in front
     *     would break them.
     *   - It is not a filter for text a visitor typed. It refuses the two
     *     shapes below; it does not judge anything else about a route.
     *
     * WHAT IT REFUSES, AND WHY. The answer always starts with one "/", so
     * that it is an address on THIS site. Three kinds of character straight
     * after that "/" would make a browser read it as ANOTHER site: a second
     * "/" ("//host"), a backslash (browsers read "\" as "/"), and a tab,
     * line break or other control character (browsers drop those, so
     * "/<tab>/host" is "//host" too). So:
     *   - a tag whose content does not start with exactly one "/" followed
     *     by something harmless is not believed, and the answer is built as
     *     if there were no tag;
     *   - a route that starts that way (once its leading "/" are taken
     *     off) is refused, and the answer is the organisation's front page.
     * This used to believe both. No caller passes a visitor's text today,
     * and the page's own policy blocks requests to other sites, so nothing
     * could use it; the refusal is here so that it stays that way.
     *
     * @param {string} route  The page's address, with or without a leading
     *                        "/", and with any "?…" it needs.
     * @returns {string}      The address to ask for.
     */
    function portalUrl(route) {
        var tag  = document.querySelector('meta[name="portal-base"]');
        var base = tag !== null ? (tag.getAttribute('content') || '/') : '/';
        if (/^\/(?![\/\\\u0000-\u001f\u007f])/.test(base) === false) {
            base = '/';
        }
        var page = String(route).replace(/^\/+/, '');
        if (/^[\\\u0000-\u001f\u007f]/.test(page) === true) {
            page = '';
        }

        // Exactly one "/" between the two, however either was written.
        return base.replace(/\/+$/, '') + '/' + page;
    }

    // Expose public API on window.Portal
    window.Portal = window.Portal || {};
    window.Portal.url = portalUrl;
    window.Portal.fetch = portalFetch;
    window.Portal.toast = showToast;
    // 🔄 Published so a page that posts with its own `fetch()` — rather than
    //    through Portal.fetch above — still keeps the anti-forgery token
    //    current without writing its own copy of this. Read the token with
    //    Portal.csrf() AT THE MOMENT OF POSTING, never once at page load, and
    //    hand every answer to Portal.rememberCsrf(). See #634.
    //
    //    Portal.writeCsrf(token) is for the caller that has already pulled the
    //    token out of an answer shape this file does not know. It is the ONE
    //    place the three carriers are written (#768) — the meta tag, every
    //    form's hidden field, and every [data-csrf] element. A caller that
    //    writes a carrier itself is a fourth copy waiting to go stale; extend
    //    writeCsrf instead.
    window.Portal.csrf = getMetaCsrf;
    window.Portal.rememberCsrf = rememberCsrf;
    window.Portal.writeCsrf = writeCsrf;
})();
