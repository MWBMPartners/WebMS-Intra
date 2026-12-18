<?php
// Path: _core/DirectorySync.php
/**
 * -----------------------------------------------------------------------------
 * Directory user sync from Microsoft Entra ID 🗂️
 * -----------------------------------------------------------------------------
 * The ONE place that decides what the company's own people list (Microsoft
 * Entra ID, the cloud directory that an on-site Active Directory feeds
 * through Microsoft's "Entra Connect" tool) means for this organisation's
 * accounts, and the ONE place that reads it.
 *
 * THREE OUTCOMES, AND ONLY THREE
 *   - LISTED: somebody in the directory with no account here. Only counted and
 *     shown to the administrator who pressed "Run now", with an Invite button
 *     (the ordinary invitation flow). Nothing is created by the sync.
 *   - SWITCHED OFF IN THE DIRECTORY: an account here whose directory person is
 *     switched off (`accountEnabled` is false), or, for a person the portal has
 *     seen there before, is no longer in the directory at all. In mode "on"
 *     only, that person's membership of THIS organisation is switched off,
 *     their other sign-ins are ended, and the change is recorded in fixed
 *     words and numbers. Nothing is deleted. Erasure is never touched.
 *   - NOTHING TO DO.
 *
 * WHAT IS READ, AND WHAT IS NOT. Only the sign-in e-mail address (the `mail`
 * and `userPrincipalName` fields) and the `accountEnabled` flag. Names, phone
 * numbers and job titles are never asked for (`$select`), never kept. The
 * addresses of "listed" people exist only in the answer to the Run-now
 * request that read them: nothing stores them (so an erasure or an account
 * merge has nothing of the directory's to reach beyond the per-person note
 * in `tblDirectorySyncPerson`, which is registered for both). What is stored
 * per organisation (`tblDirectorySync`) is the mode, the cap and COUNTS.
 *
 * SAFETY RAILS (each is a decision recorded in `plan()`, which is pure and
 * tested):
 *   - Off by default, per organisation (a missing row is off).
 *   - "Preview" reads and reports and changes nobody's access.
 *   - A read that returns nobody, or fewer than half of the number last seen,
 *     is REFUSED: a failed or empty read must never switch people off.
 *   - A run that would switch off more than the organisation's cap (default
 *     20, hard maximum 100) switches off NOBODY and says so: a surprising
 *     number of leavers is a reason for a person to look, not for the portal to
 *     carry on.
 *   - Administrators of the organisation and global administrators are never
 *     switched off by a run; they are listed for a human.
 *   - A person an administrator switched back on by hand is left alone
 *     ("kept on") until the directory's answer for them changes.
 *   - A person never seen in the directory is never switched off for being
 *     absent from it (a member from outside the company has no directory
 *     entry). Absence counts only for somebody seen there before, so the
 *     first run in mode "on" records who is there and the second can act.
 *   - Erased accounts and accounts merged away are never changed.
 *
 * HOW IT TALKS TO MICROSOFT. With the Microsoft app the installation already
 * registered for "Sign in with Microsoft" (`Teams::appCredentials()` reads its
 * tenant, client id and secret), using the client-credentials flow and the
 * APPLICATION permission `User.Read.All` (an administrator of the company's
 * Microsoft account must grant it once). Both hosts are Microsoft's own, fixed
 * in this file, and no address anybody typed is ever fetched here, so this
 * does NOT go through `SafeFetch` (which guards addresses people type, and has
 * no way to carry a bearer token or hand back a reply to a POST). The same
 * protections are applied by hand: https only, redirects off, proxies off,
 * short timeouts, a ceiling on how much of a reply is read, and a next-page
 * address is followed only if it begins with the Graph address. NEITHER the
 * keys, the address list nor a reply's body is ever logged.
 *
 * WHAT IT CANNOT DO, said plainly: it cannot tell a person who left the company
 * from a person whose e-mail address was changed in the directory (they look
 * "no longer there" and are switched off, and an administrator can switch them
 * back on); it matches ONE e-mail address per person (the sign-in address); it
 * cannot read an on-site Active Directory directly.
 *
 * TWO DIRECTORIES, ONE AT A TIME (D-260). An organisation chooses ONE directory
 * to compare its accounts with: Microsoft Entra ID (above) or Google Workspace
 * (`GoogleDirectory`, through a service account). Never both at once, on
 * purpose: somebody who is in only one company directory would look "no longer
 * there" in the other and be switched off. Everything else (the three
 * outcomes, the safety rails, the cap) is identical for both.
 *
 * NIGHTLY (D-260). `runNightly()`, called by the scheduled job `cron/directory-sync`,
 * runs every organisation whose sync is in Preview or On and whose "also run
 * every night" box is ticked. It is a proper run with NO administrator behind
 * it, so it applies every refusal a hand run has and three of its own:
 *   - details SHARED with the whole installation: a hand run needs a global
 *     administrator, and a nightly run has nobody to ask, so it does not run
 *     (outcome `shared_creds`) and says so;
 *   - never run by hand first: a nightly run in mode On acts only after a
 *     person has run this sync at least once and seen what it does (outcome
 *     `needs_hand_run`), so switching it on never lets the first-ever read
 *     act at 3 a.m.;
 *   - one organisation's fault never stops the next: each is run inside its own
 *     try, and the job never throws.
 * The cap, "an empty or much smaller read is refused" and the protection of
 * administrators apply to it unchanged.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

use mysqli;

final class DirectorySync
{
    public const MODE_OFF     = 'off';
    public const MODE_PREVIEW = 'preview';
    public const MODE_ON      = 'on';

    /** Which company directory an organisation compares with (D-260). */
    public const PROVIDER_MS     = 'ms365';
    public const PROVIDER_GOOGLE = 'google';

    /** Who started a run. */
    public const BY_HAND    = 'hand';
    public const BY_NIGHTLY = 'nightly';

    /** The default and the hard maximum of the per-run switch-off cap. */
    public const DEFAULT_CAP = 20;

    /** Hours somebody must be seen missing or switched off, across runs, before they are switched off (0 = at once). */
    public const DEFAULT_GRACE_HOURS = 24;
    public const MAX_GRACE_HOURS     = 720;

    /** A run that would switch off MORE than this many people AND more than this percentage of the people the sync manages stops and asks first. */
    public const LARGE_CHANGE_MIN_PEOPLE = 3;
    public const LARGE_CHANGE_PERCENT    = 20;

    /** Notes about the grace clock, beside the three states: it starts (absent) or stops (clear). Never a state of its own. */
    public const OP_ABSENT = 'absent';
    public const OP_CLEAR  = 'clear';
    public const MAX_CAP     = 100;

    /** Never read more than this many directory pages (999 people each), and never wait longer than this many seconds in all. */
    public const MAX_PAGES        = 60;
    public const DEADLINE_SECONDS = 120;

    /** The most of one reply that is read (bytes); a larger one is a bad answer. */
    public const MAX_REPLY_BYTES = 8388608;

    /** How many "listed" addresses the report page draws. */
    public const MAX_LISTED_SHOWN = 200;

    /** What a person's note can say. */
    public const STATE_SEEN         = 'seen';
    public const STATE_SWITCHED_OFF = 'switched_off';
    public const STATE_KEPT_ON      = 'kept_on';

    /** Why a person is a candidate. */
    public const CAUSE_DISABLED = 'disabled';
    public const CAUSE_MISSING  = 'missing';

    /** Words a run ends with. These are the ONLY outcomes stored or logged. */
    public const OUTCOME_DONE          = 'done';
    public const OUTCOME_PREVIEW       = 'preview';
    public const OUTCOME_EMPTY         = 'empty';
    public const OUTCOME_SHRUNK        = 'shrunk';
    public const OUTCOME_OVER_CAP      = 'over_cap';
    public const OUTCOME_NO_TOKEN      = 'no_token';
    public const OUTCOME_NO_PERMISSION = 'no_permission';
    public const OUTCOME_UNREACHABLE   = 'unreachable';
    public const OUTCOME_BAD_ANSWER    = 'bad_answer';
    public const OUTCOME_NOT_SET_UP    = 'not_set_up';
    public const OUTCOME_COULD_NOT_READ = 'could_not_read';
    public const OUTCOME_BUSY          = 'busy';
    public const OUTCOME_OFF           = 'off';
    /** More switch-offs than a run may make unasked (see LARGE_CHANGE_*). A person can confirm a hand run; a nightly run never does. */
    public const OUTCOME_LARGE_CHANGE  = 'large_change';
    /** A nightly run found the details shared with the whole installation and has no global administrator to ask. */
    public const OUTCOME_SHARED_CREDS  = 'shared_creds';
    /** A nightly run in mode On, before any person had run this sync once. */
    public const OUTCOME_NEEDS_HAND_RUN = 'needs_hand_run';

    /** Microsoft's own addresses, written once each. */
    /**
     * 🧪 For tests only: a function taking (method, url, headers, body) and answering ['status' => int, 'body' => string],
     * used instead of the network. It is null on a real installation and nothing under web/ sets it.
     *
     * @var null|callable(string, string, list<string>, ?string): array{status: int, body: string}
     */
    public static $transport = null;

    private const LOGIN_BASE   = 'https://login.microsoftonline.com/';
    private const GRAPH_ORIGIN = 'https://graph.microsoft.com';
    private const GRAPH_BASE   = self::GRAPH_ORIGIN . '/v1.0';

    /** The first page asked for: only the three fields, as many as Graph allows at once. */
    private const FIRST_PAGE = '/users?$select=mail,userPrincipalName,accountEnabled&$top=999';

    // =========================================================================
    // 🧩 Pure parts (tested in tools/directory-sync-selftest.php)
    // =========================================================================

    /** A usable, lower-case e-mail address, or '' for anything else. */
    public static function normaliseEmail(string $typed): string
    {
        $v = strtolower(trim($typed));
        if ($v === '' || strlen($v) > 254 || filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }

        return $v;
    }

    /**
     * Read one page of Graph's answer.
     *
     * An address is added for each of `mail` and `userPrincipalName` that is a
     * real e-mail address. `accountEnabled` false is the only thing that reads as
     * switched off: a missing or odd value reads as ON (a person is never
     * switched off for a field Microsoft left out). If an address appears
     * twice, ON wins.
     *
     * @param array<string, mixed> $decoded The reply, decoded.
     *
     * @return array{ok: bool, people: int, addresses: array<string, bool>, next: ?string, primaries: array<string, true>}
     */
    public static function parsePage(array $decoded): array
    {
        $none = ['ok' => false, 'people' => 0, 'addresses' => [], 'next' => null, 'primaries' => []];
        if (isset($decoded['value']) === false || is_array($decoded['value']) === false) {
            return $none;
        }
        $addresses = [];
        $primaries = []; // ONE address per switched-on person: their mail address, else a sign-in name that looks like an address (never a guest's `#EXT#` name)
        $people    = 0;
        foreach ($decoded['value'] as $row) {
            if (is_array($row) === false) {
                continue;
            }
            $people++;
            $enabled = ($row['accountEnabled'] ?? true) !== false;
            $primary = '';
            foreach (['mail', 'userPrincipalName'] as $field) {
                $raw = $row[$field] ?? null;
                if (is_string($raw) === false) {
                    continue;
                }
                $email = self::normaliseEmail($raw);
                if ($email === '') {
                    continue;
                }
                $addresses[$email] = ($addresses[$email] ?? false) || $enabled;
                if ($primary === '' && str_contains($raw, '#') === false) {
                    $primary = $email;
                }
            }
            if ($enabled === true && $primary !== '') {
                $primaries[$primary] = true;
            }
        }
        $next = $decoded['@odata.nextLink'] ?? null;
        $next = is_string($next) === true && self::nextLinkIsSafe($next) === true ? $next : null;

        return ['ok' => true, 'people' => $people, 'addresses' => $addresses, 'next' => $next, 'primaries' => $primaries];
    }

    /** Is this "next page" address Microsoft's own Graph address for the users list, with nothing odd in it? */
    public static function nextLinkIsSafe(string $url): bool
    {
        return str_starts_with($url, self::GRAPH_BASE . '/users') === true
            && strlen($url) <= 2000
            && preg_match('/[\s\x00-\x1F\x7F\\\\]/', $url) !== 1
            && str_contains($url, '@') === false;
    }

    /** Is a typed cap acceptable (a whole number from 1 to MAX_CAP)? Returns it, or null. */
    public static function capFrom(string $typed): ?int
    {
        if (preg_match('/^[0-9]{1,3}$/', trim($typed)) !== 1) {
            return null;
        }
        $n = (int) trim($typed);

        return ($n >= 1 && $n <= self::MAX_CAP) ? $n : null;
    }

    /**
     * Decide what a read of the directory means for this organisation's accounts.
     * Pure: takes facts, answers a plan, touches nothing.
     *
     * @param array<string, bool> $directory Lower-case address => switched on there.
     * @param int                 $people    How many people the read returned.
     * @param int                 $lastSeen  How many the last good read returned (0 = none yet).
     * @param list<array{userID: int, email: string, on: bool, protected: bool}> $accounts This organisation's members ($email lower-case; $on: they can sign in here now).
     * @param array<int, array{state: string, cause: string}> $marks The portal's notes, by account number.
     * @param int                 $cap       The most switch-offs one run may make.
     * @param array<int, int>     $absentHours  Whole hours since a run in mode On first saw each account missing or switched off (absent = never noted).
     * @param int                 $graceHours   Hours to wait after that first sighting before switching off (0 = no waiting).
     * @param int                 $confirmedUpTo A person has seen a list of this many people to switch off and said go ahead: a large change is allowed only while it is no bigger than that (0 = nobody has; never set for a nightly run).
     *
     * @return array{
     *   refusal: string,
     *   listed: list<string>,
     *   candidates: list<array{userID: int, cause: string}>,
     *   waiting: list<array{userID: int, cause: string, hoursLeft: int}>,
     *   largeChange: bool,
     *   switchOff: list<array{userID: int, cause: string}>,
     *   protected: list<array{userID: int, cause: string}>,
     *   keptOn: int,
     *   overCap: bool,
     *   notes: list<array{userID: int, op: string, cause: string}>,
     *   matched: int
     * }
     */
    public static function plan(array $directory, int $people, int $lastSeen, array $accounts, array $marks, int $cap, array $absentHours = [], int $graceHours = 0, int $confirmedUpTo = 0): array
    {
        $plan = [
            'refusal' => '', 'listed' => [], 'candidates' => [], 'waiting' => [], 'largeChange' => false, 'switchOff' => [], 'protected' => [],
            'keptOn' => 0, 'overCap' => false, 'notes' => [], 'matched' => 0,
        ];
        $graceHours = max(0, min(self::MAX_GRACE_HOURS, $graceHours));
        $managed    = 0; // accounts the sync can judge: switched on here and with a usable address
        // 🛑 A read that is empty, or under half of the last good one, is a failed read until proven otherwise.
        if ($people <= 0 || count($directory) === 0) {
            $plan['refusal'] = self::OUTCOME_EMPTY;

            return $plan;
        }
        if ($lastSeen > 0 && ($people * 2) < $lastSeen) {
            $plan['refusal'] = self::OUTCOME_SHRUNK;

            return $plan;
        }

        $accountEmails = [];
        foreach ($accounts as $a) {
            $accountEmails[$a['email']] = true;
        }
        $listed = [];
        foreach ($directory as $email => $enabled) {
            if ($enabled === true && isset($accountEmails[(string) $email]) === false) {
                $listed[] = (string) $email;
            }
        }
        sort($listed);
        $plan['listed'] = $listed;

        foreach ($accounts as $a) {
            $uid     = $a['userID'];
            $email   = $a['email'];
            if ($email === '') {
                continue; // no usable address: nothing to match, so nothing is ever decided about this account
            }
            $present = $email !== '' && array_key_exists($email, $directory) === true;
            if ($present === true) {
                $plan['matched']++;
            }
            $cause = $present === false ? self::CAUSE_MISSING : ($directory[$email] === true ? '' : self::CAUSE_DISABLED);
            $mark  = $marks[$uid] ?? null;
            if ($a['on'] === true) {
                $managed++;
            }

            // 🔕 Not able to sign in here now: nothing to switch off. Only tidy the note.
            if ($a['on'] === false) {
                if ($mark !== null && $mark['state'] === self::STATE_SWITCHED_OFF && $cause === '') {
                    $plan['notes'][] = ['userID' => $uid, 'op' => self::STATE_SEEN, 'cause' => ''];
                }
                continue;
            }
            // ✅ Switched on in the directory (or "kept on" and now fine again): remember they were seen there.
            if ($cause === '') {
                if ($mark === null || $mark['state'] !== self::STATE_SEEN) {
                    $plan['notes'][] = ['userID' => $uid, 'op' => self::STATE_SEEN, 'cause' => ''];
                } elseif (isset($absentHours[$uid]) === true) {
                    // Back in the directory before the waiting ran out: the clock starts again from nothing next time.
                    $plan['notes'][] = ['userID' => $uid, 'op' => self::OP_CLEAR, 'cause' => ''];
                }
                continue;
            }
            // 🙈 Absent from the directory counts only for somebody seen there before.
            if ($cause === self::CAUSE_MISSING && $mark === null) {
                continue;
            }
            // 🛡️ Administrators are listed for a human, never switched off by a run.
            if ($a['protected'] === true) {
                $plan['protected'][] = ['userID' => $uid, 'cause' => $cause];
                continue;
            }
            // 🔒 Switched back on by hand, and the directory says what it said then: leave them.
            if ($mark !== null && $mark['state'] === self::STATE_KEPT_ON && $mark['cause'] === $cause) {
                $plan['keptOn']++;
                continue;
            }
            if ($mark !== null && $mark['state'] === self::STATE_SWITCHED_OFF && $mark['cause'] === $cause) {
                // We switched them off and somebody has since switched them on: that is a decision. Remember it.
                $plan['keptOn']++;
                $plan['notes'][] = ['userID' => $uid, 'op' => self::STATE_KEPT_ON, 'cause' => $cause];
                continue;
            }
            $plan['candidates'][] = ['userID' => $uid, 'cause' => $cause];
        }
        // ⏳ Waiting: somebody missing or switched off is acted on only once a run in mode On has
        //    seen them so for the grace period (so a short blip, or a leaver's account being
        //    moved between groups, never costs anybody their access). The first sighting starts the clock.
        $ready = [];
        foreach ($plan['candidates'] as $c) {
            $hours = $absentHours[$c['userID']] ?? null;
            if ($graceHours === 0 || ($hours !== null && $hours >= $graceHours)) {
                $ready[] = $c;
                continue;
            }
            $plan['waiting'][] = ['userID' => $c['userID'], 'cause' => $c['cause'], 'hoursLeft' => $hours === null ? $graceHours : $graceHours - $hours];
            if ($hours === null) {
                $plan['notes'][] = ['userID' => $c['userID'], 'op' => self::OP_ABSENT, 'cause' => $c['cause']];
            }
        }
        $plan['candidates'] = $ready;
        if (count($plan['candidates']) > max(1, min(self::MAX_CAP, $cap))) {
            $plan['overCap'] = true;
            $plan['refusal'] = self::OUTCOME_OVER_CAP;

            return $plan;
        }
        // 🛑 A large change stops and asks: a mistake in the directory (a group emptied by accident)
        //    looks exactly like a lot of leavers, and the portal cannot tell the two apart.
        if (count($plan['candidates']) > $confirmedUpTo && count($plan['candidates']) > self::LARGE_CHANGE_MIN_PEOPLE
            && count($plan['candidates']) * 100 > $managed * self::LARGE_CHANGE_PERCENT) {
            $plan['largeChange'] = true;
            $plan['refusal']     = self::OUTCOME_LARGE_CHANGE;

            return $plan;
        }
        $plan['switchOff'] = $plan['candidates'];

        return $plan;
    }

    /**
     * What a run's ending word means, in plain words, for the page that shows it.
     * The ONE place these sentences are written. `$cap` is the organisation's limit.
     */
    public static function outcomeWords(string $outcome, int $cap, string $provider = self::PROVIDER_MS): string
    {
        $g   = $provider === self::PROVIDER_GOOGLE;
        $who = $g === true ? 'Google' : 'Microsoft';
        switch ($outcome) {
            case self::OUTCOME_DONE:
                return 'The run finished.';
            case self::OUTCOME_PREVIEW:
                return 'Preview finished. Nobody\'s access was changed.';
            case self::OUTCOME_EMPTY:
                return $who . ' sent back nobody, so the portal did nothing. An empty answer is treated as a failed read, never as "everybody has left". '
                    . ($g === true ? 'Check that the service account has been given access (step 1 above) and try again.' : 'Check that the permission was granted (step 1 above) and try again.');
            case self::OUTCOME_SHRUNK:
                return $who . ' sent back fewer than half the people it sent last time, so the portal did nothing: that looks like a failed read, not a lot of leavers. '
                    . 'If the company really did shrink that much, switch those people off by hand in Admin, Users.';
            case self::OUTCOME_OVER_CAP:
                return 'That would switch off more people than your limit (' . $cap . '), so the portal switched off NOBODY. '
                    . 'Look at the list below. If it is right, raise the limit and run again, or switch them off by hand in Admin, Users.';
            case self::OUTCOME_LARGE_CHANGE:
                return 'That would switch off a lot of people at once (more than ' . self::LARGE_CHANGE_MIN_PEOPLE . ' and more than ' . self::LARGE_CHANGE_PERCENT
                    . ' in every 100 of the people this sync looks after), so the portal switched off NOBODY. A mistake in your directory, such as a group emptied by accident, '
                    . 'looks exactly like that. Look at the list below. If it is right, a person can press "Run anyway" on that run. A nightly run never does this by itself.';
            case self::OUTCOME_NO_TOKEN:
                return $g === true
                    ? 'Google would not accept the portal\'s service account. Usually the key was switched off or deleted in Google, the service account has not been '
                        . 'given "domain-wide delegation" yet (step 1 above), or the administrator e-mail address is not an administrator of your Google Workspace. '
                        . 'Nothing was changed.'
                    : 'Microsoft would not give the portal a key. Usually the sign-in app\'s secret has run out or was typed wrongly, or the tenant ID is wrong. '
                        . 'Nothing was changed.';
            case self::OUTCOME_NO_PERMISSION:
                return $g === true
                    ? 'Google refused to share the people list. The service account has probably not been given the "admin.directory.user.readonly" permission yet: '
                        . 'follow step 1 above, then wait a few minutes (Google can be slow to pass it on) and try again. Nothing was changed.'
                    : 'Microsoft refused to share the people list. The permission "User.Read.All" has probably not been granted yet: follow step 1 above, '
                        . 'including the "Grant admin consent" button. Nothing was changed.';
            case self::OUTCOME_UNREACHABLE:
                return $who . ' could not be reached, or was too slow. Nothing was changed. Try again shortly.';
            case self::OUTCOME_BAD_ANSWER:
                return $who . '\'s answer was not in the form the portal expected, or the list was too long to read safely. Nothing was changed.';
            case self::OUTCOME_NOT_SET_UP:
                return $g === true
                    ? 'The Google service account is not fully set up (its key file or the administrator e-mail address is missing), so a run cannot work. '
                        . 'Finish it on Admin, Integrations, Google directory.'
                    : 'The Microsoft app used for "Sign in with Microsoft" is not fully set up (its tenant ID, client ID or client secret is missing), '
                        . 'and directory sync uses the same app. Finish that first.';
            case self::OUTCOME_COULD_NOT_READ:
                return 'The portal could not read or write its own records just now, so it stopped. Try again shortly.';
            case self::OUTCOME_BUSY:
                return 'Another run is already going for this organisation. Wait a few minutes and try again.';
            case self::OUTCOME_OFF:
                return 'Directory sync is off for this organisation. Turn on "Preview" first.';
            case self::OUTCOME_SHARED_CREDS:
                return 'The nightly run did not run: the ' . $who . ' details it would use are shared by the whole installation, and only a global administrator may '
                    . 'use shared details, which a night-time run has nobody to ask. A global administrator can still run it by hand. '
                    . 'To let it run by itself, give this organisation its own ' . $who . ' details. Nothing was changed.';
            case self::OUTCOME_NEEDS_HAND_RUN:
                return 'The nightly run did nothing yet: while the sync is On, a person has to press "Run now" once and see what it does before it is allowed to act '
                    . 'by itself. Nothing was changed.';
        }

        return 'The run ended in a way this page does not recognise. Nothing was changed.';
    }

    // =========================================================================
    // 🌐 Talking to Microsoft
    // =========================================================================

    /** The Microsoft details are this organisation's own. */
    public const CREDS_OWN = 'own';
    /** The Microsoft details are the whole installation's, merely inherited. */
    public const CREDS_SHARED = 'shared';
    /** No usable Microsoft details at all. */
    public const CREDS_NONE = 'none';

    /**
     * Whose Microsoft details would a run use? 🔐 The settings reach a page
     * already merged, so an organisation with none of its own silently
     * inherits the INSTALLATION's tenant, and the people list of that tenant
     * is not the organisation's to read: the installation and the organisation
     * may be different parties (D-013). The details count as shared when the
     * client id or the client secret is the installation's own value, because
     * that is the app's identity; an organisation's own app registered in the
     * same company tenant is its own. Pure: it asks nothing.
     *
     * @param array<string, mixed> $merged The merged settings (App::settings()).
     * @param array<string, mixed> $layer  The installation-wide rows alone (InstallationSettings::layer()).
     *
     * @return string One of the CREDS_ constants.
     */
    public static function credentialSource(array $merged, array $layer): string
    {
        $mine = Teams::appCredentials($merged);
        if ($mine === null) {
            return self::CREDS_NONE;
        }
        $theirs = Teams::appCredentials($layer);
        if ($theirs !== null && ($theirs['clientId'] === $mine['clientId'] || $theirs['clientSecret'] === $mine['clientSecret'])) {
            return self::CREDS_SHARED;
        }
        // A layer with a client id or secret but no complete set still counts when a part is reused.
        $le = is_array($layer['auth']['ms365']['enduser'] ?? null) === true ? $layer['auth']['ms365']['enduser'] : [];
        if (trim((string) ($le['clientID'] ?? '')) === $mine['clientId'] || ((string) ($le['clientSecret'] ?? '') !== '' && (string) $le['clientSecret'] === $mine['clientSecret'])) {
            return self::CREDS_SHARED;
        }

        return self::CREDS_OWN;
    }

    /**
     * Why this person may not preview, run or change directory sync, or null.
     * Shared details need a global administrator.
     */
    public static function whyNotAllowed(string $source, bool $isGlobalAdmin, string $provider = self::PROVIDER_MS): ?string
    {
        if ($source === self::CREDS_SHARED && $isGlobalAdmin === false) {
            if ($provider === self::PROVIDER_GOOGLE) {
                return 'The Google service account is shared by the whole installation, so only a global administrator can use it for this. '
                    . 'To use your own, save your organisation\'s own key on Admin, Integrations, Google directory.';
            }

            return 'These Microsoft details are shared by the whole installation, so only a global administrator can run this. '
                . 'To use your own, enter your organisation\'s own Microsoft app details in Admin, Settings.';
        }

        return null;
    }

    /**
     * Read the whole directory (paged). Answers an outcome word and, when it
     * worked, the addresses and how many people were read. Never logs.
     *
     * @param array{clientId: string, clientSecret: string, tenantId: string} $creds
     *
     * @return array{outcome: string, people: int, addresses: array<string, bool>}
     */
    public static function fetchDirectory(array $creds): array
    {
        $fail = static fn (string $word): array => ['outcome' => $word, 'people' => 0, 'addresses' => [], 'primaries' => []];
        if (Teams::tenantIsUsable($creds['tenantId']) === false || function_exists('curl_init') === false) {
            return $fail(self::OUTCOME_NOT_SET_UP);
        }
        $deadline = microtime(true) + self::DEADLINE_SECONDS;
        TimeLimit::atLeast(self::DEADLINE_SECONDS + 30);

        $tokenReply = self::request(
            'POST',
            self::LOGIN_BASE . rawurlencode($creds['tenantId']) . '/oauth2/v2.0/token',
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query([
                'client_id'     => $creds['clientId'],
                'client_secret' => $creds['clientSecret'],
                'scope'         => self::GRAPH_ORIGIN . '/.default',
                'grant_type'    => 'client_credentials',
            ])
        );
        if ($tokenReply['status'] === 0) {
            return $fail(self::OUTCOME_UNREACHABLE);
        }
        $tokenJson = json_decode($tokenReply['body'], true);
        $token     = is_array($tokenJson) === true && is_string($tokenJson['access_token'] ?? null) === true ? $tokenJson['access_token'] : '';
        if ($tokenReply['status'] !== 200 || $token === '' || preg_match('/^[A-Za-z0-9._~+\/=\-]{20,6000}$/', $token) !== 1) {
            return $fail($tokenReply['status'] >= 500 ? self::OUTCOME_UNREACHABLE : self::OUTCOME_NO_TOKEN);
        }

        $url       = self::GRAPH_BASE . self::FIRST_PAGE;
        $addresses = [];
        $primaries = [];
        $people    = 0;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            if (microtime(true) > $deadline) {
                return $fail(self::OUTCOME_UNREACHABLE);
            }
            $reply = self::request('GET', $url, ['Authorization: Bearer ' . $token, 'Accept: application/json'], null);
            if ($reply['status'] === 0 || $reply['status'] === 429 || $reply['status'] >= 500) {
                return $fail(self::OUTCOME_UNREACHABLE);
            }
            if ($reply['status'] === 401 || $reply['status'] === 403) {
                return $fail(self::OUTCOME_NO_PERMISSION);
            }
            $decoded = json_decode($reply['body'], true);
            if ($reply['status'] !== 200 || is_array($decoded) === false) {
                return $fail(self::OUTCOME_BAD_ANSWER);
            }
            $parsed = self::parsePage($decoded);
            if ($parsed['ok'] === false) {
                return $fail(self::OUTCOME_BAD_ANSWER);
            }
            $people += $parsed['people'];
            foreach ($parsed['addresses'] as $email => $enabled) {
                $addresses[$email] = ($addresses[$email] ?? false) || $enabled;
            }
            $primaries += $parsed['primaries'];
            if ($parsed['next'] === null) {
                return ['outcome' => self::OUTCOME_DONE, 'people' => $people, 'addresses' => $addresses, 'primaries' => $primaries];
            }
            $url = $parsed['next'];
        }

        // More pages than we will read: a partial list is never acted on.
        return $fail(self::OUTCOME_BAD_ANSWER);
    }

    /**
     * One HTTPS request to one of Microsoft's two fixed hosts.
     *
     * @param list<string> $headers
     *
     * @return array{status: int, body: string} Status 0 when nothing usable came back.
     */
    private static function request(string $method, string $url, array $headers, ?string $body): array
    {
        if (str_starts_with($url, self::LOGIN_BASE) === false && str_starts_with($url, self::GRAPH_BASE . '/') === false) {
            return ['status' => 0, 'body' => ''];
        }
        // 🧪 A test stands in for Microsoft here (null on every real request).
        if (self::$transport !== null) {
            return (self::$transport)($method, $url, $headers, $body);
        }
        $received = '';
        $tooBig   = false;
        $ch       = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => ''];
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY          => '',
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_WRITEFUNCTION  => static function ($h, string $chunk) use (&$received, &$tooBig): int {
                if (strlen($received) + strlen($chunk) > self::MAX_REPLY_BYTES) {
                    $tooBig = true;

                    return 0;
                }
                $received .= $chunk;

                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno  = curl_errno($ch);
        unset($ch);
        if ($tooBig === true || $errno !== 0) {
            return ['status' => 0, 'body' => ''];
        }

        return ['status' => $status, 'body' => $received];
    }

    // =========================================================================
    // 🗄️ This organisation's choices and notes
    // =========================================================================

    /**
     * The organisation's own row: mode, cap and the last run's counts. A
     * missing row is "off" with the default cap.
     *
     * @return array{mode: string, cap: int, lastSeen: int, lastRunAt: ?string, lastOutcome: ?string, lastSwitchedOff: int, lastWouldSwitchOff: int, lastHeldBack: int, provider: string, nightly: bool, lastRunBy: ?string, lastHandRunAt: ?string, graceHours: int, createAccounts: bool}
     */
    public static function stateFor(mysqli $db, int $siteId): array
    {
        $out  = ['mode' => self::MODE_OFF, 'cap' => self::DEFAULT_CAP, 'lastSeen' => 0, 'lastRunAt' => null, 'lastOutcome' => null,
            'lastSwitchedOff' => 0, 'lastWouldSwitchOff' => 0, 'lastHeldBack' => 0,
            'provider' => self::PROVIDER_MS, 'nightly' => true, 'lastRunBy' => null, 'lastHandRunAt' => null, 'graceHours' => self::DEFAULT_GRACE_HOURS, 'createAccounts' => false];
        $stmt = $db->prepare(
            'SELECT `syncMode`, `switchOffCap`, `lastSeenCount`, `lastRunAt`, `lastOutcome`, `lastSwitchedOff`, `lastWouldSwitchOff`, `lastHeldBack`, '
            . '`syncProvider`, `nightly`, `lastRunBy`, `lastHandRunAt`, `graceHours`, `createAccounts` '
            . 'FROM `tblDirectorySync` WHERE `siteID` = ? LIMIT 1'
        );
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return $out;
        }
        $mode = (string) $row['syncMode'];
        if ($mode === self::MODE_PREVIEW || $mode === self::MODE_ON) {
            $out['mode'] = $mode;
        }
        $out['cap']                = max(1, min(self::MAX_CAP, (int) $row['switchOffCap']));
        $out['lastSeen']           = (int) ($row['lastSeenCount'] ?? 0);
        $out['lastRunAt']          = $row['lastRunAt'] === null ? null : (string) $row['lastRunAt'];
        $out['lastOutcome']        = $row['lastOutcome'] === null ? null : (string) $row['lastOutcome'];
        $out['lastSwitchedOff']    = (int) $row['lastSwitchedOff'];
        $out['lastWouldSwitchOff'] = (int) $row['lastWouldSwitchOff'];
        $out['lastHeldBack']       = (int) $row['lastHeldBack'];
        $out['provider']           = (string) $row['syncProvider'] === self::PROVIDER_GOOGLE ? self::PROVIDER_GOOGLE : self::PROVIDER_MS;
        // A missing or unreadable value counts as ticked: the row only matters
        // while the sync is in Preview or On, i.e. where somebody set it up.
        $out['nightly']            = (int) $row['nightly'] !== 0;
        $out['createAccounts']     = (int) $row['createAccounts'] === 1;
        $out['graceHours']         = max(0, min(self::MAX_GRACE_HOURS, (int) $row['graceHours']));
        $out['lastHandRunAt']      = $row['lastHandRunAt'] === null ? null : (string) $row['lastHandRunAt'];
        $out['lastRunBy']          = $row['lastRunBy'] === self::BY_NIGHTLY ? self::BY_NIGHTLY : ($row['lastRunBy'] === self::BY_HAND ? self::BY_HAND : null);

        return $out;
    }

    /** Save the mode (and create the row if there is none). Only the three known words are written. */
    public static function saveMode(mysqli $db, int $siteId, string $mode): bool
    {
        if ($mode !== self::MODE_OFF && $mode !== self::MODE_PREVIEW && $mode !== self::MODE_ON) {
            return false;
        }
        $stmt = $db->prepare(
            'INSERT INTO `tblDirectorySync` (`siteID`, `syncMode`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `syncMode` = VALUES(`syncMode`)'
        );
        $stmt->bind_param('is', $siteId, $mode);
        $stmt->execute();
        $stmt->close();

        return true;
    }

    /** Save the cap (and create the row if there is none). A number outside 1..MAX_CAP is not written. */
    public static function saveCap(mysqli $db, int $siteId, int $cap): bool
    {
        if ($cap < 1 || $cap > self::MAX_CAP) {
            return false;
        }
        $stmt = $db->prepare(
            'INSERT INTO `tblDirectorySync` (`siteID`, `switchOffCap`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `switchOffCap` = VALUES(`switchOffCap`)'
        );
        $stmt->bind_param('ii', $siteId, $cap);
        $stmt->execute();
        $stmt->close();

        return true;
    }

    /**
     * Save which directory this organisation compares with (and create the row
     * if there is none).
     *
     * 🧹 CHANGING IT STARTS THE SYNC'S MEMORY AGAIN, and that is a safety rule,
     * not tidiness: "seen in the directory before" and "how many people the
     * last read returned" belong to ONE directory. Kept across a change, every
     * person who is in the old directory and not the new one would look like
     * somebody who had LEFT, and the first run would try to switch them off.
     * So the seen and kept-on notes, the last count and the "a person has run
     * it by hand" mark are cleared, and a sync that was On goes back to Preview; the notes about people the sync itself
     * switched off are kept (they are a record of what happened).
     */
    public static function saveProvider(mysqli $db, int $siteId, string $provider): bool
    {
        if ($provider !== self::PROVIDER_MS && $provider !== self::PROVIDER_GOOGLE) {
            return false;
        }
        $before = self::stateFor($db, $siteId)['provider'];
        $stmt = $db->prepare(
            'INSERT INTO `tblDirectorySync` (`siteID`, `syncProvider`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `syncProvider` = VALUES(`syncProvider`)'
        );
        $stmt->bind_param('is', $siteId, $provider);
        $stmt->execute();
        $stmt->close();
        if ($before !== $provider) {
            $reset = $db->prepare(
                "UPDATE `tblDirectorySync` SET `lastSeenCount` = NULL, `lastHandRunAt` = NULL, `syncMode` = IF(`syncMode` = 'on', 'preview', `syncMode`) WHERE `siteID` = ?"
            );
            $reset->bind_param('i', $siteId);
            $reset->execute();
            $reset->close();
            $notes = $db->prepare("DELETE FROM `tblDirectorySyncPerson` WHERE `siteID` = ? AND `syncState` IN ('seen', 'kept_on')");
            $notes->bind_param('i', $siteId);
            $notes->execute();
            $notes->close();
        }

        return true;
    }

    /** Save the "also run every night" box (and create the row if there is none). */
    public static function saveNightly(mysqli $db, int $siteId, bool $on): bool
    {
        $v    = $on === true ? 1 : 0;
        $stmt = $db->prepare(
            'INSERT INTO `tblDirectorySync` (`siteID`, `nightly`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `nightly` = VALUES(`nightly`)'
        );
        $stmt->bind_param('ii', $siteId, $v);
        $stmt->execute();
        $stmt->close();

        return true;
    }

    /** Save the grace period in whole hours, 0 to MAX_GRACE_HOURS (0 = switch off at once). Anything else writes nothing. */
    public static function saveGrace(mysqli $db, int $siteId, int $hours): bool
    {
        if ($hours < 0 || $hours > self::MAX_GRACE_HOURS) {
            return false;
        }
        $stmt = $db->prepare(
            'INSERT INTO `tblDirectorySync` (`siteID`, `graceHours`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `graceHours` = VALUES(`graceHours`)'
        );
        $stmt->bind_param('ii', $siteId, $hours);
        $stmt->execute();
        $stmt->close();

        return true;
    }

    /** Switch the "Create accounts" button on or off for this organisation (off by default). */
    public static function saveCreateAccounts(mysqli $db, int $siteId, bool $on): bool
    {
        $v    = $on === true ? 1 : 0;
        $stmt = $db->prepare(
            'INSERT INTO `tblDirectorySync` (`siteID`, `createAccounts`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `createAccounts` = VALUES(`createAccounts`)'
        );
        $stmt->bind_param('ii', $siteId, $v);
        $stmt->execute();
        $stmt->close();

        return true;
    }

    /** The most accounts one press may make (a list longer than this is made by inviting, or in smaller steps). */
    public const MAX_CREATE = 50;

    /**
     * A name for a new account, made from the part of the address before the @ ("jane.smith" becomes
     * "Jane Smith"), because the directory read carries addresses only. The person can change it.
     */
    public static function nameFromAddress(string $email): string
    {
        $local = explode('@', $email, 2)[0];
        $words = preg_split('/[._\-+]+/', $local, -1, PREG_SPLIT_NO_EMPTY);
        $words = is_array($words) === true ? $words : [];
        $name  = trim(implode(' ', array_map(static fn (string $w): string => mb_convert_case($w, MB_CASE_TITLE, 'UTF-8'), $words)));

        return mb_substr($name === '' ? 'New member' : $name, 0, 100);
    }

    /**
     * ➕ Make accounts for the people the directory has and this portal has not, when an
     * administrator presses the button on a hand run's report. NEVER nightly, never on its own.
     *
     * The rules, all refusing before anything is written:
     *  - the organisation switched "Create accounts" on, and the sync is On or Preview-ready details exist;
     *  - sign-in may make new accounts here (`SsoNewAccounts`, the stricter of installation and organisation);
     *  - at most MAX_CREATE people, and ONLY addresses on the list the person was shown (`$shown`): anybody else who
     *    has appeared since stops the whole press, so nobody is made whom nobody looked at;
     *  - ONE address per person: their primary address (Microsoft: mail, else a sign-in name that is an address;
     *    Google: the primary, never an alias), so a person with several addresses gets one account, not several;
     *  - only an address no account anywhere holds (so an existing, switched-off, offboarded, merged-away
     *    or other-organisation account is never touched or joined here: those are done by hand);
     *  - the new account is an ordinary member of THIS organisation only: not an administrator, no role,
     *    no password (they sign in with Microsoft or Google), and the sync notes them as seen.
     * An erased person's old address is NOT remembered anywhere, so the directory may list somebody who
     * asked to be erased: that is why a person sees the list and presses the button.
     *
     * @param array<string, mixed> $settings The merged settings (the directory details).
     * @param list<string>         $shown    The addresses the person was shown on the report (lower case).
     *
     * @return array{outcome: string, created: list<string>, skipped: int}
     *   outcome: done | not_enabled | not_allowed | too_many | stale | no_directory | <a read outcome word>
     */
    public static function createAccounts(mysqli $db, int $siteId, int $actorId, array $settings, array $shown): array
    {
        $out = ['outcome' => 'done', 'created' => [], 'skipped' => 0];
        $state = self::stateFor($db, $siteId);
        if ($state['createAccounts'] !== true || $state['mode'] === self::MODE_OFF) {
            $out['outcome'] = 'not_enabled';

            return $out;
        }
        if (SsoNewAccounts::allowedFrom($settings, InstallationSettings::layerOrNull()) === false) {
            $out['outcome'] = 'not_allowed';

            return $out;
        }
        $creds = $state['provider'] === self::PROVIDER_GOOGLE ? GoogleDirectory::credentials($settings) : Teams::appCredentials($settings);
        if ($creds === null) {
            $out['outcome'] = self::OUTCOME_NOT_SET_UP;

            return $out;
        }
        try {
            $read = $state['provider'] === self::PROVIDER_GOOGLE ? GoogleDirectory::fetchDirectory($creds) : self::fetchDirectory($creds);
            if ($read['outcome'] !== self::OUTCOME_DONE) {
                $out['outcome'] = $read['outcome'];

                return $out;
            }
            // A failed-looking read (empty, or under half the last) is never a basis for making accounts either.
            if ($read['people'] <= 0 || ($state['lastSeen'] > 0 && $read['people'] * 2 < $state['lastSeen'])) {
                $out['outcome'] = self::OUTCOME_SHRUNK;

                return $out;
            }
            $wanted = [];
            foreach (array_keys($read['primaries'] ?? []) as $email) {
                if (filter_var((string) $email, FILTER_VALIDATE_EMAIL) !== false && strlen((string) $email) <= 255) {
                    $wanted[] = (string) $email;
                }
            }
            sort($wanted);
            // Which of them does ANY account already hold? (Compared in lower case, as the sync does everywhere.)
            $held = [];
            foreach (array_chunk($wanted, 200) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $stmt  = $db->prepare('SELECT LOWER(`emailAddress`) FROM `tblUsers` WHERE LOWER(`emailAddress`) IN (' . $marks . ')');
                $stmt->bind_param(str_repeat('s', count($chunk)), ...$chunk);
                $stmt->execute();
                foreach ($stmt->get_result()->fetch_all() as $row) {
                    $held[(string) $row[0]] = true;
                }
                $stmt->close();
            }
            $toMake = array_values(array_filter($wanted, static fn (string $e): bool => isset($held[$e]) === false));
            $out['skipped'] = count($wanted) - count($toMake);
            $shownSet = array_flip(array_map('strval', $shown));
            $unseen   = array_filter($toMake, static fn (string $e): bool => isset($shownSet[$e]) === false);
            if (count($toMake) > self::MAX_CREATE || $unseen !== []) {
                $out['outcome'] = count($toMake) > self::MAX_CREATE ? 'too_many' : 'stale';

                return $out;
            }
            foreach ($toMake as $email) {
                $name = self::nameFromAddress($email);
                try {
                    $db->begin_transaction();
                    $stmt = $db->prepare('INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES (?, ?, 1)');
                    $stmt->bind_param('ss', $name, $email);
                    $stmt->execute();
                    $newId = (int) $stmt->insert_id;
                    $stmt->close();
                    if ($newId <= 0) {
                        throw new \RuntimeException('no id');
                    }
                    $stmt = $db->prepare('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 0, 0)');
                    $stmt->bind_param('ii', $newId, $siteId);
                    $stmt->execute();
                    $stmt->close();
                    self::writeNote($db, $siteId, $newId, self::STATE_SEEN, '');
                    $db->commit();
                    $out['created'][] = $email;
                } catch (\Throwable $e) {
                    try {
                        $db->rollback();
                    } catch (\Throwable $ignored) {
                        // The connection is gone.
                    }
                    $out['skipped']++;
                }
            }
            Logger::activity(
                'DirectorySyncAccountsCreated',
                'Directory sync in organisation #' . $siteId . ': ' . count($out['created']) . ' account(s) made by an administrator; ' . $out['skipped'] . ' skipped',
                $actorId > 0 ? $actorId : null
            );
        } catch (\Throwable $e) {
            $out['outcome'] = self::OUTCOME_COULD_NOT_READ;
        }

        return $out;
    }

    /** The grace period as a typed value: a whole number from 0 to MAX_GRACE_HOURS, nothing else. */
    public static function graceFrom(string $typed): ?int
    {
        $typed = trim($typed);
        if (preg_match('/^\d{1,3}$/', $typed) !== 1) {
            return null;
        }
        $n = (int) $typed;

        return $n <= self::MAX_GRACE_HOURS ? $n : null;
    }

    // =========================================================================
    // 🔌 Whose details, for which directory
    // =========================================================================

    /** The directory's name in the words people use. */
    public static function providerName(string $provider): string
    {
        return $provider === self::PROVIDER_GOOGLE ? 'Google Workspace' : 'Microsoft';
    }

    /**
     * Are there usable details for this directory in these settings?
     *
     * @param array<string, mixed> $settings
     */
    public static function detailsReady(string $provider, array $settings): bool
    {
        return $provider === self::PROVIDER_GOOGLE
            ? GoogleDirectory::credentials($settings) !== null
            : Teams::appCredentials($settings) !== null;
    }

    /**
     * Whose details would a run use for this directory (own, shared, none)?
     *
     * @param array<string, mixed> $merged
     * @param array<string, mixed> $layer
     */
    public static function sourceFor(string $provider, array $merged, array $layer): string
    {
        return $provider === self::PROVIDER_GOOGLE
            ? GoogleDirectory::credentialSource($merged, $layer)
            : self::credentialSource($merged, $layer);
    }

    /**
     * The settings a run for ONE organisation needs, read straight from the
     * database for that organisation (a scheduled job works through every
     * organisation, and the settings the page loaded were merged for only the
     * first). Only the keys a run uses are read, secrets are opened the way the
     * start-up opens them (`SecretSettings::forReader()`), and the
     * organisation's own row wins over the installation's, as it does at
     * start-up. Answers the merged view and the installation's layer alone.
     *
     * @return array{merged: array<string, mixed>, layer: array<string, mixed>}
     */
    public static function settingsForSite(mysqli $db, int $siteId): array
    {
        $keys = [
            'auth.ms365.tenantID', 'auth.ms365.enduser.clientID', 'auth.ms365.enduser.clientSecret',
            GoogleDirectory::KEY_SERVICE_KEY, GoogleDirectory::KEY_ADMIN_EMAIL,
        ];
        $merged = [];
        $layer  = [];
        $stmt   = $db->prepare(
            'SELECT `settingKey`, `settingValue`, `isSensitive`, `siteID` FROM `tblSettings` '
            . 'WHERE `settingKey` IN (?, ?, ?, ?, ?) AND (`siteID` IS NULL OR `siteID` = ?) '
            // The installation's row first, so an organisation's own row, read after it, wins.
            . 'ORDER BY (`siteID` IS NULL) DESC'
        );
        $stmt->bind_param('sssssi', $keys[0], $keys[1], $keys[2], $keys[3], $keys[4], $siteId);
        $stmt->execute();
        $rs = $stmt->get_result();
        while (($r = $rs->fetch_assoc()) !== null) {
            $value = SecretSettings::forReader($r['isSensitive'], $r['settingValue']);
            $value = is_string($value) === true ? $value : '';
            // A row of the organisation's that is empty counts as "not set here",
            // so the installation's value shows through, as at start-up.
            if ($r['siteID'] === null || $value !== '') {
                self::putDotted($merged, (string) $r['settingKey'], $value);
            }
            if ($r['siteID'] === null) {
                self::putDotted($layer, (string) $r['settingKey'], $value);
            }
        }
        $stmt->close();

        return ['merged' => $merged, 'layer' => $layer];
    }

    /** @param array<string, mixed> $into */
    private static function putDotted(array &$into, string $dotKey, string $value): void
    {
        $parts = explode('.', $dotKey);
        $last  = array_pop($parts);
        $node  = &$into;
        foreach ($parts as $p) {
            if (isset($node[$p]) === false || is_array($node[$p]) === false) {
                $node[$p] = [];
            }
            $node = &$node[$p];
        }
        $node[$last] = $value;
    }

    // =========================================================================
    // ▶️ A run
    // =========================================================================

    /**
     * Run the sync once for one organisation, as the administrator who pressed
     * the button. NEVER throws: a fault becomes an outcome word and changes nothing
     * further. Answers a report for the page that asked (the "listed" addresses
     * and names live only in this answer).
     *
     * @param array<string, mixed> $settings The merged settings (the Microsoft app's details).
     *
     * @return array{
     *   outcome: string, mode: string, people: int, listed: list<string>, listedMore: int,
     *   switchedOff: list<array{name: string, cause: string}>, wouldSwitchOff: list<array{name: string, cause: string}>,
     *   protected: list<array{name: string, cause: string}>, keptOn: int, heldBack: int, matched: int
     * }
     */
    public static function run(mysqli $db, int $siteId, int $actorId, array $settings, string $by = self::BY_HAND, int $confirmedUpTo = 0): array
    {
        $report = [
            'outcome' => self::OUTCOME_OFF, 'mode' => self::MODE_OFF, 'provider' => self::PROVIDER_MS, 'by' => $by, 'people' => 0, 'listed' => [], 'listedMore' => 0,
            'switchedOff' => [], 'wouldSwitchOff' => [], 'waiting' => [], 'protected' => [], 'keptOn' => 0, 'heldBack' => 0, 'matched' => 0,
        ];
        $claimed = false;
        try {
            $state          = self::stateFor($db, $siteId);
            $report['mode']     = $state['mode'];
            $report['provider'] = $state['provider'];
            if ($state['mode'] === self::MODE_OFF) {
                return $report;
            }
            // 🔌 Which directory: the organisation's one choice (D-260). The details are
            //    checked here once, and read again by the fetch that uses them.
            $creds = $state['provider'] === self::PROVIDER_GOOGLE
                ? GoogleDirectory::credentials($settings)
                : Teams::appCredentials($settings);
            if ($creds === null) {
                $report['outcome'] = self::OUTCOME_NOT_SET_UP;

                return $report;
            }
            // 🔒 One run at a time per organisation (a claim older than ten minutes is ignored).
            $claim = $db->prepare(
                'UPDATE `tblDirectorySync` SET `runningSince` = UTC_TIMESTAMP() WHERE `siteID` = ? '
                . 'AND (`runningSince` IS NULL OR `runningSince` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))'
            );
            $claim->bind_param('i', $siteId);
            $claim->execute();
            $claimed = $claim->affected_rows === 1;
            $claim->close();
            if ($claimed === false) {
                $report['outcome'] = self::OUTCOME_BUSY;

                return $report;
            }

            $read = $state['provider'] === self::PROVIDER_GOOGLE
                ? GoogleDirectory::fetchDirectory($creds)
                : self::fetchDirectory($creds);
            if ($read['outcome'] !== self::OUTCOME_DONE) {
                $report['outcome'] = $read['outcome'];
                self::finish($db, $siteId, $report, null);

                return $report;
            }
            $report['people'] = $read['people'];

            $accounts = self::accountsFor($db, $siteId);
            $marks    = self::marksFor($db, $siteId);
            $absent   = [];
            foreach ($marks as $uid => $m) {
                if ($m['absentHours'] !== null) {
                    $absent[$uid] = $m['absentHours'];
                }
            }
            // A nightly run can never confirm a large change: nobody has seen the list.
            $plan     = self::plan($read['addresses'], $read['people'], $state['lastSeen'], $accounts, $marks, $state['cap'], $absent, $state['graceHours'], $by === self::BY_HAND ? max(0, $confirmedUpTo) : 0);
            $report['matched'] = $plan['matched'];
            $names = self::namesOf($db, array_merge(
                array_column($plan['candidates'], 'userID'),
                array_column($plan['waiting'], 'userID'),
                array_column($plan['protected'], 'userID')
            ));
            $label = static fn (array $rows): array => array_map(
                static fn (array $r): array => ['name' => $names[$r['userID']] ?? 'Account #' . $r['userID'], 'cause' => $r['cause']],
                $rows
            );

            if ($plan['refusal'] === self::OUTCOME_EMPTY || $plan['refusal'] === self::OUTCOME_SHRUNK) {
                $report['outcome'] = $plan['refusal'];
                self::finish($db, $siteId, $report, null);

                return $report;
            }

            $report['listedMore'] = max(0, count($plan['listed']) - self::MAX_LISTED_SHOWN);
            $report['listed']     = array_slice($plan['listed'], 0, self::MAX_LISTED_SHOWN);
            $report['protected']  = $label($plan['protected']);
            $report['keptOn']     = $plan['keptOn'];
            $report['heldBack']   = count($plan['protected']) + $plan['keptOn'];
            $report['waiting']    = array_map(
                static fn (array $r): array => ['name' => $names[$r['userID']] ?? 'Account #' . $r['userID'], 'cause' => $r['cause'], 'hoursLeft' => $r['hoursLeft']],
                $plan['waiting']
            );
            // The directory's own count is the benchmark for the next run, even when this run stopped at the cap.
            $seenCount = $read['people'];

            // 📝 Remember who was seen there. In preview only this (it changes nobody's access).
            foreach ($plan['notes'] as $note) {
                // In Preview only "seen" and stopping a clock are written (both make things safer); starting a clock and every other note change only in mode On.
                if ($note['op'] === self::STATE_SEEN || $note['op'] === self::OP_CLEAR || $state['mode'] === self::MODE_ON) {
                    self::writeNote($db, $siteId, $note['userID'], $note['op'], $note['cause']);
                }
            }

            if ($plan['overCap'] === true) {
                $report['outcome']        = self::OUTCOME_OVER_CAP;
                $report['wouldSwitchOff'] = $label($plan['candidates']);
                self::finish($db, $siteId, $report, $seenCount, count($plan['candidates']));
                self::record($actorId, $siteId, $report);

                return $report;
            }
            if ($plan['largeChange'] === true) {
                $report['outcome']        = self::OUTCOME_LARGE_CHANGE;
                $report['wouldSwitchOff'] = $label($plan['candidates']);
                self::finish($db, $siteId, $report, $seenCount, count($plan['candidates']));
                self::record($actorId, $siteId, $report);

                return $report;
            }
            if ($state['mode'] === self::MODE_PREVIEW) {
                $report['outcome']        = self::OUTCOME_PREVIEW;
                $report['wouldSwitchOff'] = $label($plan['switchOff']);
                self::finish($db, $siteId, $report, $seenCount, count($plan['switchOff']));
                self::record($actorId, $siteId, $report);

                return $report;
            }

            // ✂️ Mode "on": switch off, one person at a time, each in its own transaction.
            $done = [];
            foreach ($plan['switchOff'] as $person) {
                if (self::switchOffOne($db, $siteId, $person['userID'], $person['cause']) === true) {
                    $done[] = $person;
                } else {
                    $report['heldBack']++;
                }
            }
            $report['outcome']     = self::OUTCOME_DONE;
            $report['switchedOff'] = $label($done);
            self::finish($db, $siteId, $report, $seenCount, count($plan['switchOff']));
            self::record($actorId, $siteId, $report);

            return $report;
        } catch (\Throwable $e) {
            // The words of the fault can quote an address; nothing of them is kept or shown.
            $report['outcome'] = self::OUTCOME_COULD_NOT_READ;
            try {
                self::finish($db, $siteId, $report, null);
            } catch (\Throwable $ignored) {
                // Nothing more can be done; the claim expires by itself.
            }

            return $report;
        }
    }

    // =========================================================================
    // 🌙 The nightly run (D-260)
    // =========================================================================

    /**
     * The organisations a nightly run would visit: active organisations whose
     * sync is in Preview or On and whose "also run every night" box is ticked.
     * An organisation with no row, or Off, is never visited.
     *
     * @return list<int>
     */
    public static function nightlySiteIds(mysqli $db): array
    {
        $out = [];
        $rs  = $db->query(
            "SELECT d.`siteID` FROM `tblDirectorySync` d INNER JOIN `tblSites` s ON s.`siteID` = d.`siteID` AND s.`isActive` = 1 "
            . "WHERE d.`syncMode` IN ('preview', 'on') AND d.`nightly` = 1 ORDER BY d.`siteID`"
        );
        if ($rs === false) {
            return [];
        }
        while (($r = $rs->fetch_assoc()) !== null) {
            $out[] = (int) $r['siteID'];
        }
        $rs->free();

        return $out;
    }

    /**
     * Decide, from facts only, whether a nightly run may go ahead for one
     * organisation: answers the outcome word that REFUSES it, or null when it
     * may run. Pure. Every rule here is one a hand run does not need because a
     * person is there to be asked (see the header).
     */
    public static function whyNightlyRefused(string $mode, bool $ready, string $source, ?string $lastHandRunAt): ?string
    {
        if ($mode !== self::MODE_PREVIEW && $mode !== self::MODE_ON) {
            return self::OUTCOME_OFF;
        }
        if ($ready === false || $source === self::CREDS_NONE) {
            return self::OUTCOME_NOT_SET_UP;
        }
        // Shared details need a global administrator, and a night-time run has nobody to ask.
        if ($source === self::CREDS_SHARED) {
            return self::OUTCOME_SHARED_CREDS;
        }
        // Acting by itself is allowed only after a person has seen a run.
        if ($mode === self::MODE_ON && $lastHandRunAt === null) {
            return self::OUTCOME_NEEDS_HAND_RUN;
        }

        return null;
    }

    /**
     * Run the nightly sync for every organisation that has it switched on.
     * NEVER throws, and one organisation's fault never stops the next. Answers
     * counts only (no name, no address) for the job's own page.
     *
     * @return array{organisations: int, ran: int, refused: int, failed: int}
     */
    public static function runNightly(mysqli $db): array
    {
        $out = ['organisations' => 0, 'ran' => 0, 'refused' => 0, 'failed' => 0];
        try {
            $sites = self::nightlySiteIds($db);
        } catch (\Throwable $e) {
            $out['failed']++;

            return $out;
        }
        foreach ($sites as $siteId) {
            $out['organisations']++;
            try {
                // The organisation's own context: the rules about who may be switched
                // off, and the activity record, both go by the organisation that is open.
                Site::forceContext($siteId);
                $state = self::stateFor($db, $siteId);
                $facts = self::settingsForSite($db, $siteId);
                $why   = self::whyNightlyRefused(
                    $state['mode'],
                    self::detailsReady($state['provider'], $facts['merged']),
                    self::sourceFor($state['provider'], $facts['merged'], $facts['layer']),
                    $state['lastHandRunAt']
                );
                if ($why !== null) {
                    self::noteRefusal($db, $siteId, $why);
                    $out['refused']++;
                    continue;
                }
                $report = self::run($db, $siteId, 0, $facts['merged'], self::BY_NIGHTLY);
                if ($report['outcome'] === self::OUTCOME_COULD_NOT_READ) {
                    $out['failed']++;
                } else {
                    $out['ran']++;
                }
            } catch (\Throwable $e) {
                // The words of a fault can quote an address: nothing of them is kept.
                $out['failed']++;
            }
        }

        return $out;
    }

    /**
     * Write down that a nightly run was refused, and why, without touching the
     * counts of the last real run or a run that may be going by hand.
     */
    private static function noteRefusal(mysqli $db, int $siteId, string $outcome): void
    {
        $by   = self::BY_NIGHTLY;
        $stmt = $db->prepare('UPDATE `tblDirectorySync` SET `lastRunAt` = UTC_TIMESTAMP(), `lastOutcome` = ?, `lastRunBy` = ? WHERE `siteID` = ?');
        $stmt->bind_param('ssi', $outcome, $by, $siteId);
        $stmt->execute();
        $stmt->close();
        Logger::activity(
            'DirectorySyncRun',
            'Directory sync in organisation #' . $siteId . ' (nightly): not run, ' . $outcome,
            null
        );
    }

    /**
     * Switch one person's membership of this organisation off, end their other
     * sign-ins and note it. Answers whether it was done. A person AccountGuard
     * will not let this administrator reach is left alone and counted held back.
     */
    private static function switchOffOne(mysqli $db, int $siteId, int $userId, string $cause): bool
    {
        if (AccountGuard::check($userId, AccountGuard::REACH_THIS_ORG, 'switch off an account found switched off in the directory') !== AccountGuard::ALLOW) {
            return false;
        }
        try {
            $db->begin_transaction();
            $stmt = $db->prepare(Memberships::SWITCH_OFF_ONE_SQL);
            $stmt->bind_param('ii', $userId, $siteId);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();
            if ($changed < 1) {
                $db->rollback();

                return false;
            }
            // 🏠 On a one-organisation portal the gate reads the account's own switch, so that goes too.
            //    An administrator of any kind is never reached (the plan already left them out; this repeats it).
            if (AccountGuard::isSingleOrganisation() === true) {
                $acct = $db->prepare('UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = ? AND `isActive` = 1 AND `isAdmin` = 0 AND `isRootAdmin` = 0');
                $acct->bind_param('i', $userId);
                $acct->execute();
                $acct->close();
            }
            self::writeNote($db, $siteId, $userId, self::STATE_SWITCHED_OFF, $cause);
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
                // The connection is gone.
            }

            return false;
        }
        // 🚪 Sign them out only when this was their LAST active place. On a portal with several
        //    organisations they stay signed in where they remain active, and the gate (SiteGate)
        //    refuses the organisation just switched off on their next request there.
        $stillBelong = false;
        try {
            $stillBelong = self::hasAnotherOrganisation($db, $userId, $siteId);
        } catch (\Throwable $ignored) {
            $stillBelong = false;
        }
        if ($stillBelong === false) {
            try {
                Auth::endOtherSessionsOf($db, $userId);
            } catch (\Throwable $ignored) {
                // Their access is already off; a failed sign-out is the lesser fault and is not repeated here.
            }
        }

        return true;
    }

    /**
     * Does this person still belong to an organisation OTHER than the one just
     * switched off? Asks `Site::organisationsFor()`, the one list of "your
     * organisations"; there is no second membership test here. A question that
     * cannot be answered counts as "no other", so the sign-out still happens
     * (the safer way round for a leaver).
     */
    private static function hasAnotherOrganisation(mysqli $db, int $userId, int $exceptSiteId): bool
    {
        try {
            foreach (Site::organisationsFor($userId, $db) as $org) {
                if ((int) $org['siteID'] !== $exceptSiteId) {
                    return true;
                }
            }
        } catch (\Throwable $ignored) {
            return false;
        }

        return false;
    }

    /** Store the last run's counts and word, and let go of the claim. */
    private static function finish(mysqli $db, int $siteId, array $report, ?int $seenCount, int $wouldSwitchOff = 0): void
    {
        $outcome  = (string) $report['outcome'];
        $switched = count($report['switchedOff']);
        $held     = (int) $report['heldBack'];
        $seen     = $seenCount;
        $stmt = $db->prepare(
            'UPDATE `tblDirectorySync` SET `runningSince` = NULL, `lastRunAt` = UTC_TIMESTAMP(), `lastOutcome` = ?, '
            . '`lastSwitchedOff` = ?, `lastWouldSwitchOff` = ?, `lastHeldBack` = ?, `lastSeenCount` = COALESCE(?, `lastSeenCount`), `lastRunBy` = ?, '
            . '`lastHandRunAt` = IF(? = \'hand\' AND ? = 1, UTC_TIMESTAMP(), `lastHandRunAt`) WHERE `siteID` = ?'
        );
        $by = (string) ($report['by'] ?? self::BY_HAND) === self::BY_NIGHTLY ? self::BY_NIGHTLY : self::BY_HAND;
        // 👀 A hand run counts as "a person has seen what a run does" ONLY when the
        //    read itself worked and got past the empty/shrunk refusals (a count
        //    was seen). A failed read, a refused read or a crash proves nothing, and
        //    counting it would let the first successful read act at night with
        //    nobody having looked (found by the independent check of D-260).
        $handSeen = $seen !== null ? 1 : 0;
        $stmt->bind_param('siiiissii', $outcome, $switched, $wouldSwitchOff, $held, $seen, $by, $by, $handSeen, $siteId);
        $stmt->execute();
        $stmt->close();
    }

    /** The activity record: fixed words and numbers only, never a name or an address. */
    private static function record(int $actorId, int $siteId, array $report): void
    {
        Logger::activity(
            'DirectorySyncRun',
            'Directory sync in organisation #' . $siteId . ' (' . (string) $report['provider'] . ', ' . (string) $report['mode'] . ', ' . (string) $report['by'] . '): ended ' . (string) $report['outcome']
                . '; read ' . (int) $report['people'] . ', matched ' . (int) $report['matched']
                . ', not yet invited ' . (count($report['listed']) + (int) $report['listedMore'])
                . ', switched off ' . count($report['switchedOff'])
                . ', would switch off ' . count($report['wouldSwitchOff'])
                . ', waiting ' . count($report['waiting'])
                . ', held back ' . (int) $report['heldBack'],
            $actorId > 0 ? $actorId : null
        );
    }

    // =========================================================================
    // 🔎 Reading this organisation's accounts and the portal's notes
    // =========================================================================

    /**
     * This organisation's members, with whether each can sign in here now and
     * whether each is somebody a run must never switch off. Erased and merged-away
     * accounts are left out entirely.
     *
     * @return list<array{userID: int, email: string, on: bool, protected: bool}>
     */
    private static function accountsFor(mysqli $db, int $siteId): array
    {
        $stmt = $db->prepare(
            'SELECT u.`userID`, u.`emailAddress`, u.`isActive` AS `userOn`, us.`isActive` AS `memberOn`, '
            . '(u.`isRootAdmin` = 1 OR u.`isAdmin` = 1 OR us.`isSiteAdmin` = 1 OR us.`isSiteRootAdmin` = 1) AS `isProtected` '
            . 'FROM `tblUserSites` us INNER JOIN `tblUsers` u ON u.`userID` = us.`userID` '
            . 'WHERE us.`siteID` = ? AND NOT ' . GdprEraser::emptiedAccountSql('u') . ' AND NOT ' . AccountMerge::mergedAwaySql('u')
        );
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while (($r = $res->fetch_assoc()) !== null) {
            $out[] = [
                'userID'    => (int) $r['userID'],
                'email'     => self::normaliseEmail((string) $r['emailAddress']),
                'on'        => (int) $r['memberOn'] === 1 && (int) $r['userOn'] === 1,
                'protected' => (int) $r['isProtected'] === 1,
            ];
        }
        $stmt->close();

        return $out;
    }

    /** @return array<int, array{state: string, cause: string, absentHours: ?int}> absentHours: whole hours since a run in mode On first saw the person missing or switched off; null = not noted. */
    private static function marksFor(mysqli $db, int $siteId): array
    {
        $stmt = $db->prepare(
            'SELECT `userID`, `syncState`, `cause`, IF(`absentSince` IS NULL, NULL, GREATEST(0, TIMESTAMPDIFF(HOUR, `absentSince`, NOW()))) AS `absentHours` '
            . 'FROM `tblDirectorySyncPerson` WHERE `siteID` = ?'
        );
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while (($r = $res->fetch_assoc()) !== null) {
            $out[(int) $r['userID']] = [
                'state' => (string) $r['syncState'], 'cause' => (string) ($r['cause'] ?? ''),
                'absentHours' => $r['absentHours'] === null ? null : (int) $r['absentHours'],
            ];
        }
        $stmt->close();

        return $out;
    }

    /**
     * Names for the report page only (an administrator reads them in this answer;
     * they are never stored or logged).
     *
     * @param list<int> $ids
     *
     * @return array<int, string>
     */
    private static function namesOf(mysqli $db, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) === 0) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt  = $db->prepare('SELECT `userID`, `fullName` FROM `tblUsers` WHERE `userID` IN (' . $marks . ')');
        $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while (($r = $res->fetch_assoc()) !== null) {
            $out[(int) $r['userID']] = (string) $r['fullName'];
        }
        $stmt->close();

        return $out;
    }

    /** Write (or change) one person's note. `seen` carries no cause. */
    private static function writeNote(mysqli $db, int $siteId, int $userId, string $state, string $cause): void
    {
        // ⏱️ The grace clock is not a state: it starts once (and never restarts while it is running), or stops.
        if ($state === self::OP_ABSENT) {
            $stmt = $db->prepare(
                'INSERT INTO `tblDirectorySyncPerson` (`siteID`, `userID`, `syncState`, `absentSince`) VALUES (?, ?, \'seen\', NOW()) '
                . 'ON DUPLICATE KEY UPDATE `absentSince` = COALESCE(`absentSince`, NOW())'
            );
            $stmt->bind_param('ii', $siteId, $userId);
            $stmt->execute();
            $stmt->close();

            return;
        }
        if ($state === self::OP_CLEAR) {
            $stmt = $db->prepare('UPDATE `tblDirectorySyncPerson` SET `absentSince` = NULL WHERE `siteID` = ? AND `userID` = ?');
            $stmt->bind_param('ii', $siteId, $userId);
            $stmt->execute();
            $stmt->close();

            return;
        }
        if ($state !== self::STATE_SEEN && $state !== self::STATE_SWITCHED_OFF && $state !== self::STATE_KEPT_ON) {
            return;
        }
        $causeOrNull = $state === self::STATE_SEEN || ($cause !== self::CAUSE_DISABLED && $cause !== self::CAUSE_MISSING) ? null : $cause;
        $stmt = $db->prepare(
            'INSERT INTO `tblDirectorySyncPerson` (`siteID`, `userID`, `syncState`, `cause`) VALUES (?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE `syncState` = VALUES(`syncState`), `cause` = VALUES(`cause`), `changedAt` = CURRENT_TIMESTAMP, `absentSince` = NULL'
        );
        $stmt->bind_param('iiss', $siteId, $userId, $state, $causeOrNull);
        $stmt->execute();
        $stmt->close();
    }
}
