<?php
// Path: _core/RememberedSignIn.php
/**
 * -----------------------------------------------------------------------------
 * Staying signed in on one browser, for a rolling number of days 🔐 (D-286, D-289)
 * -----------------------------------------------------------------------------
 * The ONE place a "stay signed in" browser is issued, restored, rotated, ended
 * and counted, and the ONE place that names its cookie and its table. Nothing
 * else under `web/` reads or writes `tblRememberedSignIn`, except the stated
 * exceptions: the erasure, the account merge, the data copy and the nightly
 * clear-out, which only delete or list.
 *
 * THE IDEA IN FIVE LINES
 *   - A member ticks a box when signing in (only drawn while the period in force
 *     is above 0; it ships as 0 = OFF). When that sign-in is COMPLETE, the
 *     browser is given a long random cookie, `portal_ss`; the database keeps
 *     only a SHA-256 hash of it.
 *   - The PHP session is unchanged: a browser-lifetime cookie. A page opened with
 *     no session but with this cookie starts a session through
 *     `Auth::beginSessionFor()`, swaps the cookie for a new one, and sends the
 *     browser back to the same address.
 *   - THE ROW CARRIES THE ACCOUNT'S `signInVersion`. Everything that ends sessions
 *     (password change or reset, sign everybody out, offboarding, merge, the
 *     emergency button, a whole restore) already moves that number, so it ends
 *     every remembered browser too, with no new code on those pages.
 *   - A session started this way is MARKED RESTORED and is never a fresh sign-in.
 *     `wasRestored()` says so; `SelfServicePassword::recentlyProvedThemselves()`
 *     says whether somebody really has signed in lately. They are different
 *     questions and this class never records a proof.
 *   - Whose period applies is the SMALLEST of the installation's and that of every
 *     organisation the member actively belongs to, worked out again at every use
 *     (no clean-up job is needed when somebody lowers it).
 *
 * THE COOKIE. `portal_ss` = `<selector>.<secret>`: 32 hex characters, a dot,
 * 64 hex characters. The selector finds the row; the secret proves it. Stored:
 * the SHA-256 of the secret (256 random bits, so a slow password hash would add
 * nothing), compared with `hash_equals()`. HttpOnly, `Secure` by the same rule
 * as the session cookie, path `/`, no domain. SameSite=Lax and NOT Strict:
 * Strict is not sent when somebody follows a link from an e-mail, which is the
 * commonest way in. Anything that is not text of exactly that shape is ignored
 * before any query (a request may send a list).
 *
 * WHAT IS NEVER STORED, LOGGED OR SHOWN: the secret, the selector, a hash, a
 * network address, the raw browser text. The browser label comes from a short
 * fixed list ("Firefox on Windows"). Activity records use fixed words, the
 * row's number and the account in `userID`.
 *
 * COPIED COOKIES AND ROTATION (`verdict()`). A new secret is issued at every
 * restore. A browser reopening eight tabs sends the same old cookie eight
 * times and a phone can lose the answer that carried the new one, so the
 * textbook rule "an old token means theft" would sign honest people out. The
 * table is in `verdict()`; read it there. What it CANNOT do, said plainly: a
 * copy used inside the 60 seconds looks like a second tab, and a thief is only
 * noticed once BOTH holders have used the cookie. There is deliberately no rate
 * limit and no lockout for wrong guesses: the selector has 128 random bits and
 * the secret 256, and counting failures would let one bad cookie lock out a
 * whole office's address.
 *
 * FRESH SIGN-IN (D-289). Sensitive pages (adding a passkey, linking a NEW Microsoft or Google
 * sign-in, two-factor set-up, the e-mail address, deleting the account, the backup pages)
 * ask EVERYBODY for a fresh sign-in, through `SelfServicePassword::recentlyProvedThemselves()`.
 * (An identity already linked to the member is how they prove themselves, so it is never
 * turned away; the rule for a new link is in both OAuth callbacks in `Auth.php`.) `wasRestored()` and
 * `needsFreshSignIn()` here are kept apart from it on purpose: the first says HOW
 * this session began, the second what the page must do about it.
 *
 * A FAILED RESTORE IS NEVER AN ERROR PAGE, and a failed issue never undoes a
 * sign-in. A database not yet upgraded (no table, error 1146) simply means "off".
 * Any other database fault rolls back, writes fixed words to the error log and
 * leaves the person signed out.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/286-stay-signed-in-for-a-rolling-30-days.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class RememberedSignIn
{
    /** The setting: whole days, 0 to 30, 0 = off. One number, not a switch plus a number. */
    public const DAYS_KEY = 'auth.staySignedIn.days';
    /** Shipped OFF. */
    public const DAYS_DEFAULT = 0;
    /** The most any installation may allow; also how long the nightly clear-out waits. */
    public const DAYS_HARD_MAX = 30;

    /** Browsers one member may have kept signed in at once; the one used longest ago makes room. */
    public const MAX_PER_MEMBER = 10;
    /** A copy of the old secret sent this soon after it was replaced is "another tab of the same browser". */
    public const SAME_BROWSER_SECONDS = 60;
    /** A page view in a live session moves the row's "last used" at most this often. */
    public const TOUCH_EVERY_SECONDS = 3600;

    /** The cookie that carries `<selector>.<secret>`. */
    public const COOKIE = 'portal_ss';
    /** Short-lived guard against a redirect loop: set by a restore, so a browser that drops the session cookie is not sent round for ever. */
    public const GUARD_COOKIE = 'portal_sr';

    /** The sign-in methods that may be remembered. An invitation has no sign-in page, so it is not one. */
    public const VIA = ['password', 'microsoft', 'google', 'passkey'];

    // ── The session markers. Only a restore writes them; Auth::beginSessionFor() removes them (P2). ──
    /** True while the session began from a remembered browser. */
    public const SESSION_RESTORED = 'restored_sign_in';
    /** Which row this session belongs to (a number, never a secret). */
    public const SESSION_ROW = 'remembered_id';
    /** When (seconds, the server's clock) the row's "last used" was last moved by this session. */
    public const SESSION_TOUCHED = 'remembered_touched_at';
    /** True until the request AFTER the redirect has confirmed the browser really got the new cookie. */
    public const SESSION_CONFIRM = 'remembered_confirm_pending';

    // ── What verdict() says. ──
    public const V_ROTATE        = 'rotate';
    public const V_SAME_BROWSER  = 'same-browser';
    public const V_ROTATE_AGAIN  = 'rotate-again';
    public const V_ALARM         = 'alarm';

    // ── What tryRestore() says. ──
    public const R_NONE        = 'none';        // no usable cookie: nothing was asked of the database
    public const R_UNKNOWN     = 'unknown';     // well-formed, but no such row: clear the cookie
    public const R_RESTORED    = 'restored';
    public const R_REFUSED     = 'refused';     // a row was found and ended (or may not be used): clear the cookie
    public const R_ALARM       = 'alarm';       // two holders: every row of that member is gone
    public const R_UNAVAILABLE = 'unavailable'; // table missing or a database fault: signed out, nothing else changes

    /** What a person is told when the tick cannot be honoured. Plain words, no names. */
    public const SENTENCE_NOT_ALLOWED = 'Your organisation does not allow staying signed in, so this browser will ask again.';
    public const SENTENCE_GROUP_ROLES = 'Your roles come from your Microsoft or Google group and are only read when you sign in, so this browser will ask again.';
    public const SENTENCE_FAILED      = 'Staying signed in could not be set up just now, so this browser will ask again. You are signed in as usual.';

    // =========================================================================
    // 📏 The period
    // =========================================================================

    /**
     * 🪧 Should the sign-in page draw the tick? True while the period in force
     * for the organisation of THIS address is above 0 (the installation's
     * figure held to by the organisation's own). Nobody is known at that point,
     * so this is only an offer: `issue()` works the member's real period out.
     */
    public static function offeredHere(): bool
    {
        try {
            return SettingLimit::effective(self::DAYS_KEY, self::DAYS_DEFAULT, self::DAYS_HARD_MAX) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 📆 How many days THIS member may stay signed in: the smallest of the
     * installation's and every organisation they actively belong to. 0 = no,
     * and ANY fault (an unreadable list or row) is 0: allowing less is
     * recoverable, allowing more is not.
     *
     * Read live from the database each time, never from the request's snapshot,
     * so lowering it or switching it off takes effect at the next restore and
     * no clean-up job is needed. An organisation with no figure follows the
     * installation; one with a figure may hold itself lower, never higher
     * (`SettingLimit::cappedForSite()`). "Belongs" is `Site::organisationsFor()`:
     * an active membership in an active organisation, and a root administrator
     * belongs to every active one.
     */
    public static function daysFor(\mysqli $db, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        try {
            $organisations = Site::organisationsFor($userId, $db);
            if ($organisations === []) {
                return 0;
            }
            $installation = SettingLimit::ceilingFrom(
                SettingLimit::storedAtLevel($db, self::DAYS_KEY, null),
                self::DAYS_DEFAULT,
                self::DAYS_HARD_MAX
            );
            $days = $installation;
            foreach ($organisations as $organisation) {
                $own = SettingLimit::storedAtLevel($db, self::DAYS_KEY, (int) $organisation['siteID']);
                if ($own === null) {
                    continue; // follows the installation
                }
                // A stored figure that is not a plain number is unreadable, and unreadable is 0.
                $number = preg_match('/^\d{1,9}$/', trim($own)) === 1 ? (int) trim($own) : 0;
                // The installation's figure was read LIVE just above, so the organisation is held to it here rather
                // than through `SettingLimit::cappedForSite()`, which reads the request's start-up snapshot.
                $days = min($days, min($number, self::DAYS_HARD_MAX));
            }

            return max(0, min($days, self::DAYS_HARD_MAX));
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 🧑‍🤝‍🧑 Do Microsoft or Google GROUPS decide this member's roles (or whether they may sign in) in any
     * organisation they belong to? Then a remembered browser would keep a role for weeks that the group has
     * since taken away, because groups are only read at a real sign-in (D-289). Any fault counts as yes.
     */
    public static function groupsDecideAccess(\mysqli $db, int $userId, string $via): bool
    {
        if ($via !== 'microsoft' && $via !== 'google') {
            return false;
        }
        try {
            foreach (Site::organisationsFor($userId, $db) as $organisation) {
                $siteId = (int) $organisation['siteID'];
                if ($via === 'microsoft') {
                    if (SsoGroupRoles::modeFor($db, $siteId, SsoGroupRoles::PROVIDER_MS) === SsoGroupRoles::MODE_ON
                        || SsoGroupGate::isOn($db, $siteId) === true) {
                        return true;
                    }
                } elseif (SsoGroupRoles::modeFor($db, $siteId, SsoGroupRoles::PROVIDER_GOOGLE) === SsoGroupRoles::MODE_ON) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable) {
            return true;
        }
    }

    // =========================================================================
    // 🎟️ Issuing
    // =========================================================================

    /**
     * 🎟️ Remember this browser. Call it only once a sign-in is COMPLETE (after any
     * two-factor code) and the person ticked the box. It never throws and never
     * undoes the sign-in.
     *
     * @param \mysqli  $db            The connection to write through.
     * @param int      $userId        The account that has just signed in.
     * @param string   $via           One of VIA.
     * @param bool     $twoStepPassed True when that sign-in passed a two-factor code or a trusted device excused it.
     * @param int|null $signInVersion The number the SESSION is signed in under (so a password changed during a
     *                                slow sign-in leaves a dead row, not a live one). Null reads the session's
     *                                own, and failing that the account's.
     *
     * @return string '' when the browser is remembered (or the feature is not in use at all, quietly); otherwise
     *                a plain sentence for the person to read.
     */
    public static function issue(\mysqli $db, int $userId, string $via, bool $twoStepPassed, ?int $signInVersion = null): string
    {
        if ($userId <= 0 || in_array($via, self::VIA, true) === false) {
            return self::SENTENCE_FAILED;
        }
        $days = self::daysFor($db, $userId);
        if ($days <= 0) {
            return self::SENTENCE_NOT_ALLOWED;
        }
        if (self::groupsDecideAccess($db, $userId, $via) === true) {
            return self::SENTENCE_GROUP_ROLES;
        }

        try {
            $version = $signInVersion ?? self::versionOfSession() ?? self::versionOfAccount($db, $userId) ?? 0;
            $made    = self::insertRow($db, $userId, $via, $twoStepPassed, $version, self::browserLabelFrom((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')));
            if ($made === null) {
                return self::SENTENCE_FAILED;
            }
        } catch (\mysqli_sql_exception $e) {
            if ($e->getCode() === 1146) {
                return ''; // the upgrade that adds the table has not run: the feature is off, quietly
            }
            self::recordFault('issue');

            return self::SENTENCE_FAILED;
        } catch (\Throwable) {
            self::recordFault('issue');

            return self::SENTENCE_FAILED;
        }

        self::sendCookie($made['cookie'], time() + $days * 86400);
        self::activity('RememberedSignInStarted', $made['id'], $userId);

        return '';
    }

    /**
     * 🗄️ Write the row, under the account's own row lock (the order a merge and a password change use, so
     * nothing can deadlock), making room first when the member already has MAX_PER_MEMBER. A browser re-ticking
     * replaces its own earlier row rather than adding a second.
     *
     * @return array{cookie: string, id: int}|null Null when the account is not there or not switched on.
     */
    private static function insertRow(\mysqli $db, int $userId, string $via, bool $twoStepPassed, int $version, string $label): ?array
    {
        $selector = bin2hex(random_bytes(16));
        $secret   = bin2hex(random_bytes(32));
        $hash     = hash('sha256', $secret);
        $passed   = $twoStepPassed === true ? 1 : 0;

        $db->begin_transaction();
        try {
            $account = $db->prepare('SELECT `isActive` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE');
            $account->bind_param('i', $userId);
            $account->execute();
            $row = $account->get_result()->fetch_assoc();
            $account->close();
            if ($row === null || (int) $row['isActive'] !== 1) {
                $db->rollback();

                return null;
            }

            // This browser's own earlier row (the person is ticking again): replace it, never keep two.
            $mine = self::parseCookie($_COOKIE[self::COOKIE] ?? null);
            if ($mine !== null) {
                $drop = $db->prepare('DELETE FROM `tblRememberedSignIn` WHERE `selector` = ? AND `userID` = ?');
                $drop->bind_param('si', $mine['selector'], $userId);
                $drop->execute();
                $drop->close();
            }

            $count = $db->prepare('SELECT COUNT(*) AS `n` FROM `tblRememberedSignIn` WHERE `userID` = ?');
            $count->bind_param('i', $userId);
            $count->execute();
            $have = (int) ($count->get_result()->fetch_assoc()['n'] ?? 0);
            $count->close();
            $excess = $have - (self::MAX_PER_MEMBER - 1);
            if ($excess > 0) {
                $old = $db->prepare('DELETE FROM `tblRememberedSignIn` WHERE `userID` = ? ORDER BY `lastUsedAtUtc` ASC, `rememberedID` ASC LIMIT ?');
                $old->bind_param('ii', $userId, $excess);
                $old->execute();
                $old->close();
            }

            $insert = $db->prepare(
                'INSERT INTO `tblRememberedSignIn` (`userID`, `selector`, `secretHash`, `signInVersion`, `twoStepPassed`, `via`, `browserLabel`, `createdAtUtc`, `lastUsedAtUtc`) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            $insert->bind_param('issiiss', $userId, $selector, $hash, $version, $passed, $via, $label);
            $insert->execute();
            $id = (int) $db->insert_id;
            $insert->close();
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable) {
                // nothing more can be done
            }
            throw $e;
        }

        return ['cookie' => $selector . '.' . $secret, 'id' => $id];
    }

    // =========================================================================
    // 🔁 Restoring
    // =========================================================================

    /**
     * 🔁 Called ONCE per request by `index.php`, on the line after
     * `Auth::ensureSession()` (that wiring is a later package). Does nothing at all, and
     * asks the database nothing, unless the request carries the cookie or the session
     * carries a marker. It may redirect and exit.
     *
     * A restore is tried only when ALL hold: a GET opening a page (not a picture, poll,
     * `api/`, `cron/` or the service worker), no `Authorization` header (API keys are
     * untouched), nobody is signed in or part-way through signing in or at a kiosk, the
     * portal is not closed for an upgrade or an emergency, and it is not a public-door
     * request. A POST is never restored: its form token died with the session.
     *
     * With a live session it instead CONFIRMS the new cookie arrived (once) and moves
     * the row's "last used" on, at most once an hour.
     */
    public static function atStartOfRequest(\mysqli $db): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $hasCookie = isset($_COOKIE[self::COOKIE]);
        $marked    = isset($_SESSION[self::SESSION_ROW]);
        if ($hasCookie === false && $marked === false) {
            return; // the early exit that costs nothing for everybody who never ticked
        }
        if (self::isPageOpening() === false) {
            return;
        }

        if (isset($_SESSION['user_id']) === true) {
            if ($marked === true) {
                self::confirmAndTouch($db);
            }

            return;
        }
        if ($hasCookie === false) {
            return;
        }
        // Somebody part-way through signing in, or at a kiosk, is never replaced by a restore.
        if (isset($_SESSION['2fa_user_id']) === true || isset($_SESSION['kiosk_user_id']) === true) {
            return;
        }
        if (Maintenance::isActive() === true) {
            return; // cookie left alone: the member is still remembered when the portal reopens
        }
        if (isset($_COOKIE[self::GUARD_COOKIE]) === true) {
            return; // a restore was just made and the browser kept no session: answer signed out, never loop
        }

        $result = self::tryRestore($db, $_COOKIE[self::COOKIE]);

        switch ($result['result']) {
            case self::R_RESTORED:
                self::startSessionFrom($db, $result);
                break;
            case self::R_UNKNOWN:
            case self::R_REFUSED:
                self::clearCookie();
                break;
            case self::R_ALARM:
                self::clearCookie();
                Auth::noteSignedOutBecauseCookieReplayed(); // said on the sign-in page, once
                break;
            default:
                break; // none or unavailable: stay signed out, change nothing
        }
    }

    /**
     * 🔁 The restore itself, with no session, cookie or redirect in it, so it can be driven by a test.
     * Takes the cookie value as sent. One transaction; the account row is locked FIRST and the token row
     * second (the order a merge and a password change use).
     *
     * @return array{result: string, userId: int, version: int, name: string, email: string, rememberedId: int, newCookie: ?string, days: int}
     */
    public static function tryRestore(\mysqli $db, mixed $cookieValue): array
    {
        $out = ['result' => self::R_NONE, 'userId' => 0, 'version' => 0, 'name' => '', 'email' => '', 'rememberedId' => 0, 'newCookie' => null, 'days' => 0];

        $parts = self::parseCookie($cookieValue);
        if ($parts === null) {
            return $out;
        }
        $presentedHash = hash('sha256', $parts['secret']);

        try {
            // 1. Who owns this selector? (Unlocked: only to learn which account to lock first.) This read is made
            // BEFORE the transaction opens, on purpose: a plain read inside it would fix the transaction's view of
            // the data, and on a database that refuses a locking read of a row changed since that view (MariaDB
            // 11.6 and later, innodb_snapshot_isolation on by default) the FOR UPDATE below would then fail and a
            // tab opened together with others would be sent to the sign-in page (second check, finding A).
            $find = $db->prepare('SELECT `userID` FROM `tblRememberedSignIn` WHERE `selector` = ?');
            $find->bind_param('s', $parts['selector']);
            $find->execute();
            $found = $find->get_result()->fetch_assoc();
            $find->close();
            if ($found === null) {
                $out['result'] = self::R_UNKNOWN;

                return $out;
            }
            $userId = (int) $found['userID'];

            $db->begin_transaction();

            // 2. The account row, then the token row, both locked and read again.
            $account = $db->prepare('SELECT `isActive`, `signInVersion`, `totpEnabled`, `fullName`, `emailAddress` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE');
            $account->bind_param('i', $userId);
            $account->execute();
            $user = $account->get_result()->fetch_assoc();
            $account->close();

            // The two ages are worked out in THIS statement, which reads the row as it is NOW (a locking read). A
            // separate plain SELECT would answer from the transaction's older view, so a tab that waited for the
            // lock would see yesterday's "replaced at" time, miss the 60-second allowance and replace the secret
            // again (D-286 check, finding 2).
            $token = $db->prepare('SELECT *, TIMESTAMPDIFF(SECOND, `lastUsedAtUtc`, UTC_TIMESTAMP()) AS `idleSecondsNow`, TIMESTAMPDIFF(SECOND, `rotatedAtUtc`, UTC_TIMESTAMP()) AS `rotatedSecondsNow` FROM `tblRememberedSignIn` WHERE `selector` = ? FOR UPDATE');
            $token->bind_param('s', $parts['selector']);
            $token->execute();
            $row = $token->get_result()->fetch_assoc();
            $token->close();
            if ($row === null) {
                $db->rollback();
                $out['result'] = self::R_UNKNOWN;

                return $out;
            }
            $rowId = (int) $row['rememberedID'];

            // 3. Refusals. Each ENDS the row, because none of them can come right again by waiting.
            $refuse = static function () use ($db, $rowId, $userId, &$out): array {
                $del = $db->prepare('DELETE FROM `tblRememberedSignIn` WHERE `rememberedID` = ?');
                $del->bind_param('i', $rowId);
                $del->execute();
                $del->close();
                $db->commit();
                self::activity('RememberedSignInEnded', $rowId, $userId);
                $out['result'] = self::R_REFUSED;

                return $out;
            };

            // Not there or switched off, and a sign-in number that differs (or cannot be read: unlike a live
            // session, a row FAILS CLOSED when the column is missing, because nothing else would end it).
            if ($user === null || (int) $user['isActive'] !== 1 || $user['signInVersion'] === null
                || (int) $user['signInVersion'] !== (int) $row['signInVersion']) {
                return $refuse();
            }
            $idleSeconds = (int) $row['idleSecondsNow'];
            $days        = self::daysFor($db, $userId);
            if ($days <= 0 || $idleSeconds > $days * 86400) {
                return $refuse();
            }
            if ((int) $row['twoStepPassed'] !== 1 && (int) $user['totpEnabled'] === 1) {
                return $refuse(); // two-factor was switched on after that sign-in
            }
            if ((string) $row['via'] === 'password' && self::mustChoosePassword($db, $userId) === true) {
                return $refuse(); // everybody was asked for a new password and this account has not chosen one
            }
            if (self::groupsDecideAccess($db, $userId, (string) $row['via']) === true) {
                return $refuse(); // groups were switched on since: roles must be read at a real sign-in
            }

            // 4. The secret: which one was sent, and what that means (the table in verdict()).
            $match = 'other';
            $isCurrent  = hash_equals((string) $row['secretHash'], $presentedHash);
            $isPrevious = $row['previousHash'] !== null && hash_equals((string) $row['previousHash'], $presentedHash);
            if ($isCurrent === true) {
                $match = 'current';
            } elseif ($isPrevious === true) {
                $match = 'previous';
            }
            $rotatedAgo = $row['rotatedAtUtc'] === null ? null : (int) $row['rotatedSecondsNow'];
            $verdict = self::verdict([
                'match'             => $match,
                'rotatedAgoSeconds' => $rotatedAgo,
                'confirmed'         => $row['confirmedAtUtc'] !== null,
            ]);

            if ($verdict === self::V_ALARM) {
                // Two holders (or a copy that has fallen behind): end every browser of this member, here and now.
                $gone = $db->prepare('DELETE FROM `tblRememberedSignIn` WHERE `userID` = ?');
                $gone->bind_param('i', $userId);
                $gone->execute();
                $gone->close();
                Auth::endOtherSessionsOf($db, $userId);
                // Trusted devices (two-factor) are cancelled by the one method that does it; it writes through the
                // portal's own connection, the same one as $db.
                Auth::revokeAllTrustedDevices($userId);
                $db->commit();
                self::activity('RememberedSignInReplayed', $rowId, $userId);
                $out['result'] = self::R_ALARM;

                return $out;
            }

            // 5. Restore. A new secret except for "another tab of the same browser".
            $version = (int) $row['signInVersion'];
            if ($verdict === self::V_SAME_BROWSER) {
                $up = $db->prepare('UPDATE `tblRememberedSignIn` SET `lastUsedAtUtc` = UTC_TIMESTAMP() WHERE `rememberedID` = ? AND `signInVersion` = ?');
                $up->bind_param('ii', $rowId, $version);
            } else {
                // `previousHash` is the secret just PRESENTED, not the one being replaced. They differ only on
                // the "answer was lost" line, and there the replaced one must fall out of the row so whoever
                // holds it raises the alarm. `confirmedAtUtc` goes back to empty until the browser proves the
                // new cookie arrived.
                $newSecret = bin2hex(random_bytes(32));
                $newHash   = hash('sha256', $newSecret);
                $up = $db->prepare(
                    'UPDATE `tblRememberedSignIn` SET `secretHash` = ?, `previousHash` = ?, `rotatedAtUtc` = UTC_TIMESTAMP(), '
                    . '`confirmedAtUtc` = NULL, `lastUsedAtUtc` = UTC_TIMESTAMP() WHERE `rememberedID` = ? AND `signInVersion` = ?'
                );
                $up->bind_param('ssii', $newHash, $presentedHash, $rowId, $version);
                $out['newCookie'] = $parts['selector'] . '.' . $newSecret;
            }
            $up->execute();
            $up->close();
            // No "did the update change a row" test: a second tab's update inside the same second changes
            // nothing, and that is not a fault. The row was read FOR UPDATE under the account's lock a few
            // lines up, with this very sign-in number, so the update cannot miss it.
            $db->commit();

            $out['result']       = self::R_RESTORED;
            $out['userId']       = $userId;
            $out['version']      = $version;
            $out['name']         = (string) $user['fullName'];
            $out['email']        = (string) $user['emailAddress'];
            $out['rememberedId'] = $rowId;
            $out['days']         = $days;

            return $out;
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable) {
                // nothing more can be done
            }
            if ($e instanceof \mysqli_sql_exception === false || $e->getCode() !== 1146) {
                self::recordFault('restore');
            }

            return ['result' => self::R_UNAVAILABLE, 'userId' => 0, 'version' => 0, 'name' => '', 'email' => '', 'rememberedId' => 0, 'newCookie' => null, 'days' => 0];
        }
    }

    /**
     * ⚖️ The table that says what to do with the secret a browser sent, as a pure function of facts so it is
     * tested without a clock.
     *
     * | Secret sent                                          | Meaning                              | Answer       |
     * |------------------------------------------------------|--------------------------------------|--------------|
     * | the current one                                      | normal                               | rotate       |
     * | the previous one, replaced under 60 seconds ago      | another tab of the same browser      | same-browser |
     * | the previous one, older, never confirmed arrived     | the answer was lost on the way       | rotate-again |
     * | the previous one, older, confirmed                   | two holders                          | alarm        |
     * | anything else                                        | a copy that has fallen behind / guess| alarm        |
     *
     * `rotatedAgoSeconds` is null when the row has never been rotated; a "previous" secret then cannot exist,
     * and a missing figure on a previous match is read as OLD (the stricter answer).
     *
     * @param array{match?: string, rotatedAgoSeconds?: ?int, confirmed?: bool} $facts
     */
    public static function verdict(array $facts): string
    {
        $match = (string) ($facts['match'] ?? 'other');
        if ($match === 'current') {
            return self::V_ROTATE;
        }
        if ($match !== 'previous') {
            return self::V_ALARM;
        }
        $ago = $facts['rotatedAgoSeconds'] ?? null;
        if (is_int($ago) === true && $ago >= 0 && $ago < self::SAME_BROWSER_SECONDS) {
            return self::V_SAME_BROWSER;
        }

        return ($facts['confirmed'] ?? false) === true ? self::V_ALARM : self::V_ROTATE_AGAIN;
    }

    /**
     * 🪪 Begin the session for a restored person, send the new cookie and the loop guard, and send the browser
     * back to the same address. Never calls `SelfServicePassword::recordProof()`: a restored session has proved
     * nothing about who is at the keyboard.
     *
     * @param array{userId: int, version: int, name: string, email: string, rememberedId: int, newCookie: ?string, days: int} $restored
     */
    private static function startSessionFrom(\mysqli $db, array $restored): void
    {
        Auth::beginSessionFor($restored['userId'], $restored['version']);

        $_SESSION['user_id']    = $restored['userId'];
        $_SESSION['user_name']  = $restored['name'];
        $_SESSION['user_email'] = $restored['email'];
        Auth::initSessionSite($restored['userId'], $db);

        $_SESSION[self::SESSION_RESTORED] = true;
        $_SESSION[self::SESSION_ROW]      = $restored['rememberedId'];
        $_SESSION[self::SESSION_TOUCHED]  = time();
        // The request after the redirect carries the new cookie; it fills `confirmedAtUtc`. Left to the hourly
        // write, a thief and the owner could take turns for ever with no alarm.
        $_SESSION[self::SESSION_CONFIRM]  = $restored['newCookie'] !== null;

        if ($restored['newCookie'] !== null) {
            self::sendCookie($restored['newCookie'], time() + $restored['days'] * 86400);
        }
        if (headers_sent() === false) {
            // Thirty seconds: a request that still needs a restore while this is present means the browser is not
            // keeping its session cookie, so the page is answered signed out instead of going round again.
            setcookie(self::GUARD_COOKIE, '1', ['expires' => time() + 30, 'path' => '/', 'secure' => self::isHttps(), 'httponly' => true, 'samesite' => 'Lax']);
            header('Cache-Control: no-store, private');
        }
        self::activity('RememberedSignInUsed', $restored['rememberedId'], $restored['userId']);

        $target = Auth::safeRedirectUrl($_SERVER['REQUEST_URI'] ?? '', Site::url(''));
        if (headers_sent() === false) {
            header('Location: ' . $target, true, 302);
        }
        exit();
    }

    /**
     * ✔️ In a live restored session: (a) the FIRST request after the redirect confirms the browser really got the
     * new cookie, and (b) at most once an hour the row's "last used" moves on and the same cookie is sent again with
     * a new end date. If that update changes no row the row has gone: forget the marker and clear the cookie (the
     * open session is left to its own rules).
     */
    private static function confirmAndTouch(\mysqli $db): void
    {
        $rowId  = (int) ($_SESSION[self::SESSION_ROW] ?? 0);
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($rowId <= 0 || $userId <= 0) {
            return;
        }
        try {
            $parts = self::parseCookie($_COOKIE[self::COOKIE] ?? null);

            if (($_SESSION[self::SESSION_CONFIRM] ?? false) === true) {
                unset($_SESSION[self::SESSION_CONFIRM]);
                if ($parts !== null) {
                    $hash = hash('sha256', $parts['secret']);
                    $confirm = $db->prepare('UPDATE `tblRememberedSignIn` SET `confirmedAtUtc` = UTC_TIMESTAMP() WHERE `rememberedID` = ? AND `userID` = ? AND `secretHash` = ? AND `confirmedAtUtc` IS NULL');
                    $confirm->bind_param('iis', $rowId, $userId, $hash);
                    $confirm->execute();
                    $confirm->close();
                }
            }

            $touched = $_SESSION[self::SESSION_TOUCHED] ?? 0;
            if (is_int($touched) === false || time() - $touched < self::TOUCH_EVERY_SECONDS) {
                return;
            }
            $version = self::versionOfSession() ?? 0;
            $touch = $db->prepare('UPDATE `tblRememberedSignIn` SET `lastUsedAtUtc` = UTC_TIMESTAMP() WHERE `rememberedID` = ? AND `userID` = ? AND `signInVersion` = ?');
            $touch->bind_param('iii', $rowId, $userId, $version);
            $touch->execute();
            $touch->close();
            // Is the row still there, for this account and this sign-in number? (Not "did the update change
            // a row": another tab may have moved the same moment in the same second.)
            $still = $db->prepare('SELECT COUNT(*) AS `n` FROM `tblRememberedSignIn` WHERE `rememberedID` = ? AND `userID` = ? AND `signInVersion` = ?');
            $still->bind_param('iii', $rowId, $userId, $version);
            $still->execute();
            $there = (int) ($still->get_result()->fetch_assoc()['n'] ?? 0);
            $still->close();
            if ($there < 1) {
                unset($_SESSION[self::SESSION_ROW], $_SESSION[self::SESSION_TOUCHED], $_SESSION[self::SESSION_CONFIRM]);
                self::clearCookie();

                return;
            }
            $_SESSION[self::SESSION_TOUCHED] = time();
            $days = self::daysFor($db, $userId);
            if ($parts !== null && $days > 0) {
                self::sendCookie($parts['selector'] . '.' . $parts['secret'], time() + $days * 86400);
            }
        } catch (\Throwable $e) {
            if ($e instanceof \mysqli_sql_exception === false || $e->getCode() !== 1146) {
                self::recordFault('touch');
            }
        }
    }

    // =========================================================================
    // 🚪 Ending
    // =========================================================================

    /**
     * 🚪 Forget THIS browser: delete the row its cookie names, clear the cookie and the session markers.
     *
     * - `$unlessOwnedBy` null (a sign-out): delete whatever the cookie names, and clear it even when it names
     *   nothing, also when no session is left.
     * - `$unlessOwnedBy` a user number (a sign-in): delete only a row that belongs to a DIFFERENT account, so
     *   that when the second person's browser closes the first does not come back. The same person proving who
     *   they are keeps theirs.
     * Never throws; a database not yet upgraded is quietly nothing to do.
     */
    public static function forgetThisBrowser(\mysqli $db, ?int $unlessOwnedBy = null): void
    {
        $parts = self::parseCookie($_COOKIE[self::COOKIE] ?? null);
        if ($unlessOwnedBy === null) {
            unset($_SESSION[self::SESSION_RESTORED], $_SESSION[self::SESSION_ROW], $_SESSION[self::SESSION_TOUCHED], $_SESSION[self::SESSION_CONFIRM]);
        }
        try {
            if ($parts === null) {
                if ($unlessOwnedBy === null && isset($_COOKIE[self::COOKIE]) === true) {
                    self::clearCookie();
                }

                return;
            }
            if ($unlessOwnedBy === null) {
                $del = $db->prepare('DELETE FROM `tblRememberedSignIn` WHERE `selector` = ?');
                $del->bind_param('s', $parts['selector']);
                $del->execute();
                $del->close();
                self::clearCookie();

                return;
            }
            $del = $db->prepare('DELETE FROM `tblRememberedSignIn` WHERE `selector` = ? AND `userID` <> ?');
            $del->bind_param('si', $parts['selector'], $unlessOwnedBy);
            $del->execute();
            $gone = $del->affected_rows;
            $del->close();
            if ($gone > 0) {
                self::clearCookie();
            }
        } catch (\Throwable $e) {
            if ($e instanceof \mysqli_sql_exception === false || $e->getCode() !== 1146) {
                self::recordFault('forget');
            }
        }
    }

    /**
     * 🚪 End every remembered browser of one member. Returns how many rows went. The caller decides whether
     * that also ends open sessions (`Auth::endOtherSessionsOf()` does, and moves the number this class depends
     * on). Does not touch any cookie: the browsers are told when next they come.
     */
    public static function endAllFor(\mysqli $db, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        try {
            $del = $db->prepare('DELETE FROM `tblRememberedSignIn` WHERE `userID` = ?');
            $del->bind_param('i', $userId);
            $del->execute();
            $gone = $del->affected_rows;
            $del->close();
            if ($gone > 0) {
                self::activity('RememberedSignInEndedAll', $gone, $userId);
            }

            return max(0, $gone);
        } catch (\Throwable $e) {
            if ($e instanceof \mysqli_sql_exception === false || $e->getCode() !== 1146) {
                self::recordFault('end-all');
            }

            return 0;
        }
    }

    /**
     * 🧹 The nightly clear-out: rows not used for DAYS_HARD_MAX days, whatever any organisation chose, so the
     * period the privacy catalogue states is true. With `$reallyDelete` false it only counts. A database not yet
     * upgraded answers 0.
     */
    public static function sweep(\mysqli $db, bool $reallyDelete): int
    {
        $where = '`lastUsedAtUtc` < UTC_TIMESTAMP() - INTERVAL ' . self::DAYS_HARD_MAX . ' DAY';
        try {
            if ($reallyDelete === false) {
                return (int) self::scalar($db, 'SELECT COUNT(*) AS `v` FROM `tblRememberedSignIn` WHERE ' . $where);
            }
            $db->query('DELETE FROM `tblRememberedSignIn` WHERE ' . $where);

            return max(0, $db->affected_rows);
        } catch (\mysqli_sql_exception $e) {
            if ($e->getCode() === 1146) {
                return 0;
            }
            throw $e;
        }
    }

    // =========================================================================
    // 👀 Asking about this session and this member
    // =========================================================================

    /** True when THIS session began from a remembered browser rather than from somebody signing in. */
    public static function wasRestored(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE && ($_SESSION[self::SESSION_RESTORED] ?? false) === true;
    }

    /**
     * True when this session was restored AND this person has not signed in for real lately. An ordinary session
     * answers false, so nothing changes for people who never tick. D-289 asks EVERYBODY to sign in afresh on the
     * sensitive pages; those pages use `SelfServicePassword::recentlyProvedThemselves()` and do not need this.
     */
    public static function needsFreshSignIn(int $userId): bool
    {
        return self::wasRestored() === true && SelfServicePassword::recentlyProvedThemselves($userId) === false;
    }

    /**
     * 📋 A member's remembered browsers for their own account page and data copy: label, how they signed in, first
     * and last used (UTC moments as stored) and whether it is THIS browser. Never a selector, a secret or a hash.
     *
     * @return list<array{id: int, label: string, via: string, createdAtUtc: string, lastUsedAtUtc: string, thisBrowser: bool}>
     */
    public static function browsersOf(\mysqli $db, int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $mine = self::parseCookie($_COOKIE[self::COOKIE] ?? null);
        try {
            $stmt = $db->prepare(
                'SELECT `rememberedID`, `selector`, `via`, `browserLabel`, `createdAtUtc`, `lastUsedAtUtc` FROM `tblRememberedSignIn` '
                . 'WHERE `userID` = ? ORDER BY `lastUsedAtUtc` DESC, `rememberedID` DESC'
            );
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'            => (int) $row['rememberedID'],
                'label'         => (string) ($row['browserLabel'] ?? ''),
                'via'           => (string) $row['via'],
                'createdAtUtc'  => (string) $row['createdAtUtc'],
                'lastUsedAtUtc' => (string) $row['lastUsedAtUtc'],
                'thisBrowser'   => $mine !== null && hash_equals((string) $row['selector'], $mine['selector']),
            ];
        }

        return $out;
    }

    // =========================================================================
    // 🧰 Small helpers
    // =========================================================================

    /**
     * 🍪 The cookie's `<selector>.<secret>` as two strings, or null for anything that is not text of exactly that
     * shape. A request chooses the TYPE of what it sends (`portal_ss[]=x`), so a non-string is refused here, before
     * any query.
     *
     * @return array{selector: string, secret: string}|null
     */
    public static function parseCookie(mixed $value): ?array
    {
        if (is_string($value) === false || strlen($value) !== 97) {
            return null;
        }
        if (preg_match('/^([0-9a-f]{32})\.([0-9a-f]{64})$/D', $value, $m) !== 1) {
            return null;
        }

        return ['selector' => $m[1], 'secret' => $m[2]];
    }

    /**
     * 🏷️ A short, fixed-vocabulary label for a browser ("Firefox on Windows"), so no raw browser text is ever
     * stored. The order matters: Edge, Opera and Chrome all say "Chrome", and Chrome says "Safari".
     */
    public static function browserLabelFrom(string $userAgent): string
    {
        $browser = match (true) {
            str_contains($userAgent, 'Edg/') || str_contains($userAgent, 'Edge/') => 'Edge',
            str_contains($userAgent, 'OPR/') || str_contains($userAgent, 'Opera') => 'Opera',
            str_contains($userAgent, 'Firefox/') || str_contains($userAgent, 'FxiOS/') => 'Firefox',
            str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'CriOS/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => 'A browser',
        };
        $system = match (true) {
            str_contains($userAgent, 'iPhone') => 'iPhone',
            str_contains($userAgent, 'iPad') => 'iPad',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS X') || str_contains($userAgent, 'Macintosh') => 'Mac',
            str_contains($userAgent, 'CrOS') => 'ChromeOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => '',
        };

        return $system === '' ? $browser : $browser . ' on ' . $system;
    }

    /** Is this a person opening a page (as opposed to a picture, a poll, `api/`, `cron/` or the service worker)? */
    private static function isPageOpening(): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return false;
        }
        if (ApiAuth::authorizationHeader() !== '') {
            return false;
        }
        if (Site::isDoorRequest() === true) {
            return false;
        }
        $dest = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? null;
        if (is_string($dest) === true) {
            // A page opened while the portal's own service worker is in control reaches the server as
            // dest `empty` with mode `navigate` (measured in real Chrome): the worker re-fetches it. A script's
            // fetch()/XHR cannot claim mode `navigate`, so that pair is a page opening too. Everything else
            // (images, scripts, frames, cors / same-origin / no-cors modes) is refused.
            $mode = $_SERVER['HTTP_SEC_FETCH_MODE'] ?? null;
            $isPage = $dest === 'document' || ($dest === 'empty' && $mode === 'navigate');
            if ($isPage === false) {
                return false;
            }
        } elseif (isset($_SERVER['HTTP_SEC_FETCH_MODE']) === false) {
            // A browser that sends no Sec-Fetch-* headers: ask what it accepts.
            $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
            if (is_string($accept) === false || str_contains($accept, 'text/html') === false) {
                return false;
            }
        } else {
            return false;
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if (preg_match('#(^|/)(api|cron)(/|$)#', $path) === 1 || preg_match('#(^|/)assets/kiosk#', $path) === 1
            || preg_match('#(^|/)logout/?$#', $path) === 1) {
            return false;
        }

        return true;
    }

    /** Has everybody been asked for a new password and this account has not chosen one yet? (Auth is the one file that names the flag.) */
    private static function mustChoosePassword(\mysqli $db, int $userId): bool
    {
        return Auth::accountMustChooseNewPassword($db, $userId);
    }

    /** One number out of a statement that holds no request text. Used only with integers the caller already holds. */
    private static function scalar(\mysqli $db, string $sql): mixed
    {
        $result = $db->query($sql);

        return $result->fetch_assoc()['v'] ?? 0;
    }

    /** The number this SESSION is signed in under, or null when it holds none. */
    private static function versionOfSession(): ?int
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        // `Auth::SIGN_IN_VERSION_KEY` is private; the entry is read by its fixed name.
        $value = $_SESSION['sign_in_version'] ?? null;

        return is_int($value) === true ? $value : null;
    }

    /** The account's number now, or null when it cannot be read. */
    private static function versionOfAccount(\mysqli $db, int $userId): ?int
    {
        try {
            $stmt = $db->prepare('SELECT `signInVersion` FROM `tblUsers` WHERE `userID` = ?');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            return $row === null ? null : (int) $row['signInVersion'];
        } catch (\Throwable) {
            return null;
        }
    }

    private static function isHttps(): bool
    {
        return isset($_SERVER['HTTPS']) === true && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '';
    }

    /** Send the cookie. Skipped when headers have already gone (a test, or output started). */
    private static function sendCookie(string $value, int $expires): void
    {
        if (headers_sent() === true) {
            return;
        }
        setcookie(self::COOKIE, $value, [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function clearCookie(): void
    {
        if (headers_sent() === true) {
            return;
        }
        setcookie(self::COOKIE, '', [
            'expires'  => time() - 42000,
            'path'     => '/',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * An activity record in FIXED words: the type picks the sentence, and the only variable parts are numbers (the row's number
     * and a count). The account goes in `userID`. Never the cookie, selector, a hash or the label.
     */
    private static function activity(string $type, int $number, int $userId): void
    {
        $words = match ($type) {
            'RememberedSignInStarted'  => 'A browser was kept signed in (record ' . $number . ').',
            'RememberedSignInUsed'     => 'A kept-signed-in browser started a session (record ' . $number . ').',
            'RememberedSignInEnded'    => 'A kept-signed-in browser was ended and not used (record ' . $number . ').',
            'RememberedSignInEndedAll' => 'Every kept-signed-in browser of this person was ended (' . $number . ').',
            'RememberedSignInReplayed' => 'A kept-signed-in browser was used twice, so every one of this person\'s was ended (record ' . $number . ').',
            default                    => '',
        };
        if ($words === '') {
            return;
        }
        try {
            Logger::activity($type, $words, $userId);
        } catch (\Throwable) {
            // a log line must never stop a sign-in
        }
    }

    /** A fixed-words line in the error log: never the fault's own words, which could quote a value. */
    private static function recordFault(string $step): void
    {
        error_log('[WebMS-Intra] remembered sign-in: the ' . $step . ' step failed; the person carries on as usual.');
    }
}
