<?php
// Path: _core/Auth.php
/**
 * -----------------------------------------------------------------------------
 * Portal Core Auth 🔑
 * -----------------------------------------------------------------------------
 * Unified authentication helper – wraps Microsoft 365 OAuth, Google OAuth,
 * local accounts, WebAuthn/PassKeys, and account linking. Provides session
 * management, role checks, CSRF token utilities, and rate limiting integration.
 *
 * Public methods:
 *   Auth::check()                  → bool   – is user logged in?
 *   Auth::requireLogin()           → void   – redirect if not logged in
 *   Auth::ensureSession()          → void   – start session with secure params
 *   Auth::loginMS365()             → void   – begin MS OAuth flow (dormant until configured)
 *   Auth::callbackMS365()          → void   – handle OAuth redirect & verify JWT
 *   Auth::loginGoogle()            → void   – begin Google OAuth flow
 *   Auth::callbackGoogle()         → void   – handle Google OAuth redirect
 *   Auth::loginLocal($id, $pw)     → bool   – authenticate with username/email + password
 *   Auth::validatePassword($pw)    → array  – check password against policy
 *   Auth::isMS365Configured()      → bool   – are MS365 OAuth credentials set?
 *   Auth::isGoogleConfigured()     → bool   – are Google OAuth credentials set?
 *   Auth::linkAccount(...)         → bool   – link an external provider to a user
 *   Auth::unlinkAccount(...)       → bool   – remove a provider link (safety-checked)
 *   Auth::getLinkedAccounts(...)   → array  – list linked providers for a user
 *   Auth::countLoginMethods(...)   → int    – count available login methods
 *   Auth::logout()                 → void   – destroy session, clear offline copies (#507)
 *   Auth::csrfToken()              → string – get / create CSRF token
 *   Auth::verifyCsrf($tok)         → bool   – compare token constant-time
 *   Auth::curlPost($url, $data)    → ?string – HTTP POST via cURL
 *   Auth::isCoordinatorOf($id)     → bool   – event coordinator check (#341)
 *   Auth::isEventTeamMember($id)   → bool   – event team hub view check (#386)
 *   Auth::encrypt($plain)          → string – encrypt a secret (TOTP, etc.)
 *   Auth::decrypt($encoded)        → string – decrypt a secret ('' on failure)
 *   Auth::userRequires2fa($id)     → bool   – does this user have TOTP enabled?
 *   Auth::deviceIsTrusted($id)     → bool   – is this browser a trusted device?
 *
 * @see       https://owasp.org/www-community/controls/Session_Management_Cheat_Sheet
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

use RuntimeException;
use SimpleJWT\JWT as SimpleJWT;

class Auth
{
    /* ====================================================================== */
    /* Offline copies (#507)                                                  */
    /* ====================================================================== */

    /**
     * The response header that tells the portal's service worker
     * (web/public_html/sw.js) it may keep a copy of this page for offline use.
     * The worker keeps a page ONLY when this header says "allow". The same
     * name is written in sw.js (OFFLINE_COPY_HEADER) and in the sign-out page
     * script in logout(); change all three together.
     */
    private const OFFLINE_COPY_HEADER = 'X-Offline-Copy';

    /**
     * Session entries that say nothing about who the visitor is. A page is
     * marked as safe to keep offline only when the session holds NOTHING
     * except these.
     *
     * Why a list of harmless entries, and not a list of "signed in" ones:
     * being identified is not only `user_id`. A half-finished two-step
     * sign-in holds `2fa_user_id`, and the Asset Tracker kiosk holds
     * `kiosk_user_id` without any `user_id` at all. A list of "signed in"
     * entries would silently miss the next feature to add its own. With this
     * list, an entry nobody has thought about makes pages NOT kept offline —
     * a small loss of convenience instead of a leak.
     *
     * Checked against every `$_SESSION[...]` name in web/ on 14 September 2026:
     *   csrf_token      the form token every visitor gets
     *   login_redirect  where to go back to after signing in
     *   oauth_state     a random value for a Microsoft or Google sign-in in progress
     *   portal_locale   the language a visitor chose
     *   active_site_id  which organisation's pages are being shown (session
     *                   mode: the one the person chose; see setSessionSiteId())
     * Flash messages are deliberately NOT here, because they can repeat back
     * what a visitor typed. But what that achieves is narrower than it sounds:
     * the decision is made when the headers are sent, so a flash that is STILL
     * in the session at that moment stops the page being kept. Most pages read
     * and remove their flash before they send any output (for example
     * projects/view.php and assets/kiosk.php), and a page like that IS kept.
     * No harm was found on 14 September 2026, because the public flash texts
     * found are fixed wording with nothing the visitor typed, but do not rely
     * on this list to keep a flash out of the offline store. (An earlier
     * version of this comment said a page carrying a flash "is not kept"; an
     * independent check showed that was not true.)
     *
     * `reauth_proof` (#731) is deliberately NOT on this list, and the list's
     * own design is what makes that the right answer: a proof of a fresh
     * sign-in holds the ACCOUNT NUMBER it was recorded for, so it says exactly
     * what this list is about. Being left off means a page is not kept offline
     * while a proof is in the session, which is the small loss of convenience
     * the comment above describes. **In practice it changes nothing**, said
     * plainly rather than claimed as a protection: a proof only ever exists
     * alongside `user_id` or `2fa_user_id`, neither of which is on this list
     * either, so such a page was never kept offline anyway.
     *
     * `sign_in_version` (#598, SIGN_IN_VERSION_KEY) is left off for the same
     * reason and with the same "changes nothing in practice": it is written
     * only by a sign-in, beside `user_id` or `2fa_user_id`. Where it outlives
     * one (a two-factor step abandoned part-way), a page is not kept offline,
     * which is the safe direction.
     *
     * @var list<string>
     */
    private const SESSION_KEYS_SAFE_TO_KEEP_OFFLINE = [
        'csrf_token',
        'login_redirect',
        'oauth_state',
        'portal_locale',
        'active_site_id',
    ];

    /** True once the header decision below has been registered for this request. */
    private static bool $offlineCopyDecisionRegistered = false;

    /**
     * Arrange for every response to say whether the service worker may keep it.
     *
     * WHY IT IS DONE HERE, AND AT THE LAST MOMENT
     * web/public_html/index.php calls ensureSession() for every request that
     * reaches the front controller, before any page runs — and pages that call
     * requireLogin() come through ensureSession() as well. So this is the one
     * place that covers every signed-in page, including pages that do not use
     * the shared header template (downloads, sign-in steps, JSON answers).
     *
     * The decision itself is made just before the headers leave, using PHP's
     * header_register_callback(), not now. A request can change who is signed
     * in part way through (signing in, signing out, a kiosk PIN), and deciding
     * at the start would label such a response by the wrong state.
     *
     * TRIED AND REJECTED
     *   - web/_core/templates/header.php: only pages that use the template run
     *     it, so a signed-in page that does not would go unmarked.
     *   - web/public_html/index.php: runs for every page, but before the page,
     *     so it would label by the state at the start of the request.
     *   - Relying on the Cache-Control no-store that PHP already sends: PHP
     *     sends it on public pages too, so it cannot tell the two apart.
     *
     * WHAT IT CANNOT DO
     *   - PHP keeps only ONE such callback per request; registering another
     *     anywhere replaces this one without warning. If that happens, TWO
     *     things stop being sent. The first is the "allow" marker, so the
     *     worker then keeps no pages at all and offline public pages stop
     *     working. The second is `Vary: *` (added in round 2, see
     *     oldServiceWorkerWouldStore()), so a browser still running a worker
     *     from before #507 could again store a signed-in page that finishes
     *     downloading after sign-out — the very race this class exists to
     *     close. A scratch test on 15 September 2026 confirmed neither header
     *     is sent once a second callback replaces this one. (None of web/
     *     registered one when this was written.)
     *   - Responses that never start a session (for example a file under
     *     /assets/, which the web server serves with no PHP at all) get no
     *     marker, so they are not kept. (The example here used to be
     *     /api-docs/. That page now loads the portal and starts a session
     *     like any other public page.)
     *
     * @return void
     */
    private static function registerOfflineCopyDecision(): void
    {
        if (self::$offlineCopyDecisionRegistered === true || headers_sent() === true) {
            return;
        }
        self::$offlineCopyDecisionRegistered = header_register_callback(static function (): void {
            self::sendOfflineCopyHeaders();
        });
    }

    /**
     * Runs as the headers are about to be sent. Marks a page built for an
     * unidentified visitor as keepable. For an identified visitor it makes
     * sure the response carries "no-store" or "private" — normally
     * "no-store" is already there from PHP's session start, and "private"
     * is added only when a page replaced that with its own value — and
     * adds `Vary: *` where a service worker from before #507 would
     * otherwise store it (see oldServiceWorkerWouldStore()).
     *
     * 🛡️ Codex catch-up C3 (20 September 2026): this doc comment used to
     *    say an identified visitor's response "carries private", which
     *    overstated what the code below actually does — the loop further
     *    down RETURNS as soon as it finds "private" OR "no-store" already
     *    on the response, which is the NORMAL case (PHP's own session
     *    start sends "no-store" on every page). "private" is only ever
     *    added as a fallback, for the rarer page that replaced that
     *    default with a Cache-Control value of its own. Worth writing
     *    down: a comment that promises more than the code delivers is
     *    exactly the fault this entry exists to fix.
     *
     * @return void
     */
    private static function sendOfflineCopyHeaders(): void
    {
        // 🧹 Whatever happened earlier in the request, only this decision counts.
        header_remove(self::OFFLINE_COPY_HEADER);

        // 🔍 No session loaded means we cannot know who this was for: say nothing.
        $sessionKeys = (isset($_SESSION) === true && is_array($_SESSION) === true) ? array_keys($_SESSION) : null;

        if ($sessionKeys !== null
            && array_diff($sessionKeys, self::SESSION_KEYS_SAFE_TO_KEEP_OFFLINE) === []
        ) {
            header(self::OFFLINE_COPY_HEADER . ': allow');
            return;
        }

        if ($sessionKeys === null) {
            return;
        }

        // 🚫 An identified visitor: make sure no service worker at all can store
        //    this response, however late it finishes downloading (see
        //    oldServiceWorkerWouldStore() for why, and why not on everything).
        //    The one exception is the portal's fixed offline page (see
        //    offlinePageAnswered()): refusing it emptied the worker's whole
        //    install list on servers that send /offline/ through PHP.
        if (self::oldServiceWorkerWouldStore() === true && self::offlinePageAnswered() === false) {
            header('Vary: *', false);
        }

        // 🔒 An identified visitor. PHP's session start normally already sent
        //    "no-store", but a page may have replaced it with its own value
        //    ("no-cache, must-revalidate" on a download, "public, max-age" on
        //    media). Add "private" beside such a value — as a second header
        //    line, so the page's own directives are kept — which tells shared
        //    caches and the service worker alike not to keep it.
        foreach (headers_list() as $line) {
            if (stripos($line, 'Cache-Control:') === 0
                && (stripos($line, 'private') !== false || stripos($line, 'no-store') !== false)
            ) {
                return;
            }
        }
        header('Cache-Control: private', false);
    }

    /**
     * Would a service worker from BEFORE #507 store this response? Asked only
     * for a response to an identified visitor; a yes adds `Vary: *`.
     *
     * WHAT WAS WRONG (found by the Codex review of #507): the sign-out page
     * deletes stored signed-in pages, but a worker from before #507 stores a
     * page without waiting for it, and the copy only lands once the whole page
     * has downloaded. So a signed-in page still downloading in another tab
     * could land AFTER the sign-out page had finished deleting, and that old
     * worker then showed it offline. Reproduced on 14 September 2026 in Edge
     * 153 and in Playwright's Firefox 155 and WebKit 26.6 builds, with a second
     * tab whose page finished downloading seven seconds after sign-out.
     *
     * WHY `Vary: *` CLOSES IT: the Cache Storage standard makes the browser
     * refuse to store any response whose Vary header contains "*" — put(),
     * add() and addAll() all fail with an error, whichever worker calls them
     * (add() was seen refused this way in Edge 153, Firefox 155 and WebKit
     * 26.6 on 15 September 2026). The refusal
     * happens inside the browser, when the copy would be written, so it does
     * not matter which worker version is running, when the download finishes,
     * or whether the current sw.js can be fetched. The sign-out page then only
     * has to delete what was stored before the portal started sending this.
     * Of the pages built for a signed-in visitor among those older copies, it
     * deletes all but one, which it cannot tell apart from the offline page:
     * see the last bullet under "WHAT IT CANNOT DO" below.
     *
     * WHY IT MUST STAY EVEN ONCE NO OLD WORKER IS LEFT: a worker from after
     * #507 refuses these responses in its FETCH handler (mayKeepCopy() in
     * sw.js wants the "allow" marker on a page and turns away anything
     * "private"). But its INSTALL step stores each file on its list with
     * cache.add(), and cache.add() does not look at Cache-Control at all. So
     * for the install list, `Vary: *` is the only thing that stops a
     * signed-in page being stored. On a server that sends /offline/ through
     * PHP, that page is the dashboard of an organisation whose site key is
     * "offline".
     * WHAT THIS COMMENT USED TO SAY, AND WHY IT WAS WRONG: that the "private"
     * added below already protected a current worker, so this header was
     * only for older ones. Tested 15 September 2026: with only the `Vary: *`
     * line switched off and "private" still sent, Edge 153 stored that
     * signed-in dashboard at install time, kept it after sign-out and showed
     * it offline with the person's name. A scratch probe the same day stored
     * a "no-store, private" page through cache.add() in Edge 153, Firefox 155
     * and WebKit 26.6, and refused the same page carrying `Vary: *` in all
     * three. Removing this header, even once old workers are gone, reopens
     * that leak.
     *
     * WHICH RESPONSES: every response an old worker would store, plus some it
     * would not. It ignores the request method (the old worker only handles
     * GET), the old worker's /api/ exclusion, and the response status (the old
     * worker stores only successful answers). It also finds text/html anywhere
     * in the Content-Type, ignoring case. The old worker's own test also looks
     * anywhere in the value (indexOf('text/html') !== -1), but it is
     * case-sensitive. Matching
     * extra responses is harmless: they lose only ordinary browser-cache
     * reuse, and they are already "no-store" or "private". Do not narrow this
     * to fit the old worker exactly — a response it misses can still be
     * stored and shown after sign-out.
     *
     * History: an earlier version of the Content-Type check looked only at
     * the START of the value, which missed a Content-Type such as
     * "application/octet-stream; note=text/html" (found with a scratch
     * php-cgi probe on 15 September 2026). No page in web/ actually sends a
     * value shaped like that, so this was a comment-accuracy point, not a
     * live fault — but the check should not depend on staying lucky.
     *
     * It keeps every web page (text/html) through the old worker's
     * network-first path, and ANY response through its cache-first path when
     * the address starts with /assets/ or ends in a static file ending —
     * copied from the old worker's OWN rules, which are frozen (that worker's
     * code never changes again), so repeating them here is safe. The Asset
     * Tracker's signed-in downloads (/assets/labels-pdf,
     * /assets/resource-download) are the non-page responses this catches.
     * (Its label images are answered at /api/assets/qr, and an old worker
     * never stores anything under /api/.) A missing Content-Type counts as a
     * page, because text/html is what PHP sends when a page sets none.
     *
     * TRIED AND REJECTED
     *   - `Vary: *` on EVERY response for an identified visitor. Simpler to
     *     state, but Vary: * also stops the browser's ordinary cache reusing a
     *     response, and some signed-in responses rely on that: photos
     *     (Photos.php, "private, max-age=3600"), QR codes and the calendar feed.
     *     An old worker never stores those (they are not pages and not under
     *     /assets/), so they would lose their caching for no gain.
     *   - Replacing the old worker during sign-out instead (see logout()).
     *
     * WHAT IT CANNOT DO
     *   - It relies on the Vary header reaching the browser unchanged. Apache
     *     adding its own value (for example "Accept-Encoding" from compression)
     *     is fine, because the "*" stays in the list. A proxy or content delivery
     *     network in front of the portal that removed the header would reopen
     *     the gap; none was tested.
     *   - It cannot remove copies stored before the portal started sending it.
     *     The sign-out page and sw.js's activate handler remove those, with
     *     ONE exception that neither removes: a copy stored at '/offline/' by
     *     the CURRENT worker's install step while an older Auth.php (from
     *     before #507, so sending no `Vary: *`) was still live. For an
     *     organisation whose site key is "offline", on a server that sends
     *     /offline/ through PHP, that copy is the signed-in dashboard, with
     *     the person's name on it. The sign-out page keeps it on purpose,
     *     because it cannot tell it from the offline page: both sit under
     *     the same address, and the three headers the sign-out page reads
     *     (Content-Type, Cache-Control and the marker) are the same on both:
     *     text/html, the session's no-store, no marker. Neither carries
     *     `Vary: *`, which is why the browser stored them. Other headers do
     *     differ today (the shared page template gives the dashboard a
     *     Content-Security-Policy and removes X-Powered-By; the offline page
     *     uses no template, so it has neither change; seen 17 September 2026
     *     with curl, and in the copies Edge, Firefox and WebKit stored), but
     *     a rule built on them would not be safe: a web server can add a
     *     policy header to every response, the branding.hidePoweredBy
     *     setting removes X-Powered-By everywhere, and on such a server
     *     bootstrap.php already sends Strict-Transport-Security to both over
     *     HTTPS. Such a rule would one day delete the real offline page at
     *     every sign-out, with nothing logged. Only the body tells them
     *     apart, and the sign-out page reads no bodies; a body check was
     *     rejected too, because it would need fixed wording inside the
     *     offline page, and a later edit to that page would then delete it
     *     at every sign-out in the same silent way.
     *     The activate handler leaves it because it deletes only the stores
     *     of OTHER worker versions, and this copy sits in the current one. It
     *     is only certain to go when CACHE_VERSION next changes, because the
     *     new worker's activate handler then deletes the whole old store.
     *     What it costs, and the proper fix (refusing such site keys where
     *     they are saved), are in the comment above the echo in logout().
     *
     * @see https://w3c.github.io/ServiceWorker/#cache-put (a Vary value of "*"
     *      makes put() reject with a TypeError)
     * @return bool
     */
    private static function oldServiceWorkerWouldStore(): bool
    {
        $contentType = null;
        foreach (headers_list() as $line) {
            if (stripos($line, 'Content-Type:') === 0) {
                $contentType = strtolower(trim(substr($line, strlen('Content-Type:'))));
            }
        }
        if ($contentType === null || str_contains($contentType, 'text/html') === true) {
            return true;
        }

        // 📋 The same file endings as isStaticAsset() in the pre-#507 sw.js.
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (is_string($path) === false) {
            return false;
        }
        return str_starts_with($path, '/assets/') === true
            || preg_match('/\.(css|js|png|jpg|jpeg|gif|svg|ico|woff2?|ttf|eot|webp)$/i', $path) === 1;
    }

    /**
     * Has PHP included the portal's own fixed offline page
     * (web/public_html/offline/index.php) at any point while building this
     * response? Today that means this response IS the offline page, because
     * only Router.php includes that file, and only to answer the 'offline'
     * route. Asked only right before adding `Vary: *` to a response for an
     * identified visitor — see sendOfflineCopyHeaders().
     *
     * WHAT WAS WRONG: on a server that sends /offline/ through the front
     * controller (for example nginx with try_files, which sw.js says it
     * supports), a signed-in visitor's copy of the offline page got
     * `Vary: *` like any other page. The worker's install step then fetched
     * its whole list with ONE cache.addAll() call, and addAll() is all-or-
     * nothing: that single refused response emptied the whole list, so
     * nothing was stored offline at all — not the offline page, not
     * portal.css or portal.js, not the manifest. The .catch on the install
     * step hid the failure, so nothing anywhere showed it had happened.
     * (sw.js now stores each file on its own, with cache.add(). Without this
     * exemption only the offline page itself would now be lost, but that is
     * still the page the worker exists to show.)
     * Reproduced 15 September 2026 in Edge 153 and in Playwright's Firefox
     * 155 and WebKit 26.6 builds.
     *
     * WHY EXEMPTING IT IS SAFE: web/public_html/offline/index.php is fixed
     * text. It reads no session and no database — the same reason sw.js
     * already stores it at install time with no check at all.
     *
     * WHY IT CHECKS THE FILE THAT RAN, NOT THE ADDRESS: with path-prefix
     * multi-site, an organisation whose site key is "offline" gets its OWN
     * signed-in dashboard at /offline/ — Router::extractPath() strips the
     * site key from the front of the address before routing, so that
     * address no longer means "the portal's shared offline page" for that
     * organisation. An address-only rule would exempt that dashboard from
     * `Vary: *` too, and that dashboard DOES say who is signed in.
     * Reproduced in Edge, Firefox and WebKit on 15 September 2026: with an
     * address-only exemption, that signed-in dashboard was stored at install
     * time and went on being shown offline — with the visitor's name on it —
     * even after sign-out.
     *
     * TRIED AND REJECTED
     *   - Comparing the request address to '/offline' / '/offline/': the leak
     *     above.
     *   - Comparing BOTH the address and the file: the file check alone is
     *     what makes this safe. A second, separate copy of the address here
     *     would only be able to go stale, and staleness in this direction
     *     (the address check passing when the file check would have failed)
     *     is exactly the leak above.
     *   - Asking Router.php what route this request resolved to: that would
     *     mean calling another class from inside the last-moment header
     *     callback, where any exception thrown partway through breaks the
     *     headers for every kind of response, not only this one. It would
     *     also answer the wrong question — which ROUTE matched — where the
     *     point here is which FILE actually ran.
     *   - Building the path from the PORTAL_ROOT constant instead of
     *     dirname(__DIR__): PORTAL_ROOT resolves to the same folder (see
     *     bootstrap.php), but this method runs while headers are already
     *     being sent, where a missing or undefined constant would throw an
     *     Error partway through sending them. dirname(__DIR__) needs nothing
     *     beyond what loading this class itself already guarantees, and
     *     web/_install/ loads this class too without ever defining
     *     PORTAL_ROOT.
     *
     * WHAT IT CANNOT DO
     *   - It trusts web/public_html/offline/index.php to go on reading
     *     nothing about the visitor. If that page is ever changed to show
     *     who is signed in, remove this exemption.
     *   - It only sees files PHP has already included by the time the
     *     headers are sent. Any output printed before the offline page is
     *     included makes this return false, so the exemption simply does not
     *     apply — the safe direction: the page is then not stored on a
     *     front-controller server, exactly as before this method existed.
     *   - It checks for the exact file Router.php includes for the 'offline'
     *     route today. If that changes, update this method to match;
     *     otherwise the exemption silently stops applying — again the safe
     *     direction, a loss of offline support rather than a leak.
     *   - It cannot tell whether offline/index.php produced THIS response or
     *     was only included along the way: it asks whether PHP included that
     *     file at any point in the request. A scratch php-cgi probe on 15
     *     September 2026 included it (output thrown away) inside a response
     *     that was really a signed-in dashboard, and that dashboard went out
     *     with no `Vary: *`. So any other code that included offline/index.php
     *     would silently exempt its own response, and a worker from before
     *     #507 could then store that response and show it after sign-out.
     *     Include that file only from the 'offline' route in Router.php. (A
     *     search of web/ on 15 September 2026 found nothing else including
     *     it.)
     *
     * @return bool True when PHP has included the portal's own
     *              offline/index.php at any point in this request (today,
     *              only when Router.php answers the 'offline' route with it).
     */
    private static function offlinePageAnswered(): bool
    {
        // 🌐 The web folder is PORTAL_WEBROOT (set by the front controller to
        //    its own folder), the same constant Router.php uses to include
        //    this file. It used to be spelt 'public_html' here: on hosting
        //    that calls the web folder anything else the file was never
        //    found, so the offline page lost its exemption (the safe
        //    direction, but it emptied the offline helper's install list).
        //    When the constant is missing (this class loaded on its own by a
        //    tool, without bootstrap.php) the answer is no, the safe direction.
        if (defined('PORTAL_WEBROOT') === false) {
            return false;
        }
        $offlinePage = realpath(PORTAL_WEBROOT . DIRECTORY_SEPARATOR . 'offline' . DIRECTORY_SEPARATOR . 'index.php');
        return is_string($offlinePage) === true && in_array($offlinePage, get_included_files(), true) === true;
    }

    /* ====================================================================== */
    /* Session helpers                                                        */
    /* ====================================================================== */

    /**
     * Start session with secure cookie parameters if not already active.
     *
     * Sets HttpOnly, Secure, SameSite=Lax flags on the session cookie to
     * prevent XSS theft and CSRF attacks.
     *
     * Also arranges the offline-copy marker for this response (#507) — see
     * registerOfflineCopyDecision(). That happens even when some other code
     * already started the session, which is why it comes before the early
     * return.
     *
     * And it ENDS the session of an account that has been switched off or
     * erased since it signed in — see endSessionOfInactiveAccount(). That
     * runs on both ways out of this method, because a session some other
     * code started still has to be checked.
     *
     * @see https://owasp.org/www-community/controls/Session_Management_Cheat_Sheet
     *
     * @return void
     */
    public static function ensureSession(): void
    {
        self::registerOfflineCopyDecision();

        if (session_status() === PHP_SESSION_ACTIVE) {
            self::endSessionOfInactiveAccount();

            return;
        }

        self::prepareSessionStart();
        session_start();
        self::endSessionOfInactiveAccount();
    }

    /**
     * Everything that has to be settled BEFORE a session is started: the
     * cookie's rules, and dropping a session cookie PHP would refuse.
     *
     * Moved out of ensureSession() word for word on 12 October 2026, so that
     * peekSession() below starts its read-only look under exactly the same
     * rules. Two copies would drift, and the copy that drifted would be the
     * one deciding which organisation a person is in.
     *
     * @return void
     */
    private static function prepareSessionStart(): void
    {
        // 🔒 Refuse a session id we never issued (#705).
        //
        //    With this off — PHP's default up to and including 8.5 — PHP
        //    ADOPTS whatever well-formed session id a request sends, even one
        //    that names no session, and starts a session under it. With it on,
        //    PHP throws that id away and issues one of its own.
        //
        //    ⚠️ BE EXACT ABOUT WHAT THIS DOES AND DOES NOT FIX, because the
        //    first version of this comment was overstated and an independent
        //    check caught it. It claimed an attacker could plant an id, wait
        //    for the victim to SIGN IN, and then use the id they chose. THAT
        //    ATTACK NEVER WORKED HERE. Every one of the six places that grants
        //    `$_SESSION['user_id']` is immediately preceded by a rotation —
        //    since #900 by beginSessionFor(), which calls
        //    `session_regenerate_id(true)`: loginLocal(), the two single-sign-on
        //    callbacks, auth/login/webauthn.php, invites/accept.php and the
        //    two-factor step (which before #900 inherited the password step's
        //    rotation instead). So the id somebody is signed in UNDER was
        //    already always one PHP minted.
        //
        //    🛑 WHICH MEANS: THIS SETTING DOES NOT MAKE THAT ROTATION
        //    REDUNDANT. Strict mode does
        //    not rotate an id at a privilege boundary; it only refuses an id
        //    nobody issued. Remove the rotations believing this covers them
        //    and you open the real hole.
        //
        //    WHAT IT GENUINELY CLOSES is session state that is NOT behind a
        //    sign-in rotation:
        //      - the kiosk hand-over. `_apps/assets/kiosk-action.php` line 208
        //        puts a REAL MEMBER'S account number in the session, and that
        //        file calls `session_regenerate_id` NOWHERE. Before this, an
        //        id chosen by somebody else could be the one a member is
        //        identified under at a shared terminal.
        //      - anything else kept before a sign-in ever happens.
        //
        //    And the plainest benefit, which needs no attack at all: 8.6 turns
        //    this on itself, so setting it here keeps the behaviour the SAME on
        //    8.4, 8.5 and 8.6. A setting that is on for some customers and off
        //    for others is a difference nobody tests.
        //
        //    It must be set BEFORE session_start(), which is why it is here and
        //    not in bootstrap.php: this method is the one place that runs
        //    immediately before every session start, read-only looks included.
        //
        //    THIS IS NOT THE SAME CHECK AS THE ONE BELOW, and the two are not
        //    interchangeable. This one is about an id that is well formed but
        //    names no session; the one below is about an id that is not well
        //    formed at all, which PHP itself would refuse with two warnings.
        //
        //    The return value is deliberately not read: if a host has disabled
        //    ini_set for session settings there is nothing useful to do about
        //    it in the request, and on 8.6 the default already does this.
        ini_set('session.use_strict_mode', '1');

        // 🔒 Set secure cookie parameters before starting the session
        // See: https://www.php.net/manual/en/function.session-set-cookie-params.php
        session_set_cookie_params([
            'lifetime' => 0,            // Session cookie (expires when browser closes)
            'path'     => '/',
            'domain'   => '',           // Current domain only
            'secure'   => (isset($_SERVER['HTTPS']) === true && $_SERVER['HTTPS'] !== 'off'),
            'httponly'  => true,         // 🛡️ Prevents JavaScript access to session cookie
            'samesite'  => 'Lax',       // 🛡️ Prevents CSRF via cross-origin requests
        ]);

        // #509 point 1. A session cookie PHP itself would refuse — not
        // 1 to 256 characters of letters, digits, comma or hyphen, which is
        // PHP's own session-id rule — is dropped BEFORE session_start(),
        // because otherwise session_start() raises two warnings, the
        // portal's own error handler writes each one to tblErrors, and the
        // session never actually starts. That meant every LATER call to
        // this method in the same request repeated the same two warnings
        // (this is why the holding page wrote more error rows than
        // /cron/health for the same malformed cookie — it calls
        // ensureSession() more than once), AND the visitor was left with NO
        // session at all for the whole request, open or closed, signed in
        // or not. Anybody can send such a cookie without signing in, on any
        // address.
        //
        // PHP reads the session id from $_COOKIE, so removing it there
        // before session_start() runs is enough — session_start() then
        // simply hands the visitor a fresh, valid id, exactly as it would
        // for a first-time visitor with no cookie at all.
        //
        // WHAT THIS CANNOT DO: validate the session's CONTENTS (that is a
        // different question, answered elsewhere), and it does not touch a
        // well-formed id that happens to name no real session — PHP already
        // handles that case correctly by starting a new, empty one.
        $cookieName = session_name();
        if (isset($_COOKIE[$cookieName]) === true
            && (is_string($_COOKIE[$cookieName]) === false
                || preg_match('/^[a-zA-Z0-9,-]{1,256}$/', $_COOKIE[$cookieName]) !== 1)
        ) {
            unset($_COOKIE[$cookieName]);
        }
    }

    /**
     * 👀 A read-only look at the session, for Site::preDetect() in session
     * mode (#502): who is signed in, and which organisation they chose.
     *
     * WHY IT EXISTS. The organisation has to be decided while the portal is
     * starting up, because it decides whose settings are loaded. The session
     * is only started afterwards, by web/public_html/index.php. So in
     * session mode the organisation was decided without ever seeing the
     * session, and came out as organisation 1 on every request.
     *
     * WHAT IT DOES. It opens the session, copies two numbers out, and closes
     * it again at once (PHP's `read_and_close`), then puts `$_SESSION` back
     * to "not there". The rest of start-up therefore runs exactly as it does
     * in the other two ways, with no session active; index.php then starts
     * the session properly through ensureSession().
     *
     * It does nothing at all, and starts nothing, when:
     *   - the request sent no session cookie. Somebody with no cookie cannot
     *     be signed in. So a signed-out visitor, a scheduled job and a
     *     request made with an API key are never given a session by this.
     *   - PHP is running from the command line.
     *
     * WHY IT DOES NOT CALL ensureSession()
     *   - ensureSession() looks the account up (endSessionOfInactiveAccount())
     *     through App, and App does not exist yet at this point in start-up.
     *     Today that look-up would quietly skip and run again later, but the
     *     protection of every signed-in page should not rest on the order of
     *     two lines in two files. This method never touches that look-up, so
     *     index.php's call is always the first and runs in full.
     *     (Site::detectFromSession() makes its own check that the account is
     *     active before it honours anything read here.)
     *   - Leaving the session ACTIVE during start-up would change start-up
     *     itself, in session mode only: the block in bootstrap.php that
     *     loads a person's saved language runs only when a session is
     *     active, and never has been at that point. The language shown
     *     would then differ between the three ways.
     *
     * WHAT IT CANNOT DO
     *   - It cannot see a change made to the session between this look and
     *     the real start a moment later (a sign-out in another tab, say).
     *     Site::resolvedUserId() records who the organisation was worked out
     *     for, and SiteGate refuses the request if somebody else is signed
     *     in by then.
     *   - It writes nothing back. A saved organisation the person no longer
     *     belongs to stays in the session; it is simply never honoured.
     *   - It cannot hide that the session is opened twice in one request
     *     (this look, then the real start): in session mode PHP therefore
     *     sends a `Set-Cookie` for the same session on every signed-in
     *     answer, which is harmless, because it carries the identifier the
     *     browser already holds, under the same rules, and has no lifetime
     *     of its own (it ends with the browser), so nothing is renewed,
     *     lengthened or handed to anybody new.
     *
     * @return array{userId:int, siteId:int} 0 for "nobody" and "none chosen".
     */
    public static function peekSession(): array
    {
        $nobody = ['userId' => 0, 'siteId' => 0];
        if (PHP_SAPI === 'cli') {
            return $nobody;
        }

        // Some other code already started it (a server with
        // session.auto_start on): read it where it is, and leave it alone.
        if (session_status() === PHP_SESSION_ACTIVE) {
            return [
                'userId' => (int) ($_SESSION['user_id'] ?? 0),
                'siteId' => (int) ($_SESSION['active_site_id'] ?? 0),
            ];
        }

        self::prepareSessionStart();
        if (isset($_COOKIE[session_name()]) === false) {
            return $nobody;
        }

        if (session_start(['read_and_close' => true]) === false) {
            return $nobody;
        }
        $seen = [
            'userId' => (int) ($_SESSION['user_id'] ?? 0),
            'siteId' => (int) ($_SESSION['active_site_id'] ?? 0),
        ];
        // Back to "no session yet", as in the other two ways. The session's
        // stored data is untouched; ensureSession() reads it again.
        unset($_SESSION);

        return $seen;
    }

    /**
     * The account number already asked about in this request, or null.
     * See endSessionOfInactiveAccount() for why it is a number and not a
     * plain "done" flag.
     */
    private static ?int $activeAccountAsked = null;

    /**
     * End the session of an account that is switched off, or no longer
     * exists (12 October 2026).
     *
     * WHAT WAS WRONG
     * check() asks only "does the session hold an account number?". Nothing
     * ever asked whether that account is still allowed in. So somebody who
     * was offboarded, switched off by an administrator, or erased at their
     * own request stayed signed in on every browser they had open, for as
     * long as the session lasted, with every right they had before. A
     * switched-off global administrator still walked past maintenance mode.
     *
     * WHY HERE, AND NOT INSIDE check()
     * About 300 files read `$_SESSION['user_id']` directly, and some decide
     * "signed in or not" from it without calling check() at all, on
     * addresses anybody can open (calendar/submit.php is one). A test
     * inside check() would have left all of those seeing the old account
     * number. web/public_html/index.php calls ensureSession() for every
     * request, before the maintenance gate, the channel gate and the router,
     * so this ONE place covers every page, every handler and every data
     * endpoint.
     *
     * WHAT IT DOES
     * No account number in the session: nothing, and NO query. That is
     * every signed-out visitor, every scheduled job and every request made
     * with an API key (a key belongs to an organisation, carries its own
     * on/off flag and uses no session). Somebody half way through two-step
     * sign-in holds `2fa_user_id`, not `user_id`, so they are not asked
     * about either; if their account is switched off in that minute, the
     * request after they finish is the one that ends it.
     *
     * Otherwise it reads the account's `isActive`. Not exactly 1, or no such
     * row: the session is ENDED FOR REAL. `$_SESSION` is emptied and the
     * session is given a new identifier, which deletes the old session's
     * stored data. The rest of the request carries on with a new, empty
     * session, as for a visitor who never signed in.
     *
     * A SECOND REASON, since #598 (D-104, D-108): the same row's
     * `signInVersion`. Every password reset or change (and an administrator
     * setting the password) adds a random amount to it. A session carries the number it
     * was signed in under; one carrying ANY OTHER number (higher included:
     * a restore, see below) is ended the same way, and the browser that
     * made the change (given the new number after its commit by
     * passwordChangeCommitted()) is not. Read in the same query, so it costs
     * nothing extra. See SIGN_IN_VERSION_KEY for why a number and not a time.
     *
     * TRIED AND REJECTED
     *   - Answering "no" from check() and leaving the session alone. Every
     *     direct reader of `$_SESSION` would still see the account. And
     *     switching the account back ON would bring the old browser session
     *     back to life, which is not what "switch off" should mean.
     *   - session_destroy(), as logout() uses. logout() ends the request;
     *     this does not. The request usually goes on to a redirect to the
     *     sign-in page, and that code expects a live session for the form
     *     token and for messages.
     *   - Re-checking only every minute or so. It saves one look-up by
     *     primary key and leaves a window in which an erased person's
     *     session still works.
     *   - Reading the answer from App::user()'s own query, which already
     *     selects isActive. That query joins the organisation and returns
     *     "nobody" when it cannot be prepared, so "could not ask" and "not
     *     active" would look the same.
     *   - A plain "already done in this request" flag. A request that signs
     *     somebody in (the sign-in pages, the invitation page) starts with
     *     no account number; a flag set then would let the account that
     *     arrives later in the same request go unasked. Remembering WHICH
     *     account was asked about costs the same and has no such gap.
     *
     * WHAT "ACTIVE" MEANS
     * `tblUsers.isActive = 1`, and the row exists. NOT membership of one
     * organisation (`tblUserSites.isActive`): a person removed from one
     * organisation may still belong to another. What they may see in an
     * organisation is a membership question, asked by the pages.
     *
     * WHEN IT CANNOT ASK
     * A failed look-up is NEVER read as "not active": one database hiccup
     * would sign everybody out.
     *   - No database connection at all (only the stand-alone error page
     *     gets this far without one): it does nothing. Nothing can be read
     *     without a database anyway.
     *   - The query throws: the exception goes to the portal's error
     *     handler and the session is left alone. The account number is
     *     remembered BEFORE the query runs, so that the error page, which
     *     comes back through here, does not run the same failing query
     *     again and fail in turn.
     *
     * WHAT IT COSTS
     * One look-up by primary key for each request that carries a signed-in
     * session, and none for any other request. No cache.
     *
     * WHAT IT CANNOT DO
     *   - It acts on the person's NEXT request. A page already open in a
     *     browser stays on screen, and a download already running finishes.
     *   - It does not look at API keys, or at a personal calendar feed
     *     address: neither uses a session.
     *   - It ends the session it is asked about. It does not hunt down the
     *     same person's sessions in other browsers; each of those is ended
     *     the same way on its own next request.
     *
     * @return void
     */
    private static function endSessionOfInactiveAccount(): void
    {
        if (isset($_SESSION['user_id']) === false) {
            return;
        }
        $userId = (int) $_SESSION['user_id'];
        if (self::$activeAccountAsked === $userId) {
            return;
        }

        try {
            $db = App::db();
        } catch (RuntimeException) {
            return;
        }

        // Remembered BEFORE the query: see "WHEN IT CANNOT ASK" above.
        self::$activeAccountAsked = $userId;

        // ⚠️ THIS RUNS ON THE DATABASE UPGRADE PAGE TOO (admin/upgrade), on a
        //    database that is still part way through upgrading. `userID` and
        //    `isActive` have been in tblUsers since the first install script.
        //    `signInVersion` arrived with migration 270 (#598, D-104), so on
        //    a database that has not run it yet this query fails with error
        //    1054 ("unknown column") — and failing here would lock the
        //    administrator out of the very page that adds the column. So that
        //    ONE error, and only that one, falls back to the old query, which
        //    works on every database however old. Every other error goes to
        //    the error handler exactly as before.
        //
        //    WHY THE NEW COLUMN IS READ HERE AND NOT IN A QUERY OF ITS OWN:
        //    this row is already read once for every signed-in request, so a
        //    password change can end other sessions at no extra cost. The
        //    fallback costs one failed prepare, and only between files reaching
        //    a server and somebody pressing "Run migrations".
        //
        //    The query, that fallback and the comparison below live in ONE
        //    place since #922: signInFacts() reads the row and signInVerdict()
        //    judges it, and Auth::signInStateNow() asks the same two, so the
        //    backup page's "your next page will sign you out" can never
        //    disagree with what this method then does.
        $facts = self::signInFacts($db, $userId);
        if ($facts === null) {
            // Only possible if the connection stops reporting errors by
            // throwing. Could not ask, so the session is left alone, and
            // the reason is written down instead of passing silently.
            error_log('Auth: could not ask whether account ' . $userId . ' is still active; its session was left as it was.');

            return;
        }
        $row     = $facts['row'];
        $verdict = self::signInVerdict($row, $facts['readsVersion']);

        // 🔢 isActive is compared as a NUMBER inside signInVerdict(). The flag
        //    arrives from a prepared statement as the whole number 1, not the
        //    text '1'; `=== '1'` would sign every active person out on every
        //    request.
        if ($verdict === self::SIGN_IN_CURRENT || $verdict === self::SIGN_IN_NOT_CURRENT) {
            // 🔐 Still allowed in. Now: was this session signed in under the
            //    account's CURRENT number (#598, D-104, D-108)? Every account
            //    starts at 0, and a session with no number (signed in before
            //    this existed) counts as 0, so nothing changes for anybody
            //    until their password is first reset, changed or set.
            //
            //    ANY DIFFERENCE ENDS IT, NOT ONLY A LOWER NUMBER (check round
            //    2, measured). A session can hold a number HIGHER than the
            //    account's in two ordinary ways: a whole-database RESTORE puts
            //    tblUsers back to lower numbers while session files are not
            //    restored, and a change that ROLLED BACK after giving its
            //    browser the new number. With "end only a lower number" such a
            //    session outlived the member's next reset: account at 1, a
            //    session carrying 1, account restored to 0, the member resets
            //    to 1 — and that session was still signed in. The browser
            //    that made a change is given the number only AFTER the change
            //    commits (passwordChangeCommitted()), so the only session
            //    meant to be equal is.
            if ($verdict === self::SIGN_IN_CURRENT) {
                return;
            }

            self::endThisSession();
            // 📣 #922: say WHY on the sign-in page this request is about to
            //    send them to. Until #922 the person simply found themselves
            //    signed out with nothing said - the administrator who had
            //    just run a restore included. Only a word goes in (no
            //    account, no snapshot, nothing the next person at this
            //    browser could not be told), and it is taken out the first
            //    time the sign-in page reads it: takeSignedOutNotice().
            //    ONLY on this branch: a session ended because the account
            //    was switched off, or is gone, says nothing (see
            //    takeSignedOutNotice()); section Q of
            //    tools/backup-page-selftest.php drives that.
            $_SESSION[self::SIGNED_OUT_NOTICE_KEY] = self::SIGNED_OUT_NOT_CURRENT;
            Logger::activity(
                // Worded for BOTH causes (check round 3): a password reset,
                // change or administrator's new password, AND a whole-database
                // restore, which puts the account's number back with no
                // password change at all. This line cannot tell which.
                'SessionEndedSignInNotCurrent',
                'A signed-in session was ended because its sign-in is no longer current: the password was reset, '
                    . 'changed or set by an administrator, or the database was restored, since it signed in.',
                $userId
            );

            return;
        }

        self::endThisSession();

        // The account number goes in the row's own column only when the
        // account still exists; that column is linked to tblUsers, and a row
        // naming a number that is gone would be refused.
        Logger::activity(
            'SessionEndedInactiveAccount',
            $row !== null
                ? 'A signed-in session was ended because the account has been switched off.'
                : 'A signed-in session was ended because account #' . $userId . ' no longer exists.',
            $row !== null ? $userId : null
        );
    }

    /**
     * 🚪 End the session this request carries, FOR REAL: emptied first, so
     * that even if a new identifier cannot be issued the old one names an
     * empty session, then a new identifier with the old one's stored data
     * deleted. The rest of the request carries on with a new, empty session.
     *
     * The ONE way endSessionOfInactiveAccount() ends a session, for both of
     * its reasons (an account switched off, and a password reset or changed
     * since the sign-in began), so the two can never end it differently.
     */
    private static function endThisSession(): void
    {
        $_SESSION = [];
        if (headers_sent() === false) {
            // `true` deletes the old session's stored data.
            session_regenerate_id(true);
        }
        self::$activeAccountAsked = null;
        App::resetUser();
    }

    /**
     * 🔢 The session entry holding the SIGN-IN VERSION this session was signed
     * in under (#598, D-104, D-108): a whole number, compared with the
     * account's `tblUsers.signInVersion` by endSessionOfInactiveAccount().
     *
     * WHY A NUMBER AND NOT A TIME (round 1 of the independent check, measured
     * over real HTTP). The first version stamped each session with the MOMENT
     * its sign-in began and gave the account a "sign-ins valid from" moment.
     * That has a hole: a sign-in with the OLD password reads the stored
     * password, spends about 175 ms checking it, and only then stamps the
     * session — so if a password change commits inside those 175 ms, the
     * stamp comes out AFTER the change's moment and the session is never
     * ended, while the change page says "signed out on every other browser".
     * Delays of 200-350 ms got in and stayed in. A time is taken when the
     * stamp is WRITTEN; what matters is which password was READ.
     *
     * A version number closes it because it is read in the SAME statement as
     * the password hash (loginLocalOneAtATime()), and a change writes the hash
     * and the number in one transaction. So a sign-in that read the old hash
     * read the old number too, whenever it gets round to stamping the session,
     * and that session is ended on its next request. Measured with a barrier
     * between the read and the stamp: part T2 of
     * tools/sign-in-limits-selftest.php.
     */
    private const SIGN_IN_VERSION_KEY = 'sign_in_version';

    /**
     * 📣 The session entry saying why the person was just signed out (#922),
     * read ONCE by the sign-in page through takeSignedOutNotice(). It holds
     * one of the words below and nothing else: never an account, a name or
     * anything about a restore, because the session it is written into is a
     * NEW, empty one belonging to nobody yet, and whoever uses this browser
     * next reads it.
     */
    private const SIGNED_OUT_NOTICE_KEY = 'signed_out_because';

    /** The reason word for a replayed remembered-browser cookie (see noteSignedOutBecauseCookieReplayed()). */
    private const SIGNED_OUT_REPLAYED = 'replayed';

    /** The sign-in was no longer current: a password reset, change or set, or a database restore. */
    public const SIGNED_OUT_NOT_CURRENT = 'not_current';

    /**
     * 📣 Why this browser was just signed out, in words for the sign-in page,
     * or '' when it was not (#922). Taken out of the session as it is read, so
     * it is said once and a reload does not say it again.
     *
     * The only reason recorded today is SIGNED_OUT_NOT_CURRENT, set by
     * endSessionOfInactiveAccount(). The sentence names both causes because
     * this browser cannot tell which it was - the same reason the activity
     * line it writes names both. An account switched OFF is deliberately not
     * told anything here: that is an administrator's decision about the
     * person, and saying it to whoever opens the browser next is not this
     * page's to do.
     */
    public static function takeSignedOutNotice(): string
    {
        $why = $_SESSION[self::SIGNED_OUT_NOTICE_KEY] ?? null;
        unset($_SESSION[self::SIGNED_OUT_NOTICE_KEY]);
        if ($why === self::SIGNED_OUT_REPLAYED) {
            return I18n::t('auth.signed_out_replayed');
        }
        if ($why !== self::SIGNED_OUT_NOT_CURRENT) {
            return '';
        }

        return I18n::t('auth.signed_out_not_current');
    }

    /**
     * 🚨 A remembered browser's cookie was presented a second time after the first holder had already used the
     * new one (D-286): everything of that member was ended. The sign-in page says so, once. Called only by
     * RememberedSignIn. It is kept under the SAME key as the notice above, not in `flash_msg`, because the
     * sign-in page never prints `flash_msg` (#900's concern: a message left for somebody else), so the first
     * version of this said nothing to the person it was for (found by tools/stay-signed-in-selftest.php, E09).
     */
    public static function noteSignedOutBecauseCookieReplayed(): void
    {
        $_SESSION[self::SIGNED_OUT_NOTICE_KEY] = self::SIGNED_OUT_REPLAYED;
    }

    /** signInVerdict(): the session's sign-in is current; it is left alone. */
    public const SIGN_IN_CURRENT = 'current';

    /** signInVerdict(): the account is there and switched on, but its number has moved: the session is ended and told why. */
    public const SIGN_IN_NOT_CURRENT = 'not_current';

    /** signInVerdict(): the account is there and switched off: the session is ended and told nothing. */
    public const SIGN_IN_SWITCHED_OFF = 'switched_off';

    /** signInVerdict(): no such account: the session is ended and told nothing. */
    public const SIGN_IN_NO_ACCOUNT = 'no_account';

    /**
     * 🔢 What THIS browser's next request will find about its sign-in (#922):
     * one of the four SIGN_IN_* words above, or null when nobody is signed in
     * or the account could not be read.
     *
     * It asks exactly what endSessionOfInactiveAccount() asks - through the
     * same signInFacts() and signInVerdict(), so there is one test and not
     * two - and ENDS NOTHING. It exists for the one page that changes the
     * answer under its own feet: a whole-database restore puts every
     * account's number, switch and very existence back as the snapshot held
     * them, so the administrator who ran it can be signed out by their next
     * click. The backup page asks this straight after a restore and says so
     * in the result, in words that fit the case: a moved number must sign in
     * again, with its password, passkeys and Microsoft or Google links as they
     * were when the snapshot was taken; a switched-off account cannot sign in
     * until it is switched back on, and a missing account cannot sign in at
     * all. (#922 round 9: this used to say "can sign in again with the old
     * password", which was withdrawn from the page in round 7 and is untrue
     * for an account that had no password in the snapshot.)
     */
    public static function signInStateNow(): ?string
    {
        if (isset($_SESSION['user_id']) === false) {
            return null;
        }
        try {
            $facts = self::signInFacts(App::db(), (int) $_SESSION['user_id']);
        } catch (\Throwable) {
            return null;
        }

        return $facts === null ? null : self::signInVerdict($facts['row'], $facts['readsVersion']);
    }

    /**
     * 🔎 The ONE read of an account's sign-in facts (#598, #922): its
     * `isActive` and `signInVersion`, or no row when there is no such
     * account. On a database still waiting for migration 270 the version
     * column does not exist; that one error (1054) falls back to reading
     * `isActive` alone and says so in `readsVersion`. Every other error is
     * thrown, as before.
     *
     * @return array{row: ?array<string, mixed>, readsVersion: bool}|null Null
     *         only when the statement could not be prepared without throwing.
     */
    private static function signInFacts(\mysqli $db, int $userId): ?array
    {
        $readsVersion = true;
        try {
            $stmt = $db->prepare('SELECT `isActive`, `signInVersion` FROM `tblUsers` WHERE `userID` = ? LIMIT 1');
        } catch (\mysqli_sql_exception $unknownColumn) {
            if ($unknownColumn->getCode() !== 1054) {
                throw $unknownColumn;
            }
            $readsVersion = false;
            $stmt = $db->prepare('SELECT `isActive` FROM `tblUsers` WHERE `userID` = ? LIMIT 1');
        }
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return ['row' => $row, 'readsVersion' => $readsVersion];
    }

    /**
     * ⚖️ The ONE judgement of THIS session against an account's facts: one
     * of the four SIGN_IN_* words. Any difference in the number ends the
     * session, a higher session number included (see the note in
     * endSessionOfInactiveAccount() on why). With no version column
     * (migration 270 not run) a switched-on account is current.
     *
     * @param array<string, mixed>|null $row From signInFacts().
     */
    private static function signInVerdict(?array $row, bool $readsVersion): string
    {
        if ($row === null) {
            return self::SIGN_IN_NO_ACCOUNT;
        }
        if ((int) $row['isActive'] !== 1) {
            return self::SIGN_IN_SWITCHED_OFF;
        }
        if ($readsVersion === false || self::sessionVersion() === (int) ($row['signInVersion'] ?? 0)) {
            return self::SIGN_IN_CURRENT;
        }

        return self::SIGN_IN_NOT_CURRENT;
    }

    /**
     * The account whose TWO-FACTOR CODE step is about to call
     * beginSessionFor(), or null. Set only by codeStepCompletesSignInOf(),
     * from `_apps/auth/2fa/verify.php`, and used up by the next
     * beginSessionFor() call. See there for why only that step keeps the
     * session's number.
     */
    private static ?int $codeStepFor = null;

    /** This session's sign-in version; none (signed in before #598) counts as 0. */
    private static function sessionVersion(): int
    {
        $value = $_SESSION[self::SIGN_IN_VERSION_KEY] ?? 0;

        return is_int($value) === true ? $value : 0;
    }

    /**
     * The account's sign-in version now, or null when it cannot be read
     * (no such account, or a database still waiting for migration 270:
     * error 1054, and only that, is treated as "no number").
     */
    private static function accountVersion(\mysqli $db, int $userId): ?int
    {
        // Through signInFacts(), the one read of this row (#922), so the
        // 1054 fallback and the query exist once.
        $facts = self::signInFacts($db, $userId);
        if ($facts === null || $facts['readsVersion'] === false || $facts['row'] === null) {
            return null;
        }

        return (int) $facts['row']['signInVersion'];
    }

    /**
     * 🔢 Say that the NEXT beginSessionFor() call completes the two-factor
     * code step for this account, so the session KEEPS the sign-in version
     * the password step gave it (#598 round 1, item 6). Called by
     * `_apps/auth/2fa/verify.php` alone, on the line before its grant.
     *
     * WHY ONLY THAT STEP. The code step finishes a sign-in that began at the
     * password step; the password was READ there, so the number read with it
     * is the one that must stand — a reset between the two steps must still
     * end this session. Every other sign-in (a password, Microsoft, Google, a
     * passkey, an invitation) is a fresh proof of who somebody is and takes
     * the number as it is NOW, even when the same person was already waiting
     * at the code step: the first version kept the old moment for any
     * same-person sign-in, so somebody who typed their password again after
     * a change was bounced once afterwards.
     */
    public static function codeStepCompletesSignInOf(int $userId): void
    {
        self::$codeStepFor = $userId;
    }

    /**
     * 🔐 SIGN THIS PERSON OUT OF EVERY OTHER BROWSER (#598, D-104, D-108).
     * The ONE place it is done.
     *
     * The owner's decisions: a forgotten-password reset and a signed-in
     * password change (D-104), and an administrator setting the password
     * (D-108), sign the person out everywhere else. So it is called by
     * exactly three pages: `auth/reset-password/save.php`,
     * `auth/account/change-password.php` and `admin/users/save.php`.
     *
     * HOW. A session is a PHP file and the portal keeps no list of whose files
     * are whose, so nothing is found and deleted. The account's
     * `signInVersion` goes up by a random amount, and endSessionOfInactiveAccount() ends
     * every session of this person carrying any other number, on that
     * session's next request. If THIS browser's session is this person's, it
     * is given the new number once the caller has committed and called
     * passwordChangeCommitted(), so it is the one that stays; the browser of an
     * administrator setting somebody else's password is a different person
     * and is not touched.
     *
     * CALL IT IN THE SAME TRANSACTION AS THE PASSWORD WRITE. That is what
     * makes a concurrent sign-in safe: it reads the hash and the number in one
     * statement, so it sees either both old (and its session is ended) or both
     * new (and the old password does not match).
     *
     * WHY IT IS NOT INSIDE setPassword(). That method stores a password and
     * deliberately does not own WHO may set one or WHEN; this is a rule about
     * an event, not about storing. And setPassword()'s other callers must not
     * sign anybody out: the installer, an invitation and an administrator's
     * NEW account have no sessions to end, and adding a password to an account
     * that had none (#731) is an addition, not a change — the person's
     * Microsoft, Google and passkey sign-ins stay, and so do the browsers they
     * signed in with.
     *
     * REMEMBERED DEVICES (two-factor trust, #1269) are cancelled here too, so
     * that EVERY path that ends a person's sessions also makes the next sign-in
     * ask for the code. It used to be left to each caller, and an
     * administrator setting a password, "sign everybody out" and a restore
     * forgot: somebody holding the old cookie and the new password, or the old
     * password after a restore, skipped the code.
     *
     * WHAT IT DOES NOT DO
     *   - It acts on each other browser's NEXT request. A page already open
     *     stays on screen until it is reloaded or used.
     *   - It does not open a transaction; see above.
     *
     * ON A DATABASE NOT YET UPGRADED (no column, error 1054) it records an
     * error and answers false, and the caller carries on: refusing a password
     * reset — the one way back in without an administrator — because a
     * migration is waiting would be the worse failure. Any other error is
     * thrown, under the portal's strict reporting.
     *
     * @param \mysqli $db     The connection to write through.
     * @param int     $userId The account whose password was reset, changed or set.
     *
     * @return bool True when every other session of this person will be ended;
     *              false when the database could not record it.
     */
    public static function endOtherSessionsOf(\mysqli $db, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        // 🎲 UP BY A RANDOM AMOUNT, NOT BY ONE (#598 check round 2). A number
        //    must never come BACK. A whole-database restore puts the account's
        //    number back while session files stay as they were; counting up by
        //    one, the member's next reset would then reach the very number a
        //    session from before the restore is still carrying — "account at 1,
        //    session carrying 1, restored to 0, reset to 1" — and that session
        //    would match again and stay signed in. A random step (1 to
        //    2,147,483,647, into a BIGINT) makes landing on the same number
        //    again a chance of about one in two thousand million.
        // Before the number: it must happen even on a database with no
        // `signInVersion` column, where the rest of this method gives up.
        self::cancelTrustedDevices($db, $userId);

        $step = random_int(1, 2147483647);
        try {
            $stmt = $db->prepare('UPDATE `tblUsers` SET `signInVersion` = `signInVersion` + ? WHERE `userID` = ?');
        } catch (\mysqli_sql_exception $unknownColumn) {
            if ($unknownColumn->getCode() !== 1054) {
                throw $unknownColumn;
            }
            Logger::errorPlatform(
                'Auth',
                'Error',
                'SIGN_OUT_OTHERS_NO_COLUMN',
                'A password was reset, changed or set, but the person could not be signed out of their other browsers: '
                    . 'the database upgrade that adds this (migration 270) has not been run. Run it at Admin, Upgrade.',
                ''
            );

            return false;
        }
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('ii', $step, $userId);
        $stmt->execute();
        $stmt->close();

        // 🖥️ The new number, read back on the same connection (so inside the
        //    caller's transaction it sees its own increase), is NOT written
        //    into this browser's session yet: it is kept until the caller
        //    says the change committed (passwordChangeCommitted()). Written
        //    here, a change that then ROLLED BACK left this browser holding a
        //    number higher than the account's, which outlived later resets
        //    (check round 2). Not committed, nothing written: the session keeps
        //    the number it had, which is still the account's.
        $now = self::accountVersion($db, $userId);
        if ($now === null) {
            return false;
        }
        self::$numberAfterCommit = ['userId' => $userId, 'version' => $now];

        return true;
    }

    /**
     * 🔐 END EVERY SESSION AFTER A WHOLE-DATABASE RESTORE (#1137).
     * The ONE place it is done; only `DbBackup::restoreAllWork()` calls it.
     *
     * THE FAULT. A session names an account by NUMBER and is kept while that
     * account exists, is switched on and carries the number the session was
     * stamped with. Nothing identifies the PERSON. A restore replaces
     * `tblUsers`, so a snapshot from another installation (or an older state
     * of this one) can hand account 1 to somebody else, with the same sign-in
     * number (0 on a fresh installation), and the restorer stayed signed in
     * as that other person. The install rehearsal measured exactly that.
     *
     * THE CURE. Every account's `signInVersion` goes up by one fresh RANDOM
     * amount, inside the restore's own transaction. Every session that
     * existed carries a number no account now holds, so each is ended on its
     * next request and the sign-in page already says why.
     *
     * WHY NOT COMPARE THE PERSON (e-mail address, name)? It would miss the
     * commonest real case: the same administrator installs a test copy and the
     * live portal with the same address, both as account 1. WHY RANDOM, NOT
     * +1? A number must never come back (see endOtherSessionsOf()).
     *
     * COST, said plainly: after ANY whole restore, this installation's own
     * snapshot included, everybody signs in again, and anybody with two-step
     * sign-in is asked for the code again (remembered devices are cancelled,
     * #1269: the snapshot may hold devices that have since been cancelled).
     * That is the safe direction.
     *
     * No column yet (error 1054, migration 270 not run): an error is recorded
     * and false answered, so the caller can WARN; any other error is thrown, so
     * the restore's transaction rolls back (a restore that cannot end sessions
     * must not complete). It opens no transaction and writes no session.
     *
     * @param \mysqli $db The restore's own connection, inside its transaction.
     *
     * @return bool True when every session will be ended; false when the
     *              database has no column to record it in.
     */
    public static function endEverySessionAfterRestore(\mysqli $db): bool
    {
        self::cancelTrustedDevices($db, null);

        $step = random_int(1, 2147483647);
        try {
            $stmt = $db->prepare('UPDATE `tblUsers` SET `signInVersion` = `signInVersion` + ?');
        } catch (\mysqli_sql_exception $unknownColumn) {
            if ($unknownColumn->getCode() !== 1054) {
                throw $unknownColumn;
            }
            Logger::errorPlatform(
                'Auth',
                'Error',
                'SIGN_OUT_ALL_NO_COLUMN',
                'A database was restored, but nobody could be signed out: the database upgrade that adds this '
                    . '(migration 270) has not been run. Run it at Admin, Upgrade.',
                ''
            );

            return false;
        }
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('i', $step);
        $stmt->execute();
        $stmt->close();

        return true;
    }

    /**
     * 🚪 END EVERY SIGN-IN ON PURPOSE (#582 item 1).
     *
     * The same act as {@see endEverySessionAfterRestore()}, under the name that
     * says what it does when no restore is involved: the Emergency shutdown page
     * and `admin/maintenance/sign-everyone-out` call it. It is a wrapper, not a
     * second copy, because "every session ends" must be ONE rule (a number no
     * account holds, so each browser is ended on its next request). That also
     * ends the PRESSING administrator's own sign-in, which the pages say.
     * Callers outside a restore have no transaction around it. It is two
     * statements: remembered devices are cancelled first, then the number
     * moves, so a failure between them leaves the safe half done (devices
     * asked for a code again, nobody left trusted).
     *
     * @return bool True when every session will be ended; false when the
     *              database has no column to record it in (migration 270).
     */
    public static function endEverySession(\mysqli $db): bool
    {
        return self::endEverySessionAfterRestore($db);
    }

    /**
     * The number the last endOtherSessionsOf() produced, waiting for its
     * caller's commit; null when none is waiting. See passwordChangeCommitted().
     *
     * @var array{userId:int, version:int}|null
     */
    private static ?array $numberAfterCommit = null;

    /**
     * 🖥️ Say that the change endOtherSessionsOf() was part of has COMMITTED,
     * so this browser keeps its sign-in (#598 check round 2). Call it straight
     * after the commit, and only then; on a rollback, do not.
     *
     * It gives this browser the new number ONLY WHEN THIS BROWSER IS SIGNED IN
     * AS THAT SAME PERSON. A reset made on a browser where somebody else is
     * signed in, and above all an administrator setting somebody else's
     * password (D-108), leave that other person's number exactly as it was —
     * which matters more now that any difference ends a session: an
     * administrator's browser given the member's number would be signed out.
     */
    public static function passwordChangeCommitted(): void
    {
        $waiting                 = self::$numberAfterCommit;
        self::$numberAfterCommit = null;
        if ($waiting !== null
            && session_status() === PHP_SESSION_ACTIVE
            && (int) ($_SESSION['user_id'] ?? 0) === $waiting['userId']
        ) {
            $_SESSION[self::SIGN_IN_VERSION_KEY] = $waiting['version'];
        }
    }

    /**
     * 🔐 Is this session's sign-in still under the account's CURRENT number?
     * Asked by the two-factor code step before it issues a "trust this device"
     * cookie (#598 check round 2): a sign-in that typed its password before a
     * reset is ended on its next request anyway, but it must not leave behind
     * a remembered device the reset has just cancelled. A database still
     * waiting for migration 270 has no numbers: yes.
     */
    public static function signInStillCurrentFor(int $userId): bool
    {
        $account = self::accountVersion(App::db(), $userId);

        return $account === null || self::sessionVersion() === $account;
    }

    /**
     * Session entries that are KEPT when the person signing in is not the
     * person the session already belonged to (#900). Everything else is
     * thrown away. See beginSessionFor(), the one place this list is used.
     *
     * It is a list of what to KEEP, never a list of what to remove, for the
     * same reason SESSION_KEYS_SAFE_TO_KEEP_OFFLINE is: the next feature to
     * keep something in the session will not think to add it to a removal
     * list, and what it keeps would then pass to the next person. With this
     * list, a new entry is removed on a change of person unless somebody
     * decides otherwise here, with a reason.
     *
     * The one entry, and why (worked out from the code on 9 November 2026):
     *
     *   portal_locale  The language this BROWSER is being shown, chosen from
     *                  the globe menu. When nobody was signed in, the sign-in
     *                  page the new person has just used was drawn in it, so
     *                  dropping it would switch the screen to another language
     *                  at the moment of signing in. (When somebody else was
     *                  signed in with a saved language of their own, the page
     *                  was drawn in THAT, which is not kept.) It is not the
     *                  person's own saved choice:
     *                  that is `user_locale`, which is NOT kept, so on the
     *                  next request I18n::reconsiderNowSessionExists() reads
     *                  the new person's choice from their account, and
     *                  resolveLocale() asks that first. What it CAN carry,
     *                  said plainly: if the previous person was signed in and
     *                  chose a language, this holds that choice, and a new
     *                  person with no saved choice of their own goes on
     *                  seeing the screen in it.
     *
     * Entries deliberately NOT kept, because each looks as if it should be:
     *
     *   login_redirect  Where to go back to after signing in. It is written
     *                  in two kinds of place only, both FOR THE SESSION'S
     *                  CURRENT PERSON: the four two-factor branches (after
     *                  the identity is granted, for the person waiting for a
     *                  code) and the "Add a password" page (for the person
     *                  signed in). Established with
     *                  `grep -rn "login_redirect'\] *=" web` on 76709e3e,
     *                  which answers those five lines; nothing a visitor
     *                  reaches before signing in writes it. So a value
     *                  waiting at a grant always belongs to the person
     *                  already in the session. When that is the person
     *                  signing in, the whole session is kept and
     *                  comeBackAfterSignIn() still finds it; when it is
     *                  somebody else, it is the page THEY were trying to
     *                  reach, and it must not take the next person there.
     *   oauth_state    Already spent: both callbacks unset it before the
     *                  identity is granted. And a Microsoft or Google sign-in
     *                  started before a different person signed in by another
     *                  route should not be able to finish afterwards.
     *   csrf_token     The form token. csrfToken() makes a new one on demand,
     *                  and a token the previous person was shown should not
     *                  be good for the next. Every grant answers with a
     *                  redirect (a passkey with an address to go to), so no
     *                  page drawn with the old token is still meant to post.
     *   active_site_id Which organisation is open. Every first sign-in step
     *                  sets it again straight afterwards (setSessionSiteId(),
     *                  or initSessionSite() for a passkey and an invitation),
     *                  and in session mode that method removes it first for
     *                  this very reason. The two-factor step does not set it
     *                  and does not need to: it only ever completes the SAME
     *                  person, whose session is kept whole.
     *   user_locale    The previous person's own saved language. Keeping it
     *                  would also stop the new person's saved language being
     *                  read at all, because reconsiderNowSessionExists()
     *                  reads the account only while `user_locale` is NOT set.
     *
     * @var list<string>
     */
    private const SESSION_KEYS_KEPT_FOR_A_DIFFERENT_PERSON = [
        'portal_locale',
    ];

    /**
     * 👤 Whose session this is right now: the signed-in person, else the
     * person who has given their password and is waiting for their
     * two-factor code, else nobody (0).
     *
     * Only those two entries count. The Asset Tracker kiosk's
     * `kiosk_user_id` is NOT a sign-in — it lets a member borrow equipment at
     * a shared terminal and opens no page — so a kiosk session is nobody's
     * here, and a real sign-in on that browser starts clean.
     *
     * @return int The account number, or 0 for nobody.
     */
    private static function sessionPerson(): int
    {
        foreach (['user_id', '2fa_user_id'] as $key) {
            $value = $_SESSION[$key] ?? null;
            if ((is_int($value) === true || (is_string($value) === true && ctype_digit($value) === true))
                && (int) $value > 0
            ) {
                return (int) $value;
            }
        }

        return 0;
    }

    /**
     * 🔗 The account a signed-in member is LINKING from (D-208, #1073), or 0
     * for an ordinary sign-in.
     *
     * Linking is the Microsoft or Google callback reached by a browser that is
     * SIGNED IN: the Account page's "Link Google" / "Link Microsoft 365"
     * buttons and "Add a password" (#731) send a member there on purpose.
     * Only `user_id` counts. A browser waiting for a two-step code
     * (`2fa_user_id`) is nobody signed in, so it is an ordinary sign-in and
     * must not be refused; a kiosk browser (`kiosk_user_id`) is no sign-in
     * either (see `sessionPerson()`).
     *
     * Read it in step 5 of each callback, BEFORE anything below can change
     * the session.
     *
     * @return int The signed-in account number, or 0.
     */
    private static function linkingFor(): int
    {
        $value = $_SESSION['user_id'] ?? null;
        if ((is_int($value) === true || (is_string($value) === true && ctype_digit($value) === true))
            && (int) $value > 0
        ) {
            return (int) $value;
        }

        return 0;
    }

    /**
     * 🔑 D-289: should a Microsoft or Google sign-in that a SIGNED-IN member opens directly be turned away
     * before it starts? Yes when they have not signed in within five minutes AND no sign-in of that provider
     * is linked to their account: such a round trip could only try to LINK a new one, which the callback
     * refuses without a recent sign-in anyway, so nothing is gained by sending them to the provider first.
     * An account that already has that provider linked is let through, because that sign-in is how it
     * proves itself ("Add a password" sends the member exactly there). The callback is the real gate and
     * does not rely on this.
     *
     * @param string $provider 'ms365' or 'google' (the tblLinkedAccounts value).
     */
    private static function linkingNeedsSignInFirst(string $provider): bool
    {
        $who = self::linkingFor();
        if ($who === 0 || SelfServicePassword::recentlyProvedThemselves($who) === true) {
            return false;
        }
        // An administrator's "Test sign-in" (SsoSetupTest) comes here signed in, and its callback stops
        // before anything is linked, so it must not be turned away.
        if (isset($_SESSION[SsoSetupTest::SESSION_KEY]) === true) {
            return false;
        }
        global $mysqli;
        if ($mysqli instanceof \mysqli === false) {
            return true;
        }
        try {
            $stmt = $mysqli->prepare('SELECT 1 FROM `tblLinkedAccounts` WHERE `userID` = ? AND `provider` = ? LIMIT 1');
            $stmt->bind_param('is', $who, $provider);
            $stmt->execute();
            $has = $stmt->get_result()->fetch_assoc() !== null;
            $stmt->close();
        } catch (\Throwable) {
            return true; // cannot tell: the safe answer is to ask them to sign in again
        }

        return $has === false;
    }

    /** The activity type written when a linking attempt is refused (D-208, #1073). */
    private const LINK_REFUSED_EVENT = 'AccountLinkRefused';

    /**
     * 📝 Record that a linking attempt was refused (D-208, #1073). Fixed words
     * only (#933): never the e-mail address the provider sent, the provider's
     * subject, or the OTHER account's number — the record is under the
     * signed-in member's own number. It does not call `oauthError()`: each
     * caller names its own `SsoSignInProblem` constant there.
     *
     * @param string $providerWords 'Microsoft' or 'Google' — this file's own words.
     * @param int    $linkingFor    The signed-in member's account number.
     * @param string $why           One of three fixed phrases chosen by the caller.
     */
    private static function recordLinkingRefused(string $providerWords, int $linkingFor, string $why): void
    {
        Logger::activity(
            self::LINK_REFUSED_EVENT,
            'A ' . $providerWords . ' sign-in started while signed in ' . $why
                . ', so nothing was linked or made and the sign-in was not changed',
            $linkingFor
        );
    }

    /**
     * 🔢 The account's sign-in number now, or null when it cannot be read (D-286). A thin public
     * wrapper so `RememberedSignIn` and the account pages never reach the private reader.
     */
    public static function signInVersionOf(\mysqli $db, int $userId): ?int
    {
        return self::accountVersion($db, $userId);
    }

    /**
     * 🔐 Take the wish to stay signed in out of the session, once (a Microsoft or Google sign-in).
     * Anything but a real `true` is false.
     */
    private static function takeStayWish(): bool
    {
        $wish = ($_SESSION['oauth_stay'] ?? false) === true;
        unset($_SESSION['oauth_stay']);

        return $wish;
    }

    /**
     * 🔐 The ONE call every sign-in makes once it is COMPLETE (after any two-factor code): when
     * the person ticked "Stay signed in", remember this browser (D-286). It spends the carried
     * wish whether or not it is used, so none lingers. It never throws and never undoes the
     * sign-in; a sentence from `RememberedSignIn::issue()` is shown as the next page's notice.
     *
     * @param bool $wish          Did they tick it, on a sign-in that may offer it (never while linking)?
     * @param bool $twoStepPassed True when a code passed, or a trusted device excused it.
     */
    public static function staySignedInIfAsked(\mysqli $db, int $userId, string $via, bool $wish, bool $twoStepPassed): void
    {
        unset($_SESSION['stay_after_code'], $_SESSION['stay_via']);
        if ($wish !== true || $userId <= 0) {
            return;
        }
        $sentence = RememberedSignIn::issue($db, $userId, $via, $twoStepPassed);
        if ($sentence !== '') {
            $_SESSION['flash_msg']  = $sentence;
            $_SESSION['flash_type'] = 'warning';
        }
    }

    /**
     * 🔑 THE ONE PLACE A SIGN-IN DECIDES WHAT IT KEEPS OF THE SESSION BEFORE
     * IT (#900). Call it at every grant of an identity, IMMEDIATELY BEFORE
     * `$_SESSION['user_id']` is written (for the second step, before the
     * promotion from waiting-for-a-code), and nowhere else.
     *
     * WHAT WAS WRONG. Each sign-in path called `session_regenerate_id(true)`
     * and then wrote the person's number. That gives the session a NEW
     * IDENTIFIER and keeps EVERY ENTRY in it. The sign-in page refuses a
     * browser that is already signed in, but the Microsoft and Google
     * addresses, the passkey endpoint and an invitation link do not — and the
     * sign-in page does not refuse a browser part-way through somebody else's
     * two-factor step. So whatever was waiting in the session for one person
     * — a message about to be shown ("Total must be greater than zero."), a
     * success message naming their receipt files, typing kept for a form, an
     * API key or kiosk token made a moment ago and shown once — was handed to
     * whoever signed in next on that browser. Found by the independent check
     * on the Expenses package (#869-#871), by editing a session file.
     *
     * WHAT IT DOES
     *   - A DIFFERENT person (sessionPerson() is not $userId — and nobody is
     *     different from everybody): the session is emptied except the
     *     entries in SESSION_KEYS_KEPT_FOR_A_DIFFERENT_PERSON. A first sign-in
     *     on a browser nobody was signed in on counts too: a visitor's waiting
     *     message or form typing belongs to whoever was at the keyboard, who
     *     need not be the person now signing in.
     *   - The SAME person (re-authenticating — the "Add a password" page's
     *     "sign in again with Microsoft, Google or a passkey" (#731), or the
     *     two-factor step completing what the password step began): nothing
     *     is removed. Their own waiting message, their come-back address and
     *     everything else of theirs stays. Said exactly, because the code
     *     cannot know more: "of theirs" means "written while the session was
     *     theirs". Something written in the minutes between a password and a
     *     two-factor code, by whoever is at the keyboard then, is kept too —
     *     as it was before #900. That needs a second person to use the browser
     *     between somebody's two sign-in steps.
     *   - EITHER WAY the identifier is replaced and the old one's stored data
     *     deleted (`session_regenerate_id(true)`). That rotation is NOT made
     *     redundant by `session.use_strict_mode` (#705): strict mode refuses an
     *     identifier nobody issued; it does not replace one at a privilege
     *     boundary. The session is emptied BEFORE the rotation, as
     *     endSessionOfInactiveAccount() does, so that even if a new identifier
     *     cannot be issued the old one names an emptied session.
     *
     * WHY THE PROOF OF A FRESH SIGN-IN SURVIVES. SelfServicePassword's proof
     * (#731) is recorded by every path AFTER this call, for the person just
     * signed in, so the sign-in that records it never removes it. A proof
     * belonging to the PREVIOUS person is removed, which is right: it names
     * them, and recentlyProvedThemselves() would refuse it for anybody else.
     *
     * WHY NOT REFUSE A SIGNED-IN BROWSER AT /login/ms365 AND /login/google
     * INSTEAD, as the sign-in page does. The "Add a password" page sends a
     * signed-in member to exactly those addresses to prove who they are
     * (#731), so refusing would break the recovery route that feature exists
     * for. Deciding by WHO signs in covers that case and the shared browser
     * alike. (D-208, #1073: what the callbacks DO refuse while linking is
     * creating an account or signing in as a different one; they check that in
     * step 5, before this is reached.)
     *
     * WHAT IT CANNOT DO
     *   - Tell apart two people who share one ACCOUNT: to the portal that is
     *     one person.
     *   - Reach the kiosk hand-over (`kiosk_user_id`), which grants no sign-in
     *     and is not one of the six places that set `user_id`.
     *   - Judge whether somebody MAY sign in. Every caller has decided that.
     *
     * @param int $userId The account about to be signed in (for the second
     *                    step, about to be promoted from waiting-for-a-code).
     * @param int|null $versionReadWithPassword The account's sign-in version
     *                    as read in the SAME statement as the password hash
     *                    (#598). Only the password sign-in has one; every
     *                    other grant passes nothing and the number is read
     *                    here.
     *
     * @return void
     *
     * @throws \LogicException When no session is active. Every caller starts
     *                         one first; a grant into no session would be
     *                         silently lost, so it is refused loudly.
     */
    public static function beginSessionFor(int $userId, ?int $versionReadWithPassword = null): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new \LogicException('A sign-in was granted with no session active.');
        }

        // 🔢 Decided BEFORE anything is removed: is this the two-factor code
        //    step completing the SAME person's sign-in? Used up either way, so
        //    it can never carry over to a later grant in the same request.
        $completesCodeStep = self::$codeStepFor === $userId && self::sessionPerson() === $userId;
        self::$codeStepFor = null;

        if (self::sessionPerson() !== $userId) {
            // 🧹 Keep only what is on the list, by name. array_intersect_key()
            //    compares KEYS, so no value is ever looked at.
            $_SESSION = array_intersect_key(
                $_SESSION,
                array_flip(self::SESSION_KEYS_KEPT_FOR_A_DIFFERENT_PERSON)
            );
        }

        // 🔢 The sign-in version this session is signed in under (#598,
        //    D-104), so that a later password reset or change ends it. See
        //    SIGN_IN_VERSION_KEY for why a number and not a time.
        //      - The two-factor CODE step keeps the number its password step
        //        stored: a reset between the two must still end this session.
        //      - A PASSWORD sign-in passes the number it read in the same
        //        statement as the hash, so a change committing while the
        //        password is being checked still ends it.
        //      - Every other grant (Microsoft, Google, a passkey, an
        //        invitation) takes the account's number as it is now: none of
        //        them used the password, so no password change can be "missed".
        //    A database still waiting for migration 270 has no number; the
        //    session then carries none, which counts as 0.
        if ($completesCodeStep === true && is_int($_SESSION[self::SIGN_IN_VERSION_KEY] ?? null) === true) {
            // kept as it is
        } else {
            $version = $versionReadWithPassword ?? self::accountVersion(App::db(), $userId);
            if ($version === null) {
                unset($_SESSION[self::SIGN_IN_VERSION_KEY]);
            } else {
                $_SESSION[self::SIGN_IN_VERSION_KEY] = $version;
            }
        }

        // 🔖 A fresh sign-in is never a "restored" one (D-286): the markers of a remembered
        //    browser are removed here, and only `RememberedSignIn::startSessionFrom()` sets
        //    them again (after this call). The same person re-proving who they are therefore
        //    stops counting as restored.
        unset(
            $_SESSION[RememberedSignIn::SESSION_RESTORED],
            $_SESSION[RememberedSignIn::SESSION_ROW],
            $_SESSION[RememberedSignIn::SESSION_TOUCHED],
            $_SESSION[RememberedSignIn::SESSION_CONFIRM]
        );
        // 🧑‍🤝‍🧑 If this browser holds a "stay signed in" cookie that belongs to a DIFFERENT
        //    account, delete that row now: otherwise, when this person's browser is closed,
        //    the first person would come back. The same person keeps theirs. Never throws.
        RememberedSignIn::forgetThisBrowser(App::db(), $userId);

        // 🔄 A new identifier; `true` deletes the old one's stored data.
        session_regenerate_id(true);

        // 🔁 Anything this request already worked out about "the current
        //    person" was about the previous one.
        self::$activeAccountAsked = null;
        App::resetUser();
    }

    /**
     * Check if a user is currently authenticated.
     *
     * @return bool True if user is logged in
     */
    public static function check(): bool
    {
        self::ensureSession();
        return isset($_SESSION['user_id']);
    }

    /**
     * Require authentication or redirect to login page.
     * Saves the current URL so the user can be redirected back after login.
     *
     * THE SIGN-IN PAGE IS THE ORGANISATION'S OWN (#536). This used to send
     * everybody to the bare "/login". Where organisations are told apart by
     * the first part of the address, that is the DEFAULT organisation's
     * sign-in page: somebody who asked for "/north/account" signed in under
     * the wrong organisation's name and colours, and every link on that
     * page led further away from their own. Site::url() puts the
     * organisation's part on, and adds nothing when none is in use, so an
     * ordinary installation still gets exactly "/login?redirect=…".
     *
     * The address to come back to is the one the visitor asked for, as they
     * typed it, so it already carries the organisation's part.
     * safeRedirectUrl() judges it again after sign-in; nothing here is
     * trusted for that.
     *
     * @return void (terminates with redirect if not authenticated)
     */
    public static function requireLogin(): void
    {
        if (self::check() === false) {
            $asked = $_SERVER['REQUEST_URI'] ?? '/';
            // 🔐 #1148: a scheduled job sent here carries its token in the
            //    address, and "come back to" would put it in the sign-in
            //    page's address too: browser histories and server logs. Only
            //    the job addresses are cut; an ordinary page may carry its
            //    own `key` or `token` that the person needs on the way back
            //    (the e-mail template editor's `?key=`).
            $path = Router::extractPath();
            if ($path === 'cron' || str_starts_with($path, 'cron/') === true || str_starts_with($path, 'admin/maintenance/') === true) {
                $asked = Logger::withoutJobToken($asked);
            }
            header('Location: ' . Site::url('login') . '?redirect=' . urlencode($asked), true, 302);
            exit();
        }
    }

    /**
     * Check whether the active user is an event coordinator for the given
     * event (#341). Coordinators have edit / manage rights for ONE event
     * without site-wide admin privileges. Admins implicitly pass this check.
     *
     * Usage in event-mutating handlers:
     *   if (App::isAdmin() === false && Auth::isCoordinatorOf($eventId) === false) {
     *       http_response_code(403); exit('Forbidden');
     *   }
     */
    public static function isCoordinatorOf(int $eventId): bool
    {
        if ($eventId <= 0 || self::check() === false) {
            return false;
        }
        if (App::isAdmin() === true) {
            return true;
        }
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        $db = App::db();
        $stmt = $db->prepare(
            'SELECT 1 FROM tblEventCoordinators '
            . 'WHERE eventID = ? AND userID = ? AND revokedAt IS NULL LIMIT 1'
        );
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('ii', $eventId, $userId);
        $stmt->execute();
        $ok = (bool) $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($ok === false) {
            return false;
        }

        // 🛡️ DBS gate (#310). When safeguarding.dbs_required_for_coordinators
        //    is enabled, a coordinator must hold a valid (non-expired,
        //    non-revoked) DBS check or this method returns false. Settings
        //    lookup is per-request so toggling takes effect immediately.
        if ((string) Settings::get('safeguarding.dbs_required_for_coordinators', '0') === '1') {
            $stmt = $db->prepare(
                'SELECT 1 FROM tblDbsChecks '
                . 'WHERE userID = ? AND status = "valid" AND expiresAt >= CURDATE() '
                . 'ORDER BY dbsCheckID DESC LIMIT 1'
            );
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $hasDbs = (bool) $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($hasDbs === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check whether the active user is any kind of Event Team Hub member
     * for the given event (#386 Phase 1) — coordinator, crew leader/
     * participant, job assignee, or a `tblEventPeople` row (host / speaker
     * / organiser / …). Broader than `isCoordinatorOf()` (which grants
     * MANAGE rights); this grants VIEW rights on the Team Hub only.
     *
     * Mirrors `isCoordinatorOf()`'s shape exactly — admin bypass + DBS
     * gate come for free via the `isCoordinatorOf()` short-circuit below,
     * since a coordinator is always also a team member.
     *
     * Usage in the hub page:
     *   if ($eventId <= 0 || Auth::isEventTeamMember($eventId) === false) {
     *       http_response_code(403); exit('Forbidden');
     *   }
     */
    public static function isEventTeamMember(int $eventId): bool
    {
        if ($eventId <= 0 || self::check() === false) {
            return false;
        }
        if (self::isCoordinatorOf($eventId) === true) {
            return true;
        }
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        $db = App::db();

        // 🎨 Crew leader or participant.
        $stmt = $db->prepare(
            'SELECT 1 FROM tblEventCrewMembers m '
            . 'JOIN tblEventCrews c ON c.crewID = m.crewID '
            . 'WHERE c.eventID = ? AND m.userID = ? LIMIT 1'
        );
        if ($stmt !== false) {
            $stmt->bind_param('ii', $eventId, $userId);
            $stmt->execute();
            $ok = (bool) $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($ok === true) {
                return true;
            }
        }

        // 🧰 Job assignee.
        $stmt = $db->prepare(
            'SELECT 1 FROM tblEventJobAssignments a '
            . 'JOIN tblEventJobs j ON j.jobID = a.jobID '
            . 'WHERE j.eventID = ? AND a.userID = ? LIMIT 1'
        );
        if ($stmt !== false) {
            $stmt->bind_param('ii', $eventId, $userId);
            $stmt->execute();
            $ok = (bool) $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($ok === true) {
                return true;
            }
        }

        // 👤 Event person (host / speaker / musician / organiser / …).
        $stmt = $db->prepare(
            'SELECT 1 FROM tblEventPeople WHERE eventID = ? AND userID = ? LIMIT 1'
        );
        if ($stmt !== false) {
            $stmt->bind_param('ii', $eventId, $userId);
            $stmt->execute();
            $ok = (bool) $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($ok === true) {
                return true;
            }
        }

        return false;
    }

    /* ====================================================================== */
    /* CSRF protection                                                        */
    /* ====================================================================== */

    /**
     * Get or generate a CSRF token for form protection.
     *
     * @return string The CSRF token (64-character hex string)
     */
    public static function csrfToken(): string
    {
        self::ensureSession();

        if (isset($_SESSION['csrf_token']) === false) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }

    /**
     * Verify a submitted CSRF token using constant-time comparison.
     * Rotates the token after successful verification to prevent replay.
     *
     * @see https://owasp.org/www-community/attacks/csrf
     *
     * @param mixed $token The submitted token to verify. Typed `mixed`
     *                     because a request chooses the SHAPE of what it sends:
     *                     `csrf_token[]=x` used to throw and answer 500 (#624).
     *                     Anything that is not text is refused.
     *
     * @return bool True if the token is valid
     */
    public static function verifyCsrf(mixed $token): bool
    {
        self::ensureSession();

        if (is_string($token) === false || isset($_SESSION['csrf_token']) === false) {
            return false;
        }

        $valid = hash_equals($_SESSION['csrf_token'], $token);

        // 🔄 Rotate the token after successful verification to prevent replay attacks
        if ($valid === true) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $valid;
    }

    /**
     * The page that asks "Sign out?" with one button. See logout().
     *
     * Self-contained on purpose: it must draw when an organisation could not
     * be worked out, during maintenance, and for somebody who is not a member
     * of the organisation the address belongs to, so it uses no template.
     */
    private static function drawSignOutButton(): never
    {
        $esc = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        header('Cache-Control: no-store, private');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; "
            . "form-action 'self'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>Sign out</title>'
            . '<style>body{font-family:system-ui,sans-serif;text-align:center;padding:4rem 1rem;}'
            . 'button{padding:.625rem 1.5rem;border:0;border-radius:.375rem;background:#374151;color:#fff;font-size:1rem;cursor:pointer;}'
            . 'p{margin-top:1.5rem;}</style></head><body>'
            . '<h1>Sign out?</h1>'
            . '<form method="post" action="' . $esc(Site::url('logout')) . '">'
            . '<input type="hidden" name="csrf_token" value="' . $esc(self::csrfToken()) . '">'
            . '<button type="submit">Sign out</button></form>'
            . '<p><a href="' . $esc(Site::url('')) . '">Stay signed in</a></p>'
            . '</body></html>';
        exit();
    }

    /**
     * Check a form token WITHOUT spending it — for a read-only GET download only.
     *
     * WHY THIS EXISTS. `verifyCsrf()` above replaces the token every time it
     * accepts one, which is right for a write: it stops the same token being
     * replayed. It is wrong for a DOWNLOAD reached by an ordinary link, and
     * the Expenses approvals page proved why (#634). That page carries two
     * things built from the same token: the "Export" link, and the form that
     * approves or rejects a claim. Whichever was used first spent the token,
     * so the other one was then refused — export a list and the next approval
     * failed; approve a claim and the export link gave "Invalid or expired
     * form token". A download cannot fix this the way a background post can,
     * by taking a replacement token from the answer: the answer is a CSV file,
     * and the page it was clicked from never reloads.
     *
     * WHAT THIS DOES AND DOES NOT PROTECT. It still refuses a request that
     * carries no token, a wrong token, or one from another session, so a
     * stranger's page cannot make a signed-in person fetch this. What it gives
     * up is single use: the same address works twice. That is an acceptable
     * trade for a GET that only READS — it changes nothing, so there is
     * nothing for a replay to do twice — and it is NOT acceptable for anything
     * that writes.
     *
     * DO NOT USE THIS FOR A WRITE, and do not "simplify" a write onto it. If
     * you are reaching for this on a POST, the answer you want is
     * `ApiAuth::noteCsrfRotation()` and handing the replacement back.
     *
     * @param mixed $token The submitted token to check (not text: refused)
     *
     * @return bool True if the token is valid; the stored token is left alone
     */
    public static function verifyCsrfWithoutSpending(mixed $token): bool
    {
        self::ensureSession();

        if (is_string($token) === false || isset($_SESSION['csrf_token']) === false) {
            return false;
        }

        // Constant-time, exactly as above. The ONLY difference from
        // verifyCsrf() is that nothing is written back to the session.
        return hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * 🛡️ Validate and sanitize a redirect URL to prevent open redirect attacks.
     * Only allows relative paths on the same origin. Rejects protocol-relative
     * URLs, backslash tricks, anything with a scheme and external hosts.
     *
     * A SCHEME IS LOOKED FOR ONLY WHERE A BROWSER READS ONE (#910, D-161,
     * 15 November 2026). A browser takes "name:" as a scheme only at the very
     * start of an address, before its first "/", "?" or "#" (the WHATWG URL
     * standard's scheme state). This judge used to refuse a letter-run and a
     * colon ANYWHERE, so "/calendar?from=2026-06-01T10:30" was sent to the
     * front page ("T10:" read as a scheme), and with it every sign-in
     * `redirect` back to such a page and the language switch's return. The
     * owner decided the judge looks only at the part before the first "/",
     * "?" or "#". For an address this judge can accept, that part is EMPTY:
     * the rule "must begin with a single /" below is checked on the address
     * AS SENT (round 6), so nothing stands before its first "/" — and a
     * scheme must begin with a letter and stand before it. Decoding changes
     * only "%" codes, so the decoded address begins with "/" too. That rule
     * is what now
     * keeps `javascript:`, `data:` and every other scheme out. So there is no separate scheme test
     * any more — one that could never fire would only look like protection.
     * If the leading-"/" rule is ever loosened, the scheme question comes back
     * with it, and `tools/come-back-addresses-selftest.php` sends
     * "javascript:alert(1)" to every judged page to say so.
     *
     * THE SAME DECISION REACHES TWO MORE RULES (round 2 of #910's check): the
     * backslash rule and the DECODED control-character rule read only the path
     * — the address as sent, up to its first "?" or "#" — and so do the
     * "." / ".." rule and the organisation rule (round 3). A backslash or an encoded tab in a query or a fragment does
     * nothing to where a browser goes, and refusing them sent
     * "/people?search=C%3A%5CUsers" to the front page. A RAW control character
     * is still refused anywhere in the address, because a browser removes it
     * from the whole address before reading it, and so is a space at the very
     * end, which a browser trims. Measured by a differential run of this
     * method against the version before #910, in a one-organisation set-up
     * and with organisations told apart by the first part of the address:
     * nothing it accepts leaves the site, or the organisation — read both as
     * text and the way the server reads it, through Site::pathOfRequest() —
     * when a browser (WHATWG) resolves it.
     *
     * TWO RULES WERE ADDED BY THE LINK SWEEP (#536). Every older rule is
     * still here, in the same order, unchanged — except the old scheme test,
     * which #910 (D-161) replaced as described above.
     *
     * 1. NO TAB OR OTHER CONTROL CHARACTER, in any installation. A browser
     *    takes tabs and line breaks OUT of an address before reading it, so
     *    "/<tab>/other.example" is read as "//other.example", which is
     *    another site. None of the older rules saw that: the text does not
     *    start with "//" until the browser has removed the tab. A real
     *    address of this portal never holds such a character.
     *
     * 2. IT MUST STAY IN THE ORGANISATION THIS REQUEST IS IN, where
     *    organisations are told apart by the first part of the address. See
     *    staysInThisOrganisation(). Without it, a link to an organisation's
     *    sign-in page could carry "come back to /another-organisation/…",
     *    and a person who belongs to both would be working in the wrong one
     *    straight after signing in, with nothing on the page to say so.
     *
     * ONE RULE WAS ADDED BY #620, and every older rule is still here (the
     * scheme test was narrowed later, by #910).
     *
     * 3. NO "." OR ".." PART, in any installation, as sent or once decoded
     *    ("%2e%2e" is ".." to a browser). A browser works those out before
     *    it asks, so "/north/assets/../../outside" arrives as "/outside". The
     *    link sweep refused them only where organisations are told apart by
     *    the first part of the address, because only there do they leave an
     *    organisation; with one organisation, or the other two ways of
     *    telling them apart, such an address was ACCEPTED. That was right
     *    about where it leads and wrong as a rule: an address that says one
     *    place and goes to another is never one this portal writes, and the
     *    pages that once judged come-back addresses for themselves (#620)
     *    each needed the same refusal. Nothing the portal builds holds such a
     *    part (Site::url() never writes one), and only the PATH is read:
     *    "?a=../b" after the "?" is not a path part and is not refused. The
     *    path is what comes before the first RAW "?" or "#"; a "%3F" or "%23"
     *    inside it does not end it, because a browser does not read it as
     *    one, so "/north/x%3F/%2e%2e/%2e%2e/south" is refused (#910 round 3:
     *    the decoded text used to be cut at its decoded "?", and that address
     *    was accepted while a browser walked out to "/south").
     *
     * THE FALLBACK IS THE ORGANISATION'S OWN FRONT PAGE. It used to be the
     * bare "/", which under "the first part of the address" is the DEFAULT
     * organisation's front page. Callers that have no address to come back
     * to pass "/" as the address; under an organisation's part that is now
     * refused by rule 2 and so becomes that organisation's front page too.
     * With no organisation's part in use both are still exactly "/".
     *
     * WHAT IT CANNOT DO
     *   - It does not know whether the address is a real page. A made-up
     *     address inside the organisation is accepted, and answers "page not
     *     found" there.
     *   - It does not ask whether the PERSON belongs to the organisation.
     *     SiteGate does that on the next request, for every address.
     *   - In the other two ways of telling organisations apart (the sign-in
     *     session, or an address of its own each) the path does not say
     *     which organisation, so rule 2 has nothing to judge and does not
     *     run. An address with another host name is refused by the older
     *     rules in every way.
     *
     * @see https://cheatsheetseries.owasp.org/cheatsheets/Unvalidated_Redirects_and_Forwards_Cheat_Sheet.html
     * @see https://url.spec.whatwg.org/#concept-basic-url-parser  (tabs and line breaks are removed)
     *
     * WHY IT TAKES `mixed` RATHER THAN `string`
     * Every caller hands this method a value the REQUEST chose, and a request
     * chooses the TYPE as well as the value. Five callers pass
     * `$_GET['redirect']`, where `?redirect[]=x` makes PHP hand over an ARRAY;
     * `_apps/auth/login/webauthn.php` passes `$input['redirect']` out of the
     * posted JSON, where the type is chosen just as freely. While this was
     * declared `string $url`, such a value threw a TypeError inside the caller,
     * and on the two-factor gates the request died with the session half built —
     * found by the Codex review of 27 October 2026, and a fifth gate found after
     * it by the independent check, precisely because a search for
     * `safeRedirectUrl($_GET[` cannot see a JSON body. All of those gates were
     * reordered so a throw there is harmless, but a method whose whole job is to
     * make untrusted input safe should not be the thing that explodes on it.
     * Anything that is not a string is treated exactly like a refused address:
     * the caller gets the fallback. Do not narrow this back to `string`.
     *
     * @param mixed       $url      The raw redirect address, normally from
     *                              `$_GET['redirect']`. Anything that is not a
     *                              string is refused rather than throwing.
     * @param string|null $fallback Where to go when the address is refused.
     *                              Null (the usual case) means this
     *                              organisation's own front page.
     *
     * @return string A safe redirect URL
     */
    public static function safeRedirectUrl(mixed $url, ?string $fallback = null): string
    {
        // 🏠 A default value in the list of parameters must be fixed text, so
        //    the organisation's front page is worked out here instead.
        $fallback ??= Site::url('');

        // 🚫 Not a string at all (an array from `?redirect[]=x`, or a number):
        //    refuse it the same way a bad address is refused.
        if (is_string($url) === false) {
            return $fallback;
        }

        // 🔍 Decode the URL to catch encoded bypass attempts (%2F, %5C, etc.)
        $decoded = rawurldecode($url);

        // 🚫 Must start with a single forward slash (relative path), AS SENT.
        //    This is also the scheme rule (#910, D-161): a scheme can only
        //    stand before the first "/", "?" or "#", and here nothing does.
        //
        //    AS SENT, not decoded (round 6 of #910's check). Only the decoded
        //    form used to be asked, so "%2Fx/a:0" was accepted: decoded it
        //    begins with "/", but a browser does not decode it first — it
        //    reads "%2Fx/a:0" as RELATIVE to the page it is on and sends
        //    "/payments/%2Fx/a:0", which is not the address the rules below
        //    judged. With a raw "/" first, what they judge is what a browser
        //    sends. This one test refuses all of: an encoded "/" first
        //    ("%2F…", "%252F…"), and a raw tab, line break or space in front
        //    (which a browser would strip), since none of them is a "/".
        //    "/%2F…" decodes to "//" and is refused by the next rule.
        //    The decoded form is no longer asked here: once the address as
        //    sent begins with "/", so does the decoded one (decoding changes
        //    only "%" codes), so that half could never fire and was removed
        //    (round 7). Nothing the portal builds writes a come-back address
        //    beginning with an encoded "/".
        if (str_starts_with($url, '/') === false) {
            return $fallback;
        }

        // 🚫 Reject protocol-relative URLs (//evil.com)
        if (str_starts_with($decoded, '//') === true) {
            return $fallback;
        }

        // ✂️ THE PATH, AS SENT (#910, D-161, round 2 of its check). Everything
        //    before the first "?" or "#" of the address as it was handed in —
        //    split on the RAW text, never the decoded, because "%3F" in a path
        //    is not a "?" to a browser. The backslash and decoded-control-
        //    character rules below read ONLY this part. A browser does nothing
        //    with a backslash or an encoded tab in a query or a fragment: it
        //    stays on the page the path names. Reading the whole address
        //    refused "/people?search=C%3A%5CUsers" and "/people?q=x%09y", and
        //    the language switch, which hands the judge its whole return
        //    address, sent such a page to the front page. D-161 rules out the
        //    judge reading the whole address.
        $pathSent    = substr($url, 0, strcspn($url, '?#'));
        $pathDecoded = rawurldecode($pathSent);

        // 🚫 Reject a backslash in the path, as sent or decoded: a browser
        //    reads "/\host" as "//host", another site.
        if (str_contains($pathDecoded, '\\') === true) {
            return $fallback;
        }

        // 🚫 Reject tabs, line breaks and every other control character
        //    (rule 1 above): AS SENT, ANYWHERE in the address — a browser takes
        //    a raw tab or line break out of the whole address before reading
        //    it, and a raw line break in a Location header is never wanted —
        //    and once DECODED, in the path only ("%09" in a query is three
        //    ordinary characters to a browser).
        if (preg_match('/[\x00-\x1F\x7F]/', $url . $pathDecoded) === 1) {
            return $fallback;
        }

        // 🚫 Reject a space at the END of the address as sent. A browser trims
        //    spaces from both ends of an address before reading it (the WHATWG
        //    parser removes leading and trailing C0 controls and spaces), so
        //    "/north/.. " is read as "/north/..", which climbs out of the
        //    organisation, while the "." / ".." rule below sees a part ".. ".
        //    Found by the differential run of round 3 of #910's check. (A
        //    space at the start is already refused: the address as sent must
        //    begin with "/". A space inside is encoded, not trimmed.)
        if (str_ends_with($url, ' ') === true) {
            return $fallback;
        }

        // 🚫 (#910, D-161) No "letter-run and colon ANYWHERE" test here any
        //    more. It refused "/calendar?from=2026-06-01T10:30" and every other
        //    address with a time in it, while the only place a browser reads a
        //    scheme is already covered by the leading-"/" rule above. See the
        //    docblock. Do not put it back to "be safe": it is the cry-wolf
        //    direction, and it sent people to the wrong page.

        // 🚫 Refuse an address the SERVER could not read a path out of (round
        //    4 of #910's check). PHP's parse_url() gives up on a path holding a
        //    colon and one to five digits ("/north/a:0", "/north/x:12345",
        //    "/north/2026-06-01T10:30"), and both of the portal's own readers of
        //    a request's path then use "/": the request is answered as the
        //    DEFAULT organisation, whatever its first part says. Asked of the
        //    address as a browser will SEND it — without its fragment, which a
        //    browser never sends ("/north/a:0#x" is sent as "/north/a:0") — and
        //    through Site::pathOfRequest(), the same rule the server uses, so
        //    the two cannot drift. A time in the QUERY is unaffected
        //    ("/calendar?from=2026-06-01T10:30" reads as "/calendar"). This is
        //    refused in every set-up (truly so only since round 6, when the
        //    address as sent was required to begin with "/" as well; before,
        //    "%2Fx/a:0" was judged as "/a:0" while a browser sent something
        //    else): with one organisation such an address is
        //    answered as the front page, which is not where it says it goes,
        //    and no page the portal draws has such a path.
        //
        //    WHAT ROUND 3 GOT WRONG, kept so it is not repeated: an older
        //    parse_url() test here was removed as dead because it "could never
        //    find a host" — true of hosts, and the measurement behind it was
        //    about leaving the SITE. But a failed parse_url() was also the only
        //    thing refusing these paths, which stay on the site and leave the
        //    ORGANISATION. Removing it let "/north/a:0" through from inside
        //    "north" (measured over HTTP: the person landed in the default
        //    organisation). This test is that one, asked the server's way.
        if (Site::pathOfRequest(substr($url, 0, strcspn($url, '#'))) === null) {
            return $fallback;
        }

        // 🚫 Reject a "." or ".." part, in every set-up (rule 3 above), in the
        //    path ONCE DECODED — which covers the path as sent too: decoding
        //    leaves every raw "." and "/" where it was and can only ADD a "/"
        //    (from "%2F"), so a "." or ".." part as sent is still one once
        //    decoded. A second test of the path as sent therefore changed no
        //    answer over millions of addresses (round 4 of #910's check) and
        //    was removed rather than left to look like protection.
        //    The decoded path is NOT cut again at a "?" or "#" it holds: those
        //    came from "%3F" and "%23", which a browser does not read as the end
        //    of the path. The first version cut it, so
        //    "/north/x%3F/%2e%2e/%2e%2e/south/p" was judged only as far as
        //    "/north/x" while a browser walked out to "/south/p" (round 3 of
        //    #910's check; older than #910).
        $parts = explode('/', $pathDecoded);
        if (in_array('.', $parts, true) === true || in_array('..', $parts, true) === true) {
            return $fallback;
        }

        // 🏢 Reject an address that leaves this organisation (rule 2 above),
        //    judged on the same two forms of the path, for the same reason.
        if (self::staysInThisOrganisation($pathSent, $pathDecoded) === false) {
            return $fallback;
        }

        // ✅ URL is a safe relative path
        return $url;
    }

    /**
     * 🔙 Where to send somebody after a sign-in, when the request itself does
     *    not say — and the ONE place `login_redirect` is taken out of the
     *    session.
     *
     * WHAT THIS FIXED, measured rather than assumed (#731). `login_redirect`
     * is documented at the top of this class as "where to go back to after
     * signing in", and FOUR places WRITE it — `_apps/auth/login/index.php`,
     * `_apps/auth/login/webauthn.php` and the two single-sign-on callbacks in
     * this file — but every one of them only in its two-factor branch, and
     * only `_apps/auth/2fa/verify.php` ever READ it. Established with
     * `git grep -n login_redirect 5f37e4f -- web/`: four writes, one read, and
     * two mentions in comments. The ordinary
     * single-sign-on path ended `self::safeRedirectUrl($_GET['redirect'] ?? '/')`,
     * and nothing puts a `redirect` parameter on a callback address: the
     * provider sends the person to the one address registered with it. So a
     * page that wanted somebody brought back to it after a Microsoft or Google
     * sign-in had no way to ask.
     *
     * "Add a password to my own account" needs exactly that: the person is
     * asked to sign in again by the method they really have, and must come
     * back to the page they were on.
     *
     * IT IS TAKEN, not merely read. Leaving it behind would send the person's
     * NEXT sign-in to the same place, long after they had given up on it.
     *
     * **Be exact about that, because `??` SHORT-CIRCUITS.** Every caller writes
     * `$_GET['redirect'] ?? self::comeBackAfterSignIn()`, so when the request
     * DOES carry a `redirect` this method is never called and the stored
     * address is not taken — it stays for the next sign-in. Nothing can put a
     * `redirect` on a callback address today, which is why that branch is not
     * reached in practice; the claim above is "it is taken when it is read",
     * never "it can never linger".
     *
     * WHAT IT DOES NOT DO: it does not judge the address. Every caller already
     * hands the answer to {@see safeRedirectUrl()}, which is the one place an
     * address is judged safe, and adding a second test here would be a second
     * copy of that rule.
     *
     * TWO THINGS THIS CANNOT DO, said plainly:
     *   - It cannot carry a come-back address through a two-factor step on a
     *     single-sign-on account by itself. That branch overwrites
     *     `login_redirect` with its own value, which is now built from this
     *     answer so the address survives — but if that branch is ever changed
     *     back to a literal, the come-back is lost again and nothing here
     *     would notice.
     *   - It is not exercised end to end by any test in this repository,
     *     because that needs a real Microsoft or Google sign-in. The rule
     *     itself — take it, answer the fall-back when there is none — is asked
     *     directly by `tools/self-service-password-selftest.php`.
     *
     * @return string The stored address, or '/' when there is none. Pass it
     *                through {@see safeRedirectUrl()} before using it.
     */
    public static function comeBackAfterSignIn(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '/';
        }
        $kept = $_SESSION['login_redirect'] ?? null;
        unset($_SESSION['login_redirect']);

        return is_string($kept) === true && $kept !== '' ? $kept : '/';
    }

    /**
     * 🏢 Would this address keep the visitor in the organisation the request
     * is in? Only asked where organisations are told apart by the first part
     * of the address; in every other set-up the answer is yes, because the
     * path says nothing about the organisation.
     *
     * It is handed the PATH only, in both forms: as it was sent (up to its
     * first raw "?" or "#") and that once decoded, NOT cut again at a "?" or
     * "#" the decoding produced (#910 round 3: cutting at a decoded "%3F" let
     * "/north/x%3F/%2e%2e/%2e%2e/south/p" through). BOTH must pass. The
     * browser is handed the first; a server in between may see the second.
     *
     * A "." or ".." part never reaches here: safeRedirectUrl() refuses it
     * first, in every set-up (rule 3 there, #620). It used to be refused
     * HERE, which is why it held only where organisations are told apart by
     * the first part of the address. The test below stays as a second line,
     * because without it "/north/../south/x" would be judged by its first
     * part, "north", and pass.
     *
     *   - A "." or ".." part is refused (see above).
     *   - The request is under an organisation's part ("/north/login"): the
     *     address must start with that same part, spelt the same way.
     *     Anything else is refused, another organisation's part and an
     *     address with no part at all alike.
     *   - The request has no organisation's part ("/login", which is the
     *     default organisation): the address must not start with the part of
     *     another active organisation. That needs the database, and asks it
     *     the same question Site::detectFromPath() asks about a request, so
     *     the two agree on what counts as an organisation's part (capital
     *     letters included; the database compares them its own way). If the
     *     question cannot be asked, the address is refused.
     *
     * WHY THE QUESTION IS WRITTEN OUT HERE and not shared with Site: Site.php
     * was outside the package that added this (roll-out F8). If the question
     * in Site::detectFromPath() ever changes, change this one with it.
     *
     * WHAT IT CANNOT DO: it judges the first part only. Whether the rest is
     * a real page, and whether the person may open it, are other checks.
     */
    private static function staysInThisOrganisation(string $pathSent, string $pathDecoded): bool
    {
        if (Site::isMultisiteEnabled() === false || Site::detectionMode() !== Site::MODE_PATH) {
            return true;
        }

        $prefix = Site::pathPrefix();
        $firsts = [];
        foreach ([$pathSent, $pathDecoded] as $form) {
            // Each form is already the path only (nothing after a RAW "?" or
            // "#" chooses the organisation). It is not cut again at a "?" or
            // "#" the decoding produced. That choice IS visible — cutting
            // would refuse more, e.g. "/south%3Fx/p" from the default
            // organisation — but refusing those is not needed: the server
            // reads the RAW first part ("south%3Fx", no organisation), and the
            // "." / ".." rule has already refused any dot part behind it.
            //
            // THE AS-SENT FORM IS THE ONE THAT MATTERS here: Site's own
            // detectFromPath() reads the RAW first part and never decodes it,
            // so "/%6eorth/x" or "/north%2Fx" from inside "north" would put the
            // person in the default organisation. Both are pinned by
            // tools/come-back-addresses-selftest.php and site-addresses.
            // The DECODED form only ever refuses MORE: from the default
            // organisation, "/%73outh/x" is looked up as "south" and refused,
            // although the server would read "%73outh", find nothing and stay
            // in the default organisation. That refusal is harmless and kept
            // on purpose (an address naming another organisation in disguise
            // is never one the portal writes); come-back-addresses pins it.
            //
            // The "." / ".." test below is a DELIBERATE SECOND LINE that no
            // test can tell apart from its absence today: safeRedirectUrl()
            // refuses such a part before calling this. It stays because this
            // helper's answer would be wrong without it if it were ever called
            // first ("/north/../south/x" judged by "north" alone).
            $parts = explode('/', ltrim($form, '/'));
            if (in_array('.', $parts, true) === true || in_array('..', $parts, true) === true) {
                return false;
            }
            if ($prefix !== '' && $parts[0] !== $prefix) {
                return false;
            }
            $firsts[$parts[0]] = true;
        }
        if ($prefix !== '') {
            return true;
        }

        try {
            $stmt = App::db()->prepare('SELECT siteID FROM tblSites WHERE siteKey = ? AND isActive = 1 LIMIT 1');
            if ($stmt === false) {
                return false;
            }
            foreach (array_keys($firsts) as $first) {
                $first = (string) $first; // PHP turns a key of digits into a number
                if ($first === '') {
                    continue;
                }
                $stmt->bind_param('s', $first);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                // 🔢 A number from a prepared statement, never text.
                if ($row !== null && (int) $row['siteID'] !== Site::id()) {
                    $stmt->close();

                    return false;
                }
            }
            $stmt->close();
        } catch (\Throwable $e) {
            // Refused, and said once in PHP's error log: a sign-in that lands
            // on the front page for no visible reason should be findable.
            error_log('[WebMS-Intra] Auth::safeRedirectUrl could not ask which organisation an address belongs to, so it was refused: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    /* ====================================================================== */
    /* Microsoft 365 OAuth flow                                               */
    /* ====================================================================== */

    /**
     * Begin the Microsoft 365 OAuth authorization flow.
     * Redirects the user to Microsoft's login page.
     *
     * @see https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-auth-code-flow
     *
     * @return void (terminates with redirect)
     */
    public static function loginMS365(): void
    {
        global $SETTINGS;

        if (($SETTINGS['auth']['ms365']['enduser']['clientID'] ?? '') === '') {
            throw new RuntimeException('MS365 client ID not configured.');
        }

        $clientId    = $SETTINGS['auth']['ms365']['enduser']['clientID'];
        $redirectUri = $SETTINGS['auth']['ms365']['enduser']['redirectURI'];
        $tenantId    = $SETTINGS['auth']['ms365']['tenantID'];

        self::ensureSession();
        // 🔑 D-289: a signed-in member opening this address directly, with no recent sign-in and nothing of
        //    this provider linked yet, can only be trying to link a new sign-in: turned away here, as the
        //    callback would anyway.
        if (self::linkingNeedsSignInFirst('ms365') === true) {
            self::recordLinkingRefused('Microsoft', self::linkingFor(), 'without a recent sign-in');
            self::oauthError(SsoSignInProblem::NEEDS_SIGN_IN, 'Microsoft', 403);
        }

        // 🔐 Generate state parameter for CSRF protection of the OAuth flow
        $state = bin2hex(random_bytes(16));
        $_SESSION['oauth_state'] = $state;
        // 🔐 The wish to stay signed in (D-286), written true OR false EVERY time so an old "true"
        //    can never linger. True only when the tick was drawn here and sent as `?stay=1`.
        $_SESSION['oauth_stay'] = (($_GET['stay'] ?? '') === '1' && RememberedSignIn::offeredHere() === true);

        $authUrl  = 'https://login.microsoftonline.com/' . $tenantId . '/oauth2/v2.0/authorize?';
        $authUrl .= http_build_query([
            'client_id'     => $clientId,
            'response_type' => 'code',
            'redirect_uri'  => $redirectUri,
            'response_mode' => 'query',
            'scope'         => 'openid email profile offline_access User.Read',
            'state'         => $state,
        ]);

        header('Location: ' . $authUrl, true, 302);
        exit();
    }

    /**
     * Handle the OAuth callback from Microsoft after user consent.
     * Exchanges the authorization code for tokens, verifies the JWT ID token,
     * upserts the user in the database, and creates a session.
     *
     * D-208 (#1073): when the browser is already SIGNED IN (the Account page's
     * link button, "Add a password") this is LINKING, and it never creates an
     * account or signs in as a different one: it attaches only to the member's
     * own account, and refuses an identity that matches nobody, is linked to
     * another account, or carries another account's e-mail address.
     *
     * @see https://learn.microsoft.com/en-us/entra/identity-platform/id-tokens
     *
     * @return void (terminates with redirect on success or error message on failure)
     */
    public static function callbackMS365(): void
    {
        self::ensureSession();
        global $SETTINGS, $mysqli;

        /* ----------------------- 0. Rate limit OAuth callbacks ------------- */
        if (RateLimiter::isBlocked() === true) {
            self::oauthError(SsoSignInProblem::TOO_MANY, 'Microsoft', 429);
        }

        /* ----------------------- 1. Validate OAuth state ------------------- */
        // 🛡️ The STORED state must exist and be non-empty before anything is
        //    compared. This used to be `hash_equals($_SESSION['oauth_state'] ?? '',
        //    $_GET['state'] ?? '')`, and an empty `?state=` therefore PASSED when no
        //    sign-in had been started at all: `isset()` is true for an empty string
        //    and `hash_equals('', '')` is true. That let somebody fetch an
        //    authorization code for THEIR OWN account and hand a visitor a callback
        //    address carrying it, signing that visitor into the attacker's account —
        //    with no credential of the victim's needed. Found by the Codex review,
        //    27 October 2026. The GUARD'S LOGIC was reproduced against real PHP
        //    before it was changed; no live Microsoft or Google sign-in was ever
        //    run, here or in the check, because nothing in this repository can
        //    get a real authorization code.
        //    `is_string()` is here because `?state[]=x` would otherwise reach
        //    hash_equals() as an array and throw.
        $storedState = (string) ($_SESSION['oauth_state'] ?? '');
        if ($storedState === ''
            || isset($_GET['state']) === false
            || is_string($_GET['state']) === false
            || hash_equals($storedState, $_GET['state']) === false
        ) {
            Logger::errorPlatform('Auth', 'Error', 'OAUTH_STATE', 'Invalid OAuth state parameter', '');
            self::oauthError(SsoSignInProblem::STATE, 'Microsoft');
        }

        if (isset($_GET['code']) === false) {
            Logger::errorPlatform('Auth', 'Error', 'OAUTH_CODE', 'Authorization code missing from callback', '');
            self::oauthError(SsoSignInProblem::NO_CODE, 'Microsoft');
        }

        // 🧹 Clear the OAuth state to prevent replay
        unset($_SESSION['oauth_state']);
        // 🔐 The wish to stay signed in (D-286) is taken out HERE, before beginSessionFor() can empty
        //    the session, and spent once. It is deliberately NOT on the list of entries kept for a
        //    different person: somebody who ticked and gave up must not hand their tick to the next.
        $stay = self::takeStayWish();

        // 🧪 A "Test sign-in" from the step-by-step guide (see SsoSetupTest): asked once,
        //    here, after the state is proven. A test stops after the token is checked and
        //    never signs in, creates, links or changes anything.
        $setupTest = SsoSetupTest::take('ms365', App::isAdmin() === true);
        if (SsoSetupTest::wasTurnedDown() === true) {
            SsoSetupTest::fail('ms365', 'test_expired', 'The test sign-in ran out of time or no longer matched. Nothing was changed. Start the test again.');
        }

        $code         = $_GET['code'];
        $clientId     = $SETTINGS['auth']['ms365']['enduser']['clientID'];
        $clientSecret = $SETTINGS['auth']['ms365']['enduser']['clientSecret'];
        $redirectUri  = $SETTINGS['auth']['ms365']['enduser']['redirectURI'];
        $tenantId     = $SETTINGS['auth']['ms365']['tenantID'];

        /* ----------------------- 2. Exchange code for tokens --------------- */
        $tokenEndpoint = 'https://login.microsoftonline.com/' . $tenantId . '/oauth2/v2.0/token';
        $tokenResp = self::curlPost($tokenEndpoint, [
            'client_id'     => $clientId,
            'scope'         => 'openid email profile offline_access User.Read',
            'code'          => $code,
            'redirect_uri'  => $redirectUri,
            'grant_type'    => 'authorization_code',
            'client_secret' => $clientSecret,
        ]);

        if ($tokenResp === null) {
            self::oauthError(SsoSignInProblem::TOKEN_REQUEST, 'Microsoft');
        }

        $tokenData = json_decode($tokenResp, true);
        if (json_last_error() !== JSON_ERROR_NONE || isset($tokenData['id_token']) === false) {
            Logger::errorPlatform('Auth', 'Error', 'TOKEN_RESPONSE', 'Invalid token response from MS365', '');
            self::oauthError(SsoSignInProblem::TOKEN_RESPONSE, 'Microsoft');
        }

        $idToken = $tokenData['id_token'];

        /* ----------------------- 3. Verify ID token via JWKS --------------- */
        // 🔐 Fetch the JWKS keys from Microsoft's discovery endpoint
        // See: https://learn.microsoft.com/en-us/entra/identity-platform/access-tokens#validating-tokens
        $jwksUri  = 'https://login.microsoftonline.com/' . $tenantId . '/discovery/v2.0/keys';
        $jwksJson = file_get_contents($jwksUri);
        if ($jwksJson === false) {
            Logger::errorPlatform('Auth', 'Error', 'JWKS_FETCH', 'Unable to retrieve JWKS from ' . $jwksUri, '');
            self::oauthError(SsoSignInProblem::SIGNING_KEYS, 'Microsoft');
        }

        $jwks = json_decode($jwksJson, true);

        try {
            $payload = SimpleJWT::decode($idToken, $jwks, [
                'aud' => $clientId,
                'iss' => [
                    'https://login.microsoftonline.com/' . $tenantId . '/v2.0',
                    'https://sts.windows.net/' . $tenantId . '/',
                ],
            ]);
        } catch (RuntimeException $ex) {
            Logger::errorPlatform('JWT', 'Error', 'VERIFY_FAIL', $ex->getMessage(), '');
            self::oauthError(SsoSignInProblem::TOKEN_VERIFY, 'Microsoft');
        }

        /* ----------------------- 4. Extract user info ---------------------- */
        $sub    = $payload['sub'] ?? $payload['oid'] ?? '';
        $email  = strtolower($payload['preferred_username'] ?? ($payload['email'] ?? ''));
        $name   = $payload['name'] ?? '';
        $avatar = $payload['picture'] ?? '';

        if ($email === '') {
            Logger::errorPlatform('Auth', 'Error', 'NO_EMAIL', 'No email in ID token payload', '');
            self::oauthError(SsoSignInProblem::NO_EMAIL, 'Microsoft');
        }

        // 🧪 End of a test sign-in (before any account is looked at). Never returns.
        if ($setupTest === true) {
            SsoSetupTest::finish(SsoSetupTest::microsoftResult($mysqli, $payload, (string) $tenantId, SsoSetupTest::siteId()));
        }

        // 🚪 The sign-in group list: when an organisation has switched it on, only people in a listed
        //    Microsoft group get further. Asked HERE, before anything can update, link, create or
        //    sign in, so a refusal leaves no trace on any account. The account the sign-in will reach
        //    is found by a READ only (the same two lookups as step 5) and judged in every organisation
        //    it belongs to, because a signed-out request names only the address's organisation. It
        //    fails closed (no list of groups = refused); see `SsoGroupGate`.
        $gateCandidate = self::findUserByLink('ms365', $sub !== '' ? $sub : $email, $mysqli) ?? self::findUserByEmail($email, $mysqli);
        $groupGate = SsoGroupGate::decideForSignIn($mysqli, Site::id(), $gateCandidate ?? 0, $payload, (string) $tenantId);
        if ($groupGate['allowed'] !== true) {
            SsoGroupGate::recordRefusal($groupGate);
            self::oauthError(SsoSignInProblem::GROUP_REQUIRED, 'Microsoft', 403);
        }

        /* ----------------------- 5. Find or create user -------------------- */
        // 🔗 D-208 (#1073): is a SIGNED-IN member linking? Read before anything
        //    below can change the session. While linking, the only account
        //    this may attach to is the member's own; nothing is created and
        //    nobody is switched. Every refusal sits BEFORE any update, link,
        //    creation or sign-in, so the other account is left untouched.
        $linkingFor = self::linkingFor();
        // #1121: set when the identity's link row turned out to be another account's.
        $linkNotMade = false;

        // 🔍 Check if there's already a linked account for this MS365 sub
        $userId = self::findUserByLink('ms365', $sub !== '' ? $sub : $email, $mysqli);

        if ($userId !== null && $linkingFor !== 0 && $userId !== $linkingFor) {
            self::recordLinkingRefused('Microsoft', $linkingFor, 'is already linked to a different account');
            self::oauthError(SsoSignInProblem::LINKED_ELSEWHERE, 'Microsoft', 403);
        }

        // 🔗 #1121: the same refusal when the other account is switched off
        //    (the look-up above does not see it). Refused here, before any
        //    update, and without saying whose it is.
        if ($userId === null && $linkingFor !== 0
            && !in_array(self::identityLinkedTo('ms365', $sub !== '' ? $sub : $email, $mysqli), [null, $linkingFor], true)) {
            self::recordLinkingRefused('Microsoft', $linkingFor, 'is already linked to a different account');
            self::oauthError(SsoSignInProblem::LINKED_ELSEWHERE, 'Microsoft', 403);
        }

        if ($userId === null) {
            // 🔍 Try to match by email address (auto-link / legacy upsert)
            $userId = self::findUserByEmail($email, $mysqli);

            if ($userId !== null) {
                // 🔗 D-208 (#1073): its e-mail address is somebody ELSE's account.
                //    Refused before the update and the link below, which would
                //    change that account and sign this browser in as it.
                if ($linkingFor !== 0 && $userId !== $linkingFor) {
                    self::recordLinkingRefused('Microsoft', $linkingFor, 'carries the e-mail address of a different account');
                    self::oauthError(SsoSignInProblem::EMAIL_ELSEWHERE, 'Microsoft', 403);
                }

                // 🔑 D-289: LINKING a new sign-in to the account is a sensitive change, so it asks for a
                //    sign-in within the last five minutes — from EVERYBODY, not only a kept sign-in.
                //    Reached only when this identity is NOT yet linked to the member (an identity already
                //    linked to them is how they prove themselves, and passes: `$userId` would then have
                //    come from `findUserByLink()` above and this branch is skipped). The proof was
                //    recorded by whichever real sign-in the person last did, never by this callback
                //    first, so a borrowed or kept session cannot attach a new way in. Refused BEFORE
                //    the update and the link below.
                if ($linkingFor !== 0 && SelfServicePassword::recentlyProvedThemselves($linkingFor) === false) {
                    self::recordLinkingRefused('Microsoft', $linkingFor, 'without a recent sign-in');
                    self::oauthError(SsoSignInProblem::NEEDS_SIGN_IN, 'Microsoft', 403);
                }

                // ♻️ Update existing user's name and avatar
                // D-305: a sign-in never switches an account back on. The look-up
                //    found it switched on; writing `isActive` here only undid a
                //    switch-off made in between.
                // 🔒 #1064 round 8: never on an account a merge has closed. The look-up
                //    above found it switched on, but a merge committing in between
                //    would otherwise be undone here. The condition is re-read
                //    after any wait for the merge's lock (`AccountMerge::stillClosedSql()`'s marker).
                $upd = $mysqli->prepare('UPDATE `tblUsers` SET `fullName` = ?, `avatarPath` = ? WHERE `userID` = ? '
                    . "AND `emailAddress` <> CONCAT('merged-', `userID`, '@merged.invalid')");
                if ($upd !== false) {
                    $upd->bind_param('ssi', $name, $avatar, $userId);
                    $upd->execute();
                    $upd->close();
                }

                // 🔗 Auto-link the MS365 account
                if (self::linkAccount($userId, 'ms365', $sub !== '' ? $sub : $email, $email, $mysqli) === false) {
                    if ($linkingFor !== 0) {
                        self::oauthError(SsoSignInProblem::LINKED_ELSEWHERE, 'Microsoft', 403);
                    }
                    $linkNotMade = true;
                }
            } else {
                // 🚫 Deactivated-account guard (#B7b). See
                // findInactiveUserByEmail()'s docblock for the full
                // rationale — without this, an offboarded user signing
                // back in via MS365 would crash createUser() on the
                // emailAddress UNIQUE constraint instead of seeing a
                // clean error.
                $switchedOffId = self::findInactiveUserByEmail($email, $mysqli);
                if ($switchedOffId !== null) {
                    // #933: the account's NUMBER, and the account in its own
                    //    column, never the e-mail address in the words — an
                    //    erasure empties the column and cannot reach words.
                    Logger::activity('LoginBlocked', 'MS365 sign-in attempt for deactivated account #' . $switchedOffId, $switchedOffId);
                    self::oauthError(SsoSignInProblem::SWITCHED_OFF, 'Microsoft', 403);
                }

                // 🆕 May a Microsoft sign-in make a NEW account here? (#1042,
                //    D-185). Asked only here, after the link, the e-mail
                //    address and the switched-off guard have all found
                //    nothing — which is also exactly what a member whose link
                //    and address changed after a restored backup looks like,
                //    and why it is a setting. A refusal signs nobody in and
                //    makes nothing.
                // 🔗 D-208 (#1073): linking NEVER makes an account, whatever
                //    `auth.sso.createAccounts` says. Only somebody signing in can.
                if ($linkingFor !== 0) {
                    self::recordLinkingRefused('Microsoft', $linkingFor, 'matched no account');
                    self::oauthError(SsoSignInProblem::NO_ACCOUNT, 'Microsoft', 403);
                }

                self::refuseNewAccountUnlessAllowed('Microsoft');

                // ➕ Create new user + link
                $userId = self::createUser($name, $email, $avatar, $mysqli);
                if (self::linkAccount($userId, 'ms365', $sub !== '' ? $sub : $email, $email, $mysqli) === false) {
                    $linkNotMade = true;
                }
            }
        } else {
            // ♻️ Update name/avatar on existing linked user
            $upd = $mysqli->prepare('UPDATE tblUsers SET fullName = ?, avatarPath = ? WHERE userID = ?');
            if ($upd !== false) {
                $upd->bind_param('ssi', $name, $avatar, $userId);
                $upd->execute();
                $upd->close();
            }
        }

        /* ----------------------- 6. Create session -------------------------- */
        // 🔑 beginSessionFor() is the ONE place a sign-in decides what it keeps
        //    of the session before it (#900): somebody else's waiting messages
        //    and typing are removed, the same person's are kept, and the
        //    identifier is replaced either way (fixation defence — see
        //    https://owasp.org/www-community/attacks/Session_fixation). This
        //    used to be a bare `session_regenerate_id(true)`, which keeps every
        //    entry: and this address does not refuse a browser somebody is
        //    already signed in on, because the "Add a password" page sends a
        //    signed-in member here on purpose (#731).
        self::beginSessionFor($userId);

        $_SESSION['user_id']    = $userId;
        $_SESSION['user_name']  = $name;
        $_SESSION['user_email'] = $email;

        if ($linkNotMade === true) {
            // After beginSessionFor(), which clears waiting messages. Says
            // nothing about whose link it is.
            $_SESSION['flash_msg']  = 'You are signed in, but your Microsoft account could not be linked to this account. An administrator can help.';
            $_SESSION['flash_type'] = 'warning';
        }

        // 🌐 Set active site ID for multi-site context
        self::setSessionSiteId($userId, $mysqli);

        // 🔑👥 Roles from Microsoft sign-in groups (migration 360). Off unless an
        //    organisation switched it on; never throws into this sign-in; only
        //    roles the portal itself handed out are ever taken away.
        //    `SsoGroupRoles` is the ONE place that decides what the groups mean.
        SsoGroupRoles::reconcileAtSignIn($mysqli, $userId, is_array($payload) === true ? $payload : []);

        // 🔑 RECORD THAT THIS PERSON HAS JUST PROVED WHO THEY ARE (#731).
        //    `SelfServicePassword` is the ONE place that records and reads
        //    that proof, and this is one of the FOUR paths allowed to record
        //    it, because each of them has really just re-authenticated
        //    somebody. A proof must NEVER come from an existing session: a
        //    session can be borrowed, which is the entire reason the gate on
        //    "add a password to my own account" exists.
        //
        //    Recorded HERE, where the identity is granted, rather than after
        //    the two-factor gate below — that gate takes the sign-in away and
        //    redirects, so a proof written after it would never be written for
        //    an account that uses two-factor authentication, and such an
        //    account could then never add a password. Nothing can USE a proof
        //    while the session is still waiting for the code, because
        //    `recentlyProvedThemselves()` compares it against the SIGNED-IN
        //    person, who at that moment is nobody.
        SelfServicePassword::recordProof($userId, SelfServicePassword::METHOD_MICROSOFT);

        /* ----------------------- 7. 🔐 2FA gate (#B2) ------------------------ */
        // 🛡️ SSO auto-links by email (step 5 above), so WITHOUT this gate a
        // 2FA-enrolled user — or an attacker who has taken over their SSO
        // identity — would sail straight past the TOTP challenge that the
        // password login path enforces. Mirrors
        // `_apps/auth/login/index.php`'s POST handler EXACTLY: same session
        // keys (`2fa_user_id`, `login_redirect`), same unset() pair, same
        // deviceIsTrusted() "remembered device" bypass, same redirect
        // target. The verify handler promotes `2fa_user_id` back to
        // `user_id` on a successful challenge.
        if (self::userRequires2fa($userId) === true && self::deviceIsTrusted($userId) === false) {
            // 🛡️ TAKE THE SIGN-IN AWAY FIRST, then work out where to send them.
            //    This used to build `login_redirect` BEFORE the unset(), and
            //    safeRedirectUrl() WAS declared `string $url` at the time (it takes
            //    `mixed` now, as part of the same fix): `?redirect[]=x` on the
            //    callback made it throw a TypeError with `user_id` still in the
            //    session. PHP writes the session at shutdown, so the next request saw
            //    a fully signed-in person who had never passed the second factor —
            //    exactly the hole this gate exists to close. Order matters more than
            //    tidiness here; do not move the unset() back down.
            $_SESSION['2fa_user_id'] = $userId;
            unset($_SESSION['user_id'], $_SESSION['2fa_passed']);
            // 🔙 The come-back a page asked for survives the two-factor step
            //    (#731): without this fall-back, this line replaced it with the
            //    organisation's front page and the person never returned to the
            //    page that sent them. The ORDER above is untouched and must stay
            //    as it is — the sign-in is taken away first.
            $_SESSION['login_redirect'] = self::safeRedirectUrl($_GET['redirect'] ?? self::comeBackAfterSignIn());
            // 🔐 The wish to stay signed in rides through the code step (D-286): written as the LAST
            //    lines of the gate, after the sign-in was taken away and the come-back kept.
            //    Never while linking.
            $_SESSION['stay_after_code'] = ($stay === true && $linkingFor === 0);
            $_SESSION['stay_via']        = 'microsoft';
            Logger::activity('LoginMS365Pending2fa', 'MS365 login pending 2FA challenge', $userId);
            header('Location: ' . Site::url('auth/2fa/verify'), true, 302);
            exit();
        }

        /* ----------------------- 8. Redirect --------------------------------- */
        // 📝 Log the successful login
        Logger::activity('LoginMS365', 'User logged in via Microsoft 365');

        // 🔐 Stay signed in (D-286): only a COMPLETE sign-in gets here. `true` for the code step
        //    means a trusted device excused it. Never while linking. A failure never undoes this.
        self::staySignedInIfAsked($mysqli, $userId, 'microsoft', $stay === true && $linkingFor === 0, self::userRequires2fa($userId) === true);

        // 🔙 `comeBackAfterSignIn()` and not a bare '/' (#731). A provider
        //    sends the person to the ONE address registered with it, so
        //    nothing can put a `redirect` parameter here; the session is the
        //    only way a page can ask to be returned to. The address is still
        //    judged by `safeRedirectUrl()`, exactly as before.
        $target = self::safeRedirectUrl($_GET['redirect'] ?? self::comeBackAfterSignIn());
        header('Location: ' . $target, true, 302);
        exit();
    }

    /* ====================================================================== */
    /* Google OAuth flow                                                      */
    /* ====================================================================== */

    /**
     * Begin the Google OAuth authorization flow.
     * Redirects the user to Google's consent screen.
     *
     * @see https://developers.google.com/identity/protocols/oauth2/web-server
     *
     * @return void (terminates with redirect)
     */
    public static function loginGoogle(): void
    {
        global $SETTINGS;

        if (($SETTINGS['auth']['google']['clientID'] ?? '') === '') {
            throw new RuntimeException('Google OAuth client ID not configured.');
        }

        $clientId    = $SETTINGS['auth']['google']['clientID'];
        $redirectUri = $SETTINGS['auth']['google']['redirectURI'];

        self::ensureSession();
        // 🔑 D-289: a signed-in member opening this address directly, with no recent sign-in and nothing of
        //    this provider linked yet, can only be trying to link a new sign-in: turned away here, as the
        //    callback would anyway.
        if (self::linkingNeedsSignInFirst('google') === true) {
            self::recordLinkingRefused('Google', self::linkingFor(), 'without a recent sign-in');
            self::oauthError(SsoSignInProblem::NEEDS_SIGN_IN, 'Google', 403);
        }

        // 🔐 Generate state parameter for CSRF protection of the OAuth flow
        $state = bin2hex(random_bytes(16));
        $_SESSION['oauth_state'] = $state;
        // 🔐 The wish to stay signed in (D-286), written true OR false EVERY time so an old "true"
        //    can never linger. True only when the tick was drawn here and sent as `?stay=1`.
        $_SESSION['oauth_stay'] = (($_GET['stay'] ?? '') === '1' && RememberedSignIn::offeredHere() === true);

        $authUrl  = 'https://accounts.google.com/o/oauth2/v2/auth?';
        $params   = [
            'client_id'     => $clientId,
            'response_type' => 'code',
            'redirect_uri'  => $redirectUri,
            'scope'         => 'openid email profile',
            'state'         => $state,
            'access_type'   => 'online',
            'prompt'        => 'select_account',
        ];

        // 🏢 Restrict to a specific Google Workspace domain if configured
        $hd = $SETTINGS['auth']['google']['hostedDomain'] ?? '';
        if ($hd !== '') {
            $params['hd'] = $hd;
        }

        $authUrl .= http_build_query($params);

        header('Location: ' . $authUrl, true, 302);
        exit();
    }

    /**
     * Handle the OAuth callback from Google after user consent.
     * Exchanges the authorization code for tokens, verifies the ID token via
     * Google's JWKS, upserts the user, creates a linked account record, and
     * starts a session.
     *
     * D-208 (#1073): a browser already SIGNED IN is LINKING, and as in
     * callbackMS365() it never creates an account or signs in as another.
     *
     * @see https://developers.google.com/identity/protocols/oauth2/openid-connect
     *
     * @return void (terminates with redirect on success or error message on failure)
     */
    public static function callbackGoogle(): void
    {
        self::ensureSession();
        global $SETTINGS, $mysqli;

        /* ----------------------- 0. Rate limit OAuth callbacks ------------- */
        if (RateLimiter::isBlocked() === true) {
            self::oauthError(SsoSignInProblem::TOO_MANY, 'Google', 429);
        }

        /* ----------------------- 1. Validate OAuth state ------------------- */
        // 🛡️ The STORED state must exist and be non-empty before anything is
        //    compared. This used to be `hash_equals($_SESSION['oauth_state'] ?? '',
        //    $_GET['state'] ?? '')`, and an empty `?state=` therefore PASSED when no
        //    sign-in had been started at all: `isset()` is true for an empty string
        //    and `hash_equals('', '')` is true. That let somebody fetch an
        //    authorization code for THEIR OWN account and hand a visitor a callback
        //    address carrying it, signing that visitor into the attacker's account —
        //    with no credential of the victim's needed. Found by the Codex review,
        //    27 October 2026. The GUARD'S LOGIC was reproduced against real PHP
        //    before it was changed; no live Microsoft or Google sign-in was ever
        //    run, here or in the check, because nothing in this repository can
        //    get a real authorization code.
        //    `is_string()` is here because `?state[]=x` would otherwise reach
        //    hash_equals() as an array and throw.
        $storedState = (string) ($_SESSION['oauth_state'] ?? '');
        if ($storedState === ''
            || isset($_GET['state']) === false
            || is_string($_GET['state']) === false
            || hash_equals($storedState, $_GET['state']) === false
        ) {
            Logger::errorPlatform('Auth', 'Error', 'OAUTH_STATE', 'Invalid Google OAuth state parameter', '');
            self::oauthError(SsoSignInProblem::STATE, 'Google');
        }

        if (isset($_GET['code']) === false) {
            Logger::errorPlatform('Auth', 'Error', 'OAUTH_CODE', 'Google authorization code missing from callback', '');
            self::oauthError(SsoSignInProblem::NO_CODE, 'Google');
        }

        // 🧹 Clear the OAuth state to prevent replay
        unset($_SESSION['oauth_state']);
        // 🔐 The wish to stay signed in (D-286) is taken out HERE, before beginSessionFor() can empty
        //    the session, and spent once. It is deliberately NOT on the list of entries kept for a
        //    different person: somebody who ticked and gave up must not hand their tick to the next.
        $stay = self::takeStayWish();

        // 🧪 A "Test sign-in" from the step-by-step guide (see SsoSetupTest): asked once,
        //    here, after the state is proven. A test stops after the token is checked and
        //    never signs in, creates, links or changes anything.
        $setupTest = SsoSetupTest::take('google', App::isAdmin() === true);
        if (SsoSetupTest::wasTurnedDown() === true) {
            SsoSetupTest::fail('google', 'test_expired', 'The test sign-in ran out of time or no longer matched. Nothing was changed. Start the test again.');
        }

        $code         = $_GET['code'];
        $clientId     = $SETTINGS['auth']['google']['clientID'];
        $clientSecret = $SETTINGS['auth']['google']['clientSecret'];
        $redirectUri  = $SETTINGS['auth']['google']['redirectURI'];

        /* ----------------------- 2. Exchange code for tokens --------------- */
        $tokenResp = self::curlPost('https://oauth2.googleapis.com/token', [
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'code'          => $code,
            'redirect_uri'  => $redirectUri,
            'grant_type'    => 'authorization_code',
        ]);

        if ($tokenResp === null) {
            self::oauthError(SsoSignInProblem::TOKEN_REQUEST, 'Google');
        }

        $tokenData = json_decode($tokenResp, true);
        if (json_last_error() !== JSON_ERROR_NONE || isset($tokenData['id_token']) === false) {
            Logger::errorPlatform('Auth', 'Error', 'TOKEN_RESPONSE', 'Invalid token response from Google', '');
            self::oauthError(SsoSignInProblem::TOKEN_RESPONSE, 'Google');
        }

        $idToken = $tokenData['id_token'];

        /* ----------------------- 3. Verify ID token via JWKS --------------- */
        // 🔐 Fetch Google's JWKS keys
        // See: https://developers.google.com/identity/protocols/oauth2/openid-connect#validatinganidtoken
        $jwksUri  = 'https://www.googleapis.com/oauth2/v3/certs';
        $jwksJson = file_get_contents($jwksUri);
        if ($jwksJson === false) {
            Logger::errorPlatform('Auth', 'Error', 'JWKS_FETCH', 'Unable to retrieve JWKS from Google', '');
            self::oauthError(SsoSignInProblem::SIGNING_KEYS, 'Google');
        }

        $jwks = json_decode($jwksJson, true);

        try {
            $payload = SimpleJWT::decode($idToken, $jwks, [
                'aud' => $clientId,
                'iss' => ['https://accounts.google.com', 'accounts.google.com'],
            ]);
        } catch (RuntimeException $ex) {
            Logger::errorPlatform('JWT', 'Error', 'VERIFY_FAIL', $ex->getMessage(), '');
            self::oauthError(SsoSignInProblem::TOKEN_VERIFY, 'Google');
        }

        /* ----------------------- 4. Extract user info ---------------------- */
        $sub    = $payload['sub'] ?? '';
        $email  = strtolower($payload['email'] ?? '');
        $name   = $payload['name'] ?? '';
        $avatar = $payload['picture'] ?? '';

        if ($email === '' || $sub === '') {
            Logger::errorPlatform('Auth', 'Error', 'NO_EMAIL', 'No email/sub in Google ID token', '');
            self::oauthError(SsoSignInProblem::NO_IDENTITY, 'Google');
        }

        // 🔒 An address Google itself says it has NOT verified must never be
        //    used to find or link an account: below, a matching address signs
        //    the person in AS that member, so anybody who could make Google
        //    sign a token for somebody else's address would take their
        //    account. Google writes the claim as a boolean (older tokens: the
        //    text "true"/"false"). Only an explicit "no" is refused, because a
        //    token that does not carry the claim at all is not evidence of
        //    anything, and the token's signature has already been checked, so
        //    only Google could have left it out. Same words as a missing
        //    address: the address Google gave cannot be used.
        $verifiedClaim = $payload['email_verified'] ?? true;
        if ($verifiedClaim === false || $verifiedClaim === 'false' || $verifiedClaim === 0 || $verifiedClaim === '0') {
            Logger::errorPlatform('Auth', 'Error', 'EMAIL_NOT_VERIFIED', 'Google ID token says the e-mail address is not verified', '');
            self::oauthError(SsoSignInProblem::NO_IDENTITY, 'Google');
        }

        // 🏢 Enforce hosted domain restriction if configured
        $requiredHd = $SETTINGS['auth']['google']['hostedDomain'] ?? '';
        if ($requiredHd !== '') {
            $tokenHd = $payload['hd'] ?? '';
            if (strtolower($tokenHd) !== strtolower($requiredHd)) {
                Logger::errorPlatform('Auth', 'Error', 'HD_MISMATCH', 'Google domain mismatch: expected ' . $requiredHd . ', got ' . $tokenHd, '');
                self::oauthError(SsoSignInProblem::DOMAIN, 'Google');
            }
        }

        // 🧪 End of a test sign-in (before any account is looked at). Never returns.
        if ($setupTest === true) {
            SsoSetupTest::finish([
                'provider' => 'google',
                'ok'       => true,
                'words'    => 'Google accepted the sign-in and the portal could read it. Nothing was changed on your account.',
            ]);
        }

        /* ----------------------- 5. Find or create user -------------------- */
        // 🔗 D-208 (#1073): is a SIGNED-IN member linking? Read before anything
        //    below can change the session. While linking, the only account
        //    this may attach to is the member's own; nothing is created and
        //    nobody is switched. Every refusal sits BEFORE any update, link,
        //    creation or sign-in, so the other account is left untouched.
        $linkingFor = self::linkingFor();
        // #1121: set when the identity's link row turned out to be another account's.
        $linkNotMade = false;

        // 🔍 Check if there's already a linked account for this Google sub
        $userId = self::findUserByLink('google', $sub, $mysqli);

        if ($userId !== null && $linkingFor !== 0 && $userId !== $linkingFor) {
            self::recordLinkingRefused('Google', $linkingFor, 'is already linked to a different account');
            self::oauthError(SsoSignInProblem::LINKED_ELSEWHERE, 'Google', 403);
        }

        // 🔗 #1121: the same refusal when the other account is switched off
        //    (the look-up above does not see it). Refused here, before any
        //    update, and without saying whose it is.
        if ($userId === null && $linkingFor !== 0
            && !in_array(self::identityLinkedTo('google', $sub, $mysqli), [null, $linkingFor], true)) {
            self::recordLinkingRefused('Google', $linkingFor, 'is already linked to a different account');
            self::oauthError(SsoSignInProblem::LINKED_ELSEWHERE, 'Google', 403);
        }

        if ($userId === null) {
            // 🔍 Try to match by email address (auto-link)
            $userId = self::findUserByEmail($email, $mysqli);

            if ($userId !== null) {
                // 🔗 D-208 (#1073): its e-mail address is somebody ELSE's account.
                //    Refused before the update and the link below, which would
                //    change that account and sign this browser in as it.
                if ($linkingFor !== 0 && $userId !== $linkingFor) {
                    self::recordLinkingRefused('Google', $linkingFor, 'carries the e-mail address of a different account');
                    self::oauthError(SsoSignInProblem::EMAIL_ELSEWHERE, 'Google', 403);
                }

                // 🔑 D-289: LINKING a new sign-in to the account is a sensitive change, so it asks for a
                //    sign-in within the last five minutes — from EVERYBODY, not only a kept sign-in.
                //    Reached only when this identity is NOT yet linked to the member (an identity already
                //    linked to them is how they prove themselves, and passes: `$userId` would then have
                //    come from `findUserByLink()` above and this branch is skipped). The proof was
                //    recorded by whichever real sign-in the person last did, never by this callback
                //    first, so a borrowed or kept session cannot attach a new way in. Refused BEFORE
                //    the update and the link below.
                if ($linkingFor !== 0 && SelfServicePassword::recentlyProvedThemselves($linkingFor) === false) {
                    self::recordLinkingRefused('Google', $linkingFor, 'without a recent sign-in');
                    self::oauthError(SsoSignInProblem::NEEDS_SIGN_IN, 'Google', 403);
                }

                // ♻️ Update name/avatar from Google profile
                // D-305: never switches an account back on (see callbackMS365()).
                // 🔒 #1064 round 8: never on an account a merge has closed. The look-up
                //    above found it switched on, but a merge committing in between
                //    would otherwise be undone here. The condition is re-read
                //    after any wait for the merge's lock (`AccountMerge::stillClosedSql()`'s marker).
                $upd = $mysqli->prepare('UPDATE `tblUsers` SET `fullName` = ?, `avatarPath` = ? WHERE `userID` = ? '
                    . "AND `emailAddress` <> CONCAT('merged-', `userID`, '@merged.invalid')");
                if ($upd !== false) {
                    $upd->bind_param('ssi', $name, $avatar, $userId);
                    $upd->execute();
                    $upd->close();
                }

                // 🔗 Auto-link the Google account
                if (self::linkAccount($userId, 'google', $sub, $email, $mysqli) === false) {
                    if ($linkingFor !== 0) {
                        self::oauthError(SsoSignInProblem::LINKED_ELSEWHERE, 'Google', 403);
                    }
                    $linkNotMade = true;
                }
            } else {
                // 🚫 Deactivated-account guard (#B7b) — same rationale as
                // callbackMS365() above.
                $switchedOffId = self::findInactiveUserByEmail($email, $mysqli);
                if ($switchedOffId !== null) {
                    // #933: as in callbackMS365() above.
                    Logger::activity('LoginBlocked', 'Google sign-in attempt for deactivated account #' . $switchedOffId, $switchedOffId);
                    self::oauthError(SsoSignInProblem::SWITCHED_OFF, 'Google', 403);
                }

                // 🆕 May a Google sign-in make a NEW account here? (#1042,
                //    D-185). Asked only here, after every way of matching an
                //    existing account has failed. A refusal signs nobody in
                //    and makes nothing.
                // 🔗 D-208 (#1073): linking NEVER makes an account, whatever
                //    `auth.sso.createAccounts` says. Only somebody signing in can.
                if ($linkingFor !== 0) {
                    self::recordLinkingRefused('Google', $linkingFor, 'matched no account');
                    self::oauthError(SsoSignInProblem::NO_ACCOUNT, 'Google', 403);
                }

                self::refuseNewAccountUnlessAllowed('Google');

                // ➕ Create new user + link
                $userId = self::createUser($name, $email, $avatar, $mysqli);
                if (self::linkAccount($userId, 'google', $sub, $email, $mysqli) === false) {
                    $linkNotMade = true;
                }
            }
        } else {
            // ♻️ Update name/avatar on existing linked user
            $upd = $mysqli->prepare('UPDATE tblUsers SET fullName = ?, avatarPath = ? WHERE userID = ?');
            if ($upd !== false) {
                $upd->bind_param('ssi', $name, $avatar, $userId);
                $upd->execute();
                $upd->close();
            }
        }

        /* ----------------------- 6. Create session -------------------------- */
        // 🔑 The one place a sign-in decides what it keeps of the session
        //    before it (#900) — see the same call in callbackMS365() above.
        self::beginSessionFor($userId);

        $_SESSION['user_id']    = $userId;
        $_SESSION['user_name']  = $name;
        $_SESSION['user_email'] = $email;

        if ($linkNotMade === true) {
            // After beginSessionFor(), which clears waiting messages. Says
            // nothing about whose link it is.
            $_SESSION['flash_msg']  = 'You are signed in, but your Google account could not be linked to this account. An administrator can help.';
            $_SESSION['flash_type'] = 'warning';
        }

        // 🌐 Set active site ID for multi-site context
        self::setSessionSiteId($userId, $mysqli);

        // 🔑👥 Roles from Google groups (D-260). Google's token carries no group
        //    list, so this asks Google's directory with the service account an
        //    administrator set up. Off unless an organisation switched it on;
        //    never throws into this sign-in; when Google cannot answer, no role
        //    is changed. `SsoGroupRoles` is the ONE place that decides what the
        //    groups mean.
        //    Hardening: roles are looked up only when Google EXPLICITLY said the
        //    address is verified and named a Workspace domain (`hd`); a token
        //    that left either out is not evidence about a directory member.
        if (($payload['email_verified'] ?? false) === true && (string) ($payload['hd'] ?? '') !== '') {
            SsoGroupRoles::reconcileGoogleAtSignIn($mysqli, $userId, $email);
        }

        // 🔑 RECORD THAT THIS PERSON HAS JUST PROVED WHO THEY ARE (#731).
        //    `SelfServicePassword` is the ONE place that records and reads
        //    that proof, and this is one of the FOUR paths allowed to record
        //    it, because each of them has really just re-authenticated
        //    somebody. A proof must NEVER come from an existing session: a
        //    session can be borrowed, which is the entire reason the gate on
        //    "add a password to my own account" exists.
        //
        //    Recorded HERE, where the identity is granted, rather than after
        //    the two-factor gate below — that gate takes the sign-in away and
        //    redirects, so a proof written after it would never be written for
        //    an account that uses two-factor authentication, and such an
        //    account could then never add a password. Nothing can USE a proof
        //    while the session is still waiting for the code, because
        //    `recentlyProvedThemselves()` compares it against the SIGNED-IN
        //    person, who at that moment is nobody.
        SelfServicePassword::recordProof($userId, SelfServicePassword::METHOD_GOOGLE);

        /* ----------------------- 7. 🔐 2FA gate (#B2) ------------------------ */
        // 🛡️ Same SSO-bypass hole as callbackMS365() above — see the comment
        // there for the full rationale. Mirrors the password login path's
        // gate EXACTLY: same session keys, same unset() pair, same
        // deviceIsTrusted() bypass, same redirect target.
        if (self::userRequires2fa($userId) === true && self::deviceIsTrusted($userId) === false) {
            // 🛡️ TAKE THE SIGN-IN AWAY FIRST, then work out where to send them.
            //    This used to build `login_redirect` BEFORE the unset(), and
            //    safeRedirectUrl() WAS declared `string $url` at the time (it takes
            //    `mixed` now, as part of the same fix): `?redirect[]=x` on the
            //    callback made it throw a TypeError with `user_id` still in the
            //    session. PHP writes the session at shutdown, so the next request saw
            //    a fully signed-in person who had never passed the second factor —
            //    exactly the hole this gate exists to close. Order matters more than
            //    tidiness here; do not move the unset() back down.
            $_SESSION['2fa_user_id'] = $userId;
            unset($_SESSION['user_id'], $_SESSION['2fa_passed']);
            // 🔙 The come-back a page asked for survives the two-factor step
            //    (#731): without this fall-back, this line replaced it with the
            //    organisation's front page and the person never returned to the
            //    page that sent them. The ORDER above is untouched and must stay
            //    as it is — the sign-in is taken away first.
            $_SESSION['login_redirect'] = self::safeRedirectUrl($_GET['redirect'] ?? self::comeBackAfterSignIn());
            // 🔐 The wish to stay signed in rides through the code step (D-286): written as the LAST
            //    lines of the gate, after the sign-in was taken away and the come-back kept.
            //    Never while linking.
            $_SESSION['stay_after_code'] = ($stay === true && $linkingFor === 0);
            $_SESSION['stay_via']        = 'google';
            Logger::activity('LoginGooglePending2fa', 'Google login pending 2FA challenge', $userId);
            header('Location: ' . Site::url('auth/2fa/verify'), true, 302);
            exit();
        }

        /* ----------------------- 8. Redirect --------------------------------- */
        Logger::activity('LoginGoogle', 'User logged in via Google OAuth');

        // 🔐 Stay signed in (D-286): see callbackMS365().
        self::staySignedInIfAsked($mysqli, $userId, 'google', $stay === true && $linkingFor === 0, self::userRequires2fa($userId) === true);

        // 🔙 See the matching comment in callbackMS365() (#731).
        $target = self::safeRedirectUrl($_GET['redirect'] ?? self::comeBackAfterSignIn());
        header('Location: ' . $target, true, 302);
        exit();
    }

    /* ====================================================================== */
    /* Local account authentication                                           */
    /* ====================================================================== */

    /**
     * A password fingerprint that belongs to nobody, checked when a sign-in
     * name has no usable account (#580).
     *
     * WHAT WAS WRONG. A name with no account, or a switched-off one, was
     * refused before any password was checked: about 24 ms, against about
     * 570 ms for a name that has an account (measured 12 October 2026). The
     * words on screen were the same, so the SPEED told a stranger which
     * names and e-mail addresses have accounts.
     *
     * NOW password_verify() runs against this fingerprint instead, so both
     * roads cost one check. Its answer is thrown away: it was made from
     * random text nobody kept, and no account holds it.
     *
     * WHAT THIS CANNOT DO. The two roads cost the same only while accounts'
     * own fingerprints have the cost written here ("12", the third field).
     * That is what password_hash(…, PASSWORD_DEFAULT) gives on PHP 8.4 and
     * 8.5. An account whose password was last set under an older PHP (cost
     * 10) is checked about four times FASTER than this, and can be told
     * apart until its password is next changed. If PHP raises its default,
     * raise this with it: tools/sign-in-limits-selftest.php fails when the
     * two differ.
     *
     * @see https://www.php.net/manual/en/function.password-hash.php
     */
    private const NO_ACCOUNT_HASH = '$2y$12$drQh0whqjEooC7q5gAX6y.PSGYIHj6Ydav0K7s1BHBHyhIRcgtyqC';

    /**
     * The name of the database lock one visitor address holds while one
     * sign-in try is counted, checked and recorded: see loginLocal(). Its one
     * value is the address. The database's own name is mixed in because these
     * locks are shared by every database on a server, and two installations
     * on one server (a test copy beside the live one) must not make each
     * other wait. The result is 47 characters; MySQL allows 64.
     *
     * WHY SHA2 AND NOT SHA1 (#887, 9 November 2026). This used SHA1(), and
     * MySQL 9.7 has NO SHA1(), SHA() or MD5() at all: measured on 9.7.4,
     * `SELECT SHA1('x')` answers ERROR 1305 "FUNCTION <db>.SHA1 does not
     * exist" (SHA2() is still there). The old signInLock() caught that error
     * and answered "busy", so on MySQL 9.7 EVERY password
     * sign-in was refused with "Too many failed attempts" and no password
     * was ever checked — on a database version DbServer calls supported.
     * LEFT(SHA2(…, 256), 40) is 40 characters exactly as SHA1's answer was,
     * so the name is still 47 characters, and it works on MySQL 8.0, 8.4
     * and 9.7 and on MariaDB 11.4 and 12.3 (each measured). Every named
     * lock in the portal had the same fault and was changed with this one;
     * tools/audit-checks/check_no_removed_sql_functions.py stops any of the
     * three coming back.
     */
    private const SIGN_IN_LOCK_SQL = "CONCAT('signin:', LEFT(SHA2(CONCAT(IFNULL(DATABASE(), ''), ':', ?), 256), 40))";

    /** How long, in seconds, a sign-in try waits for that lock before it is refused. */
    private const SIGN_IN_LOCK_WAIT = 5;

    /** Minutes to wait, set by the last loginLocal() when it refused because of a limit; otherwise 0. */
    private static int $localSignInWait = 0;

    /** True when the last loginLocal() refused because the sign-in lock could not be asked for at all (#887). */
    private static bool $localSignInFault = false;

    /** True when the last loginLocal() held a CORRECT password back because a new one must be chosen (#582 item 2). */
    private static bool $localMustChoose = false;

    /**
     * 🔁 True when the last loginLocal() said no only because an administrator
     * asked everybody to choose a new password and this person has not yet.
     * The sign-in page words it; see mustChooseNewPassword().
     */
    public static function localMustChooseNewPassword(): bool
    {
        return self::$localMustChoose;
    }

    /** What takeSignInLock() answers: taken, held by another try, or not askable at all. */
    private const LOCK_TAKEN = 'taken';
    private const LOCK_BUSY  = 'busy';
    private const LOCK_FAULT = 'fault';

    /**
     * Why the last loginLocal() said no. Above 0: a limit was reached (for
     * the address or for the name) and no password was checked; the number is
     * the minutes to wait, for the "Too many failed attempts" message. 0: the
     * name or the password was wrong.
     *
     * It is asked for separately, and loginLocal() still answers yes or no,
     * so a caller that only wants to know whether the person is signed in
     * cannot get it wrong.
     */
    public static function localSignInWaitMinutes(): int
    {
        return self::$localSignInWait;
    }

    /**
     * True when the last loginLocal() said no because sign-in could not be
     * done AT ALL: the database would not answer the request for the sign-in
     * lock (#887). No password was checked and nobody tried too often, so the
     * page must NOT say "Too many failed attempts" — it says sign-in is
     * temporarily unavailable. localSignInWaitMinutes() is 0 in this case.
     *
     * WHY THIS EXISTS. On MySQL 9.7, which has no SHA1(), the lock request
     * failed on every try and was reported as "another try is still being
     * checked": every member who signs in with a password was told "Too many
     * failed attempts. Please try again in 1 minute(s)" for ever, the
     * activity log said the same untrue thing, and nothing reached the error
     * log, so nobody looking after the installation could see why.
     */
    public static function localSignInUnavailable(): bool
    {
        return self::$localSignInFault;
    }

    /**
     * Authenticate a user with username or email and password (local account).
     * Queries tblLocalAccounts (joined with tblUsers) for the password hash,
     * checks rate limiting, verifies the hash, and creates a session.
     *
     * ONE TRY AT A TIME FOR EACH VISITOR ADDRESS (#580).
     * WHAT WAS WRONG: the count of failures was read, the password was
     * checked (about half a second), and only then was the failure written.
     * Tries sent at the same moment all read the same count, so forty at once
     * from one address had 5, 5, 8, 7 and 10 passwords checked in five runs,
     * against a limit of five.
     * NOW "count, check, record" is one step for an address: the try holds a
     * named database lock for its address from before the count until after
     * the record is written, so the next try from that address counts the
     * failure this one wrote.
     *
     * - The lock is always let go, in the `finally` below. If the request
     *   dies first, MySQL frees a named lock itself when the connection that
     *   holds it closes, and this portal opens a new connection for every
     *   request. So a dead request cannot leave an address locked.
     * - A try that cannot have the lock within SIGN_IN_LOCK_WAIT seconds is
     *   refused as blocked, with no password checked. Refusing is the safe
     *   answer: letting it through would be the old fault again.
     * - GET_LOCK() is the same on MySQL 8.0, 8.4 and 9.7 and on MariaDB 11.4
     *   and 12.3 (each measured, #887), needs no table and no special
     *   permission, and so works on shared hosting. The lock's NAME must use
     *   only functions every one of them has — see SIGN_IN_LOCK_SQL.
     * - A lock that cannot be ASKED FOR at all (the database refuses the
     *   statement, or GET_LOCK() answers NULL) is still refused — letting the
     *   try through would mean tries from one address no longer take turns —
     *   but it is NOT reported as "busy": it writes an error record and an
     *   activity line naming a database fault, and the page says sign-in is
     *   temporarily unavailable (#887). Before that, a broken lock read
     *   exactly like the limiter working, to the member AND in the records.
     *
     * REJECTED: writing the failure record first and counting afterwards.
     * The right password would then need its record taken back, and a
     * request that died in between would leave a failure nobody made.
     *
     * WHAT THIS CANNOT DO. It makes tries from ONE address take turns. Tries
     * at ONE name from many addresses at the same moment still do not, so the
     * limit for a name (ten) can be passed by about as many tries as arrive
     * together. And another database user on the same server who learns the
     * lock's name could hold it; people at that address would then be told
     * "too many failed attempts" until it was let go.
     *
     * @see https://www.php.net/manual/en/function.password-verify.php
     * @see https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html
     *
     * @param string $identifier The user's username or email address
     * @param string $password   The plaintext password to verify
     *
     * @return bool True if login succeeded, false otherwise. After a false,
     *              localSignInWaitMinutes() says whether a limit was the reason.
     */
    public static function loginLocal(string $identifier, string $password): bool
    {
        self::ensureSession();
        global $mysqli;

        self::$localSignInWait  = 0;
        self::$localSignInFault = false;
        self::$localMustChoose  = false;
        $identifier = strtolower(trim($identifier));
        $ip         = RateLimiter::clientIp();

        $lock = self::takeSignInLock($mysqli, $ip);
        if ($lock === self::LOCK_FAULT) {
            // 🧯 Not "busy": the database would not answer the question at all
            //    (#887). Refused all the same — see the docblock above — and
            //    said truthfully, in all three places that say anything.
            self::$localSignInFault = true;
            Logger::activity('LoginUnavailable', 'Sign-in try refused: the sign-in lock could not be taken because of a database fault. No password was checked.');
            return false;
        }
        if ($lock === self::LOCK_BUSY) {
            self::$localSignInWait = 1;
            Logger::activity('LoginBlocked', 'Sign-in try refused: another try from this address was still being checked. No password was checked.');
            return false;
        }

        try {
            return self::loginLocalOneAtATime($mysqli, $identifier, $password, $ip);
        } finally {
            self::releaseSignInLock($mysqli, $ip);
        }
    }

    /**
     * Take the sign-in lock for one visitor address, waiting up to
     * SIGN_IN_LOCK_WAIT seconds.
     *
     * Answers one of three things, because they need different words (#887):
     * - LOCK_TAKEN: GET_LOCK() answered 1.
     * - LOCK_BUSY: GET_LOCK() answered 0 — another try from this address held
     *   it for the whole wait. The ordinary "too many at once" case.
     * - LOCK_FAULT: the database refused the statement (it threw), or
     *   GET_LOCK() answered NULL, which MySQL documents as "an error
     *   occurred". An error record is written whose title and detail hold
     *   only the exception's class and code — never the database's own
     *   words, which could quote the lock name and so the hash of the
     *   visitor's address. (The record's own `visitorIP` column holds the
     *   address, as every error record's does; the title, the detail, the
     *   alert e-mail and the outside error monitor never carry it.)
     *
     * This used to be one method answering true or false, with every
     * exception swallowed into false — so a missing SQL function read as
     * "busy". Never put that catch-all back.
     *
     * It never throws: a try that cannot have the lock is refused by
     * loginLocal().
     */
    private static function takeSignInLock(\mysqli $db, string $ip): string
    {
        try {
            $wait = self::SIGN_IN_LOCK_WAIT;
            $stmt = $db->prepare('SELECT GET_LOCK(' . self::SIGN_IN_LOCK_SQL . ', ?) AS done');
            $stmt->bind_param('si', $ip, $wait);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable $e) {
            self::recordSignInLockFault(get_class($e) . ' (code ' . (string) $e->getCode() . ')');

            return self::LOCK_FAULT;
        }

        $done = $row['done'] ?? null;
        if ($done === null) {
            self::recordSignInLockFault('GET_LOCK() answered NULL');

            return self::LOCK_FAULT;
        }

        return (int) $done === 1 ? self::LOCK_TAKEN : self::LOCK_BUSY;
    }

    /**
     * Write the error record for a sign-in lock that could not be asked for.
     * `$what` is a class name and an error code, or a fixed phrase — never the
     * database's own words, which could quote the lock name and so the hash
     * of the visitor's address. Recording must never stop the refusal, so a
     * failure here is swallowed: the activity line and the page still say it.
     */
    private static function recordSignInLockFault(string $what): void
    {
        try {
            // Critical, not Error: the seeded alert levels are "Critical,Fatal",
            // and a fault that refuses EVERY password sign-in is worth an alert
            // (Logger's cooldown keeps it to one per cooldown period).
            Logger::errorPlatform(
                'Auth',
                'Critical',
                'SIGN_IN_LOCK',
                'Password sign-in refused: the sign-in lock could not be taken because of a database fault',
                $what . '. Every password sign-in is refused until this is fixed; single sign-on is not affected. See #887.'
            );
        } catch (\Throwable $ignored) {
            // Nothing more to do: the caller refuses either way.
        }
    }

    /**
     * Let go of the sign-in lock. Never throws, and its answer is not needed:
     * a lock that cannot be let go is freed by the database when the
     * request's connection closes.
     */
    private static function releaseSignInLock(\mysqli $db, string $ip): void
    {
        try {
            $stmt = $db->prepare('SELECT RELEASE_LOCK(' . self::SIGN_IN_LOCK_SQL . ') AS done');
            $stmt->bind_param('s', $ip);
            $stmt->execute();
            $stmt->get_result();
            $stmt->close();
        } catch (\Throwable $ignored) {
            // Freed when the connection closes; see above.
        }
    }

    /**
     * The sign-in try itself. Only loginLocal() calls this, holding the lock
     * for the visitor's address, which is what makes the counts below true
     * at the moment the password is checked.
     */
    private static function loginLocalOneAtATime(\mysqli $mysqli, string $identifier, string $password, string $ip): bool
    {
        // 🛡️ The limit for this ADDRESS: five failures less than 15 minutes
        //    old. (The sign-in page asks this too, before it reads the form.
        //    This is the answer that counts, because the lock is held.)
        if (RateLimiter::isBlocked($ip) === true) {
            self::$localSignInWait = max(1, RateLimiter::lockoutRemaining($ip));
            // The typed name stays READABLE here on purpose (D-137, #933): an
            //    administrator looking into repeated failed sign-ins needs to
            //    see which name was tried. It is the one place in this file a
            //    record keeps text somebody typed about a person.
            Logger::activity('LoginBlocked', 'Rate-limited login attempt for: ' . $identifier);
            return false;
        }

        // 🔍 Look up the user via tblLocalAccounts joined with tblUsers
        // Accepts either a username (tblLocalAccounts.username) or an email
        // (tblUsers.emailAddress) so users can sign in with either one.
        //
        // 🔢 AND THE ACCOUNT'S SIGN-IN VERSION, IN THE SAME STATEMENT AS THE
        //    HASH (#598, D-104). A password change writes both in one
        //    transaction, so this one read sees either the old hash with the
        //    old number or the new hash with the new number — never the old
        //    hash with the new number. The session is stamped with what was
        //    read here, however long the password check takes, so a sign-in
        //    with the old password is ended by the change even when it was
        //    still being checked as the change committed. (A separate read
        //    after the check, or a time taken at the stamp, both left that
        //    window open: measured by the independent check.)
        //    On a database still waiting for migration 270 the column is not
        //    there: error 1054, and only that, falls back to the query without
        //    it, so an administrator can still sign in to run the upgrade.
        $readsVersion = true;
        try {
            $stmt = $mysqli->prepare(
                'SELECT LA.localID, LA.username, LA.passwordHash, '
                . 'U.userID, U.fullName, U.emailAddress, U.isActive, U.`signInVersion` '
                . 'FROM tblLocalAccounts LA '
                . 'JOIN tblUsers U ON U.userID = LA.userID '
                . 'WHERE LA.username = ? OR U.emailAddress = ? '
                . 'ORDER BY LA.localID LIMIT 2'
            );
        } catch (\mysqli_sql_exception $unknownColumn) {
            if ($unknownColumn->getCode() !== 1054) {
                throw $unknownColumn;
            }
            $readsVersion = false;
            $stmt = $mysqli->prepare(
                'SELECT LA.localID, LA.username, LA.passwordHash, '
                . 'U.userID, U.fullName, U.emailAddress, U.isActive '
                . 'FROM tblLocalAccounts LA '
                . 'JOIN tblUsers U ON U.userID = LA.userID '
                . 'WHERE LA.username = ? OR U.emailAddress = ? '
                . 'ORDER BY LA.localID LIMIT 2'
            );
        }

        if ($stmt === false) {
            Logger::errorPlatform('Auth', 'Error', 'DB_PREPARE', 'Failed to prepare login query: ' . $mysqli->error, '');
            return false;
        }

        $stmt->bind_param('ss', $identifier, $identifier);
        $stmt->execute();
        $result = $stmt->get_result();
        $row    = $result->fetch_assoc();
        // 🔀 AMBIGUOUS TEXT (#1246). One text can match two DIFFERENT people: one
        //    account's sign-in name can equal another person's e-mail address
        //    (a name set to an address that later changed hands). The old query
        //    took whichever row the database happened to return first, so the
        //    right person might be unable to sign in with their e-mail address,
        //    and the wrong account could be the one that was tried. REFUSING
        //    BEATS CHOOSING (#728's rule): when the text names two different
        //    people, nobody is signed in by it; each can still use the
        //    sign-in name that is only theirs. The refusal reads exactly like a
        //    wrong password, so it tells a stranger nothing. A second row for
        //    the SAME person (two local accounts, which no key forbids) is not
        //    ambiguous; the first by number is used, the same every time.
        $second = $row !== null ? $result->fetch_assoc() : null;
        $stmt->close();
        if ($row !== null && $second !== null && (int) $second['userID'] !== (int) $row['userID']) {
            Logger::errorPlatform('Auth', 'Warning', 'LOGIN_NAME_AMBIGUOUS', 'A sign-in text matched two different accounts, so it was refused (#1246)', '');
            $row = null;
        }

        // 🧮 The name this try is counted under (#580): the account's user
        //    name when there is an account, whichever of the user name and
        //    the e-mail address was typed; otherwise the text typed.
        //    WHAT WAS WRONG: it was always the text typed, so an account
        //    could be tried ten times by its user name and ten more by its
        //    e-mail address. A column for the account's number would do the
        //    same job and needs a database change; this needs none.
        //    WHAT THIS GIVES AWAY, knowingly: somebody who uses up the ten
        //    tries on an e-mail address and then finds a user name blocked
        //    too has learned that the two belong to one account. Counting by
        //    account cannot avoid that.
        $countedAs = $row !== null ? strtolower(trim((string) $row['username'])) : $identifier;

        // 🛡️ The limit for this NAME: ten failures from any number of
        //    addresses (#52). A made-up name is counted and refused in
        //    exactly the same way, so this gives nothing away.
        if (RateLimiter::isNameBlocked($countedAs) === true) {
            self::$localSignInWait = max(1, RateLimiter::nameLockoutRemaining($countedAs));
            Logger::activity('LoginBlocked', 'Rate-limited login attempt for: ' . $countedAs);
            return false;
        }

        // 🔐 Verify the user exists, is active, and has a password hash
        if ($row === null || (int) $row['isActive'] !== 1 || ($row['passwordHash'] ?? '') === '') {
            // ⏱️ Spend the time a real check would take: see NO_ACCOUNT_HASH.
            //    The answer is deliberately not used.
            password_verify($password, self::NO_ACCOUNT_HASH);
            // 📝 Log the failed attempt (used by RateLimiter). The name stays
            //    readable on purpose (D-137, #933): the limit for one name
            //    counts these records by their exact words, and an
            //    administrator needs to see which name was tried. An erasure
            //    cannot reach it — a failed attempt names no account — and the
            //    owner chose that knowingly.
            Logger::activity('LoginFailed', RateLimiter::FAILED_NO_ACCOUNT . $countedAs);
            return false;
        }

        // 🔑 Verify password using PHP's built-in password_verify
        // See: https://www.php.net/manual/en/function.password-verify.php
        if (password_verify($password, $row['passwordHash']) === false) {
            Logger::activity('LoginFailed', RateLimiter::FAILED_WRONG_PASSWORD . $countedAs);
            return false;
        }

        // 🔁 AN ADMINISTRATOR HAS ASKED EVERYBODY TO CHOOSE A NEW PASSWORD
        //    (#582 item 2). The password above is right, so this person is who
        //    they say they are; they are simply not let in on the OLD password.
        //    They are told to choose a new one through "Forgot your password?",
        //    the machinery that already proves e-mail ownership and ends other
        //    sessions. Asked only AFTER a correct password, so the message
        //    tells a stranger nothing (a wrong password gets the usual refusal).
        //    No session is started and nothing is counted as a failure.
        //    A person who signs in another way (passkey, Microsoft, Google)
        //    never reaches this function, which is why they are not affected.
        if (self::mustChooseNewPassword($mysqli, (int) $row['localID']) === true) {
            self::$localMustChoose = true;
            Logger::activity('LoginNewPasswordNeeded', 'Sign-in held back: an administrator asked for a new password to be chosen first.');
            return false;
        }

        // 🔑 beginSessionFor() is the ONE place a sign-in decides what it keeps
        //    of the session before it (#900), and replaces the identifier
        //    (fixation defence — see
        //    https://owasp.org/www-community/attacks/Session_fixation). The
        //    sign-in page refuses a browser that is already SIGNED IN, but not
        //    one part-way through somebody else's two-factor step, nor a
        //    visitor's session holding a message or typing; this used to be a
        //    bare `session_regenerate_id(true)`, which kept all of it.
        self::beginSessionFor(
            (int) $row['userID'],
            $readsVersion === true ? (int) $row['signInVersion'] : null
        );

        // ✅ Create the user session using data from tblUsers
        $_SESSION['user_id']    = (int) $row['userID'];
        $_SESSION['user_name']  = $row['fullName'];
        $_SESSION['user_email'] = $row['emailAddress'];

        // 🌐 Set active site ID for multi-site context
        self::setSessionSiteId((int) $row['userID'], $mysqli);


        // 🔑 RECORD THAT THIS PERSON HAS JUST PROVED WHO THEY ARE (#731).
        //    `SelfServicePassword` is the ONE place that records and reads
        //    that proof, and this is one of the FOUR paths allowed to record
        //    it, because each of them has really just re-authenticated
        //    somebody. A proof must NEVER come from an existing session: a
        //    session can be borrowed, which is the entire reason the gate on
        //    "add a password to my own account" exists.
        //
        //    Recorded HERE, where the identity is granted, rather than after
        //    the two-factor gate. **For the password route that gate is in
        //    `_apps/auth/login/index.php`, NOT below in this function** — a
        //    copied version of this comment said "the gate below", which is
        //    true of the two callbacks and not of here. Wherever it sits, it
        //    takes the sign-in away and redirects, so a proof written after it
        //    would never be written for
        //    an account that uses two-factor authentication, and such an
        //    account could then never add a password. Nothing can USE a proof
        //    while the session is still waiting for the code, because
        //    `recentlyProvedThemselves()` compares it against the SIGNED-IN
        //    person, who at that moment is nobody.
        SelfServicePassword::recordProof((int) $row['userID'], SelfServicePassword::METHOD_PASSWORD);

        // 🕐 Update lastLogin timestamp on tblLocalAccounts
        $updateStmt = $mysqli->prepare('UPDATE tblLocalAccounts SET lastLogin = NOW() WHERE localID = ?');
        if ($updateStmt !== false) {
            $localId = (int) $row['localID'];
            $updateStmt->bind_param('i', $localId);
            $updateStmt->execute();
            $updateStmt->close();
        }

        // 📝 Log the successful login
        Logger::activity('LoginLocal', 'User logged in with local account');

        return true;
    }

    /* ====================================================================== */
    /* Password-reset links                                                   */
    /* ====================================================================== */

    /**
     * Fixed text put in front of a reset link's secret before it is
     * fingerprinted for storage (#580). It is load-bearing; do not tidy it
     * away.
     *
     * WHY. Until 12 October 2026 a link's expiry was written on the PAGE's
     * clock, in the organisation's time zone (see storeResetLink()). Rows
     * written that way cannot be told from rows written in UTC, and read as
     * UTC they would stay good for hours in a zone ahead of UTC. Those rows
     * hold the fingerprint WITHOUT this text, so no link matches them any
     * more: a link sent before the change simply reads as not valid, and the
     * person asks for a new one. At most an hour's worth of links is
     * affected, once.
     */
    private const RESET_LINK_FORM = 'reset-link-utc:';

    /**
     * 🔐 How long a sign-in name may be, and why the limit is here and not
     *    guessed at the call site.
     *
     * `tblLocalAccounts.username` is `VARCHAR(50) NOT NULL` and UNIQUE across
     * the whole installation, while `tblUsers.emailAddress` is `VARCHAR(255)`.
     * Every caller that creates a row uses the e-mail address as the sign-in
     * name, so an address of 51 characters or more cannot become one — and the
     * database's answer to that is a truncation or an error depending on how
     * strict it is, neither of which is a sentence anybody can act on.
     */
    public const SIGN_IN_NAME_MAX = 50;

    /**
     * 🔑 THE ONE PLACE A PASSWORD IS HASHED AND STORED (#728).
     *
     * WHY THIS EXISTS
     * ---------------
     * Seven places across six files each hashed a password and wrote it with
     * their own SQL: the installer, `invites/accept.php`,
     * `users/api/create.php`, `auth/reset-password/save.php`,
     * `auth/account/change-password.php`, and TWO sites in
     * `admin/users/save.php`. Every one of them was correct. The cost was that
     * **a rule about passwords could not be enforced in one place** — and #586
     * was exactly such a rule: a password cannot be stored for an account with
     * no `tblLocalAccounts` row. That fault existed because the rule lived
     * nowhere, and its fix was a read-back inside one page's transaction,
     * which protected that page and nothing else.
     *
     * This repository's whole approach is "ONE place decides":
     * `DbServer::connect()` for a connection, `PhpRuntime` for the PHP
     * version, `SettingLimit` for a limit, `MailRoutes` for the mail route.
     * Each of those is recorded because a second copy had already gone wrong
     * somewhere. An authentication path with seven copies was the same
     * exposure, not yet paid for.
     *
     * WHAT IT OWNS, AND WHAT IT DELIBERATELY DOES NOT
     * -----------------------------------------------
     * It owns the STORING: the hashing algorithm, whether the row has to be
     * created, the sign-in name's two honest refusals, and the read-back that
     * proves the write happened.
     *
     * **It does not own WHO may set a password, or when.** Each caller has its
     * own rules — an administrator's gate, a reset link's validity, the
     * person's own current password — and those stay with the caller. Moving
     * them here would be a behaviour change dressed as a refactor.
     *
     * WHAT IT ANSWERS
     * ---------------
     * `['ok' => bool, 'created' => bool, 'why' => string]`. `why` is a sentence
     * for a person, empty when `ok` is true. **It never contains the password,
     * any part of the hash, or whose sign-in name is already in use** (#521:
     * telling somebody whose address is taken tells them that address has an
     * account).
     *
     * WHAT IT CANNOT DO, said plainly because an overstated guarantee is worse
     * than none
     * -----------------------------------------------------------------------
     *   - **It does not open or close a transaction.** A caller that needs the
     *     password write to stand or fall with other writes must wrap it, as
     *     `auth/reset-password/save.php` does. Doing it here would nest inside
     *     callers that already have one, and MySQL has no nested
     *     transactions — the inner `begin_transaction()` would silently commit
     *     the outer one's work.
     *   - **It does not check the password's strength.** That is the caller's
     *     form, and the rules differ between the installer and a member's own
     *     page.
     *   - **It THROWS rather than answering when the database itself refuses.**
     *     `DbServer::connect()` sets `MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR`
     *     — it takes BOTH, measured — so a failed `prepare()` or `execute()`
     *     raises `mysqli_sql_exception` instead of returning false. That is
     *     deliberate and matches the rest of `web/_core`, but it means **a
     *     caller inside a transaction must keep its own try/catch**: an
     *     exception escaping here leaves that transaction open.
     *   - **It refuses an account with MORE THAN ONE set of sign-in details**
     *     rather than choosing between them, because setting one would leave
     *     the other usable. Nothing here creates that state; taking a password
     *     away does reach every row, which is why
     *     `_apps/offboarding/do.php` clears the hash itself with
     *     `WHERE userID = ?` and is a stated exception to "one place stores a
     *     password", not an oversight.
     *   - **Creating a row is serialised by a lock on the account's own row,
     *     and that lock is only real inside a caller's transaction** (#697: a
     *     lock outside one is decoration). Every caller that can create a row
     *     is inside a transaction today; a future one that is not would have
     *     no protection, and nothing here can tell. Without the lock two
     *     requests at once really did create two sets of sign-in details —
     *     measured, with both reporting success. The unique key on `username`
     *     catches only the case where the two names MATCH.
     *
     * @param \mysqli     $db       The connection to write through.
     * @param int         $userId   The account the password belongs to.
     * @param string      $plain    The password as typed. Refused when empty —
     *                              an empty password is never a password, and
     *                              an unusable one goes through
     *                              {@see setUnusablePassword()}.
     * @param string|null $signName The sign-in name to use IF a row has to be
     *                              created. Null means "only update an
     *                              existing row, and refuse if there is none".
     * @param bool|null   $verified What to write to `isVerified` when creating
     *                              a row. Null leaves the column's own default
     *                              (0). It is never changed on an UPDATE: a new
     *                              password does not prove an address.
     *
     * @return array{ok:bool, created:bool, why:string}
     */
    public static function setPassword(
        \mysqli $db,
        int $userId,
        string $plain,
        ?string $signName = null,
        ?bool $verified = null
    ): array {
        if ($userId <= 0) {
            return ['ok' => false, 'created' => false, 'why' => 'No account was named, so no password was stored.'];
        }
        if ($plain === '') {
            return ['ok' => false, 'created' => false, 'why' => 'No password was given, so nothing was stored.'];
        }

        return self::storeHash($db, $userId, password_hash($plain, PASSWORD_DEFAULT), $signName, $verified);
    }

    /** passwordState(): a password row with a password in it. */
    public const PASSWORD_USABLE = 'usable';

    /** passwordState(): a password row with the unusable empty marker (offboarding writes it). */
    public const PASSWORD_EMPTIED = 'emptied';

    /** passwordState(): no password row at all (Microsoft, Google or passkey only). */
    public const PASSWORD_NONE = 'none';

    /**
     * 🔑 What an account's password rows say, for words that must be true
     * about how somebody can sign in (#982 round 7, the rehire page). Reads
     * only; it is here, beside the one writer, because this file is the one
     * place that may name the hash column in a statement next to the table
     * (`check_one_password_writer.py`), and a page asking the same question
     * would have to repeat what "unusable" means - the empty string, which
     * loginLocal() refuses before any comparison.
     *
     * An emptied row can be given a new password by its owner through
     * "Forgot your password?"; an account with NO row cannot do that,
     * because that page needs a row. On the Users page an administrator can
     * set a new password on an existing row (emptied or not), and for an
     * account with NO row the save creates one only when the account has no
     * other way in - no linked Microsoft or Google account and no passkey:
     * D-018 forbids a SECOND way in, not a first - and only when the sign-in
     * name it makes (the e-mail address) fits in 50 characters and is not
     * already in use (admin/users/save.php, step 10b). Step 11's
     * setPassword() then also refuses an account holding more than one
     * sign-in row, which it should never have (storeHash()).
     *
     * @return string|null One of the PASSWORD_* words, or null when the rows
     *                     could not be read.
     */
    public static function passwordState(\mysqli $db, int $userId): ?string
    {
        try {
            $stmt = $db->prepare(
                'SELECT COUNT(*) AS `rows`, SUM(`passwordHash` <> \'\') AS `usable` FROM `tblLocalAccounts` WHERE `userID` = ?'
            );
            if ($stmt === false) {
                return null;
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable) {
            return null;
        }
        if ((int) ($row['rows'] ?? 0) === 0) {
            return self::PASSWORD_NONE;
        }

        return (int) ($row['usable'] ?? 0) > 0 ? self::PASSWORD_USABLE : self::PASSWORD_EMPTIED;
    }

    /**
     * 🚫 Give an account a password NOBODY CAN USE.
     *
     * Used where an account is created for somebody who will sign in another
     * way, or set their own password later through the reset link. It has
     * exactly ONE caller, `_apps/users/api/create.php` — a draft of this
     * docblock also claimed offboarding, which is wrong in the reassuring
     * direction: `_apps/offboarding/do.php` writes the marker with its own SQL
     * and is this class's one stated exception, for the reason given under
     * {@see setPassword()}. The row has to exist and `passwordHash` is
     * `NOT NULL`, so something must go in it.
     *
     * **IT WRITES THE EMPTY STRING, BECAUSE THAT IS THE MARKER THIS PORTAL
     * ALREADY ENFORCES — and the first version of this method got it wrong.**
     * It wrote a hash of random bytes, on the reasoning that an empty marker
     * "could be made to succeed by a caller that got its own logic wrong".
     * **That reasoning is false, measured on PHP 8.5:** `password_verify()`
     * answers false for `''`, `'0'`, `'x'` and `'*'` against both a real
     * password and an empty one. More to the point, it is not the only guard —
     * {@see loginLocal()} REFUSES an empty hash outright, before
     * `password_verify()` is ever reached:
     *
     *     if ($row === null || (int) $row['isActive'] !== 1
     *         || ($row['passwordHash'] ?? '') === '') {
     *
     * **The real cost of a random hash is that nothing can TELL.**
     * **FOUR places READ it and ONE WRITES it**, and an earlier version of this
     * sentence got the count, the direction and one of the names wrong:
     *   - READ: `Auth::loginLocal()` refuses an empty hash before
     *     `password_verify()` is reached; `_apps/auth/account/change-password.php`
     *     and `_apps/auth/2fa/disable.php` both refuse on
     *     `($row['passwordHash'] ?? '') === ''`; and
     *     `docs/disaster-recovery-runbook.md` reads `passwordHash <> ''` as
     *     "this account has a password".
     *   - WRITES: `_apps/offboarding/do.php`, to take a sign-in away.
     *
     * The earlier version said "three places read" and cited
     * `admin/users/save.php`'s #586 read-back as one of them — **which THIS
     * change deleted**, so it was citing as evidence the very thing it
     * removed. It also missed two real readers and called the writer a reader.
     *
     * A random hash passes every one of those readers as a working password
     * that nobody can use — which is the state `users/api/create.php` had been
     * leaving accounts in, and which this conversion fixes rather than moves.
     *
     * @return array{ok:bool, created:bool, why:string}
     */
    public static function setUnusablePassword(
        \mysqli $db,
        int $userId,
        ?string $signName = null,
        ?bool $verified = null
    ): array {
        if ($userId <= 0) {
            return ['ok' => false, 'created' => false, 'why' => 'No account was named, so nothing was stored.'];
        }

        return self::storeHash($db, $userId, '', $signName, $verified);
    }

    /**
     * The write itself: update the row where there is one, create it where
     * there is not and a name was given, and REFUSE rather than report success
     * where neither is possible.
     *
     * **The refusal is the point of #728.** Before this existed, a caller that
     * updated a row which was not there affected nought rows and carried on —
     * the page said the password was saved and nothing had been stored. That is
     * #586's fault, and it could only be fixed per-page because the rule lived
     * nowhere.
     *
     * **The read-back is what makes "stored" true rather than attempted.**
     * `affected_rows` is 0 both for "no such row" and for "the same hash was
     * already there", so it cannot be trusted on its own; the row is read back
     * and the hash compared.
     *
     * @return array{ok:bool, created:bool, why:string}
     */
    private static function storeHash(
        \mysqli $db,
        int $userId,
        string $hash,
        ?string $signName,
        ?bool $verified
    ): array {
        // 🔍 `tblLocalAccounts.userID` carries a plain KEY, NOT a unique one,
        //    so the schema does not stop an account having two rows. Nothing
        //    in this portal creates a second one — but if one exists, this
        //    method REFUSES rather than choosing.
        //
        //    **Choosing is the dangerous option, and a draft of this did
        //    choose.** It took `MIN(localID)`, which is at least
        //    deterministic — `LIMIT 1` with no ordering is not even that. But
        //    deterministic is not safe: setting the password on one row leaves
        //    the OTHER row's old password working, so a member who resets
        //    because they fear their account is compromised would still be
        //    signable-in with the password they just replaced. Refusing says
        //    so; choosing says "saved".
        //
        //    `_apps/offboarding/do.php` is the counter-example that settled
        //    it: it clears the hash with `WHERE userID = ?`, reaching EVERY
        //    row, which is right for taking a password AWAY and is why that
        //    step is deliberately not routed through here.
        // 🔒 LOCK THE ACCOUNT'S OWN ROW BEFORE COUNTING, or two requests at once
        //    really do create two sets of sign-in details — MEASURED, not
        //    reasoned, and a first version of this method said it was
        //    impossible.
        //
        //    What was measured, on MySQL 8.0.36 with two connections, each in
        //    its own transaction, both setting a password for the SAME account
        //    with DIFFERENT sign-in names: **both reported success and the
        //    account ended with TWO rows.** Under REPEATABLE READ neither
        //    transaction can see the other's insert, so neither `COUNT(*)`
        //    finds a clash. Afterwards that account can never have a password
        //    set through this method again — it refuses, correctly — while
        //    BOTH old passwords go on working. That is precisely the harm the
        //    refusal below exists to prevent, caused by the method itself.
        //
        //    **The unique key does NOT cover this.** It is on `username`, so it
        //    catches the case where the two names MATCH — one administrator
        //    double-clicking Save — and nothing where they differ, which is
        //    the case that does damage. A unique key on
        //    `tblLocalAccounts.userID` would be the structural answer and is a
        //    schema change for the owner to decide, not a tidy-up.
        //
        //    **A lock outside a transaction is decoration** (#697), and this
        //    method deliberately opens none. So this bites only inside a
        //    caller's transaction — and every caller that can CREATE a row is
        //    inside one: the installer, `invites/accept.php`,
        //    `users/api/create.php` and both sites in `admin/users/save.php`.
        //    The one caller with no transaction,
        //    `auth/account/change-password.php`, passes no sign-in name, so it
        //    can only ever update. **If a future caller creates a row outside a
        //    transaction, this protection is not there for it**, and nothing
        //    here can tell.
        //
        //    `tblUsers` is the row locked rather than `tblLocalAccounts`,
        //    because the row being guarded against is one that does not exist
        //    yet: locking the parent is what two requests can both wait on.
        $lock = $db->prepare('SELECT userID FROM tblUsers WHERE userID = ? FOR UPDATE');
        $lock->bind_param('i', $userId);
        $lock->execute();
        $lock->get_result();
        $lock->close();

        $count = 0;
        $existing = null;
        // 🧮 `$row !== null` below is a backstop, not a live branch: a COUNT
        //    always returns exactly one row. It is kept so the variables are
        //    never read unset, and said to be a backstop so nobody reads it as
        //    a guard that fires.
        $read = $db->prepare(
            'SELECT COUNT(*) AS howMany, MIN(localID) AS lowest FROM tblLocalAccounts WHERE userID = ?'
        );
        $read->bind_param('i', $userId);
        $read->execute();
        $row = $read->get_result()->fetch_assoc();
        $read->close();
        if ($row !== null) {
            $count = (int) $row['howMany'];
            if ($row['lowest'] !== null) {
                $existing = (int) $row['lowest'];
            }
        }

        if ($count > 1) {
            return [
                'ok'      => false,
                'created' => false,
                'why'     => 'This account has more than one set of sign-in details, which it should never have. '
                           . 'No password was stored, because storing one would leave the other set usable. '
                           . 'Please report this to whoever looks after the portal.',
            ];
        }

        $created = false;
        $wroteRow = 0;

        if ($existing !== null) {
            // 🔄 An existing row. `isVerified` is NOT touched: a new password
            //    does not prove an e-mail address, and silently setting it
            //    would hand a verification nobody earned.
            $write = $db->prepare('UPDATE tblLocalAccounts SET passwordHash = ? WHERE localID = ?');
            $write->bind_param('si', $hash, $existing);
            $write->execute();
            $write->close();
            $wroteRow = $existing;
            // 🔁 A new password ends "choose a new password" (#582 item 2), in
            //    its own statement so a database still waiting for migration
            //    492 (no column, error 1054) keeps working. Any password
            //    storing, the unusable marker included, clears it: a row with
            //    no usable password has nothing to be asked about.
            self::clearMustChoosePassword($db, $existing);
        } else {
            if ($signName === null || trim($signName) === '') {
                return [
                    'ok'      => false,
                    'created' => false,
                    'why'     => 'This account has no sign-in details, so a password cannot be stored for it. '
                               . 'Nothing was changed.',
                ];
            }
            $name = trim($signName);
            if (mb_strlen($name) > self::SIGN_IN_NAME_MAX) {
                return [
                    'ok'      => false,
                    'created' => false,
                    'why'     => 'That sign-in name is too long: it may be at most ' . self::SIGN_IN_NAME_MAX
                               . ' characters, and this one is ' . mb_strlen($name) . '. Nothing was changed.',
                ];
            }
            // 🙈 The name is unique across the WHOLE installation, so a clash
            //    is possible with somebody this caller cannot see. The refusal
            //    NEVER says whose it is (#521): naming them would tell a
            //    stranger that address has an account here.
            $taken = $db->prepare('SELECT 1 FROM tblLocalAccounts WHERE username = ? LIMIT 1');
            $taken->bind_param('s', $name);
            $taken->execute();
            $clash = $taken->get_result()->fetch_assoc();
            $taken->close();
            if ($clash !== null) {
                return [
                    'ok'      => false,
                    'created' => false,
                    'why'     => 'That sign-in name is already in use. Nothing was changed.',
                ];
            }

            if ($verified === null) {
                $write = $db->prepare(
                    'INSERT INTO tblLocalAccounts (userID, username, passwordHash) VALUES (?, ?, ?)'
                );
                $write->bind_param('iss', $userId, $name, $hash);
            } else {
                $flag  = $verified === true ? 1 : 0;
                $write = $db->prepare(
                    'INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, ?)'
                );
                $write->bind_param('issi', $userId, $name, $hash, $flag);
            }
            $write->execute();
            $wroteRow = (int) $write->insert_id;
            $write->close();
            $created = true;
        }

        // ✅ READ IT BACK, BY THE ROW THAT WAS WRITTEN. `affected_rows`
        //    answers 0 both for "no such row" and for "the value was already
        //    that", so it cannot tell a successful write from a missing one.
        //    The row itself can — but only if the right row is asked. Reading
        //    back by `userID` would ask an arbitrary one of an account's rows,
        //    which is the fault this method exists to stop, one level down.
        $check = $db->prepare('SELECT passwordHash FROM tblLocalAccounts WHERE localID = ?');
        $check->bind_param('i', $wroteRow);
        $check->execute();
        $stored = $check->get_result()->fetch_assoc();
        $check->close();

        if ($stored === null || (string) $stored['passwordHash'] !== $hash) {
            // 🙅 The wording does NOT say "nothing was changed", because that
            //    is not known. The likeliest cause is that the write did not
            //    land at all; but another request setting a password for the
            //    same account between the write and this read would look
            //    exactly the same, and in THAT case something did change — just
            //    not to this value. Asserting the comfortable half of a
            //    sentence nobody can verify is how an untrue message ships.
            return [
                'ok'      => false,
                'created' => false,
                'why'     => 'The password could not be confirmed as stored, so it should be treated as not set. '
                           . 'Please try again.',
            ];
        }

        self::markWayInChangedByOther($db, $userId);

        return ['ok' => true, 'created' => $created, 'why' => ''];
    }

    /**
     * 🔁 ASK EVERYBODY WITH A PASSWORD TO CHOOSE A NEW ONE (#582 item 2).
     * The ONE place the flag `tblLocalAccounts.mustChangePasswordAt` is SET
     * (see also clearMustChoosePassword() and mustChooseNewPassword(); the hard
     * gate `check_one_must_choose_password_flag.py` fails when any other file
     * writes it).
     *
     * One statement. It marks only rows that HAVE a usable password
     * (`passwordHash <> ''`, the empty-string marker of #728 stays exactly as
     * it is and is never touched), and leaves the row of `$exceptUserId` alone:
     * the administrator pressing the button must not lock themselves out on a
     * portal whose e-mail may be the very thing that is broken. A person with
     * no password row at all (passkey, Microsoft or Google only) has nothing to
     * mark and is not affected. Rows already marked keep their ORIGINAL moment.
     *
     * @return int|null Rows newly marked, or null when the database has no
     *                  column yet (migration 492 not run; error 1054). Any
     *                  other database error is thrown.
     */
    public static function requireNewPasswordFromEveryone(\mysqli $db, int $exceptUserId): ?int
    {
        try {
            $stmt = $db->prepare(
                'UPDATE `tblLocalAccounts` SET `mustChangePasswordAt` = UTC_TIMESTAMP() '
                . 'WHERE `passwordHash` <> \'\' AND `mustChangePasswordAt` IS NULL AND `userID` <> ?'
            );
        } catch (\mysqli_sql_exception $unknownColumn) {
            if ($unknownColumn->getCode() !== 1054) {
                throw $unknownColumn;
            }

            return null;
        }
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('i', $exceptUserId);
        $stmt->execute();
        $marked = (int) $stmt->affected_rows;
        $stmt->close();

        return $marked;
    }

    /**
     * 🔁 How many people have a usable password and how many of those are still
     * waiting to choose a new one, for the "Make everybody choose a new
     * password" page (read only). Null when it could not be read (no column yet
     * or a database fault), so the page can say so instead of showing 0.
     *
     * @return array{withPassword:int, waiting:int}|null
     */
    public static function newPasswordCounts(\mysqli $db): ?array
    {
        try {
            $res = $db->query(
                'SELECT COUNT(DISTINCT `userID`) AS `withPassword`, '
                . 'COUNT(DISTINCT CASE WHEN `mustChangePasswordAt` IS NOT NULL THEN `userID` END) AS `waiting` '
                . 'FROM `tblLocalAccounts` WHERE `passwordHash` <> \'\''
            );
            if ($res === false) {
                return null;
            }
            $row = $res->fetch_assoc();
            $res->free();
        } catch (\Throwable) {
            return null;
        }

        return ['withPassword' => (int) ($row['withPassword'] ?? 0), 'waiting' => (int) ($row['waiting'] ?? 0)];
    }

    /**
     * 🔁 Has this sign-in row been asked to choose a new password? Read by
     * loginLocalOneAtATime() after a correct password. A database without the
     * column (error 1054) answers false: nobody can have been asked yet. Any
     * other error is thrown, so a failed read never reads as "no" quietly.
     */
    private static function mustChooseNewPassword(\mysqli $db, int $localId): bool
    {
        try {
            $stmt = $db->prepare('SELECT `mustChangePasswordAt` FROM `tblLocalAccounts` WHERE `localID` = ?');
        } catch (\mysqli_sql_exception $unknownColumn) {
            if ($unknownColumn->getCode() !== 1054) {
                throw $unknownColumn;
            }

            return false;
        }
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('i', $localId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row !== null && $row['mustChangePasswordAt'] !== null;
    }

    /**
     * 🔁 Has ANY password sign-in of this ACCOUNT been asked to choose a new password and not yet done so?
     * Read by RememberedSignIn before a remembered PASSWORD sign-in is restored (D-286): somebody everybody
     * was asked to re-choose a password for must not be let back in on the old one's say-so. This file is
     * the only one that names the flag, so the question is asked here. Any fault is thrown, as the private
     * one above does.
     */
    public static function accountMustChooseNewPassword(\mysqli $db, int $userId): bool
    {
        $stmt = $db->prepare('SELECT `localID` FROM `tblLocalAccounts` WHERE `userID` = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $row) {
            if (self::mustChooseNewPassword($db, (int) $row['localID']) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * 🔁 Clear the flag on ONE sign-in row (storeHash() calls it, and nothing
     * else). Same 1054 allowance as the other two.
     */
    private static function clearMustChoosePassword(\mysqli $db, int $localId): void
    {
        try {
            $stmt = $db->prepare('UPDATE `tblLocalAccounts` SET `mustChangePasswordAt` = NULL WHERE `localID` = ?');
        } catch (\mysqli_sql_exception $unknownColumn) {
            if ($unknownColumn->getCode() !== 1054) {
                throw $unknownColumn;
            }

            return;
        }
        if ($stmt === false) {
            return;
        }
        $stmt->bind_param('i', $localId);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * 🔑 Record that somebody OTHER than this account just chose its way in
     *    (#1064, D-190): the account merge refuses an agreement from such an
     *    account for a while, because an administrator who may set a password
     *    (D-108) could otherwise sign in as both of a member's accounts and
     *    "agree" to a merge the member never saw.
     *
     * "Somebody other" is: a signed-in person who is not this account, or a
     * request made with a programme key. A request with nobody signed in (the
     * reset link, the installer, accepting an invitation) is the account's own
     * person, so nothing is recorded — the address a reset link went to is
     * covered separately: changing it is recorded by the administrator's user
     * page.
     *
     * ⚠️ NOTHING the account's own session does ever clears this. An
     *    administrator signed in AS the member could otherwise change the
     *    password "themselves" and launder it.
     *
     * On a database not yet upgraded (no column, error 1054) it records
     * nothing: the merge's own tables arrive in the same migration, so no merge
     * can be agreed to there either. Any other error is thrown.
     */
    public static function markWayInChangedByOther(\mysqli $db, int $userId): void
    {
        // ⚠️ ApiAuth is asked ONLY if it is already loaded (`class_exists(..., false)`
        //    never autoloads). The installer has no autoloader and requires
        //    Auth.php by hand (#728), so naming ApiAuth unguarded here would be a
        //    "class not found" on every installation. A programme-key request has
        //    always loaded ApiAuth to authenticate, so nothing is missed.
        $actor   = session_status() === PHP_SESSION_ACTIVE ? (int) ($_SESSION['user_id'] ?? 0) : 0;
        $byKey   = class_exists(ApiAuth::class, false) === true && ApiAuth::source() === 'apikey';
        $byOther = ($actor > 0 && $actor !== $userId) || $byKey;
        if ($byOther === false || $userId <= 0) {
            return;
        }
        try {
            $stmt = $db->prepare('UPDATE `tblUsers` SET `signInChangedByOtherAtUtc` = UTC_TIMESTAMP() WHERE `userID` = ?');
        } catch (\mysqli_sql_exception $unknownColumn) {
            if ($unknownColumn->getCode() !== 1054) {
                throw $unknownColumn;
            }

            return;
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * What is stored for a reset link: a SHA-256 fingerprint, never the link
     * itself. Somebody who reads the table cannot work a link back out of it.
     *
     * @param string $token The secret part of the link (64 characters).
     */
    public static function resetLinkFingerprint(string $token): string
    {
        return hash('sha256', self::RESET_LINK_FORM . $token);
    }

    /**
     * Store a new reset link for one person, good for `$minutes` minutes.
     *
     * THE EXPIRY IS A MOMENT IN UTC, WRITTEN AND READ BY THE DATABASE (#580).
     * WHAT WAS WRONG: it was written with PHP's date() and read back with
     * strtotime(), both on the page's clock in the organisation's time zone.
     * A time written that way has no zone, so on the night the clocks go
     * back a link asked for at 00:50 in London was good for 120 minutes, and
     * one asked for at 01:30 in New York for none (worked out on 12 October
     * 2026). NOW the database adds the minutes to its own UTC clock here, and
     * findResetLink() compares with that same clock. UTC has no clock
     * changes, and neither PHP's time zone nor the database's takes part.
     *
     * WHAT THIS CANNOT DO: it trusts the database server's clock to be right.
     *
     * @param \mysqli $db      The connection to write through.
     * @param string  $token   The secret part of the link.
     * @param int     $minutes How long the link is good for.
     * @param string  $ip      The address that asked, for the record.
     *
     * @throws \mysqli_sql_exception when the row cannot be written.
     */
    public static function storeResetLink(\mysqli $db, int $userId, string $token, int $minutes, string $ip): void
    {
        $fingerprint = self::resetLinkFingerprint($token);
        $stmt = $db->prepare(
            'INSERT INTO tblPasswordResets (userID, tokenHash, expiresAt, createdIP) '
            . 'VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ? MINUTE, ?)'
        );
        $stmt->bind_param('isis', $userId, $fingerprint, $minutes, $ip);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Look a reset link up. The ONE place that decides whether a link can be
     * used; the reset page and its save page both ask here, so they cannot
     * disagree.
     *
     * - 'usable':  not used, not past its time, and the account is switched on.
     * - 'expired': a real, unused link that is past its time.
     * - 'none':    anything else. That includes a link for an account that
     *              has been switched off since the link was sent (#580: such
     *              a link used to change the password, which then stood when
     *              the account was switched back on). It is answered exactly
     *              like a link that never existed.
     *
     * @return array{state: string, resetID: int, userID: int} The two numbers
     *         are 0 unless the state is 'usable'.
     *
     * @throws \mysqli_sql_exception when the table cannot be read.
     */
    public static function findResetLink(\mysqli $db, string $token): array
    {
        $none = ['state' => 'none', 'resetID' => 0, 'userID' => 0];
        if ($token === '') {
            return $none;
        }

        $fingerprint = self::resetLinkFingerprint($token);
        $stmt = $db->prepare(
            'SELECT PR.resetID, PR.userID, (PR.expiresAt > UTC_TIMESTAMP()) AS inTime '
            . 'FROM tblPasswordResets PR '
            . 'JOIN tblUsers U ON U.userID = PR.userID AND U.isActive = 1 '
            . 'WHERE PR.tokenHash = ? AND PR.usedAt IS NULL '
            . 'LIMIT 1'
        );
        $stmt->bind_param('s', $fingerprint);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row === null) {
            return $none;
        }
        if ((int) $row['inTime'] !== 1) {
            return ['state' => 'expired', 'resetID' => 0, 'userID' => 0];
        }

        return ['state' => 'usable', 'resetID' => (int) $row['resetID'], 'userID' => (int) $row['userID']];
    }

    /* ====================================================================== */
    /* Checking a signed-in person's CURRENT password (#598 item 5)           */
    /* ====================================================================== */

    /**
     * The limit on wrong current passwords, per ACCOUNT: five in 15 minutes.
     *
     * WHAT WAS WRONG. Two signed-in pages ask for the current password before
     * doing something serious — changing it (`auth/account/change-password.php`)
     * and switching two-factor sign-in off (`auth/2fa/disable.php`) — and
     * neither counted wrong answers. Somebody holding a borrowed or stolen
     * session (an unlocked shared computer is enough) could guess the
     * password there as fast as they could post, with no limit at all, while
     * the sign-in page refuses after five.
     *
     * ONE limit, shared by the two pages, so that guessing cannot be split
     * between them to get ten tries. Counted per ACCOUNT, not per address:
     * the person guessing is already inside that account's session, so the
     * account is the thing being guessed at, whatever address they use.
     * Only a WRONG password counts, and the limit is asked BEFORE the
     * password is checked, so a refused try costs no password check at all.
     * Kept in the limiter's general counter (`tblApiRateLimits`), with a
     * family so stale rows are tidied (#712).
     *
     * WHAT IT CANNOT DO: it slows guessing to five tries per 15 minutes; it
     * does not end the session. And it means the real owner, after five
     * slips, waits too — the same trade the sign-in page makes.
     */
    private const PASSWORD_CHECK_FAMILY = 'pwcheck:';
    private const PASSWORD_CHECK_MAX    = 5;
    private const PASSWORD_CHECK_WINDOW = 900;

    /**
     * Has this account used up its wrong current-password tries? Ask BEFORE
     * `password_verify()`; see PASSWORD_CHECK_FAMILY above.
     */
    public static function currentPasswordTriesUsedUp(int $userId): bool
    {
        return RateLimiter::tooMany(
            self::PASSWORD_CHECK_FAMILY . $userId,
            self::PASSWORD_CHECK_MAX,
            self::PASSWORD_CHECK_WINDOW
        );
    }

    /** Count one WRONG current password against this account. */
    public static function recordWrongCurrentPassword(int $userId): void
    {
        RateLimiter::recordHit(
            self::PASSWORD_CHECK_FAMILY . $userId,
            self::PASSWORD_CHECK_WINDOW,
            self::PASSWORD_CHECK_FAMILY
        );
    }

    /* ====================================================================== */
    /* Password policy                                                        */
    /* ====================================================================== */

    /**
     * Validate a password against the configurable policy stored in tblSettings.
     *
     * Settings used (all under auth.password.*):
     *   minLength        – minimum character count (default 12)
     *   maxLength        – maximum character count (default 128 — bcrypt truncates at 72)
     *   requireUppercase – must contain A-Z (default true)
     *   requireLowercase – must contain a-z (default true)
     *   requireNumber    – must contain 0-9 (default true)
     *   requireSpecial   – must contain a non-alphanumeric char (default true)
     *
     * @param string $password The password to validate
     *
     * @return array{valid: bool, errors: list<string>} Validation result
     */
    public static function validatePassword(string $password): array
    {
        $errors = [];

        $minLength      = (int) (App::settings('auth.password.minLength') ?? '12');
        $maxLength      = (int) (App::settings('auth.password.maxLength') ?? '128');
        $requireUpper   = (App::settings('auth.password.requireUppercase') ?? 'true') === 'true';
        $requireLower   = (App::settings('auth.password.requireLowercase') ?? 'true') === 'true';
        $requireNumber  = (App::settings('auth.password.requireNumber') ?? 'true') === 'true';
        $requireSpecial = (App::settings('auth.password.requireSpecial') ?? 'true') === 'true';

        // 🔢 Length checks — use byte length (strlen) because that's what bcrypt sees.
        $length = strlen($password);
        if ($length < $minLength) {
            $errors[] = 'Password must be at least ' . $minLength . ' characters.';
        }
        if ($maxLength > 0 && $length > $maxLength) {
            $errors[] = 'Password must be no more than ' . $maxLength . ' characters.';
        }

        if ($requireUpper === true && preg_match('/[A-Z]/', $password) !== 1) {
            $errors[] = 'Password must contain at least one uppercase letter.';
        }

        if ($requireLower === true && preg_match('/[a-z]/', $password) !== 1) {
            $errors[] = 'Password must contain at least one lowercase letter.';
        }

        if ($requireNumber === true && preg_match('/[0-9]/', $password) !== 1) {
            $errors[] = 'Password must contain at least one number.';
        }

        if ($requireSpecial === true && preg_match('/[^a-zA-Z0-9]/', $password) !== 1) {
            $errors[] = 'Password must contain at least one special character.';
        }

        return ['valid' => (count($errors) === 0), 'errors' => $errors];
    }

    /**
     * Return the active password policy as a structured array suitable for
     * rendering on password-set forms (so users see the requirements upfront).
     *
     * @return array{minLength:int, maxLength:int, requireUppercase:bool, requireLowercase:bool, requireNumber:bool, requireSpecial:bool, rules:list<string>}
     */
    public static function passwordPolicy(): array
    {
        $minLength      = (int) (App::settings('auth.password.minLength') ?? '12');
        $maxLength      = (int) (App::settings('auth.password.maxLength') ?? '128');
        $requireUpper   = (App::settings('auth.password.requireUppercase') ?? 'true') === 'true';
        $requireLower   = (App::settings('auth.password.requireLowercase') ?? 'true') === 'true';
        $requireNumber  = (App::settings('auth.password.requireNumber') ?? 'true') === 'true';
        $requireSpecial = (App::settings('auth.password.requireSpecial') ?? 'true') === 'true';

        $rules = ['At least ' . $minLength . ' characters'];
        if ($requireUpper === true) {
            $rules[] = 'At least one uppercase letter (A-Z)';
        }
        if ($requireLower === true) {
            $rules[] = 'At least one lowercase letter (a-z)';
        }
        if ($requireNumber === true) {
            $rules[] = 'At least one number (0-9)';
        }
        if ($requireSpecial === true) {
            $rules[] = 'At least one special character (e.g. !@#$%^&*)';
        }

        return [
            'minLength'        => $minLength,
            'maxLength'        => $maxLength,
            'requireUppercase' => $requireUpper,
            'requireLowercase' => $requireLower,
            'requireNumber'    => $requireNumber,
            'requireSpecial'   => $requireSpecial,
            'rules'            => $rules,
        ];
    }

    /* ====================================================================== */
    /* TOTP secret encryption (#B1)                                           */
    /* ====================================================================== */

    /**
     * Encrypt a value for storage (e.g. a TOTP shared secret) using the same
     * libsodium secretbox scheme as the settings encryptor.
     *
     * 🔐 Thin wrapper around the global `encrypt_setting()` helper defined in
     * bootstrap.php — kept here so 2FA call sites (`_apps/auth/2fa/*.php`)
     * can go through `Auth::` like every other Auth-owned secret operation,
     * without reaching past the class into the global namespace. Signature
     * mirrors `encrypt_setting()` exactly.
     *
     * @param string $plain Plaintext value to encrypt
     *
     * @return string Base64-encoded "nonce + ciphertext", safe for storage
     */
    public static function encrypt(string $plain): string
    {
        return encrypt_setting($plain);
    }

    /**
     * Decrypt a value previously produced by `Auth::encrypt()` /
     * `encrypt_setting()`.
     *
     * 🔐 Thin wrapper around the global `decrypt_setting()` helper — see
     * `Auth::encrypt()` above. Matches `decrypt_setting()`'s contract
     * exactly: returns an EMPTY STRING (never `false`) if the value is
     * malformed, was encrypted under a different key, or has been tampered
     * with — callers must check `!== ''`, not `!== false`.
     *
     * @param string $encoded Base64-encoded ciphertext (nonce prepended)
     *
     * @return string Decrypted plaintext, or '' on failure
     */
    public static function decrypt(string $encoded): string
    {
        // 🛡️ Fail SOFT (security-review follow-up). decrypt_setting() can
        // THROW (e.g. SodiumException when a corrupt/truncated ciphertext
        // decodes to fewer than the nonce length) rather than returning '',
        // which would fatal a login flow mid-request. A stored secret is only
        // ever written as valid ciphertext, so this only triggers on genuine
        // DB corruption — return '' (treated by callers as "no/invalid
        // secret") instead of a 500.
        try {
            return decrypt_setting($encoded);
        } catch (\Throwable $e) {
            error_log('Auth::decrypt() failed: ' . $e->getMessage());
            return '';
        }
    }

    /* ====================================================================== */
    /* Trusted devices (2FA — remember this device)                           */
    /* ====================================================================== */

    /**
     * Cookie name used to remember a trusted device after a 2FA challenge.
     * Only the SHA-256 of the cookie value is stored in tblTrustedDevices.
     */
    private const TRUSTED_DEVICE_COOKIE = 'portal_td';

    /**
     * Whether the given user has TOTP 2FA enabled and therefore must pass
     * the /auth/2fa/verify challenge after primary authentication.
     * Returns false on DB error (fail open — primary auth still applies).
     */
    public static function userRequires2fa(int $userId): bool
    {
        $stmt = App::db()->prepare(
            'SELECT totpEnabled FROM tblUsers WHERE userID = ? LIMIT 1'
        );
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row !== null && (int) ($row['totpEnabled'] ?? 0) === 1;
    }

    /**
     * 🔢 An authenticator code works ONCE (#624). THE ONE PLACE a code is
     * accepted as proof.
     *
     * Answers 'ok' (the code is right and is now used up), 'used' (right, but
     * this step or a later one has been accepted already: the person waits for
     * the app's next code; a slow clock can do this too) or 'wrong'.
     *
     * The claim is ONE conditional statement, so of two requests carrying the
     * same code at the same moment only one changes the row. Neither the code
     * nor the step is logged.
     *
     * A DATABASE WITHOUT THE COLUMN (files arrived, migration 521 not yet run)
     * answers as before #624, so that nobody, the administrator who must run
     * the upgrade included, is locked out.
     */
    public static function claimAuthenticatorCode(\mysqli $db, int $userId, string $secret, string $code): string
    {
        if ($userId <= 0 || $secret === '' || preg_match('/^[0-9]{6}$/', $code) !== 1) {
            return 'wrong';
        }
        $step = Totp::matchedStep($secret, $code);
        if ($step === null) {
            return 'wrong';
        }
        try {
            $stmt = $db->prepare('UPDATE `tblUsers` SET `totpLastStep` = ? WHERE `userID` = ? AND (`totpLastStep` IS NULL OR `totpLastStep` < ?)');
            $stmt->bind_param('iii', $step, $userId, $step);
            $stmt->execute();
            $claimed = $stmt->affected_rows === 1;
            $stmt->close();
        } catch (\mysqli_sql_exception $unknownColumn) {
            if ($unknownColumn->getCode() !== 1054) {
                throw $unknownColumn;
            }

            return 'ok';
        }

        return $claimed === true ? 'ok' : 'used';
    }

    /**
     * Set the last accepted step for an account: the step of the code that
     * switched a NEW key on, or null when two-step is switched off. Nothing
     * else may write `totpLastStep`, apart from the claim above.
     */
    public static function rememberAuthenticatorStep(\mysqli $db, int $userId, ?int $step): void
    {
        try {
            $stmt = $db->prepare('UPDATE `tblUsers` SET `totpLastStep` = ? WHERE `userID` = ?');
            $stmt->bind_param('ii', $step, $userId);
            $stmt->execute();
            $stmt->close();
        } catch (\mysqli_sql_exception $unknownColumn) {
            if ($unknownColumn->getCode() !== 1054) {
                throw $unknownColumn;
            }
        }
    }

    /**
     * Issue a trusted-device cookie + DB record for the given user.
     * Called right after a successful 2FA verify, only if the user ticked
     * "Trust this device for X days".
     */
    public static function issueTrustedDevice(int $userId): void
    {
        $days = (int) (App::settings('auth.twoFactor.trustedDeviceDays') ?? '30');
        if ($days < 1) {
            $days = 30;
        }

        // 🔐 64-char hex token; only the SHA-256 hash is stored.
        $token = bin2hex(random_bytes(32));
        $hash  = hash('sha256', $token);

        $expires = gmdate('Y-m-d H:i:s', time() + ($days * 86400));
        $label   = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $ip      = self::clientIpForCookie();

        $db = App::db();
        $stmt = $db->prepare(
            'INSERT INTO tblTrustedDevices (userID, tokenHash, label, createdIP, expiresAt) '
            . 'VALUES (?, ?, ?, ?, ?)'
        );
        if ($stmt !== false) {
            $stmt->bind_param('issss', $userId, $hash, $label, $ip, $expires);
            $stmt->execute();
            $stmt->close();
        }

        // 🍪 Set the cookie. HttpOnly + Secure + SameSite=Lax + 2FA-windowed lifetime.
        setcookie(self::TRUSTED_DEVICE_COOKIE, $token, [
            'expires'  => time() + ($days * 86400),
            'path'     => '/',
            'secure'   => (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Check whether the requesting browser carries a valid, non-expired,
     * non-revoked trusted-device cookie for the given user. If yes, the
     * 2FA challenge should be skipped.
     *
     * Also updates lastSeenAt as a side-effect on a successful match —
     * lets admins see "last seen" in the future device-management UI.
     */
    public static function deviceIsTrusted(int $userId): bool
    {
        $token = $_COOKIE[self::TRUSTED_DEVICE_COOKIE] ?? '';
        if ($token === '' || ctype_xdigit($token) === false || strlen($token) !== 64) {
            return false;
        }
        $hash = hash('sha256', $token);

        $db = App::db();
        $stmt = $db->prepare(
            'SELECT deviceID FROM tblTrustedDevices '
            . 'WHERE userID = ? AND tokenHash = ? '
            . 'AND revokedAt IS NULL AND expiresAt > NOW() '
            . 'LIMIT 1'
        );
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('is', $userId, $hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row === null) {
            return false;
        }

        // 🕐 Bump lastSeenAt (ON UPDATE CURRENT_TIMESTAMP fires on any UPDATE).
        $touch = $db->prepare(
            'UPDATE tblTrustedDevices SET lastSeenAt = NOW() WHERE deviceID = ?'
        );
        if ($touch !== false) {
            $id = (int) $row['deviceID'];
            $touch->bind_param('i', $id);
            $touch->execute();
            $touch->close();
        }

        return true;
    }

    /**
     * Revoke a single trusted device (used by /account device-management UI
     * and on password change / account deletion).
     */
    public static function revokeTrustedDevice(int $deviceId, int $userId): void
    {
        $stmt = App::db()->prepare(
            'UPDATE tblTrustedDevices SET revokedAt = NOW() '
            . 'WHERE deviceID = ? AND userID = ?'
        );
        if ($stmt !== false) {
            $stmt->bind_param('ii', $deviceId, $userId);
            $stmt->execute();
            $stmt->close();
        }
    }

    /**
     * Revoke ALL trusted devices for a user. Called on password change,
     * account deletion, turning two-step verification off, and when an admin
     * disables a user.
     */
    public static function revokeAllTrustedDevices(int $userId): void
    {
        self::cancelTrustedDevices(App::db(), $userId);
    }

    /**
     * Cancel remembered devices on the connection given (so inside the
     * caller's transaction): one person's, or everybody's when $userId is null.
     * `lastSeenAt` is written back to itself: it has ON UPDATE, and the
     * network-address clear-out holds a row for as long as it was last seen,
     * so a mass cancel must not restart that clock (#1269).
     */
    private static function cancelTrustedDevices(\mysqli $db, ?int $userId): void
    {
        $sql  = 'UPDATE `tblTrustedDevices` SET `revokedAt` = NOW(), `lastSeenAt` = `lastSeenAt` WHERE `revokedAt` IS NULL';
        $stmt = $db->prepare($userId === null ? $sql : $sql . ' AND `userID` = ?');
        if ($stmt === false) {
            return;
        }
        if ($userId !== null) {
            $stmt->bind_param('i', $userId);
        }
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Client IP detection for cookie audit fields. Mirrors RateLimiter's
     * logic — CF > XFF > REMOTE_ADDR. Kept private to Auth since it's
     * advisory only (not used for any security gate here).
     */
    private static function clientIpForCookie(): string
    {
        // 🛑 This used to read the Cloudflare and X-Forwarded-For headers
        //    directly and believe them. Anybody can send those headers, so
        //    anybody could claim any address they liked. RateLimiter::clientIp()
        //    is now the ONE place in the portal that decides which address to
        //    believe: it trusts those headers only when the request really
        //    arrived through a proxy listed in the portal.trustedProxies
        //    setting, and otherwise uses the address the connection actually
        //    came from. Delegating means a fix to that rule reaches this code
        //    too, instead of this copy quietly drifting out of step - which is
        //    exactly how it went wrong. Here the address is written into the
        //    trusted-device sign-in record, a record that is only worth keeping
        //    if it is true.
        $ip = RateLimiter::clientIp();
        return substr((string) $ip, 0, 45);
    }

    /* ====================================================================== */
    /* SSO configuration checks                                               */
    /* ====================================================================== */

    /**
     * Check whether Microsoft 365 OAuth credentials are configured.
     * Used to conditionally show the MS365 sign-in button on the login page.
     *
     * @return bool True if the MS365 enduser client ID is non-empty
     */
    public static function isMS365Configured(): bool
    {
        return (App::settings('auth.ms365.enduser.clientID') ?? '') !== '';
    }

    /**
     * Check whether Google OAuth credentials are configured.
     * Used to conditionally show the Google sign-in button on the login page.
     *
     * @return bool True if the Google client ID is non-empty
     */
    public static function isGoogleConfigured(): bool
    {
        return (App::settings('auth.google.clientID') ?? '') !== '';
    }

    /* ====================================================================== */
    /* Account linking                                                        */
    /* ====================================================================== */

    /**
     * Link an external identity provider account to a portal user.
     *
     * @param int      $userId       The portal user ID
     * @param string   $provider     Provider name (ms365, google, local)
     * @param string   $providerSub  Provider-specific unique identifier
     * @param string   $providerEmail Email from the provider
     * @param \mysqli  $db           Database connection
     *
     * @return bool True if the link was created successfully
     */
    public static function linkAccount(int $userId, string $provider, string $providerSub, string $providerEmail, \mysqli $db): bool
    {
        // 🔗 #1121: the identity may already have a row for ANOTHER account
        //    (the look-up skips switched-off ones). That row must not be
        //    touched, and nothing may be reported as linked: so the update is
        //    conditional and the row is read back below.
        $stmt = $db->prepare(
            'INSERT INTO tblLinkedAccounts (userID, provider, providerSub, providerEmail) '
            . 'VALUES (?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE providerEmail = IF(`userID` = VALUES(`userID`), VALUES(`providerEmail`), `providerEmail`)'
        );
        if ($stmt === false) {
            Logger::errorPlatform('Auth', 'Error', 'LINK_PREP', 'Failed to prepare link insert: ' . $db->error, '');
            return false;
        }

        $stmt->bind_param('isss', $userId, $provider, $providerSub, $providerEmail);
        $result = $stmt->execute();
        $stmt->close();

        if ($result === true && self::identityLinkedTo($provider, $providerSub, $db) !== $userId) {
            $result = false;
        }

        if ($result === true) {
            // #933: the provider and the account's NUMBER, never the
            //    provider's e-mail address. This runs inside a sign-in
            //    callback, BEFORE anybody is signed in, so without the third
            //    argument the record named nobody in its own column and held
            //    the address in its words — the one place an erasure cannot
            //    reach. The address is on the account's own link row
            //    (tblLinkedAccounts), which an erasure does reach.
            Logger::activity('AccountLink', 'Linked a ' . $provider . ' sign-in to account #' . $userId, $userId);
        }

        return $result;
    }

    /**
     * Which account holds the link row for this identity, switched on or not,
     * or null when there is none. For linking only: who may SIGN IN by a link
     * is `findUserByLink()`, which also asks for an account that is on.
     */
    private static function identityLinkedTo(string $provider, string $providerSub, \mysqli $db): ?int
    {
        $stmt = $db->prepare('SELECT `userID` FROM `tblLinkedAccounts` WHERE `provider` = ? AND `providerSub` = ? LIMIT 1');
        $stmt->bind_param('ss', $provider, $providerSub);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (int) $row['userID'];
    }

    /**
     * Unlink an external provider from a user. Safety check: will refuse to
     * unlink if it would leave the user with zero login methods.
     *
     * @param int      $userId   The portal user ID
     * @param int      $linkID   The tblLinkedAccounts.linkID to remove
     * @param \mysqli  $db       Database connection
     *
     * @return array{success: bool, error: string}
     */
    public static function unlinkAccount(int $userId, int $linkID, \mysqli $db): array
    {
        // 🛡️ Verify the link belongs to this user
        $stmt = $db->prepare('SELECT `provider` FROM `tblLinkedAccounts` WHERE `linkID` = ? AND `userID` = ?');
        if ($stmt === false) {
            return ['success' => false, 'error' => 'Database error.'];
        }
        $stmt->bind_param('ii', $linkID, $userId);
        $stmt->execute();
        $link = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($link === null) {
            return ['success' => false, 'error' => 'Link not found.'];
        }

        // 🛡️ Safety: ensure the user has at least 2 login methods before unlinking
        $methodCount = self::countLoginMethods($userId, $db);
        if ($methodCount <= 1) {
            return ['success' => false, 'error' => 'Cannot unlink your only login method. Add another method first.'];
        }

        $del = $db->prepare('DELETE FROM tblLinkedAccounts WHERE linkID = ? AND userID = ?');
        if ($del === false) {
            return ['success' => false, 'error' => 'Database error.'];
        }
        $del->bind_param('ii', $linkID, $userId);
        $del->execute();
        $del->close();

        // #933: as in linkAccount() — the provider and the account's number,
        //    never the provider's e-mail address.
        Logger::activity('AccountUnlink', 'Unlinked a ' . $link['provider'] . ' sign-in (link #' . $linkID . ') from account #' . $userId, $userId);

        return ['success' => true, 'error' => ''];
    }

    /**
     * Get all linked external accounts for a user.
     *
     * @param int     $userId The portal user ID
     * @param \mysqli $db     Database connection
     *
     * @return array List of linked account rows
     */
    public static function getLinkedAccounts(int $userId, \mysqli $db): array
    {
        $stmt = $db->prepare(
            'SELECT linkID, provider, providerSub, providerEmail, linkedAt '
            . 'FROM tblLinkedAccounts WHERE userID = ? ORDER BY linkedAt ASC'
        );
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /**
     * Count the total number of login methods available to a user.
     * Includes: local account (if exists) + linked accounts + WebAuthn credentials.
     *
     * @param int     $userId The portal user ID
     * @param \mysqli $db     Database connection
     *
     * @return int Number of available login methods
     */
    public static function countLoginMethods(int $userId, \mysqli $db): int
    {
        $count = 0;

        // 📝 Check for local account
        $stmt = $db->prepare('SELECT 1 FROM tblLocalAccounts WHERE userID = ? LIMIT 1');
        if ($stmt !== false) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                $count++;
            }
            $stmt->close();
        }

        // 🔗 Count linked external accounts
        $stmt = $db->prepare('SELECT COUNT(*) AS cnt FROM tblLinkedAccounts WHERE userID = ?');
        if ($stmt !== false) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $count += (int) ($row['cnt'] ?? 0);
            $stmt->close();
        }

        // 🔐 Count WebAuthn credentials
        $stmt = $db->prepare('SELECT COUNT(*) AS cnt FROM tblWebAuthnCredentials WHERE userID = ?');
        if ($stmt !== false) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $count += (int) ($row['cnt'] ?? 0);
            $stmt->close();
        }

        return $count;
    }

    /* ====================================================================== */
    /* Logout                                                                 */
    /* ====================================================================== */

    /**
     * Destroy the current session, clear what the browser kept, then send the
     * visitor to the home page.
     *
     * WHAT WAS WRONG (#507): this used to end the session and redirect, and do
     * nothing else. The portal's service worker (web/public_html/sw.js) had
     * kept copies of the signed-in pages, and those stayed readable offline for
     * the next person to use the browser.
     *
     * WHAT IT DOES NOW
     *   1. Ends the session exactly as before.
     *   2. Sends `Clear-Site-Data: "cache"`. That ASKS the browser to empty its
     *      ordinary download cache for this site — which matters for signed-in
     *      files the portal allows the browser to reuse for a while, such as
     *      photos ("private, max-age=3600") and asset labels. Browsers do not
     *      all honour it: MDN's compatibility data (checked 14 September 2026)
     *      lists Chrome's support for "cache" as partial, Firefox as supporting
     *      it from version 138 (and earlier from 63 to 94), and Safari from 17.
     *      Treat it as a help, not a guarantee.
     *   3. Answers with a tiny page, instead of a redirect, whose script deletes
     *      every stored page from the service worker's storage (Cache Storage),
     *      keeping only static files, the offline page and manifest (except in
     *      a store written by a worker from before #507 — see the comment
     *      above the echo below), and pages the portal marked as built for a
     *      signed-out visitor. Then it goes to the front page of the
     *      organisation the person signed out of (see "WHERE IT GOES
     *      AFTERWARDS" below).
     *
     * WHY BOTH 2 AND 3: tested on 14 September 2026 in Edge 153 and in
     * Playwright's Firefox 155 and WebKit 26.6 builds, `Clear-Site-Data:
     * "cache"` does NOT touch the service worker's Cache Storage in any of
     * them. The script is what reaches the stored pages. It works whichever
     * version of the worker is running, so it also clears copies kept by the
     * old worker in a browser that has not yet picked up the new sw.js.
     *
     * WHY STEP 3 IS ENOUGH WHILE ANOTHER TAB IS STILL DOWNLOADING: on its own
     * it was not (found by the Codex review; reproduced in all three browsers
     * above). A worker from before #507 could write a signed-in page that
     * finished downloading after step 3 had run. What closes that is not on
     * this page: sendOfflineCopyHeaders() gives signed-in pages `Vary: *`,
     * which browsers refuse to put into Cache Storage at all. So no signed-in
     * page can land after step 3, apart from the fixed offline page. That page
     * is exempt because it holds nothing about the visitor (see
     * offlinePageAnswered()). Step 3 only removes what was stored before.
     * Details in oldServiceWorkerWouldStore().
     *
     * TRIED AND REJECTED
     *   - `Clear-Site-Data: "storage"` does empty Cache Storage (same test), but
     *     it also unregisters the service worker — which cancels the browser's
     *     push notification subscription (#322) — and wipes localStorage (theme
     *     and readability choices) and IndexedDB (the offline form queue, #233).
     *     Too much to take away from somebody signing out of their own phone.
     *   - Asking the worker to clear itself by message: a worker from before
     *     this fix does not understand the message, and those are exactly the
     *     browsers holding signed-in copies.
     *   - Closing the race from this page by replacing the old worker: fetch
     *     the current sw.js, wait for it to install, ask it to delete the old
     *     stores whole, and remove the worker registration if no current worker
     *     answered. Built and tested on 14 September 2026 in the same three
     *     browsers; it did NOT close the race. The tab still downloading runs
     *     the page footer's worker registration when it finishes loading, and
     *     that brought the old worker straight back — in Edge even when sw.js
     *     could not be fetched — so the late copy was shown offline again. Edge
     *     also held the new worker back while the old one was busy and it did
     *     not answer in time, so sign-out removed the registration, and with it
     *     the push subscription (#322), for no reason. In Firefox and WebKit,
     *     putting the new worker in charge cut off the other tab's download.
     *   - Deleting again after a fixed wait. A page cannot see another tab's
     *     downloads, so any wait is a guess, and it slows every sign-out.
     *
     * WHERE IT GOES AFTERWARDS (#536). The page used to end at the bare "/"
     * in all three of its ways out: the script, the fallback for a browser
     * with scripts switched off, and the "Continue" link. Where organisations
     * are told apart by the first part of the address, "/" is the DEFAULT
     * organisation, so somebody signing out of "/north/…" was handed the
     * wrong organisation's sign-in page. All three now go to Site::url(''),
     * the front page of the organisation the sign-out was asked for, which is
     * still exactly "/" when no organisation's part is in use. It is worked
     * out from the address of this request, not from the session, which no
     * longer exists by then.
     *
     * WHAT IT CANNOT DO
     *   - It cannot reach a browser that never loads this page: a session that
     *     simply expires, or one ended by offboarding, removes nothing from the
     *     browser. The protection there is that sw.js no longer keeps signed-in
     *     pages at all.
     *   - With JavaScript switched off the script cannot run, so nothing is
     *     removed; the page moves on by itself and the session still ends. A
     *     browser that ran a worker from before #507 on earlier visits and then
     *     had JavaScript switched off keeps what that worker stored. If
     *     JavaScript is switched back on, that old worker can show those copies
     *     offline again, until the browser fetches the current sw.js (whose
     *     activate handler deletes the old store).
     *   - It keeps '/offline/' in the current worker's store by address. If
     *     the current sw.js installed while an older Auth.php was still live,
     *     then for an organisation whose site key is "offline", on a server
     *     that sends that address through PHP, that entry is the signed-in
     *     dashboard, and it is kept. Details in the comment above the echo
     *     below.
     *
     * @return void (terminates after sending the sign-out page)
     */
    public static function logout(): void
    {
        self::ensureSession();

        // 🛡️ Signing a person out is something only they may start. It used to
        //    happen on any visit to /logout, so another website could sign a
        //    member out with a link or a picture. Now it needs a POST carrying
        //    the form token (the menu's "Sign out" is such a form).
        //
        //    NOBODY IS EVER STUCK SIGNED IN. A visit without the token (an old
        //    link, a bookmark, a "Sign out" link on a refusal page, or a form
        //    whose token went stale in a tab left open) gets a page with one
        //    button, drawn with the token as it is NOW, and pressing it works.
        //    A browser with nobody signed in needs no token: there is nothing
        //    to protect, and a half-finished two-step sign-in must be
        //    abandonable.
        if (isset($_SESSION['user_id']) === true) {
            $posted = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
            $token  = is_string($_POST['csrf_token'] ?? null) === true ? $_POST['csrf_token'] : '';
            if ($posted === false || self::verifyCsrf($token) === false) {
                self::drawSignOutButton();
            }
        }

        // 📝 Log before destroying the session (need user_id for the log)
        if (isset($_SESSION['user_id']) === true) {
            Logger::activity('Logout', 'User logged out');
        }

        // 🔐 Sign out ends THIS browser's "stay signed in" too (D-286), also when no session is
        //    left. Other browsers of the same person are not touched. Never throws.
        RememberedSignIn::forgetThisBrowser(App::db());

        // 🧹 Clear all session data
        $_SESSION = [];

        // 🍪 Delete the session cookie
        if (ini_get('session.use_cookies') === '1') {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        session_destroy();

        // 🧹 Ask the browser to empty its ordinary cache for this site. Not
        //    every browser honours this fully (see "WHAT IT DOES NOW" above).
        header('Clear-Site-Data: "cache"');

        // 🔒 The sign-out page itself must never be kept offline: "private"
        //    makes sw.js refuse it even though the now-empty session would
        //    otherwise earn it the "allow" marker.
        header('Cache-Control: no-store, private');

        // 🛡️ Only this page's own script may run, nothing else may load.
        $nonce = App::cspNonce();
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; "
            . "base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=UTF-8');

        $nonceAttr = htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8');

        // 🏢 Where the page goes when it has finished: see "WHERE IT GOES
        //    AFTERWARDS" above. Two forms of the one address, because it is
        //    printed in two kinds of place: inside HTML (escaped for HTML),
        //    and inside the script's own double quotes (escaped for a
        //    script; Router::urlForScript() says why those differ).
        $homeAttr = htmlspecialchars(Site::url(''), ENT_QUOTES, 'UTF-8');
        $homeJs   = Router::urlForScript('');

        // 📄 The script below decides what to delete from Cache Storage.
        //    KEPT: the addresses in ALWAYS_KEEP, which are the non-personal
        //    entries of the worker's install list — the offline page under its
        //    current name '/offline/' and its pre-fix name '/offline' (still
        //    used by an older worker), and '/manifest.json'. They are checked
        //    BEFORE the "private" rule on purpose: the install list is fetched
        //    with the sign-in cookie, so the portal labels the manifest
        //    "private" too, and an earlier version of this script therefore
        //    deleted it — leaving the offline page's manifest link broken
        //    until the worker next installed. Neither page reads anything
        //    about the visitor, which is what makes keeping them safe; if
        //    either ever does, take it out of this list and out of
        //    PRECACHE_ASSETS in sw.js.
        //    THE ADDRESS ALONE IS NOT PROOF OF WHICH FILE ANSWERED IT. On a
        //    server that sends these addresses through PHP, an organisation
        //    whose site key is "offline" (path-prefix multi-site) has its OWN
        //    signed-in dashboard at /offline and /offline/ — Router strips the
        //    site key from the front of the address before routing, so those
        //    addresses reach that organisation's dashboard, not the portal's
        //    shared offline page. A worker from before #507 stored whatever
        //    answered at install time with no check at all, so for that
        //    organisation it stored the DASHBOARD under /offline. Keeping
        //    ALWAYS_KEEP purely by address kept that dashboard after sign-out
        //    too, and the old worker went on showing it offline — with the
        //    visitor's name on it. Reproduced in Edge 153 and in Playwright's
        //    Firefox 155 and WebKit 26.6 builds on 15 September 2026.
        //    THE FIX: ALWAYS_KEEP now applies only OUTSIDE the stores a
        //    pre-#507 worker wrote — 'portal-v1' and 'portal-v2' (see
        //    PRE_507_STORES below). Those two names are frozen: that old
        //    worker's code never changes again, so it can only ever have
        //    written a store under one of those two names. Inside such a
        //    store, these addresses fall through to the ordinary rules below
        //    instead, which is what deletes a wrongly-stored dashboard.
        //    WHY THE CURRENT WORKER'S OWN STORE IS NORMALLY SAFE WITHOUT THIS
        //    CHECK: once this Auth.php is live, the browser refuses to let the
        //    current worker's install step store any copy carrying `Vary: *`.
        //    The dashboard of an organisation keyed "offline" gets that
        //    header; the real offline page is exempt (see
        //    Auth::offlinePageAnswered()). The worker's fetch handler stores a
        //    page only when the response carries the "allow" marker.
        //    WHAT THIS CANNOT PROTECT: the install step checks nothing itself.
        //    If the current sw.js installs while an OLDER Auth.php is still
        //    live, that older file sends no `Vary: *`. So for an organisation
        //    whose site key is "offline", on a server that sends /offline/
        //    through PHP, the signed-in dashboard IS stored as '/offline/' in
        //    the current store. This script then keeps it at every sign-out,
        //    and the worker shows it offline with the person's name, until
        //    CACHE_VERSION next changes. The window is the deploy that FIRST
        //    brings this file and the matching sw.js to a server whose
        //    Auth.php sends no `Vary: *` (any version from before #507).
        //    Later deploys find this Auth.php already live, and it already
        //    sends that header, so they do not reopen the window, unless a
        //    later change stops the header being sent or the server is rolled
        //    back to an older Auth.php. When this was written, deploy.yml
        //    uploaded web/public_html/ (sw.js) before web/_core/ (this file),
        //    so that first deploy opens the window while web/_core/ uploads.
        //    It stays open if that deploy stops half way, and a customer
        //    uploading files by hand can open it the same way.
        //    Reproduced 15 September 2026 in Edge 153, Firefox 155 and
        //    WebKit 26.6. The cause is a site key taking over a fixed portal
        //    address. That belongs where site keys are saved
        //    (web/_apps/admin/sites/save.php, which now refuses such keys,
        //    #515) — an organisation keyed that way BEFORE the refusal
        //    existed is not renamed by it, and stays flagged on the health
        //    page, the admin dashboard and the organisations page until an
        //    administrator changes its key. A cookie-free install fetch was
        //    tried and rejected; see the install step in sw.js.
        //    WHAT THIS COSTS: during the changeover, a browser still running
        //    a worker from before #507 on such a server shows the bare "you
        //    appear to be offline" message after sign-out, instead of the
        //    portal's offline page — because that wrongly-stored dashboard
        //    copy is now correctly deleted, and nothing else was ever stored
        //    under that address for the old worker to fall back to. On the
        //    project's own Apache hosting, the old worker's copy at
        //    '/offline' was in any case a redirect to '/offline/', and
        //    browsers already refuse to show a stored redirected response for
        //    a page load (see OFFLINE_PAGE in sw.js), so nothing changes
        //    there.
        //    TRIED AND REJECTED:
        //      - Dropping only '/offline' from ALWAYS_KEEP, keeping
        //        '/offline/' unconditionally: the old worker stores
        //        '/offline/' under this same fault when THAT is the
        //        organisation's home address instead.
        //      - Keeping ALWAYS_KEEP unconditionally, but only inside a store
        //        literally named 'portal-v3': the very next CACHE_VERSION
        //        change (portal-v4, and so on) would then silently stop
        //        keeping the offline page at sign-out for every visitor, not
        //        only the ones affected by this fault.
        //    Also KEPT: pages stored with the marker and without
        //    "private" (built for a signed-out visitor, the same test sw.js
        //    uses); static files — an address with a file ending from the same
        //    list as isStaticAsset() in sw.js, whose stored answer is not a
        //    page and not "no-store"/"private".
        //    DELETED: everything else, in every store, whatever its name — so
        //    copies from an older worker version go too.
        //    Deliberately NOT keeping everything under /assets/: the Asset
        //    Tracker's signed-in pages live there (/assets/my, /assets/item).
        //    IT WAITS FOR EVERY DELETION TO SETTLE — succeeded OR failed —
        //    before leaving the page, because leaving early could stop the
        //    rest part way through. Codex catch-up C2 (20 September 2026):
        //    WHAT WAS WRONG — the two nested Promise.all() calls below used
        //    to wait on the deletions directly. Promise.all() gives up and
        //    rejects the moment its FIRST promise rejects; the .catch()
        //    right after this script then ran immediately and sent the
        //    visitor home, while any OTHER deletion that had not yet
        //    finished kept running in the background, unwatched — the
        //    opposite of what this comment already promised. Reproduced
        //    with stubbed caches: one deletion rejecting at once and
        //    another settling 200ms later produced the order "delete A
        //    rejects, THEN goHome, THEN delete B settles" — the visitor was
        //    already on the next page before every deletion had actually
        //    finished. THE FIX: settle() below turns any promise into one
        //    that always resolves (with null), whether the original
        //    succeeded or failed, so wrapping every per-store and
        //    per-request promise in it means Promise.all() only completes
        //    once EVERY deletion has truly finished, in either direction —
        //    this is Promise.allSettled() written by hand, because this
        //    page has to keep working in a browser that does not have it.
        //    With the fix, the same stubbed test produces "delete A
        //    rejects, delete B settles, THEN goHome" — last, as promised.
        echo '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Signed out</title>
<noscript><meta http-equiv="refresh" content="0;url=' . $homeAttr . '"></noscript>
<script nonce="' . $nonceAttr . '">
(function () {
    "use strict";
    // 💾 Saved drafts (#1263 M27, D-273): signing out erases every draft this
    //    browser holds for the portal. portal-form-keep.js does the same when
    //    the sign-out button is pressed and on every later page, but this page
    //    is where a sign-out that began elsewhere (an old link, another tab)
    //    always arrives, and it must not depend on any other file loading.
    try {
        var draftKeys = [];
        for (var d = 0; d < window.localStorage.length; d++) {
            var dk = window.localStorage.key(d);
            if (dk !== null && dk.indexOf("portal-draft:") === 0) { draftKeys.push(dk); }
        }
        draftKeys.forEach(function (k) { window.localStorage.removeItem(k); });
    } catch (e) { /* storage unavailable: nothing was kept */ }
    var ALWAYS_KEEP = ["/offline/", "/offline", "/manifest.json"];
    // 📋 Stores a worker from before #507 could have written. Frozen: the
    //    code of that old worker never changes again, so it can only ever be
    //    one of these two names. See the comment above the echo() in
    //    Auth::logout() for why ALWAYS_KEEP must not apply inside them.
    var PRE_507_STORES = ["portal-v1", "portal-v2"];
    var MARKER = "' . self::OFFLINE_COPY_HEADER . '";
    var STATIC_FILE = /\.(css|js|png|jpg|jpeg|gif|svg|ico|woff2?|ttf|eot|webp)$/i;
    function goHome() { window.location.replace("' . $homeJs . '"); }
    // 🛡️ Codex catch-up C2: turns ANY promise into one that always
    //    resolves, whichever way the original one went, so wrapping every
    //    per-store and per-request deletion in this means Promise.all()
    //    below only finishes once EVERY deletion has genuinely settled —
    //    see the long comment above the echo() in Auth::logout() for the
    //    full account of what was wrong before this and how it was
    //    reproduced.
    function settle(p) { return p.then(null, function () { return null; }); }
    function keep(storeName, request, response) {
        if (!response) { return false; }
        var path = new URL(request.url).pathname;
        var cc = (response.headers.get("Cache-Control") || "").toLowerCase();
        var isPage = (response.headers.get("Content-Type") || "").toLowerCase().indexOf("text/html") !== -1;
        if (ALWAYS_KEEP.indexOf(path) !== -1 && PRE_507_STORES.indexOf(storeName) === -1) { return true; }
        if (cc.indexOf("private") !== -1) { return false; }
        if (isPage) { return response.headers.get(MARKER) === "allow"; }
        return STATIC_FILE.test(path) && cc.indexOf("no-store") === -1;
    }
    if (typeof window.caches === "undefined") { goHome(); return; }
    caches.keys().then(function (names) {
        return Promise.all(names.map(function (name) {
            return settle(caches.open(name).then(function (cache) {
                return cache.keys().then(function (requests) {
                    return Promise.all(requests.map(function (request) {
                        return settle(cache.match(request).then(function (response) {
                            return keep(name, request, response) ? null : cache.delete(request);
                        }));
                    }));
                });
            }));
        }));
    }).catch(function () { /* nothing more can be done here; still move on */ }).then(goHome);
}());
</script>
</head>
<body>
<p>You have been signed out. <a href="' . $homeAttr . '">Continue</a></p>
</body>
</html>';
        exit();
    }

    /* ====================================================================== */
    /* Internal utilities                                                     */
    /* ====================================================================== */

    /**
     * Perform an HTTP POST request using cURL.
     *
     * @param string $url  The URL to POST to
     * @param array  $data Key-value pairs for the POST body (form-encoded)
     *
     * @return string|null Response body, or null on failure
     */
    public static function curlPost(string $url, array $data): ?string
    {
        $ch = curl_init($url);

        if ($ch === false) {
            Logger::errorPlatform('cURL', 'Error', 'INIT_FAIL', 'curl_init() returned false for: ' . $url, '');
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST            => true,
            CURLOPT_POSTFIELDS      => http_build_query($data),
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_TIMEOUT         => 15,
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_MAXREDIRS       => 3,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
        ]);

        $resp = curl_exec($ch);

        if ($resp === false) {
            Logger::errorPlatform('cURL', 'Error', (string) curl_errno($ch), curl_error($ch), '');
            // PHP 8+ auto-closes cURL handles; no curl_close needed.
            return null;
        }

        return $resp;
    }

    /**
     * Find a user ID by linked account (provider + providerSub).
     *
     * @param string  $provider    Provider name (ms365, google)
     * @param string  $providerSub Provider-specific unique identifier
     * @param \mysqli $db          Database connection
     *
     * @return int|null User ID if found, null otherwise
     */
    private static function findUserByLink(string $provider, string $providerSub, \mysqli $db): ?int
    {
        $stmt = $db->prepare(
            'SELECT LA.userID FROM tblLinkedAccounts LA '
            . 'JOIN tblUsers U ON U.userID = LA.userID '
            . 'WHERE LA.provider = ? AND LA.providerSub = ? AND U.isActive = 1 '
            . 'LIMIT 1'
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('ss', $provider, $providerSub);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row !== null ? (int) $row['userID'] : null;
    }

    /**
     * Find a user ID by email address.
     *
     * @param string  $email Email address (already lowercased)
     * @param \mysqli $db    Database connection
     *
     * @return int|null User ID if found, null otherwise
     */
    private static function findUserByEmail(string $email, \mysqli $db): ?int
    {
        $stmt = $db->prepare('SELECT userID FROM tblUsers WHERE emailAddress = ? AND isActive = 1 LIMIT 1');
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row !== null ? (int) $row['userID'] : null;
    }

    /**
     * 🚫 Check whether an email address belongs to a DEACTIVATED user
     * (`isActive = 0`) — the mirror image of `findUserByEmail()`, which
     * only ever matches active users.
     *
     * Used by the OAuth callbacks (#B7b) to detect an offboarded person
     * signing back in via SSO. Offboarding (`_apps/offboarding/do.php`)
     * deactivates the user AND deletes their `tblLinkedAccounts` row, so
     * without this check `findUserByLink()`/`findUserByEmail()` both come
     * back null and the callback would fall through to `createUser()` —
     * which then throws on the `tblUsers.emailAddress` UNIQUE constraint
     * (mysqli is configured MYSQLI_REPORT_STRICT, so that's an uncaught
     * exception / white-screen, not a clean error).
     *
     * @param string  $email Email address (already lowercased)
     * @param \mysqli $db    Database connection
     *
     * @return int|null Deactivated user's ID if found, null otherwise
     */
    private static function findInactiveUserByEmail(string $email, \mysqli $db): ?int
    {
        $stmt = $db->prepare('SELECT userID FROM tblUsers WHERE emailAddress = ? AND isActive = 0 LIMIT 1');
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row !== null ? (int) $row['userID'] : null;
    }

    /**
     * 🚫 A Microsoft or Google sign-in failed: say why, and send the browser
     * to the page that will say it.
     *
     * The callbacks name the PROBLEM, never the words (#1042 round 4).
     * `SsoSignInProblem::words()` is the ONE place they are worded, and it
     * words them for the person this browser belongs to: somebody signing in
     * reads what the sign-in page has always said; a member who is ALREADY
     * signed in (sent here by the Account page or "Add a password") reads
     * that the sign-in could not be used with THEIR account and why. Round 3
     * showed them the signed-out words, which told a member with an account
     * to ask for an invitation, and read "This account has been deactivated"
     * about somebody else's account on their own Account page.
     *
     * @param string $problem  One of `SsoSignInProblem`'s constants.
     * @param string $provider 'Microsoft' or 'Google' — this file's own words.
     * @param int    $httpCode Optional HTTP status code (default 400)
     * @return never
     */
    private static function oauthError(string $problem, string $provider, int $httpCode = 400): never
    {
        self::ensureSession();
        // 🧪 A test sign-in lands back on its guide page, in the same words.
        if (SsoSetupTest::isActive() === true) {
            SsoSetupTest::fail(strtolower($provider) === 'microsoft' ? 'ms365' : 'google', $problem, SsoSignInProblem::words($problem, $provider, false));
        }
        http_response_code($httpCode);
        $signedIn = self::check() === true;
        // #1042: under the sign-in problem's OWN key. It used to be the general
        // `flash_msg`, which the sign-in page never printed, so the person was
        // told nothing; see takeSignInProblem().
        $_SESSION[self::SIGN_IN_PROBLEM_KEY] = SsoSignInProblem::words($problem, $provider, $signedIn);
        // 👤 Somebody ALREADY SIGNED IN reaches these callbacks on purpose: the
        //    Account page's "link" buttons and "Add a password" (#731) both
        //    send them to login/ms365 or login/google. The sign-in page sends
        //    a signed-in browser straight on before it reads anything, so for
        //    them it would never be said (#1042 round 3). They go back to a
        //    page that reads it instead. Their session is still their own: no
        //    callback grants anything before the step that fails.
        header('Location: ' . ($signedIn === true ? self::signedInProblemPage() : Site::url('login')));
        exit();
    }

    /** The session key a failed Microsoft or Google sign-in leaves its words under (#1042). */
    private const SIGN_IN_PROBLEM_KEY = 'sign_in_problem';

    /**
     * 🔙 Where a SIGNED-IN member whose Microsoft or Google sign-in failed is
     * sent (#1042 round 3): back to "Add a password" when that is the page that
     * sent them (it leaves its own address as the come-back, #731), else the
     * Account page. Both print `takeSignInProblem()`. The come-back is TAKEN
     * here, because the attempt it was kept for is over.
     *
     * @return string
     */
    private static function signedInProblemPage(): string
    {
        $addPassword = Site::url('account/add-password');

        return self::comeBackAfterSignIn() === $addPassword ? $addPassword : Site::url('account');
    }

    /**
     * ❌ Why the last Microsoft or Google sign-in in this browser failed, or ''
     * (#1042). Taken out of the session as it is read, so it is said once.
     * The ONE reader; only `oauthError()` writes it, always with
     * `SsoSignInProblem`'s own words, never a visitor's.
     *
     * THREE PAGES ASK IT, and each reaches only the person the words are for.
     * The sign-in page asks it for somebody NOT signed in (`oauthError()`
     * sends them there directly). The Account page and "Add a password" ask
     * it for somebody who IS (`signedInProblemPage()`), and those words were
     * written while that same person was signed in: a sign-in by anybody,
     * from a session nobody was signed in to or by somebody else, starts with
     * only the language kept (`beginSessionFor()`), and signing out empties
     * the session, so another person's words cannot be waiting there.
     *
     * @return string
     */
    public static function takeSignInProblem(): string
    {
        $words = $_SESSION[self::SIGN_IN_PROBLEM_KEY] ?? null;
        unset($_SESSION[self::SIGN_IN_PROBLEM_KEY]);

        return is_string($words) === true ? $words : '';
    }

    /**
     * 🆕 Stop a Microsoft or Google sign-in here unless it may make a new
     * account (#1042, D-185). `SsoNewAccounts::allowed()` is the ONE rule.
     *
     * D-208 (#1073): a member who is already signed in (linking) never reaches
     * this: the callbacks refuse them first, whatever the setting says.
     *
     * On a refusal: nobody is signed in (the callback has granted nothing yet
     * — `beginSessionFor()` and `$_SESSION['user_id']` come after the account
     * is found or made), nothing is created, the person reads
     * `SsoSignInProblem::NO_ACCOUNT`'s words (D-185's sentence for somebody
     * signing in; for a member already signed in, that the sign-in could not
     * be used with their account and why, never "ask to be invited"), and
     * the refusal is recorded. The record
     * names the provider and NOT the e-mail address the provider sent: an
     * activity description is fixed words (#933), and this address belongs to
     * nobody on the portal, so an erasure could never find it.
     *
     * @param string $providerWords 'Microsoft' or 'Google' — this file's own words, never a visitor's.
     *
     * @return void
     */
    private static function refuseNewAccountUnlessAllowed(string $providerWords): void
    {
        if (SsoNewAccounts::allowed() === true) {
            return;
        }
        Logger::activity(
            SsoNewAccounts::REFUSAL_EVENT,
            'A ' . $providerWords . ' sign-in matched no account, and new accounts by Microsoft or Google sign-in '
                . 'are switched off here, so none was made'
        );
        self::oauthError(SsoSignInProblem::NO_ACCOUNT, $providerWords, 403);
    }

    /**
     * Create a new user record.
     *
     * @param string  $name   Full name
     * @param string  $email  Email address
     * @param string  $avatar Avatar URL
     * @param \mysqli $db     Database connection
     *
     * @return int The new user's ID
     *
     * @throws RuntimeException If the insert fails
     */
    private static function createUser(string $name, string $email, string $avatar, \mysqli $db): int
    {
        // 🔄 Wrap multi-table insert in a transaction for atomicity
        App::beginTransaction();

        try {
            $stmt = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, avatarPath, isActive) VALUES (?, ?, ?, 1)');
            if ($stmt === false) {
                throw new RuntimeException('DB prepare failed: ' . $db->error);
            }
            $stmt->bind_param('sss', $name, $email, $avatar);
            $stmt->execute();
            $newId = $stmt->insert_id;
            $stmt->close();

            if ($newId <= 0) {
                throw new RuntimeException('User insert returned invalid ID.');
            }

            // 🌐 Assign new user to the current site
            $siteId = Site::id();
            $siteStmt = $db->prepare(
                'INSERT IGNORE INTO tblUserSites (userID, siteID, isSiteAdmin, isSiteRootAdmin) '
                . 'VALUES (?, ?, 0, 0)'
            );
            if ($siteStmt === false) {
                throw new RuntimeException('DB prepare failed for tblUserSites: ' . $db->error);
            }
            $siteStmt->bind_param('ii', $newId, $siteId);
            $siteStmt->execute();
            $siteStmt->close();

            App::commit();

            return $newId;
        } catch (\Throwable $ex) {
            App::rollback();
            throw $ex;
        }
    }

    /**
     * 🌐 Public wrapper for setSessionSiteId — for use outside Auth class
     * (e.g. WebAuthn login handler in separate file).
     *
     * @param int    $userId User ID
     * @param \mysqli $db    Database connection
     *
     * @return void
     */
    public static function initSessionSite(int $userId, \mysqli $db): void
    {
        self::setSessionSiteId($userId, $db);
    }

    /**
     * 🌐 Record, at sign-in, which organisation the person is in. Every way
     * of signing in ends here: a password, the second step, Microsoft,
     * Google, and a passkey (through initSessionSite() above).
     *
     * SESSION MODE (#502). The saved number is what Site::detectFromSession()
     * reads on the next request, so this is where the choice at sign-in is
     * made:
     *   - one organisation: that one is saved, and the person never sees
     *     the chooser;
     *   - two or more: NOTHING is saved, so the next request finds no
     *     choice and SiteGate sends the person to /site/choose. An
     *     organisation left in the session by whoever used this browser
     *     before is removed, for the same reason;
     *   - none: nothing is saved, and SiteGate refuses every page.
     * It used to save "the organisation this address opens, if they belong
     * to it, else their first by number". In session mode the address opens
     * the default organisation for everybody, so a person in several
     * organisations was put in organisation 1 or their lowest-numbered one
     * without being asked.
     *
     * THE OTHER TWO WAYS, AND ONE ORGANISATION ONLY: unchanged. Nothing
     * reads the saved number there; the address decides.
     *
     * If the list of organisations cannot be read, nothing is saved. In
     * session mode that leaves the person with no organisation chosen,
     * which is the safe side: the next request asks again.
     *
     * @param int     $userId User ID
     * @param \mysqli $db     Database connection
     *
     * @return void
     */
    private static function setSessionSiteId(int $userId, \mysqli $db): void
    {
        if (Site::isMultisiteEnabled() === true && Site::detectionMode() === Site::MODE_SESSION) {
            unset($_SESSION['active_site_id']);
            try {
                $own = Site::organisationsFor($userId, $db);
            } catch (\Throwable $e) {
                error_log('[WebMS-Intra] Auth: could not read the organisations of account ' . $userId
                    . ' at sign-in; none was chosen: ' . $e->getMessage());

                return;
            }
            if (count($own) === 1) {
                $_SESSION['active_site_id'] = $own[0]['siteID'];
            }

            return;
        }

        $currentSiteId = Site::id();

        // 🔍 Check if the user belongs to the current (pre-detected) site
        if (Site::userBelongsTo($userId, $currentSiteId, $db) === true) {
            $_SESSION['active_site_id'] = $currentSiteId;
            return;
        }

        // 🔄 Fall back to the user's first assigned site
        $defaultSite = Site::resolveDefaultSiteForUser($userId, $db);
        $_SESSION['active_site_id'] = $defaultSite;
    }
}
