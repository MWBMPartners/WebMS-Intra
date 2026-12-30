<?php
// Path: _core/App.php
/**
 * -----------------------------------------------------------------------------
 * Application Registry 🏛️
 * -----------------------------------------------------------------------------
 * Lightweight service registry providing static access to core resources:
 * database connection, settings, current user, version info, and environment.
 *
 * This class allows new code to avoid the `global $mysqli, $SETTINGS` pattern
 * while remaining backward-compatible with existing code that uses globals.
 *
 * Usage:
 *   App::db()                     → mysqli instance
 *   App::settings('site.name')    → resolved setting value via dot-notation
 *   App::user()                   → current authenticated user array or null
 *   App::isDebug()                → true if debug mode active AND user is admin
 *   App::version()                → portal version string (e.g. "0.1.0")
 *   App::env()                    → release channel (prod|beta|alpha|dev)
 *   App::siteId()                 → active site ID (delegates to Site::id())
 *   App::isAdmin()                → 4-tier admin check (umbrella/site root/site/legacy)
 *   App::isSiteAdmin()            → site-level admin check for current site
 *   App::isSiteRootAdmin()        → site root admin check for current site
 *   App::isUmbrellaAdmin()        → umbrella (global root) admin check
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

use mysqli;

class App
{
    /** @var mysqli|null Cached database connection */
    private static ?mysqli $db = null;

    /** @var array Cached settings array (multidimensional) */
    private static array $settings = [];

    /** @var array|null Cached current user data (lazy-loaded from DB) */
    private static ?array $currentUser = null;

    /** @var bool Whether the user data has been loaded (to distinguish null = "not loaded" vs "not logged in") */
    private static bool $userLoaded = false;

    /** @var string Portal version number — lazy-loaded from _core/version.php (single source of truth) */
    private static string $version = '';

    /**
     * Initialise the App registry. Called from bootstrap.php after DB and settings are ready.
     *
     * @param mysqli $db       Active database connection
     * @param array  $settings Multidimensional settings array (from tblSettings dot-notation)
     *
     * @return void
     */
    public static function init(mysqli $db, array $settings): void
    {
        self::$db       = $db;
        self::$settings = $settings;

        // 📌 The version always comes from _core/version.php. That file is the
        //    single source of truth, shared with the installer, which cannot
        //    load this framework at all and so could never read a database
        //    setting.
        //
        //    This used to prefer a `portal.version` setting whenever one had a
        //    value, which quietly defeated the point. Because of a separate
        //    fault in how portal-wide settings were stored (see migration 187),
        //    the copy that won on a fresh install was the one seeded by
        //    migration 003 — '0.1.0'. So the portal reported itself as version
        //    0.1.0 no matter what version.php said. Migration 187 removes the
        //    setting; this makes sure it can never take precedence again.
        self::$version = self::loadVersionFile();
    }

    /**
     * Read the authoritative portal version from _core/version.php.
     * Used both by init() and as a lazy fallback in version() if init()
     * hasn't been called yet.
     *
     * @return string
     */
    private static function loadVersionFile(): string
    {
        return (string) (require __DIR__ . DIRECTORY_SEPARATOR . 'version.php');
    }

    /**
     * Get the database connection.
     * Falls back to the global $mysqli if init() hasn't been called yet.
     *
     * @return mysqli
     */
    public static function db(): mysqli
    {
        if (self::$db !== null) {
            return self::$db;
        }

        // 🔄 Fallback to global for backward compatibility
        global $mysqli;
        if ($mysqli instanceof mysqli) {
            self::$db = $mysqli;
            return self::$db;
        }

        throw new \RuntimeException('Database connection not available. Ensure bootstrap.php has been loaded.');
    }

    /**
     * Retrieve a setting value using dot-notation.
     *
     * Examples:
     *   App::settings('site.name')          → "Cambridge Mill Road..."
     *   App::settings('auth.ms365.tenantID') → "abc-123-..."
     *   App::settings()                      → entire settings array
     *
     * @param string $dotKey Dot-separated key, or empty string for all settings
     *
     * @return mixed Setting value, or null if the key does not exist
     */
    public static function settings(string $dotKey = ''): mixed
    {
        // 📋 Return the entire settings array if no key specified
        if ($dotKey === '') {
            return self::$settings;
        }

        // 🔍 Walk the dot-notation path through the multidimensional array
        $parts = explode('.', $dotKey);
        $node  = self::$settings;

        foreach ($parts as $part) {
            if (is_array($node) === false || array_key_exists($part, $node) === false) {
                return null;
            }
            $node = $node[$part];
        }

        return $node;
    }

    /**
     * Resolve a SINGLE setting's effective value for a SPECIFIC site, at call
     * time, directly from tblSettings — NOT from the bootstrap $SETTINGS
     * snapshot (which is frozen for the host-detected site).
     *
     * This exists for the API bearer path (#323 Phase 2): a bearer request is
     * pinned to the key's own site (Site::forceContext), which may differ from
     * the host-detected site the bootstrap snapshot was built for. Reading a
     * per-site override (e.g. api.events.create.enabled scoped to siteID=A, or
     * api.rateLimit.perKey.maxRequests) against the frozen snapshot would read
     * the WRONG tenant. A site-specific row wins over the global (siteID IS
     * NULL) default; returns null when neither exists.
     *
     * @param string $settingKey Flat setting key (e.g. 'api.events.create.enabled').
     * @param int    $siteId     The authoritative site to resolve against.
     *
     * @return string|null The effective value, or null if unset.
     */
    public static function settingForSite(string $settingKey, int $siteId): ?string
    {
        $db = self::db();
        // Prefer the site-specific override; fall back to the global default.
        // `siteID IS NULL` sorts to 1 (true) for the global row and 0 for the
        // site-specific row, so ASC returns the site-specific row first.
        $stmt = $db->prepare(
            'SELECT settingValue FROM tblSettings '
            . 'WHERE settingKey = ? AND (siteID = ? OR siteID IS NULL) '
            . 'ORDER BY (siteID IS NULL) ASC LIMIT 1'
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('si', $settingKey, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row !== null ? (string) $row['settingValue'] : null;
    }

    /**
     * Get the current authenticated user's data.
     * Lazy-loads from the database using the session user_id.
     * Returns null if no user is logged in.
     *
     * @return array|null User row from tblUsers, or null
     */
    public static function user(): ?array
    {
        // 🔄 Return cached user if already loaded
        if (self::$userLoaded === true) {
            return self::$currentUser;
        }

        self::$userLoaded = true;

        // 🔍 Check if a user is logged in via session
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        if (isset($_SESSION['user_id']) === false) {
            return null;
        }

        $userId = (int) $_SESSION['user_id'];
        $db     = self::db();

        // 📝 Fetch full user record from the database, including site-level role flags
        $siteId = Site::id();
        $stmt = $db->prepare(
            'SELECT U.userID, U.fullName, U.emailAddress, U.phoneNumber, U.avatarPath, U.displayPhoto, '
            . 'U.isActive, U.isAdmin, U.isRootAdmin, U.createdAt, '
            . 'COALESCE(US.isSiteAdmin, 0) AS isSiteAdmin, '
            . 'COALESCE(US.isSiteRootAdmin, 0) AS isSiteRootAdmin '
            . 'FROM tblUsers U '
            . 'LEFT JOIN tblUserSites US ON US.userID = U.userID AND US.siteID = ? AND US.isActive = 1 '
            . 'WHERE U.userID = ? LIMIT 1'
        );
        if ($stmt === false) {
            return null;
        }

        $stmt->bind_param('ii', $siteId, $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $user   = $result->fetch_assoc();
        $stmt->close();

        if ($user === null || $user === false) {
            return null;
        }

        self::$currentUser = $user;
        return self::$currentUser;
    }

    /**
     * Check if debug mode is active.
     * Debug mode requires ALL THREE of:
     *   1. The URL parameter ?debug=true
     *   2. PORTAL_ENV is not 'prod' (production env unconditionally refuses)
     *   3. The current user is an Admin or Root Admin
     *
     * @return bool True if debug mode is active
     */
    public static function isDebug(): bool
    {
        // 🔍 Check URL parameter first (quick exit if not present)
        if (isset($_GET['debug']) === false || $_GET['debug'] !== 'true') {
            return false;
        }

        // 🛡️ Unconditionally disabled in production, regardless of role.
        //    A MISSING constant counts as production. WHAT WAS WRONG: this
        //    refused only when the constant existed and said 'prod', so
        //    code that ran before start-up had decided the channel was
        //    treated as a pre-release copy. Since 12 October 2026 the portal
        //    assumes it is live when nothing says otherwise
        //    (_core/Channel.php), and this leans the same way.
        if (defined('PORTAL_ENV') === false || PORTAL_ENV === 'prod') {
            return false;
        }

        // 🛡️ Require admin privileges for debug access
        $user = self::user();
        if ($user === null) {
            return false;
        }

        // 🔢 Was `$user['isAdmin'] === '1' || $user['isRootAdmin'] === '1'`.
        //    Both flags arrive as the whole number 1, never the text '1', so
        //    this was false for every administrator and debug mode could never
        //    switch on. See flagIsOn() below for the full explanation.
        return (self::flagIsOn($user, 'isAdmin') === true
            || self::flagIsOn($user, 'isRootAdmin') === true);
    }

    /**
     * 🔢 Is a yes/no flag on the current user's record switched on?
     *
     * -------------------------------------------------------------------------
     * WHAT WAS WRONG BEFORE
     * -------------------------------------------------------------------------
     * The flags on the user record — isAdmin, isRootAdmin, and the two site
     * flags isSiteAdmin and isSiteRootAdmin — are TINYINT columns holding 0 or
     * 1. The checks in this class compared them with the TEXT '1', written
     * `$user['isRootAdmin'] === '1'`.
     *
     * That only works if the database hands the value back as text. It does
     * not. App::user() reads the row through a prepared statement, and with
     * mysqlnd (the database driver PHP ships with) a prepared statement hands
     * whole-number columns back as PHP whole numbers: 1, not '1'. In PHP,
     * `1 === '1'` is false, because `===` compares the type as well as the
     * value. Checked on 13 September 2026 against MySQL 8.0.36 with PHP 8.5.10
     * and mysqlnd: the flags arrived as int(1).
     *
     * The effect was that App::isRootAdmin() said "no" for every real global
     * administrator, App::hasRole() never gave a global administrator every
     * role, App::isDebug() was never true, and App::isAdmin() said "no" to a
     * global or legacy administrator who had no site-administrator flag — so
     * they were refused at /settings. The settings pages reserve portal-wide
     * changes for App::isRootAdmin(), so nobody could change one.
     *
     * The two SITE flags were not affected, because those checks happened to
     * convert the value to text first: `(string) (...) === '1'`.
     *
     * -------------------------------------------------------------------------
     * WHAT IT DOES NOW, AND WHY THIS EXACT FORM
     * -------------------------------------------------------------------------
     * It accepts exactly two things as "on": the whole number 1 and the text
     * '1'. So it gives the right answer from a prepared statement (whole
     * numbers) and from query() (text), and keeps working if the connection's
     * MYSQLI_OPT_INT_AND_FLOAT_NATIVE option is ever changed, which is the
     * setting that decides this for query().
     *
     * A cast such as `(int) $value === 1` was considered and not used. It
     * would also count true, '01', ' 1' and 1.5 as "on". None of those can come
     * out of a TINYINT column, but the brief for this change was to alter HOW
     * the flag is recognised and not WHO counts as what, and the two-value test
     * cannot widen by accident. A missing key or NULL is "off", as it was.
     *
     * WHAT THIS CANNOT DO: it only reads the row App::user() loaded, which is
     * cached for the request. A flag changed in the database part way through
     * a request is not seen until App::resetUser() is called.
     *
     * @param array<string, mixed> $user The row from App::user().
     * @param string               $flag Column name, e.g. 'isRootAdmin'.
     *
     * @return bool True only when the flag holds 1 (as a number or as text).
     */
    private static function flagIsOn(array $user, string $flag): bool
    {
        $value = $user[$flag] ?? null;
        return ($value === 1 || $value === '1');
    }

    /**
     * Get the portal version string.
     *
     * @return string Version number (e.g. "0.1.0")
     */
    public static function version(): string
    {
        // 🛟 Lazy-load if version() is called before init() (e.g. from a
        // bootstrap-only script). Keeps the API safe regardless of caller order.
        if (self::$version === '') {
            self::$version = self::loadVersionFile();
        }
        return self::$version;
    }

    /**
     * Get the release channel: 'prod' (live), 'beta', 'alpha' or 'dev'.
     *
     * When start-up has not decided it yet the answer is 'prod'. It used to
     * be 'dev', which labelled reports sent to the outside error-monitoring
     * service as coming from a test copy, and leaned the opposite way from
     * the portal's own last resort (assume live: see _core/Channel.php).
     *
     * @return string The channel, as PORTAL_ENV holds it
     */
    public static function env(): string
    {
        if (defined('PORTAL_ENV') === true) {
            return PORTAL_ENV;
        }
        return 'prod';
    }

    /**
     * Return the per-request CSP nonce.
     *
     * Generated lazily on first call and memoised for the request lifetime.
     * Inline <script> tags in shared templates ship with `nonce="<?= …
     * App::cspNonce() ?>"` so modern browsers strictly enforce the nonce
     * against `script-src 'nonce-NNN'` in the CSP header.
     *
     * Per CSP3, the presence of a `'nonce-…'` source overrides
     * `'unsafe-inline'` for <script>/<style> tags in supporting browsers;
     * older browsers that don't understand nonces still fall back to the
     * existing `'unsafe-inline'` permission, so this is purely additive —
     * no breakage on legacy clients, real XSS-injection mitigation on
     * modern ones.
     *
     * @link https://www.w3.org/TR/CSP3/#match-element-to-source-list
     */
    public static function cspNonce(): string
    {
        static $nonce = null;
        if ($nonce === null) {
            $nonce = bin2hex(random_bytes(16));
        }
        return $nonce;
    }

    /**
     * Check if the current user has a specific role, IN THE ORGANISATION
     * THAT IS OPEN RIGHT NOW (#516).
     *
     * WHAT WAS WRONG BEFORE #516: `tblRoles` used to be one portal-wide
     * list, so this method asked "does this person hold this role
     * anywhere" — a treasurer of Organisation A was answered yes for
     * Organisation B too, because the query never looked at an
     * organisation at all (proven during the #516 build: 200 in BOTH
     * organisations with a single hand-inserted row). Roles now belong to
     * one organisation each, and `Roles::has()` answers strictly for
     * `Site::id()` — the organisation open right now — which is the
     * correct scope for every call site of this method.
     *
     * ⚠️ HOW MANY CALL SITES: RUN `php tools/role-gate-count.php`, and do
     *    not put the answer back here. This sentence read "every one of the
     *    66 call sites, across 61 files" until 3 November 2026, when #727
     *    converted 49 of them to capability gates and left the figure four
     *    times too large — in the docblock of the very method whose call
     *    sites it had removed. The two figures were never right anyway:
     *    65 across 62 was the honest tokeniser count on commit `b12ff44`,
     *    and the `grep` somebody had used instead counted comments too.
     *    A count that changes every time a gate is converted does not
     *    belong in a comment; the command does.
     *
     * 🚪 A LITERAL KEY HERE IS A CANDIDATE FOR A CAPABILITY (#727).
     *    `Portal\Core\Capabilities` is where a door a customer can re-point
     *    is declared, and `App::can()` is how one is asked. Converting the
     *    rest is #739. This method stays for the gates that cannot be
     *    converted — above all the two that work their key out from a row a
     *    customer filled in (`ReportRegistry::userPassesGates()` and the
     *    guided-tour list in `web/_apps/tours/api/active.php`).
     *
     * The role KEY is compared case-insensitively at the database
     * (`Roles::has()` normalises it before the query), so a hand-typed key
     * such as 'Approver' still matches the stored 'approver' row.
     *
     * @param string $roleKey The role key to check (e.g. "treasurer") — always the fixed KEY, never the label a person sees.
     *
     * @return bool True if the user holds the specified role in the open organisation.
     */
    public static function hasRole(string $roleKey): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }

        // 🔑 Root admin has all roles implicitly, everywhere — unchanged by
        //    #516 (a global administrator is still given every role in
        //    every organisation without a row for any of them).
        //    🔢 Was `$user['isRootAdmin'] === '1'`. The flag arrives as the
        //    whole number 1, so this shortcut never fired and a global
        //    administrator only had the roles written against their own name.
        //    See flagIsOn() for the full explanation.
        if (self::flagIsOn($user, 'isRootAdmin') === true) {
            return true;
        }

        return Roles::has(self::db(), (int) $user['userID'], Site::id(), $roleKey);
    }

    /**
     * 🚪 May the signed-in person do this, in the organisation that is open
     * right now? (#727)
     *
     * The page-side door to `Portal\Core\Capabilities`, which is the ONE
     * place a capability's roles are decided. A capability is a thing a
     * person recognises ("decide the free text an erasure cannot") rather
     * than a role key, and an organisation may point it at roles of its own
     * on the roles page without anybody editing PHP.
     *
     * ⚠️ THIS IS NOT `hasRole()` WITH A DIFFERENT NAME, and the difference is
     *    the reason the class exists. `hasRole()` above answers TRUE for any
     *    global administrator who holds no role row at all — deliberate since
     *    #516. That is wrong for a capability which is a boundary between two
     *    PARTIES rather than between two jobs: an installation's
     *    administrator and an organisation's may be different people (the
     *    standing rule of 29 October 2026), and #724's erasure review must
     *    not fall open for a hosting provider's administrator.
     *
     *    So the shortcut is NOT applied here. It is passed to
     *    `Capabilities::allows()` as a fact about the account, and that
     *    method honours it only when the capability's own declaration says
     *    `globalAdminFallsOpen`. Never add a `return true` for a global
     *    administrator to this method: it would undo every such declaration
     *    in one line.
     *
     * @param string $capability A key from `Capabilities::CAPABILITIES`.
     *
     * @return bool
     *
     * @throws \InvalidArgumentException When the capability is not one this portal offers — a
     *                                  mistyped key is a fault where it is written, never a door
     *                                  quietly shut for everybody.
     */
    public static function can(string $capability): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }

        return Capabilities::allows(
            self::db(),
            (int) $user['userID'],
            Site::id(),
            $capability,
            self::flagIsOn($user, 'isRootAdmin')
        );
    }

    /**
     * 🌐 Get the active site ID. Delegates to Site::id().
     *
     * @return int Active site ID (defaults to 1)
     */
    public static function siteId(): int
    {
        return Site::id();
    }

    /**
     * Check if the current user is at least an Admin (4-tier hierarchy).
     * Returns true if user is ANY of:
     *   - Umbrella Admin (tblUsers.isRootAdmin=1)
     *   - Site Root Admin (tblUserSites.isSiteRootAdmin=1 for current site)
     *   - Site Admin (tblUserSites.isSiteAdmin=1 for current site)
     *   - Legacy Admin (tblUsers.isAdmin=1)
     *
     * @return bool True if the user has admin-level access
     */
    public static function isAdmin(): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }
        // 🔢 isAdmin and isRootAdmin were compared with `=== '1'`. They arrive
        //    as the whole number 1, so a global or legacy administrator with no
        //    site-administrator flag was refused (403 at /settings). The two
        //    site flags used `(string) (...) === '1'`, which did work; they now
        //    go through the same test so all four read the same way.
        //    See flagIsOn() for the full explanation.
        return (self::flagIsOn($user, 'isAdmin') === true
            || self::flagIsOn($user, 'isRootAdmin') === true
            || self::flagIsOn($user, 'isSiteAdmin') === true
            || self::flagIsOn($user, 'isSiteRootAdmin') === true);
    }

    /**
     * Check if the current user is a Root/Global (Umbrella) Admin.
     *
     * @return bool True if the user is Root Admin
     */
    public static function isRootAdmin(): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }
        // 🔢 Was `$user['isRootAdmin'] === '1'`, which was false for every
        //    real global administrator because the flag arrives as the whole
        //    number 1. See flagIsOn() for the full explanation.
        return self::flagIsOn($user, 'isRootAdmin');
    }

    /**
     * 🌐 Check if the current user is an Umbrella Admin (alias for isRootAdmin).
     *
     * @return bool True if the user is a global root admin
     */
    public static function isUmbrellaAdmin(): bool
    {
        return self::isRootAdmin();
    }

    /**
     * 🌐 Check if the current user is a Site Admin for the current site.
     * Includes Site Root Admins (who are also site admins by implication).
     *
     * @return bool True if the user has site admin access
     */
    public static function isSiteAdmin(): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }

        // 🛡️ Umbrella admins are implicitly site admins everywhere
        //    🔢 Was `$user['isRootAdmin'] === '1'`, which never matched because
        //    the flag arrives as the whole number 1: a global administrator
        //    only counted here if they also held a site flag.
        if (self::flagIsOn($user, 'isRootAdmin') === true) {
            return true;
        }

        // 🔢 Was `(string) (...) === '1'`. That one did work; it goes through
        //    the same test now so every flag in this class reads the same way.
        //    See flagIsOn() for the full explanation.
        return (self::flagIsOn($user, 'isSiteAdmin') === true
            || self::flagIsOn($user, 'isSiteRootAdmin') === true);
    }

    /**
     * 🌐 Check if the current user is a Site Root Admin for the current site.
     *
     * @return bool True if the user has site root admin access
     */
    public static function isSiteRootAdmin(): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }

        // 🛡️ Umbrella admins are implicitly site root admins everywhere
        //    🔢 Was `$user['isRootAdmin'] === '1'`, which never matched because
        //    the flag arrives as the whole number 1: a global administrator
        //    only counted here if they also held the site root flag.
        if (self::flagIsOn($user, 'isRootAdmin') === true) {
            return true;
        }

        // 🔢 Was `(string) (...) === '1'`. That one did work; it goes through
        //    the same test now so every flag in this class reads the same way.
        //    See flagIsOn() for the full explanation.
        return self::flagIsOn($user, 'isSiteRootAdmin');
    }

    // =========================================================================
    // 🔄 Transaction Helpers
    // =========================================================================

    /**
     * Begin a database transaction.
     * Wraps mysqli::begin_transaction() with error logging on failure.
     *
     * @return bool True on success, false on failure
     */
    public static function beginTransaction(): bool
    {
        $result = self::db()->begin_transaction();
        if ($result === false) {
            error_log('[App::beginTransaction] Failed to begin transaction: ' . self::db()->error);
        }
        return $result;
    }

    /**
     * Commit the current database transaction.
     * Wraps mysqli::commit() with error logging on failure.
     *
     * @return bool True on success, false on failure
     */
    public static function commit(): bool
    {
        $result = self::db()->commit();
        if ($result === false) {
            error_log('[App::commit] Failed to commit transaction: ' . self::db()->error);
        }
        return $result;
    }

    /**
     * Roll back the current database transaction.
     * Wraps mysqli::rollback() with error logging on failure.
     *
     * @return bool True on success, false on failure
     */
    public static function rollback(): bool
    {
        $result = self::db()->rollback();
        if ($result === false) {
            error_log('[App::rollback] Failed to rollback transaction: ' . self::db()->error);
        }
        return $result;
    }

    /**
     * Reset the cached user data (useful after role changes or for testing).
     *
     * @return void
     */
    public static function resetUser(): void
    {
        self::$currentUser = null;
        self::$userLoaded  = false;
    }
}
