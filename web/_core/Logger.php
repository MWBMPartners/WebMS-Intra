<?php
// Path: _core/Logger.php
/**
 * -----------------------------------------------------------------------------
 * Portal Core Logger 📓
 * -----------------------------------------------------------------------------
 * Centralised activity and error logger writing to tblActivityLogs,
 * tblAuditTrail and tblErrors.
 * -----------------------------------------------------------------------------
 *  • Logger::activity(...)             – audit trail for every action.
 *  • Logger::audit(...)                – before/after record of a data change.
 *  • Logger::phpError(...)             – registered as set_error_handler.
 *  • Logger::exception(...)            – registered as set_exception_handler.
 *  • Logger::errorPlatform(...)        – manual logging for external libs / systems.
 *  • Logger::errorPlatformForSite(...) – the same, for a named organisation.
 *  • Logger::errorNamingNobody(...)    – the same, keeping nothing of the
 *                                        sender, for a form that promises
 *                                        anonymity (#1044).
 * -----------------------------------------------------------------------------
 * 🛟 None of these ever throws, loops, or needs a working database. When the
 *    database cannot take the row, the essentials go to PHP's own error log
 *    instead, once. The reasons are in the section "The rule every method
 *    here follows" below.
 * -----------------------------------------------------------------------------
 * @package    Portal\Core
 * @author     Cambridge SDA
 * @license   All Rights Reserved
 * @version   1.0.1
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

use mysqli;
use Throwable;

class Logger
{
    /* ---------------------------------------------------------------------- */
    /* The rule every method here follows: never throw, never loop            */
    /* ---------------------------------------------------------------------- */
    /*
     * The logger is what runs while things are going wrong. The PHP error
     * handler calls it, the exception handler calls it, and dozens of pages
     * call it straight after a database failure. So whatever it does must not
     * itself become a new failure.
     *
     * WHAT WAS WRONG BEFORE (found by Codex while reviewing the change that
     * made the logger ask RateLimiter for the visitor's address)
     *
     *   1. No connection meant a crash. db() promised to hand back a database
     *      connection and simply returned the global $mysqli. When that was
     *      empty — a script that runs before bootstrap has connected, or a
     *      tool that never connects — PHP threw a TypeError inside the logger,
     *      so the original problem was never recorded and a new one replaced
     *      it.
     *
     *   2. A failing database meant a crash. bootstrap.php switches MySQLi to
     *      "strict" reporting, where every database failure throws an
     *      exception instead of quietly returning false. The prepare() and
     *      execute() calls here were not inside any catch, so a closed
     *      connection, a lost connection or a rejected row threw straight out
     *      of the logger. From inside the error handler, that exception
     *      replaced the error being recorded. From an ordinary page, it turned
     *      a harmless log line into a "500" error page for the visitor.
     *
     *   3. A failing alert e-mail could go round in a circle. Recording an
     *      error can send an alert e-mail. The Mailer records its own failures
     *      by calling back into this logger, which could send another alert,
     *      which could fail the same way, and so on. The only brake was a
     *      "cooldown" marker file; when that file could not be written, there
     *      was no brake at all.
     *
     * WHAT HAPPENS NOW
     *
     *   • Every database write goes through insertRow(), which catches every
     *     failure and says what went wrong instead of throwing.
     *   • If the row could not be written, ONE line goes to PHP's own error log
     *     (writeFallback()). Since #990 (15 November 2026) it carries the KIND
     *     of record and its NUMBERS only — the type, the organisation, the
     *     account — plus, for an error, the error's one-line title and where
     *     it happened, with any e-mail address taken out (D-174). It never
     *     carries an activity record's words, the visitor's network address,
     *     the page address, request headers, the session identifier or the
     *     session contents. PHP's log is kept by the hosting company, for as
     *     long as it likes, where no erasure and no clear-out can reach it, so
     *     it gets the least. (It used to carry the words and the network
     *     address too; an activity record's words can hold a typed sign-in
     *     name, and the address is personal data, D-178.)
     *   • An error's own words — its title, its detail and its code — have any
     *     e-mail address replaced with "[address]" before they go ANYWHERE:
     *     the Errors page's row, the alert e-mail, the outside error monitor
     *     and the fallback line (D-174, #1007, #990). A mail server's refusal
     *     often quotes the address it refused, and an error row names no
     *     person, so no erasure could ever find it. See withoutAddresses().
     *   • While an error is being recorded, alerted or forwarded, any further
     *     error raised by that work goes to PHP's log only — at most one line —
     *     and never to the database, alerts or the error monitor. See
     *     writeErrorRow().
     *
     * WHAT THIS CANNOT DO
     *
     *   • It cannot make the database take the row. If the database is down,
     *     the record lives only in PHP's error log, and the admin error-log
     *     screen will not show it.
     *   • PHP's own log can be switched off, or pointed at a place nobody
     *     reads, in the server's settings. Then a record that could not reach
     *     the database is lost. The logger has nowhere safer left to put it.
     *   • A fatal PHP error that stops the script (running out of memory, for
     *     example) cannot be caught by anything here.
     */

    /**
     * 🕶️ True once the request has PROMISED the person sending it anonymity
     * (#1044 round 2): see promiseAnonymity(). From then on every error this
     * class records for the request - errorPlatform(), errorPlatformForSite(),
     * the PHP error handler and the exception handler - keeps nothing of the
     * sender, and every activity() record names nobody.
     */
    private static bool $promisesAnonymity = false;

    /**
     * 🕶️ Say, ONCE, at the top of a page, that this request promises the
     * person sending it anonymity (#1044 round 2). Today one page:
     * `prayer-requests/anonymous-save.php`.
     *
     * WHY A MARK ON THE REQUEST AND NOT A CHOICE AT EACH CALL. On that page the
     * Errors-page lines are written by the page itself (a statement that
     * would not prepare or run), by PrayerChain (reached through
     * maybeAutoAssign() after the request is saved), by Mailer (an e-mail to
     * the assigned partner that failed), and by PHP itself (any warning or
     * exception). Choosing at each call site would mean every one of those
     * classes knowing whether its caller promised anonymity, and the next one
     * added would not; a mark on the request covers them all, including the
     * ones nobody has written yet.
     *
     * What it does: errorPlatform() and errorPlatformForSite() write as
     * errorNamingNobody() does (no account, network address, browser or
     * headers), which also covers phpError() and exception(); activity()
     * writes as activityNamingNobody() does. audit() is NOT changed (nothing
     * on that page writes one; a change history names who changed a record
     * and is kept for ever, D-116).
     *
     * It cannot be undone within the request, on purpose: a promise kept for
     * half a request is not kept. `check_activity_naming_nobody.py` names the
     * one page that calls it, and requires it before that page's first
     * record.
     */
    public static function promiseAnonymity(): void
    {
        self::$promisesAnonymity = true;
    }

    /** Reference to the global MySQLi connection. */
    private static ?mysqli $db = null;

    /**
     * 🔁 Write to THIS connection for the rest of the request (#649).
     *
     * For the one moment a request's own connection can no longer be trusted:
     * an expense claim whose commit could not be confirmed, where the receipt
     * files it kept must be recorded for the administrator. Without this the
     * rows would go through the failed connection and, at best, reach PHP's
     * own error log instead. The caller opens the new connection with
     * `DbServer::connectAgain()`; nothing else changes about how a row is
     * written, and a row that still cannot be written falls back exactly as
     * before.
     *
     * @param mysqli $db An open connection.
     */
    public static function useConnection(mysqli $db): void
    {
        self::$db = $db;
    }

    /**
     * 🔁 True while writeErrorRow() is busy with one error: writing its row,
     * sending its alert e-mail, or forwarding it to the error monitor.
     */
    private static bool $recordingError = false;

    /**
     * 🔁 True once a problem raised DURING the current error record has been
     * written to PHP's own log, so that only the first such problem is.
     */
    private static bool $nestedProblemNoted = false;

    /**
     * Get the connection bootstrap opened, or null when there is none.
     *
     * This used to promise a connection and hand back the global $mysqli
     * whatever it held. When that was empty, PHP threw a TypeError right here,
     * inside the logger. Answering null lets insertRow() say "no database
     * connection" and fall back to PHP's own log instead.
     *
     * A connection that exists but has been closed is still handed back; the
     * first thing done with it throws, and insertRow() catches that.
     */
    private static function db(): ?mysqli
    {
        if (self::$db === null) {
            global $mysqli; // Established in bootstrap.php
            if (($mysqli instanceof mysqli) === true) {
                self::$db = $mysqli;
            }
        }
        return self::$db;
    }

    /* ---------------------------------------------------------------------- */
    /* Activity Logging                                                       */
    /* ---------------------------------------------------------------------- */

    /* ---------------------------------------------------------------------- */
    /* What a record may keep about the browser session (#622)                */
    /* ---------------------------------------------------------------------- */
    /*
     * WHAT WAS WRONG
     *   Every activity record used to store two things about the session.
     *
     *   1. The session's own identifier, exactly as it is. That value IS the
     *      sign-in cookie. Anybody who could read the table, a backup file or
     *      a snapshot taken before an upgrade could be that person for as
     *      long as the session lived, an administrator included. The same
     *      method was already blanking the cookie out of the request headers
     *      it stored, and then stored the same secret in the next column.
     *   2. A copy of EVERYTHING in the session, with three named values left
     *      out. "Everything except a list" means whatever a page puts in the
     *      session tomorrow is copied too. That is how every set of two-step
     *      backup codes, and the authenticator key of anybody whose set-up
     *      page was open, came to be in the log in readable text.
     *
     * WHAT IS STORED NOW
     *   1. A FINGERPRINT of the identifier (fingerprintOf()). It cannot be
     *      turned back into the identifier and is no use as a cookie. Every
     *      record of one session still carries the same fingerprint, which
     *      the monthly sign-ins report needs: it joins a password sign-in to
     *      its code page by this column (_apps/admin/reports/data.php).
     *   2. A SHORT LIST OF NAMED FACTS (sessionFacts()): numbers and
     *      true/false only. It is a list of what goes IN, so a new value in
     *      the session is left out unless somebody adds it there on purpose.
     *
     * Migration 220 turns the identifiers already stored into the same
     * fingerprints and blanks the old copies.
     */

    /** What every stored fingerprint starts with: how one is told from an identifier. */
    public const FINGERPRINT_MARK = 'sha256:';

    /** The first value of every copy of a session written since #622. Migration 220 keeps a copy that starts with it and blanks any other. */
    public const SESSION_FACTS_FORMAT = 'facts-1';

    /**
     * 🔏 The ONE place a session identifier becomes something that may be
     * stored: "sha256:" and then the SHA-256 of the identifier, in hexadecimal.
     *
     * WHY IT STARTS WITH A MARK. A colon can never be in a real identifier:
     * Auth::prepareSessionStart() drops any cookie that is not letters,
     * digits, comma or hyphen. So a stored value that starts with the mark is
     * a fingerprint and nothing else, and the database upgrade can tell which
     * rows it has already done. Without that, a second run would fingerprint
     * the fingerprints, and one session's old and new records would no
     * longer match.
     *
     * WHY PLAIN SHA-256, with no key mixed in. Migration 220 has to make the
     * SAME value for rows already stored, in SQL, where the installation's
     * key file cannot be read: CONCAT('sha256:', SHA2(sessionID, 256)). A
     * session that began before the upgrade and carries on after it then
     * keeps one fingerprint across both. tools/activity-log-selftest.php
     * holds the two to the same answer.
     *
     * WHAT IT CANNOT DO. It is only as hard to guess as the identifier. PHP
     * makes the identifier of every signed-in session itself, long and
     * random (every sign-in route asks for a new one). But a visitor who is
     * NOT signed in can choose their own, and a short chosen one could be
     * found from its fingerprint by trying. That gives away only what that
     * visitor chose, for a session with nobody signed in.
     *
     * @param string $identifier A session identifier, as session_id() gives it.
     */
    public static function fingerprintOf(string $identifier): string
    {
        return self::FINGERPRINT_MARK . hash('sha256', $identifier);
    }

    /**
     * The fingerprint of THIS request's session, or null when there is no
     * session (a scheduled job, a tool).
     *
     * Anything that stores "which session" stores this and never
     * session_id() itself. tools/audit-checks/check_session_id_not_stored.py
     * fails when session_id() appears anywhere else under web/ without a
     * written reason.
     */
    public static function sessionFingerprint(): ?string
    {
        $identifier = session_id();
        if (is_string($identifier) === false || $identifier === '') {
            return null;
        }

        return self::fingerprintOf($identifier);
    }

    /**
     * 📋 The ONE place that decides what a record keeps about the session:
     * the facts below and nothing else. Null when the request has no session.
     *
     *   format                 always "facts-1": says the copy was written
     *                          by this list (migration 220 keeps such a copy
     *                          and blanks any other)
     *   signedIn               true when an account is signed in
     *   userID                 that account's number, else null
     *   organisationID         the organisation the person has chosen to
     *                          work in, else null (the record's own siteID
     *                          is the organisation the request was for)
     *   waitingForCodeUserID   the account whose password was accepted and
     *                          whose second step has not been given yet
     *   kioskUserID            the account a shared kiosk has been handed to
     *
     * Each answers "who was this?" for somebody reading the log after
     * something has gone wrong. **One thing does read them back**, and only
     * one: `ActivityLogCleaner` reads `userID` out of an older record to fill
     * in the account column that record was written without. Nothing else
     * does, and nothing may start: these are for a person to read, not for the
     * portal to make decisions on. (This said "nothing in the portal reads
     * them back" until 27 October 2026, by which time the cleaner did.)
     *
     * EVERY VALUE IS A WHOLE NUMBER, TRUE/FALSE OR NULL, AND THAT IS THE
     * SAFEGUARD. Text never crosses, so a secret that some page keeps under
     * one of these names by mistake still cannot be copied: sessionNumber()
     * answers null for anything that is not plain digits.
     *
     * TO ADD A FACT: add it here, on purpose, and say who reads it. Do not go
     * back to "everything except a list". If the list ever changes shape,
     * change SESSION_FACTS_FORMAT, and make migration 220's test for "a copy
     * written by this list" accept both.
     *
     * WHAT THIS CANNOT DO, AND IT IS THE IMPORTANT PART (#626, 27 October
     * 2026). An erasure now empties the address, the browser name, the
     * headers, the fingerprint AND this list of facts — but ONLY on records
     * whose `userID` COLUMN holds the person's number, because that is what
     * it matches on (`UPDATE ... WHERE userID = ?`).
     *
     * **THIS METHOD USED TO BE WHERE THAT GAP BIT, AND IT IS NOW CLOSED.**
     * `activity()` takes the account number as an OPTIONAL third argument,
     * and roughly half the calls under `web/` leave it out — Auth.php's own
     * 'LoginLocal' line among them, which runs AFTER $_SESSION holds the
     * account. Such a record went in with an EMPTY userID column while the
     * facts written here said `"userID": <the person>`, so an erasure never
     * reached it and the person's address, browser name, headers and account
     * number all survived being erased.
     *
     * Since 27 October 2026 `activity()` fills the column from the session
     * when the caller names nobody, using THIS list's `userID` and nothing
     * else. One rule — `WHERE userID = ?` — therefore reaches every record of
     * somebody signed in as themselves.
     *
     * **They CAN still differ, deliberately.** A caller that names an account
     * explicitly keeps it, and the facts go on describing the session the
     * request came from — so an administrator acting on somebody else's
     * account gives a record whose column is that other person, and whose
     * facts are the administrator's session. That is the right answer for both
     * (the record is ABOUT the member; it HAPPENED in the administrator's
     * session), and it is why the column is what an erasure matches on. An
     * earlier version of this note said the two "can never disagree", which
     * was wrong for every one of the roughly half of callers that pass a
     * number.
     *
     * **Records written before that** still have the empty column.
     * Portal\Core\ActivityLogCleaner fills them in as it walks the log, in
     * pieces, from the Upgrade page — or, where the account has since been
     * erased, clears what the record still says about them instead, which
     * finishes an erasure that could not reach it. Migration 221 is what
     * sends the cleaner back through the log.
     *
     * **Do not put the account anywhere but `userID`, and do not make the
     * column optional again.** Everything that has to find a person's records
     * reads that column: the erasure, the person's own data download, and the
     * "filter by person" list on Admin, Activity. The last two were quietly
     * missing a person's sign-ins for exactly as long as this gap existed.
     *
     * @return array{format: string, signedIn: bool, userID: int|null, organisationID: int|null, waitingForCodeUserID: int|null, kioskUserID: int|null}|null
     */
    public static function sessionFacts(): ?array
    {
        // Asked of $_SESSION itself, not of session_status(): a page that
        // answers the browser first and closes its session early ("Forgot
        // password" does) still has its session's values, and its records
        // still carry the session's fingerprint. Where no session was ever
        // opened (a scheduled job) there is no $_SESSION at all.
        if (isset($_SESSION) === false || is_array($_SESSION) === false) {
            return null;
        }

        $userId = self::sessionNumber('user_id');

        return [
            'format'               => self::SESSION_FACTS_FORMAT,
            'signedIn'             => $userId !== null,
            'userID'               => $userId,
            'organisationID'       => self::sessionNumber('active_site_id'),
            'waitingForCodeUserID' => self::sessionNumber('2fa_user_id'),
            'kioskUserID'          => self::sessionNumber('kiosk_user_id'),
        ];
    }

    /**
     * One session value as a whole number above zero, or null. A whole
     * number, or text that is nothing but one to ten digits, counts;
     * anything else (other text, a list, true) is null and is never copied.
     */
    private static function sessionNumber(string $name): ?int
    {
        $value = $_SESSION[$name] ?? null;
        if (is_int($value) === true) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) === true && preg_match('/^[0-9]{1,10}$/', $value) === 1 && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }

    public static function activity(string $type, string $description = '', ?int $userId = null): void
    {
        // 🕶️ A request that promised anonymity names nobody (#1044 round 2).
        if (self::$promisesAnonymity === true) {
            self::activityNamingNobody($type, $description);

            return;
        }
        // Declared before the try so the fallback line below can use whatever
        // had been worked out before anything failed.
        $siteId = null;
        $ip     = null;

        // 🛟 Everything that gathers the row's values is inside the try as
        //    well as the write itself. None of it is expected to throw, but
        //    "not expected" is not "cannot", and this runs on every action in
        //    the portal.
        try {
            $headersJson = json_encode(self::requestHeaders());
            $ip          = self::clientIp();
            $ua          = self::recordableBrowserName();

            // 🔏 A fingerprint, never the identifier; the named facts, never
            //    the session. Both are null when there is no session. See
            //    "What a record may keep about the browser session" above.
            $sessionMark  = self::sessionFingerprint();
            $sessionFacts = self::sessionFacts();
            $sessionSnap  = $sessionFacts === null ? null : json_encode($sessionFacts);
            if ($sessionSnap === false) {
                $sessionSnap = null;
            }

            // 🧍 THE ACCOUNT GOES IN ITS OWN COLUMN, NOT ONLY IN THE FACTS
            //    (#626, 27 October 2026). This is the whole of the fix; the
            //    rest of #626 follows from it.
            //
            //    WHAT WAS WRONG. `$userId` is an OPTIONAL argument, and
            //    roughly half the calls to this method under web/ leave it
            //    out — Auth.php's own 'LoginLocal' line among them, which runs
            //    AFTER $_SESSION holds the account. Those records went in with
            //    an EMPTY userID column while the facts written two lines
            //    above said `"userID": <the person>`. The method had the
            //    number in its hand and wrote NULL into the column.
            //
            //    "Roughly half" rather than a figure, on purpose. Two careful
            //    counts made on the same day disagreed (550/302/248 against
            //    551/295/256), because a plain search for the method's name
            //    also finds it in comments — these comments included. Counting
            //    it properly means stripping block comments, whole-line `//`
            //    comments and docblock continuation lines first, then matching
            //    brackets to find each call's top-level commas. The repository
            //    rule is that counts are not written down because they go
            //    stale; count from the code when you need one.
            //
            //    WHY THAT MATTERED. An erasure empties a column by matching on
            //    one: `UPDATE ... WHERE userID = ?`. A record with an empty
            //    column was never reached, so the person's address, browser
            //    name, headers, session fingerprint and the facts naming them
            //    all survived being erased. Two more things were wrong for the
            //    same reason and nobody had noticed: a person's own data
            //    download (auth/account/data-export.php) filters on this
            //    column, so their sign-ins were missing from it; and the
            //    "filter by person" list on Admin, Activity could not offer
            //    them either.
            //
            //    WHAT IT DOES NOW. When the caller named nobody, the account
            //    the SESSION says is signed in is used — exactly the value
            //    `sessionFacts()` has already put in `userID` beside it, so
            //    the column and the facts can never disagree.
            //
            //    WHAT IT DELIBERATELY DOES NOT DO:
            //    - It never overrides a caller that named somebody. All 303
            //      such calls pass the ACTOR (`$actorUserID`, `$userId`), so
            //      this agrees with them rather than changing their meaning,
            //      and no existing record is re-attributed.
            //    - It uses ONLY `userID` from the facts.
            //      `waitingForCodeUserID` is somebody part way through their
            //      second step, who is not signed in yet.
            //      `kioskUserID` is **a real member's account**, the one a
            //      shared kiosk has been handed to by a PIN (see
            //      sessionFacts() above, and _apps/assets/kiosk-action.php) —
            //      NOT "the machine's own account", which this comment said
            //      until the independent check of 27 October 2026 read the
            //      kiosk code. It is left out all the same, and deliberately:
            //      a kiosk session outlives the person at it until the idle
            //      timer clears it, so the account it names is the last
            //      person to have put their PIN in and not necessarily
            //      whoever caused this record. Naming them would attribute
            //      somebody else's action to them, and on an erasure clear
            //      their details for it.
            //
            //      **So a kiosk record still names nobody, and an erasure
            //      still cannot reach it.** That is a smaller version of the
            //      gap this change closes, left open on purpose because
            //      closing it means deciding what a shared device's record
            //      means — which is the owner's call, not this change's. Do
            //      not write "one rule now covers every record": it covers
            //      every record of somebody signed in as themselves.
            //    - It does nothing when there is no session, so a failed
            //      sign-in still names nobody.
            if ($userId === null && $sessionFacts !== null && $sessionFacts['userID'] !== null) {
                $userId = (int) $sessionFacts['userID'];
            }

            // 🌐 Include siteID for multi-site context
            $siteId = Site::id();

            $failure = self::insertRow(
                'INSERT INTO tblActivityLogs ' .
                '(siteID, userID, activityType, activityDescription, requestHeaders, sessionID, visitorIP, userAgent, sessionDataSnapshot) ' .
                'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iisssssss',
                [$siteId, $userId, $type, $description, $headersJson, $sessionMark, $ip, $ua, $sessionSnap]
            );
        } catch (Throwable $e) {
            $failure = get_class($e) . ': ' . $e->getMessage();
        }

        if ($failure !== null) {
            // 📝 The type and the numbers ONLY (#990). Not the words: they
            //    are free text from hundreds of callers and can hold a typed
            //    sign-in name (D-137) or an organisation's support address
            //    (D-175), and PHP's own log is beyond every erasure. Not the
            //    network address either (D-178), nor the session's
            //    fingerprint, facts or headers — see the top of this class.
            self::writeFallback('an activity record', $failure, [
                'type' => $type,
                'site' => $siteId,
                'user' => $userId,
            ]);
        }
    }

    /**
     * 🕶️ An activity record that NAMES NOBODY, on purpose (#988, #922).
     *
     * For two purposes and nothing else: ANONYMITY (#988), or an account that
     * is NOT IN THE DATABASE (#922). Anonymity: a page that PROMISES the person
     * sending it that what they send is anonymous - today one handler,
     * `prayer-requests/anonymous-save.php`, and the one record it causes
     * elsewhere (`PrayerChain::maybeAutoAssign()` for an anonymous request).
     * An account not in the database: a whole-database restore run by an
     * administrator whose account is not in the snapshot
     * (`admin/maintenance/backup.php`, one call) - the session still names
     * them, but the record's account column is linked to tblUsers, so naming
     * them would be refused and the line would reach only PHP's error log.
     * That line says in its own words which account ran it.
     * `tools/audit-checks/check_activity_naming_nobody.py` names every caller
     * and fails when one is added or taken away without the list changing.
     *
     * WHY A SEPARATE METHOD AND NOT `activity($type, $words, null)`. Passing
     * null to `activity()` means "I did not say who", and since #626 that
     * method then fills `userID` from the session, so a member who used the
     * anonymous prayer form while signed in got a record tying the
     * "anonymous" request to their account, readable by the organisation's
     * administrators. Null cannot mean two things, so "deliberately nobody"
     * gets its own name rather than a magic value.
     *
     * WHAT IT LEAVES OUT, AND WHY ALL OF IT. Leaving out only the account
     * number would not be enough: the record would still carry the session's
     * fingerprint (the SAME fingerprint as that member's own sign-in record,
     * so the two join), the session facts (which hold the account number in
     * so many words), and the network address and browser name (the same as
     * on every other record of that visit). So this writes the organisation,
     * the type and the words, and leaves `userID`, `requestHeaders`,
     * `sessionID`, `visitorIP`, `userAgent` and `sessionDataSnapshot` EMPTY,
     * whoever is signed in or not.
     *
     * The words must name nobody either, with ONE exception: for an account
     * that is not in the database (#922) they carry that account's NUMBER and
     * nothing else ("It was run by account #N, which is not in the restored
     * database ..."), because that number is then the only thing left saying
     * who pressed the button - never a name, address or anything typed. For
     * anonymity (#988) they carry no number at all. They are the caller's,
     * and `check_activity_descriptions_personal.py` reads this method's calls
     * as it reads `activity()`'s.
     *
     * WHAT IT CANNOT DO. It cannot make the thing being recorded anonymous.
     * The anonymous prayer request keeps the network address it came from in
     * its own row (`tblPrayerRequests.submitterIP`, kept on purpose, D-176),
     * and an administrator who compares that with a member's sign-in records
     * could match the two. This method only stops the ACTIVITY LOG from
     * doing the matching for them.
     *
     * Never throws, like every method here; a failed write leaves one line in
     * PHP's own error log with the type and the organisation's number only.
     *
     * @param string $type        The record type, as for `activity()`.
     * @param string $description Fixed words and numbers only; never a person's details.
     */
    public static function activityNamingNobody(string $type, string $description = ''): void
    {
        $siteId = null;
        try {
            $siteId  = Site::id();
            $failure = self::insertRow(
                'INSERT INTO `tblActivityLogs` ' .
                '(`siteID`, `userID`, `activityType`, `activityDescription`, `requestHeaders`, `sessionID`, `visitorIP`, `userAgent`, `sessionDataSnapshot`) ' .
                'VALUES (?, NULL, ?, ?, NULL, NULL, NULL, NULL, NULL)',
                'iss',
                [$siteId, $type, $description]
            );
        } catch (Throwable $e) {
            $failure = get_class($e) . ': ' . $e->getMessage();
        }

        if ($failure !== null) {
            self::writeFallback('an activity record that names nobody', $failure, [
                'type' => $type,
                'site' => $siteId,
            ]);
        }
    }

    /* ---------------------------------------------------------------------- */
    /* Audit Trail — Before/After Change Tracking                             */
    /* ---------------------------------------------------------------------- */

    /**
     * Log a detailed before/after change for a specific record.
     *
     * Like every method here it never throws. If the row cannot be written,
     * one line goes to PHP's own error log naming the table, record, action
     * and who did it — but NOT the old and new values, which can be personal
     * data and belong only in the database table.
     *
     * Callers that write their change inside a database transaction and then
     * call this should know: a failure to record the audit row no longer
     * throws, so it no longer rolls the change back. Every such caller in the
     * portal on 14 September 2026 called this after its commit, or outside a
     * transaction, so none relied on that.
     *
     * @param string      $tableName  Database table name (e.g. 'tblExpenseClaims')
     * @param int         $recordId   Primary key of the affected record
     * @param string      $action     One of: create, update, delete
     * @param array|null  $oldData    Previous state (null for create)
     * @param array|null  $newData    New state (null for delete)
     * @param int|null    $userId     Acting user ID
     * @param int|null    $apiKeyId   tblApiKeys.keyID when the change arrived via bearer API
     *                                key (#323 Phase 2). Null auto-resolves from
     *                                Portal\Core\ApiAuth::apiKeyId() IF that class exists yet
     *                                (it ships in a later #323 Phase 2 bundle) — guarded by
     *                                class_exists() so this stays backward-compatible until then.
     * @param string|null $source     'session' or 'apikey'. Null auto-resolves from
     *                                Portal\Core\ApiAuth::source() IF that class exists yet,
     *                                else defaults to 'session'.
     */
    public static function audit(
        string $tableName,
        int $recordId,
        string $action,
        ?array $oldData = null,
        ?array $newData = null,
        ?int $userId = null,
        ?int $apiKeyId = null,
        ?string $source = null
    ): void {
        // Declared before the try so the fallback line below can use whatever
        // had been worked out before anything failed.
        $siteId    = null;
        $ip        = null;
        $fieldName = null;

        try {
            $siteId = Site::id();

            // 🔌 Auto-resolve API-key attribution from Portal\Core\ApiAuth when
            //    the caller didn't pass it explicitly. ApiAuth doesn't exist yet
            //    as of this bundle (#323 Phase 2 B1 ships schema + primitives
            //    only) — class_exists()/method_exists() guards keep every
            //    existing call site (which never passes these two args)
            //    compiling and behaving exactly as before.
            if ($apiKeyId === null
                && class_exists('Portal\\Core\\ApiAuth') === true
                && method_exists('Portal\\Core\\ApiAuth', 'apiKeyId') === true
            ) {
                $apiKeyId = \Portal\Core\ApiAuth::apiKeyId();
            }
            if ($source === null
                && class_exists('Portal\\Core\\ApiAuth') === true
                && method_exists('Portal\\Core\\ApiAuth', 'source') === true
            ) {
                $source = \Portal\Core\ApiAuth::source();
            }
            if ($source === null) {
                $source = 'session';
            }

            // 📋 Build change set for updates (diff old vs new)
            $changeSet = null;
            if ($action === 'update' && $oldData !== null && $newData !== null) {
                $diff = [];
                foreach ($newData as $field => $newVal) {
                    $oldVal = $oldData[$field] ?? null;
                    if ((string) ($oldVal ?? '') !== (string) ($newVal ?? '')) {
                        $diff[$field] = ['old' => $oldVal, 'new' => $newVal];
                    }
                }
                if (count($diff) === 0) {
                    return; // No actual changes
                }
                $changeSet = json_encode($diff, JSON_UNESCAPED_UNICODE);
            }

            // 📋 For single-field tracking, use first changed field
            $oldValue  = null;
            $newValue  = null;

            if ($action === 'create' && $newData !== null) {
                $newValue = json_encode($newData, JSON_UNESCAPED_UNICODE);
            } elseif ($action === 'delete' && $oldData !== null) {
                $oldValue = json_encode($oldData, JSON_UNESCAPED_UNICODE);
            } elseif ($action === 'update' && $changeSet !== null) {
                $diffArr = json_decode($changeSet, true);
                if (is_array($diffArr) === true && count($diffArr) === 1) {
                    $fieldName = array_key_first($diffArr);
                    $oldValue  = (string) ($diffArr[$fieldName]['old'] ?? '');
                    $newValue  = (string) ($diffArr[$fieldName]['new'] ?? '');
                }
            }

            $ip = self::clientIp();

            $failure = self::insertRow(
                'INSERT INTO tblAuditTrail '
                . '(siteID, userID, apiKeyID, source, tableName, recordID, action, fieldName, oldValue, newValue, changeSet, ipAddress) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiississssss',
                [
                    $siteId, $userId, $apiKeyId, $source, $tableName, $recordId, $action,
                    $fieldName, $oldValue, $newValue, $changeSet, $ip,
                ]
            );
        } catch (Throwable $e) {
            $failure = get_class($e) . ': ' . $e->getMessage();
        }

        if ($failure !== null) {
            // 📝 Deliberately NOT the old/new values or the change set — see
            //    the docblock above — and, since #990, not the network
            //    address either (D-178): the kind of change and its numbers.
            self::writeFallback('an audit trail record', $failure, [
                'table'   => $tableName,
                'record'  => $recordId,
                'action'  => $action,
                'field'   => $fieldName,
                'site'    => $siteId,
                'user'    => $userId,
                'apiKey'  => $apiKeyId,
                'source'  => $source,
            ]);
        }
    }

    /* ---------------------------------------------------------------------- */
    /* PHP Error & Exception Handlers                                         */
    /* ---------------------------------------------------------------------- */

    public static function phpError(int $errno, string $errstr, string $file, int $line): void
    {
        $severity = self::severityFromErrno($errno);
        self::errorPlatform('PHP', $severity, (string) $errno, $errstr, $file . ':' . $line);
    }

    public static function exception(Throwable $ex): void
    {
        // 🛟 Building the detail cannot realistically fail, but this is the
        //    last thing that runs for an uncaught exception, so a failure here
        //    must still leave a trace rather than a second uncaught exception.
        try {
            $detail = $ex->getFile() . ':' . $ex->getLine() . "\n" . $ex->getTraceAsString();
            $code   = (string) $ex->getCode();
        } catch (Throwable $ignored) {
            $detail = '(the trace could not be read)';
            $code   = '';
        }
        self::errorPlatform('PHP', 'Fatal', $code, $ex->getMessage(), $detail);
    }

    /* ---------------------------------------------------------------------- */
    /* Generic Error Logger                                                   */
    /* ---------------------------------------------------------------------- */

    /**
     * Record a problem against WHICHEVER organisation the request is currently
     * working in.
     *
     * Unchanged, on purpose. Every existing caller — the PHP error handler, the
     * exception handler, and dozens of app pages — is a request that has
     * already worked out which organisation it belongs to, so asking Site for
     * the answer is right for all of them.
     *
     * Do not use it where the organisation is not certain. Site::id() answers 1
     * when nothing has told it otherwise, quietly, so a problem belonging to
     * one organisation would be filed against another and nothing anywhere
     * would say so. Use errorPlatformForSite() below and pass the organisation
     * in, or pass null to say honestly that it is not known.
     *
     * @param string   $platform Where the problem happened (PHP, MySQL, cURL…).
     * @param string   $severity Notification | Warning | Error | Critical | Fatal.
     * @param string   $code     A short code for this kind of problem.
     * @param string   $title    One line saying what happened.
     * @param string   $detail   The long version, including any trace.
     * @param int|null $userId   Who was affected, if anybody in particular.
     */
    public static function errorPlatform(
        string $platform,
        string $severity,
        string $code,
        string $title,
        string $detail = '',
        ?int $userId = null
    ): void {
        // 🛟 Site::id() only reads a number Site already holds. The catch is
        //    for a very early request where the Site class itself could not be
        //    loaded; then the organisation is recorded as "not known", which
        //    is the honest answer, rather than the logger throwing.
        try {
            $siteId = Site::id();
        } catch (Throwable $ignored) {
            $siteId = null;
        }
        // 🕶️ A request that promised anonymity keeps nothing of the sender
        //    (#1044 round 2; see promiseAnonymity()).
        self::writeErrorRow($siteId, $platform, $severity, $code, $title, $detail, $userId, self::$promisesAnonymity);
    }

    /**
     * Record a problem against an organisation NAMED BY THE CALLER.
     *
     * -------------------------------------------------------------------------
     * WHY THIS EXISTS
     * -------------------------------------------------------------------------
     * errorPlatform() above stamps whatever Site::id() answers. On an ordinary
     * signed-in request that is right, because working out the organisation is
     * the first thing that happens.
     *
     * It is wrong wherever there is no current organisation. Site::id() does
     * not refuse in that situation — it starts life holding the number 1 and
     * hands that back without complaint (web/_core/Site.php). So a problem
     * belonging to the second organisation on an installation would be written
     * into the FIRST organisation's error log. The first organisation's
     * administrator sees an error they cannot explain, and the second
     * organisation's administrator never learns their site had a problem at
     * all. Nothing in either log says the stamp was a guess.
     *
     * That situation is about to become common rather than rare, so the honest
     * version is being put in place first: pass the organisation in, or pass
     * null to record plainly that it is not known. An empty organisation on an
     * error row is allowed by the database and already means exactly that —
     * see tblErrors.siteID, "nullable for pre-bootstrap errors".
     *
     * Identical to errorPlatform() in every other way: same table, same
     * columns, same email alerting, same forwarding to an outside error
     * monitor. The ONLY difference is where the organisation number comes from.
     *
     * @param int|null $siteId   The organisation this belongs to, or null when
     *                           that genuinely is not known. Never a guess.
     * @param string   $platform Where the problem happened (PHP, MySQL, cURL…).
     * @param string   $severity Notification | Warning | Error | Critical | Fatal.
     * @param string   $code     A short code for this kind of problem.
     * @param string   $title    One line saying what happened.
     * @param string   $detail   The long version, including any trace.
     * @param int|null $userId   Who was affected, if anybody in particular.
     */
    public static function errorPlatformForSite(
        ?int $siteId,
        string $platform,
        string $severity,
        string $code,
        string $title,
        string $detail = '',
        ?int $userId = null
    ): void {
        // 🕶️ A request that promised anonymity keeps nothing of the sender
        //    (#1044 round 2; see promiseAnonymity()).
        self::writeErrorRow($siteId, $platform, $severity, $code, $title, $detail, $userId, self::$promisesAnonymity);
    }

    /**
     * 🕶️ Record a problem keeping NOTHING of the person whose request met it
     * (#1044): an Errors-page row with no account, no network address, no
     * browser name and no request headers, and an outside error monitor told
     * nothing of the browser either.
     *
     * FOR ONE PURPOSE ONLY: a problem met while handling a form that PROMISES
     * the person sending it that what they send is anonymous - today the
     * anonymous prayer form, through `Captcha` (its bot check could not reach
     * the provider, or got an answer that was not JSON). The ordinary
     * `errorPlatform()` keeps the sender's network address, which is the same
     * address stored on their own sign-in records, so an administrator could
     * match the "anonymous" request to them through the Errors page. It is
     * `activityNamingNobody()`'s twin, and the same gate
     * (`tools/audit-checks/check_activity_naming_nobody.py`) names every
     * caller and fails when one is added or taken away.
     *
     * WHAT IT STILL KEEPS: the organisation, the kind of problem, its words
     * (with any e-mail address taken out, as every error's are, D-174) and the
     * page address - which for a form is the form's own fixed address and
     * names nobody. It goes to the alert e-mail exactly as any other error
     * does; that e-mail never carried the sender's address.
     *
     * WHAT IT CANNOT DO: make the words anonymous. They are the caller's, and
     * must name nobody - a provider's own message, never anything typed.
     *
     * @param string $platform Where the problem happened (Captcha, cURL…).
     * @param string $severity Notification | Warning | Error | Critical | Fatal.
     * @param string $code     A short code for this kind of problem.
     * @param string $title    One line saying what happened.
     * @param string $detail   The long version.
     */
    public static function errorNamingNobody(
        string $platform,
        string $severity,
        string $code,
        string $title,
        string $detail = ''
    ): void {
        try {
            $siteId = Site::id();
        } catch (Throwable $ignored) {
            $siteId = null;
        }
        self::writeErrorRow($siteId, $platform, $severity, $code, $title, $detail, null, true);
    }

    /**
     * 🧹 Any e-mail address in an error's own words replaced with "[address]"
     * (D-174, #1007, #990). The ONE place it is done; writeErrorRow() and
     * writeFallback() call it, so every error's words are cleaned the same
     * way before they are stored or sent anywhere.
     *
     * WHY. A mail server's refusal, a provider's error and a database's
     * "Duplicate entry '…'" all quote what they were given, and that is
     * often somebody's e-mail address. An Errors-page row names no person, so
     * no erasure can find it (#1007); the owner chose to remove addresses as
     * the words are written, rather than tag rows for a later erasure.
     *
     * WHAT IT RECOGNISES: something@domain where the domain has at least one
     * dot - `name@example.org`, `<name@example.org>`, an address inside
     * quotes or brackets, an address in a web address (`https://key@host.io/`
     * is replaced too, which costs nothing). Letters beyond plain English are
     * included, byte by byte, so it never fails on text that is not valid
     * UTF-8 (a PHP error's words may not be).
     *
     * WHAT IT CANNOT SEE, said plainly: an address with no dot after the @
     * (`name@localhost`), an address written with the @ spelt out or broken
     * across two lines, and any other kind of personal detail an error
     * quotes - a name, a telephone number, a typed value. D-174 is about
     * addresses; nothing here judges the rest.
     *
     * @param string $words An error's own words.
     * @return string The same words with every e-mail address replaced.
     */
    public static function withoutAddresses(string $words): string
    {
        // ⏱️ LINEAR, NOT QUADRATIC (#1044/#990 check round 1). The first
        //    version could start a match at EVERY character of a long run of
        //    address-like characters and scan to its end each time, so 80 KB
        //    of "a.a.a…" took over a second where the pattern engine's JIT is
        //    switched off (pcre.jit=0, which some hosts set). Now a match may
        //    only START where such a run starts (the look-behind), and no part
        //    gives back what it took (the possessive `++`), so each character
        //    is looked at a bounded number of times. Measured by part E of
        //    tools/error-words-selftest.php with the JIT off.
        $cleaned = preg_replace(
            '/(?<![A-Za-z0-9._%+\-!#$&*=?^{|}~\x80-\xFF])[A-Za-z0-9._%+\-!#$&*=?^{|}~\x80-\xFF]++@[A-Za-z0-9\-\x80-\xFF]++(?:\.[A-Za-z0-9\-\x80-\xFF]++)++/',
            '[address]',
            $words
        );

        // preg_replace answers null only when the pattern engine itself fails
        // (a backtracking limit). The words are then not stored at all rather
        // than stored with an address in them.
        return is_string($cleaned) === true ? $cleaned : '(the words could not be checked for addresses, so they were not kept)';
    }

    /**
     * 🧭 THE ONE WAY THIS REQUEST'S BROWSER NAME BECOMES SAFE TO RECORD OR
     * SEND (#1119): the User-Agent with any e-mail address replaced.
     *
     * The browser name is text the sender writes, so it can hold anything, an
     * address included ("bot (+mailto:someone@example.org)", or somebody
     * probing the portal with a member's address). It was stored as sent in
     * the activity log and the error log, and sent as written to the outside
     * error monitor. An ordinary browser's name has no "@" in it, so what the
     * lists show for a real browser is unchanged.
     *
     * WHAT IT CANNOT SEE: an address written encoded ("%40") or in another
     * disguise, and any other kind of personal detail (see
     * withoutAddresses()). Rows written before this change are not cleaned.
     * The sign-in device lists keep their own copy (Auth, RememberedSignIn),
     * shown to the person it belongs to; this does not change them.
     */
    public static function recordableBrowserName(): string
    {
        return self::withoutAddresses((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }

    /**
     * The shared body behind the methods above.
     *
     * Written once rather than twice on purpose. Two copies of this would drift
     * — one would gain a column, or a change to the alerting rules, and the
     * other would not, and which of the two a problem was recorded through
     * would quietly start to matter. The two public methods differ in exactly
     * one thing, which is the organisation number, and that is the one thing
     * they each decide before calling in here.
     *
     * -------------------------------------------------------------------------
     * WHY A SECOND ERROR DURING THIS ONE GOES ONLY TO PHP'S LOG
     * -------------------------------------------------------------------------
     * Recording an error does three things: write the row, maybe send an alert
     * e-mail, and maybe forward it to an outside error monitor. The e-mail
     * part calls the Mailer, and the Mailer records ITS OWN failures by
     * calling back into here (Mailer.php — a template that will not render, a
     * mis-typed shared mailbox setting, a send the provider refused). Before
     * this guard, that nested call started a whole new record — row, alert,
     * monitor — and its alert could fail the same way and call back in again.
     * The cooldown marker file was supposed to stop the second alert, but it
     * is touched with "@", so when it cannot be written nothing notices and
     * there is no brake at all. In a test on 14 September 2026 (PHP 8.5.10,
     * MySQL 8.0.36, alerts on for "Error", a mistyped shared mailbox, no
     * writable marker) ONE error made the old code write 35,732 error rows
     * and 250,135 log lines in 40 seconds, until PHP ran out of memory and
     * the request died. The same test with this guard wrote one row and one
     * log line.
     *
     * So while one error is being recorded ($recordingError), a second one
     * raised by that work is not recorded in the database, not alerted and
     * not forwarded. It is written to PHP's own log, and only the first such
     * problem per record; any more are dropped, because they are almost
     * always the same failure repeating (the Mailer is called once per alert
     * recipient). The flag is put back in `finally`, however the record ends.
     *
     * This does not change what an ordinary error does. Nothing on the normal
     * path — a row that writes, an alert that sends — calls back in here.
     *
     * What it cannot do: a problem that genuinely happens in another part of
     * the portal while an alert is being sent (there is nothing else running
     * in the same request at that moment, so this is theoretical) would also
     * go only to PHP's log.
     *
     * @param int|null $siteId      Already decided by the caller. Not guessed here.
     * @param bool     $namesNobody True only from errorNamingNobody(): the
     *                              account, network address, browser name and
     *                              request headers are written as empty.
     */
    private static function writeErrorRow(
        ?int $siteId,
        string $platform,
        string $severity,
        string $code,
        string $title,
        string $detail = '',
        ?int $userId = null,
        bool $namesNobody = false
    ): void {
        // 🧹 D-174: the error's own words lose any e-mail address HERE, before
        //    the row, the alert, the error monitor or the fallback line sees
        //    them, so no path below can carry one.
        $code   = self::withoutAddresses($code);
        $title  = self::withoutAddresses($title);
        $detail = self::withoutAddresses($detail);
        if ($namesNobody === true) {
            $userId = null;
        }

        // 🔁 Already recording an error? Then this one was raised by that work.
        if (self::$recordingError === true) {
            if (self::$nestedProblemNoted === false) {
                self::$nestedProblemNoted = true;
                self::writeFallback(
                    'a second problem (raised while recording an earlier error)',
                    'kept out of the database, alerts and the error monitor so it cannot start a loop; only the first such problem per error is logged',
                    self::errorFallbackFields($siteId, $platform, $severity, $code, $title, $detail, $userId)
                );
            }
            return;
        }

        self::$recordingError     = true;
        self::$nestedProblemNoted = false;
        try {
            try {
                // 🕶️ #1044: nothing of the sender for a form promising anonymity.
                $headersJson = $namesNobody === true ? null : json_encode(self::requestHeaders());
                $ip          = $namesNobody === true ? null : self::clientIp();
                $ua          = $namesNobody === true ? null : ($_SERVER['HTTP_USER_AGENT'] ?? '');
                // #1119: without any e-mail address. The line above is kept as it
                // is (check_activity_naming_nobody.py pins it: nothing of the
                // sender when the form promised anonymity).
                $ua          = $ua === null ? null : self::recordableBrowserName();
                // Without a scheduled job's token: see withoutJobToken().
                $url         = self::requestAddress();

                // 🌐 $siteId arrives as a parameter. It is deliberately NOT worked out
                //    here: the whole point of having two public methods in front of
                //    this one is that the CALLER decides which organisation a problem
                //    belongs to. Asking Site::id() here would undo that, because it
                //    answers 1 when nothing has resolved a site and never says so.
                //    An empty value is written straight through and means "not
                //    known", which this column allows.

                $failure = self::insertRow(
                    'INSERT INTO tblErrors ' .
                    '(siteID, errorPlatform, errorSeverity, errorCode, errorTitle, errorDetail, userID, visitorIP, userAgent, requestURL, requestHeaders) ' .
                    'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'isssssissss',
                    [$siteId, $platform, $severity, $code, $title, $detail, $userId, $ip, $ua, $url, $headersJson]
                );
            } catch (Throwable $e) {
                $failure = get_class($e) . ': ' . $e->getMessage();
            }

            if ($failure !== null) {
                self::writeFallback(
                    'an error',
                    $failure,
                    self::errorFallbackFields($siteId, $platform, $severity, $code, $title, $detail, $userId)
                );
            }

            // 🚨 Critical-error alerting (#229).
            //    Severities matching the configured set fire an email dispatch
            //    to portal.alerts.recipients. Rate-limited per (platform, code,
            //    title) fingerprint with portal.alerts.cooldown_minutes cooldown
            //    so a runaway error doesn't spam admins. Failures here are
            //    swallowed — alert delivery must never break the logging path.
            //    This still runs when the row could not be written: an alert
            //    during a database outage is the most useful alert there is.
            try {
                self::maybeDispatchAlert($platform, $severity, $code, $title, $detail);
            } catch (Throwable $ignored) {
                error_log('Alert dispatch failed: ' . self::oneLine(self::withoutAddresses($ignored->getMessage())));
            }

            // 📡 External error monitor (#143). When monitoring.enabled = '1' AND
            //    monitoring.sentryDsn is set, forward the event to Sentry /
            //    GlitchTip. Both accept the same store-API envelope. Silent
            //    no-op when not configured. Wrapped in try/catch so any
            //    transport / config failure can never break the logging path.
            try {
                ErrorMonitor::capture($platform, $severity, $code, $title, $detail, $userId, $namesNobody);
            } catch (Throwable $ignored) {
                error_log('Error monitor capture failed: ' . self::oneLine(self::withoutAddresses($ignored->getMessage())));
            }
        } finally {
            self::$recordingError = false;
        }
    }

    private static function maybeDispatchAlert(
        string $platform,
        string $severity,
        string $code,
        string $title,
        string $detail
    ): void {
        $settings   = App::settings();
        $sevList    = (string) ($settings['portal']['alerts']['severities'] ?? 'Critical,Fatal');
        $configured = array_map('trim', explode(',', $sevList));
        if (in_array($severity, $configured, true) === false) {
            return;
        }
        $recipientsRaw = (string) ($settings['portal']['alerts']['recipients'] ?? '');
        $recipients    = array_filter(array_map('trim', explode(',', $recipientsRaw)));
        if (count($recipients) === 0) {
            return;
        }

        // 🕯️ Sabbath quiet hours (#231). Skip non-critical alerts during
        //    the configured window; critical alerts bypass when
        //    portal.sabbath.bypass_critical = '1' (default).
        if (Sabbath::isQuietNow() === true) {
            $bypass = (string) ($settings['portal']['sabbath']['bypass_critical'] ?? '1');
            $isCritical = in_array($severity, ['Critical', 'Fatal'], true);
            if (!($bypass === '1' && $isCritical === true)) {
                return;
            }
        }

        $cooldown   = (int) ($settings['portal']['alerts']['cooldown_minutes'] ?? 30);
        $fingerprint = hash('sha256', $platform . '|' . $code . '|' . $title);
        $sentinel    = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_backups'
                     . DIRECTORY_SEPARATOR . '.alert-' . substr($fingerprint, 0, 16);
        if (is_file($sentinel) === true
            && (time() - (int) filemtime($sentinel)) < ($cooldown * 60)
        ) {
            return;
        }
        // Touch sentinel BEFORE sending so a slow mail dispatch doesn't double-fire.
        // ⚠️ When this cannot be written (no _backups folder, no permission)
        //    the "@" hides it and there is no cooldown at all. That is why the
        //    loop protection lives in writeErrorRow() and does not rely on
        //    this file.
        @touch($sentinel);

        $portalName = (string) ($settings['site']['name'] ?? 'WebMS Intra');
        $subject    = sprintf('[%s] %s — %s', $portalName, strtoupper($severity), substr($title, 0, 100));
        $vars = [
            'severity' => $severity,
            'platform' => $platform,
            'code'     => $code,
            'title'    => $title,
            'detail'   => $detail,
            'url'      => self::requestAddress(), // without a scheduled job's token
        ];
        $plainFallback = sprintf(
            "Severity: %s\nPlatform: %s\nCode: %s\nTitle: %s\n\nDetail:\n%s\n\nURL: %s\n",
            $severity,
            $platform,
            $code,
            $title,
            substr($detail, 0, 2000),
            self::requestAddress()
        );
        foreach ($recipients as $to) {
            // 🪞 Use the framework Mailer's templated send if available; else
            //    fall back to mail() so alerting works even when no provider
            //    is fully configured.
            if (class_exists('Portal\\Core\\Mailer') === true
                && method_exists('Portal\\Core\\Mailer', 'sendTemplated') === true
            ) {
                try {
                    Mailer::sendTemplated($to, $subject, 'critical-alert', $vars);
                } catch (Throwable $ignored) {
                    @mail($to, $subject, $plainFallback);
                }
            } else {
                @mail($to, $subject, $plainFallback);
            }
        }
    }

    /* ---------------------------------------------------------------------- */
    /* Safe writing and the fallback to PHP's own log                         */
    /* ---------------------------------------------------------------------- */

    /**
     * 🛟 Write one row, and say what went wrong — rather than throw — if it
     * could not be written.
     *
     * This is the only place in this class that touches the database. Every
     * failure is caught: no connection at all, a connection that has been
     * closed (PHP throws an Error for that, not a database exception), and
     * prepare() or execute() failing, whether they throw (strict reporting,
     * which bootstrap.php turns on) or quietly return false (reporting off).
     *
     * On the normal path it does exactly what each method used to do inline:
     * prepare, bind the same values with the same type letters, execute,
     * close.
     *
     * @param string            $sql    A fixed INSERT written in this file, with ? placeholders.
     *                                  Never built from anything a visitor sent.
     * @param string            $types  The bind_param type letters, one per value.
     * @param array<int, mixed> $values The values, in placeholder order.
     * @return string|null Null when the row was written. Otherwise a short
     *                     reason, for the fallback line.
     */
    private static function insertRow(string $sql, string $types, array $values): ?string
    {
        $db = self::db();
        if ($db === null) {
            return 'no database connection';
        }
        try {
            $stmt = $db->prepare($sql);
            if ($stmt === false) {
                return 'prepare failed: ' . $db->error;
            }
            $stmt->bind_param($types, ...$values);
            $written = $stmt->execute();
            $reason  = $stmt->error;
            $stmt->close();
            if ($written === false) {
                return 'execute failed: ' . $reason;
            }
            return null;
        } catch (Throwable $e) {
            return get_class($e) . ': ' . $e->getMessage();
        }
    }

    /**
     * The essentials of an error, for its fallback line (#990): what kind of
     * problem, its one-line title, WHERE it happened (the first line of the
     * detail, which the error and exception handlers make the file and line),
     * the organisation and the account. The title and place arrive here with
     * any e-mail address already taken out (D-174, in writeErrorRow()).
     *
     * LEFT OUT, and why: the rest of the detail (a stack trace or a
     * provider's whole answer, which can quote any value), the visitor's
     * network address (personal data, D-178) and the page address (its query
     * can carry what a person typed). They belonged here before #990; PHP's
     * own log is kept by the hosting company where no erasure or clear-out
     * reaches, so it gets the least that still says what went wrong.
     *
     * @return array<string, string|int|null>
     */
    private static function errorFallbackFields(
        ?int $siteId,
        string $platform,
        string $severity,
        string $code,
        string $title,
        string $detail,
        ?int $userId
    ): array {
        $firstLine = strtok($detail, "\n");

        return [
            'platform' => $platform,
            'severity' => $severity,
            'code'     => $code,
            'title'    => $title,
            'where'    => $firstLine === false ? '' : mb_substr($firstLine, 0, 300),
            'site'     => $siteId,
            'user'     => $userId,
        ];
    }

    /**
     * 📝 Write ONE line to PHP's own error log for a record the database did
     * not take.
     *
     * Kept to a single line on purpose: newlines inside a message (a stack
     * trace, or text a visitor typed) are flattened, so one event is always
     * one line, and nobody can type a message that looks like a separate,
     * made-up log entry. Each value is cut at 2000 characters so a huge trace
     * cannot flood the log.
     *
     * @param string                          $what   What could not be recorded, in words.
     * @param string                          $reason Why, as insertRow() or a catch reported it.
     * @param array<string, string|int|null>  $fields The essentials to carry, already chosen by the caller.
     */
    private static function writeFallback(string $what, string $reason, array $fields): void
    {
        $parts = [];
        foreach ($fields as $name => $value) {
            $parts[] = $name . '=' . self::oneLine($value);
        }
        // 🧹 The REASON is the database's own words, and "Duplicate entry
        //    '…'" quotes a value: any address in it goes too (D-174).
        error_log(
            '[WebMS-Intra] Logger could not record ' . $what . ' in the database ('
            . self::oneLine(self::withoutAddresses($reason)) . '): ' . implode('; ', $parts)
        );
    }

    /**
     * Flatten a value onto one line and cap its length, for writeFallback().
     */
    private static function oneLine(string|int|null $value): string
    {
        if ($value === null) {
            return '(none)';
        }
        // Control characters, including every kind of newline, become a space.
        $flat = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value);
        if (is_string($flat) === false) {
            return '(could not be printed)';
        }
        if (strlen($flat) > 2000) {
            $flat = substr($flat, 0, 2000) . '...[cut]';
        }
        return $flat;
    }

    /* ---------------------------------------------------------------------- */
    /* Helpers                                                                */
    /* ---------------------------------------------------------------------- */

    private static function severityFromErrno(int $errno): string
    {
        if ($errno === E_NOTICE || $errno === E_USER_NOTICE) {
            return 'Notification';
        }
        if ($errno === E_WARNING || $errno === E_USER_WARNING) {
            return 'Warning';
        }
        if ($errno === E_ERROR || $errno === E_USER_ERROR) {
            return 'Error';
        }
        return 'Fatal';
    }

    /**
     * The names a scheduled job's address carries its token under: `key`
     * (most jobs) and `token` (the health check, the backup check and the
     * retention sweep). Found by searching web/_apps/cron/ for what each job
     * reads, on 13 October 2026. A job that takes its token under another
     * name must be added here, or its token is recorded.
     */
    private const TOKEN_PARAMETERS = ['key', 'token'];

    /**
     * ✂️ The address a request asked for, with the VALUE of a scheduled job's
     * token cut out of it and "[removed]" put in its place. Everything else
     * in the address is kept. Never throws.
     *
     * Use this wherever an address is recorded or sent anywhere: the error
     * log's row, the fallback line in PHP's own log, the alert e-mail, and
     * the outside error service (ErrorMonitor).
     *
     * WHAT WAS WRONG (#597, 13 October 2026). A scheduled job is called by
     * the host's scheduler at an address that ends "?key=…" or "?token=…",
     * and that token is all that protects the job. An error on such a
     * request was recorded with the WHOLE address. So the token sat in
     * tblErrors, on Admin, Error log, for every administrator of every
     * organisation, and in every backup of that table. It went in the alert
     * e-mail too. And it was sent to the outside error service, which was
     * harmless only while that service never worked: its own secret was
     * never decrypted (#497). This release makes it work.
     *
     * HOW A PARAMETER IS RECOGNISED: by its NAME as PHP itself will read it:
     * decoded ("%74oken" is "token"), without a leading space, and without
     * any "[…]" after it. Capital letters are ignored, although PHP does not
     * ignore them, because "?KEY=" typed into a scheduler by mistake still
     * carries the real token.
     *
     * WHAT IT COSTS: the value of ANY parameter called "key" or "token" is
     * cut, on any page, not only a scheduled job's. That is deliberate. A
     * password-reset link and an invitation carry their secret under
     * "token" as well, and telling a job's address from another by its path
     * would be one more list to keep right.
     *
     * WHAT IT CANNOT DO:
     *   - It does not clean rows already stored. An address recorded before
     *     this change keeps its token until that row is deleted, and so does
     *     anything already sent to the outside service. If a job's address
     *     ever appeared in the error log, give that job a new token.
     *   - It knows only the two names above. A secret under any other name,
     *     or written into the PATH of an address (a calendar or podcast feed),
     *     is recorded as before.
     *   - It does not look inside the text of an error. A message that
     *     quotes an address is recorded as written.
     *
     * @param string $address A path with its query, as $_SERVER['REQUEST_URI'] holds it.
     */
    public static function withoutJobToken(string $address): string
    {
        $queryStart = strpos($address, '?');
        if ($queryStart === false) {
            return $address;
        }
        $pairs = explode('&', substr($address, $queryStart + 1));
        foreach ($pairs as $i => $pair) {
            $equals = strpos($pair, '=');
            if ($equals === false || $equals === strlen($pair) - 1) {
                continue; // no value to cut
            }
            $name    = strtolower(ltrim(urldecode(substr($pair, 0, $equals))));
            $bracket = strpos($name, '[');
            if ($bracket !== false) {
                $name = substr($name, 0, $bracket);
            }
            if (in_array($name, self::TOKEN_PARAMETERS, true) === true) {
                $pairs[$i] = substr($pair, 0, $equals + 1) . '[removed]';
            }
        }

        return substr($address, 0, $queryStart + 1) . implode('&', $pairs);
    }

    /**
     * 🔗 THE ONE WAY A REQUEST'S ADDRESS BECOMES SAFE TO RECORD OR SEND (#1096).
     *
     * WHAT WAS WRONG. withoutJobToken() cuts only the secret of a scheduled
     * job, and withoutAddresses() (D-174) was applied to an error's WORDS
     * only. So a fault on `/admin/users?q=bob@example.com` stored that
     * address in `tblErrors.requestURL`, put it in the alert e-mail and sent
     * it to the outside monitoring service. An error row names no person, so
     * no erasure could ever find it.
     *
     * WHAT IT DOES (#1094). First withoutJobToken() (unchanged). Anything from
     * a "#" on is dropped. In the QUERY only the names of the parameters and
     * short numbers survive: an empty value stays, a value of 1 to 5 digits
     * stays (`page=2`, `id=12`, which help find a fault), and every other
     * value becomes "[removed]". So does a part with no "=" (`?Bob+Smith`).
     * A name is read once as a browser would write it (a "+" or "%40") and has
     * any e-mail address replaced by "[address]". The PATH is treated the same
     * way one "/" part at a time, so `/unsubscribe/a@b.co/x` becomes
     * `/unsubscribe/[address]/x` and the rest of the path stays readable.
     *
     * WHAT WAS HERE BEFORE: only e-mail addresses were cut from the query, so
     * a NAME typed into a search box was stored, e-mailed and sent to the
     * outside monitoring service, on a row that names no person and so that no
     * erasure can find.
     *
     * WHAT IT CANNOT SEE, said plainly:
     *   - a name, a telephone number or anything else written in the PATH is
     *     kept (only e-mail addresses are taken out of it);
     *   - in a path part or a parameter name, an address encoded up to
     *     ADDRESS_EXTRA_LOOKS further times is found (#1119) and the whole
     *     part becomes "[address]"; one encoded more often than that is not
     *     recognised, nor is one with no dot after the @;
     *   - a name typed as a parameter NAME is kept;
     *   - a value of 1 to 5 digits is kept, whatever it stood for.
     * It does not clean rows written before this change.
     *
     * @param string $address A path with its query, as $_SERVER['REQUEST_URI'] holds it.
     */
    public static function recordableAddress(string $address): string
    {
        $address = self::withoutJobToken($address);

        // A "#" part is never sent by a browser, but a program may send one.
        // It can hold anything typed, so it is dropped.
        $address = substr($address, 0, strcspn($address, '#'));

        $query      = '';
        $queryStart = strpos($address, '?');
        if ($queryStart !== false) {
            $query   = substr($address, $queryStart);
            $address = substr($address, 0, $queryStart);
        }

        // 🛤️ The path, one "/" part at a time.
        $segments = explode('/', $address);
        foreach ($segments as $i => $segment) {
            $segments[$i] = self::cleanedAddressPart($segment, true);
        }
        $path = implode('/', $segments);

        // ❓ The query: names kept, values only where empty or a short number,
        // rebuilt by hand from the original pairs (http_build_query would
        // reorder and re-encode all of them).
        if ($query !== '') {
            $pairs = explode('&', substr($query, 1));
            foreach ($pairs as $i => $pair) {
                $equals = strpos($pair, '=');
                if ($equals === false) {
                    // A bare part may be the typed words themselves.
                    $pairs[$i] = $pair === '' ? '' : '[removed]';
                    continue;
                }
                $value = substr($pair, $equals + 1);
                if ($value !== '' && preg_match('/\A[0-9]{1,5}\z/', $value) !== 1) {
                    $value = '[removed]';
                }
                $pairs[$i] = self::cleanedAddressPart(substr($pair, 0, $equals), false) . '=' . $value;
            }
            $query = '?' . implode('&', $pairs);
        }

        return $path . $query;
    }

    /**
     * How many MORE times a part of an address is decoded, only to LOOK for an
     * e-mail address encoded more than once (`%2540`, #1119). A small fixed
     * number, so a long chain of `%2525...` cannot make this do unbounded work.
     */
    private const ADDRESS_EXTRA_LOOKS = 3;

    /**
     * One piece of an address (a path part, a parameter name or a value): read
     * once as written on the wire, cleaned by withoutAddresses(), and put back
     * only if that changed it. Anything else keeps its original bytes.
     *
     * The extra decoding below is for DETECTION only: what it decodes is never
     * stored. When an address shows up only after decoding again, the bytes it
     * sits in cannot be cut out of the original, so the whole part goes.
     */
    private static function cleanedAddressPart(string $part, bool $isPath): string
    {
        if ($part === '') {
            return $part;
        }
        $decoded = $isPath === true ? rawurldecode($part) : urldecode($part);
        $cleaned = self::withoutAddresses($decoded);

        // Asked of the decoded text, not the cleaned one: "[address]" left by
        // the cleaning would sit against an encoded "@" and hide the second
        // address beside it. A part that changes again when decoded and holds
        // an address at that depth goes whole.
        $look = $decoded;
        for ($i = 0; $i < self::ADDRESS_EXTRA_LOOKS; $i++) {
            $next = rawurldecode($look);
            if ($next === $look) {
                break;
            }
            if (self::withoutAddresses($next) !== $next) {
                return '[address]';
            }
            $look = $next;
        }

        if ($cleaned === $decoded) {
            return $part;
        }

        // The marker is written with its square brackets showing, because a
        // person reading the error list should see "[address]" and not
        // "%5Baddress%5D". Anything else the cleaning left is encoded.
        return str_replace(['%5Baddress%5D'], ['[address]'], rawurlencode($cleaned));
    }

    /** The address THIS request asked for, as it may be recorded: see recordableAddress(). */
    private static function requestAddress(): string
    {
        return self::recordableAddress((string) ($_SERVER['REQUEST_URI'] ?? ''));
    }

    private static function requestHeaders(): array
    {
        if (function_exists('getallheaders') === true) {
            $headers = getallheaders();
        } else {
            // Fallback for non-Apache SAPIs
            $headers = [];
            foreach ($_SERVER as $name => $value) {
                if (str_starts_with($name, 'HTTP_') === true) {
                    $key           = str_replace('_', '-', substr($name, 5));
                    $headers[$key] = $value;
                }
            }
        }
        return self::redactSensitiveHeaders($headers);
    }

    /**
     * 🔒 Redact credential-bearing headers before they are persisted to
     * tblActivityLogs / tblErrors / DbBackup snapshots. Bearer tokens,
     * session cookies, CSRF tokens and API keys must never land in plain
     * text in logs. The session itself is dealt with separately: a record
     * keeps a fingerprint of its identifier and a short list of facts, never
     * the session (#622, see sessionFingerprint() and sessionFacts()).
     *
     *
     * 🔗 THE ADDRESS THE BROWSER CAME FROM (the "Referer" header) is kept, but
     * only up to its "?" (#580). WHAT WAS WRONG: a password-reset link is an
     * address with the secret after the "?". When the reset form was sent and
     * refused (passwords that differ, one too weak, an expired form), the
     * browser named the page it came from, and this stored the whole link in
     * tblActivityLogs: unused and still good for the rest of its hour, to
     * anybody who could read that table or a backup of it. Found by running
     * it on 12 October 2026. The page a request came from is still worth
     * knowing; what follows the "?" (or a "#") is not, on any page.
     *
     * WHAT THIS CANNOT DO: it does not clean rows already written. A link
     * stored before this change stays there until it is used or runs out.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private static function redactSensitiveHeaders(array $headers): array
    {
        static $sensitive = ['authorization', 'cookie', 'x-csrf-token', 'x-api-key'];
        foreach ($headers as $name => $value) {
            $lower = strtolower((string) $name);
            if (in_array($lower, $sensitive, true) === true) {
                $headers[$name] = '[redacted]';
            } elseif ($lower === 'referer' || $lower === 'origin') {
                // strcspn(): how many characters come before the first "?" or "#".
                // The query is dropped whole (#580, stricter than cleaning it:
                // a search the member typed on the PREVIOUS page, #1096, is
                // in it too). What is left is the scheme, host and path; the
                // path goes through recordableAddress() so an address written
                // into it is "[address]" (#1096).
                $kept  = substr((string) $value, 0, strcspn((string) $value, '?#'));
                $split = strpos($kept, '://');
                $slash = $split === false ? false : strpos($kept, '/', $split + 3);
                if ($slash === false) {
                    $headers[$name] = self::withoutAddresses($kept);
                } else {
                    $headers[$name] = substr($kept, 0, $slash) . self::recordableAddress(substr($kept, $slash));
                }
            } else {
                // Any other header's value can quote an address too (a
                // "From" or "X-Forwarded-..." line, a custom header): #1096.
                $headers[$name] = self::withoutAddresses((string) $value);
            }
        }
        return $headers;
    }

    /**
     * 🌐 The visitor's address, as written into the activity log, the audit
     * trail and the error log.
     *
     * -------------------------------------------------------------------------
     * WHAT WAS WRONG BEFORE
     * -------------------------------------------------------------------------
     * This used to believe the CF-Connecting-IP header, and failing that the
     * first entry of X-Forwarded-For, on EVERY request, from anybody. Only when
     * neither header was sent did it use the address the web server itself
     * saw (REMOTE_ADDR). A request header is just text the visitor types, so
     * anybody could put any address they liked on every log row about them.
     *
     * That was more than untidy logs. The sign-in lockout counts failed
     * attempts per address by reading tblActivityLogs.visitorIP — which is
     * filled in HERE. RateLimiter::clientIp() had already been fixed to stop
     * believing those headers, but the rows it counts were still written with
     * whatever address the visitor chose. So the two disagreed: a visitor who
     * sent a made-up CF-Connecting-IP had their failures filed under the
     * made-up address, while the lockout looked for failures under their real
     * one, found none, and never locked them out.
     *
     * -------------------------------------------------------------------------
     * WHAT IT DOES NOW
     * -------------------------------------------------------------------------
     * It asks RateLimiter::clientIp(), the one place that decides a visitor's
     * address, so what is logged and what the lockout counts are always the
     * same address. A forwarded header is believed only when it arrives from a
     * machine listed in the portal.trustedProxies setting; the full rules are
     * beside RateLimiter::getClientIp().
     *
     * -------------------------------------------------------------------------
     * WHY IT IS WRAPPED SO CAREFULLY
     * -------------------------------------------------------------------------
     * The logger is what runs while things are going wrong — from the PHP
     * error handler, the exception handler, and after a database failure. So:
     *
     *   1. It never throws. Anything RateLimiter throws is caught here, because
     *      an exception escaping from inside the error handler would replace
     *      the problem being recorded with a new one.
     *   2. It does not need a working database. RateLimiter reads its proxy
     *      settings from the database but catches every failure itself, and
     *      then trusts no header at all. If even that goes wrong, this uses the
     *      web server's address.
     *   3. It cannot go round in a circle. RateLimiter reads its proxy
     *      settings while working out the address. If anything in that read
     *      ever writes to the log — a "could not read the proxy settings" line
     *      is exactly what somebody might reasonably add — the logger would call
     *      this, this would ask RateLimiter again, RateLimiter would read the
     *      settings again (it only remembers them once a read has finished),
     *      and so on without end. So while one lookup is under way
     *      ($lookingUp), a second call does not start another; it answers with
     *      the web server's address straight away.
     *      Nothing inside RateLimiter writes to the log today, so this guards
     *      against a future change rather than curing a loop that happens now.
     *      A PHP WARNING raised during that read does not loop even without
     *      the guard, because PHP does not call the error handler again while
     *      the handler is still running. Both behaviours were checked on
     *      13 September 2026 with PHP 8.5.10: with the guard removed, a log
     *      call from inside the read nested until the test stopped it; with the
     *      guard in place it logged once and carried on.
     *      $lookingUp belongs to this one method and lasts for the whole
     *      request; `finally` puts it back however the lookup ends.
     *
     * The fallback is NEVER a header. Falling back to CF-Connecting-IP or
     * X-Forwarded-For would bring back the fault above, only less often.
     *
     * -------------------------------------------------------------------------
     * WHAT THIS CANNOT DO
     * -------------------------------------------------------------------------
     * When the proxy settings cannot be read, a site that genuinely sits behind
     * Cloudflare or a load balancer logs that machine's address instead of the
     * visitor's. That is the safe way round, and it is the same address the
     * lockout uses at that moment. RateLimiter remembers that failed read for
     * the rest of the request, so later lookups in the same request get the
     * same answer — also on purpose, so the log and the lockout keep agreeing.
     *
     * @return string The visitor's address, or '0.0.0.0' when there is none
     *                (outside a web request).
     */
    private static function clientIp(): string
    {
        static $lookingUp = false;

        $fallback = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

        // 🔁 Already inside a lookup (the logger was called from somewhere
        //    inside RateLimiter's own lookup)? Do not start another one.
        if ($lookingUp === true) {
            return $fallback;
        }

        $lookingUp = true;
        try {
            return RateLimiter::clientIp();
        } catch (Throwable $ignored) {
            // 🛟 RateLimiter could not answer. Use the connection's own
            //    address, never a header.
            return $fallback;
        } finally {
            $lookingUp = false;
        }
    }
}
