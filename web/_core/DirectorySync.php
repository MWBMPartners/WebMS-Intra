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
 * cannot read an on-site Active Directory directly; and it runs only when an
 * administrator presses "Run now" (a scheduled run is a later package).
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

    /** The default and the hard maximum of the per-run switch-off cap. */
    public const DEFAULT_CAP = 20;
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

    /** Microsoft's own addresses, written once each. */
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
     * @return array{ok: bool, people: int, addresses: array<string, bool>, next: ?string}
     */
    public static function parsePage(array $decoded): array
    {
        $none = ['ok' => false, 'people' => 0, 'addresses' => [], 'next' => null];
        if (isset($decoded['value']) === false || is_array($decoded['value']) === false) {
            return $none;
        }
        $addresses = [];
        $people    = 0;
        foreach ($decoded['value'] as $row) {
            if (is_array($row) === false) {
                continue;
            }
            $people++;
            $enabled = ($row['accountEnabled'] ?? true) !== false;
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
            }
        }
        $next = $decoded['@odata.nextLink'] ?? null;
        $next = is_string($next) === true && self::nextLinkIsSafe($next) === true ? $next : null;

        return ['ok' => true, 'people' => $people, 'addresses' => $addresses, 'next' => $next];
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
     *
     * @return array{
     *   refusal: string,
     *   listed: list<string>,
     *   candidates: list<array{userID: int, cause: string}>,
     *   switchOff: list<array{userID: int, cause: string}>,
     *   protected: list<array{userID: int, cause: string}>,
     *   keptOn: int,
     *   overCap: bool,
     *   notes: list<array{userID: int, op: string, cause: string}>,
     *   matched: int
     * }
     */
    public static function plan(array $directory, int $people, int $lastSeen, array $accounts, array $marks, int $cap): array
    {
        $plan = [
            'refusal' => '', 'listed' => [], 'candidates' => [], 'switchOff' => [], 'protected' => [],
            'keptOn' => 0, 'overCap' => false, 'notes' => [], 'matched' => 0,
        ];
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
        if (count($plan['candidates']) > max(1, min(self::MAX_CAP, $cap))) {
            $plan['overCap'] = true;
            $plan['refusal'] = self::OUTCOME_OVER_CAP;

            return $plan;
        }
        $plan['switchOff'] = $plan['candidates'];

        return $plan;
    }

    /**
     * What a run's ending word means, in plain words, for the page that shows it.
     * The ONE place these sentences are written. `$cap` is the organisation's limit.
     */
    public static function outcomeWords(string $outcome, int $cap): string
    {
        switch ($outcome) {
            case self::OUTCOME_DONE:
                return 'The run finished.';
            case self::OUTCOME_PREVIEW:
                return 'Preview finished. Nobody\'s access was changed.';
            case self::OUTCOME_EMPTY:
                return 'Microsoft sent back nobody, so the portal did nothing. An empty answer is treated as a failed read, never as "everybody has left". '
                    . 'Check that the permission was granted (step 1 above) and try again.';
            case self::OUTCOME_SHRUNK:
                return 'Microsoft sent back fewer than half the people it sent last time, so the portal did nothing: that looks like a failed read, not a lot of leavers. '
                    . 'If the company really did shrink that much, switch those people off by hand in Admin, Users.';
            case self::OUTCOME_OVER_CAP:
                return 'That would switch off more people than your limit (' . $cap . '), so the portal switched off NOBODY. '
                    . 'Look at the list below. If it is right, raise the limit and run again, or switch them off by hand in Admin, Users.';
            case self::OUTCOME_NO_TOKEN:
                return 'Microsoft would not give the portal a key. Usually the sign-in app\'s secret has run out or was typed wrongly, or the tenant ID is wrong. '
                    . 'Nothing was changed.';
            case self::OUTCOME_NO_PERMISSION:
                return 'Microsoft refused to share the people list. The permission "User.Read.All" has probably not been granted yet: follow step 1 above, '
                    . 'including the "Grant admin consent" button. Nothing was changed.';
            case self::OUTCOME_UNREACHABLE:
                return 'Microsoft could not be reached, or was too slow. Nothing was changed. Try again shortly.';
            case self::OUTCOME_BAD_ANSWER:
                return 'Microsoft\'s answer was not in the form the portal expected, or the list was too long to read safely. Nothing was changed.';
            case self::OUTCOME_NOT_SET_UP:
                return 'The Microsoft app used for "Sign in with Microsoft" is not fully set up (its tenant ID, client ID or client secret is missing), '
                    . 'and directory sync uses the same app. Finish that first.';
            case self::OUTCOME_COULD_NOT_READ:
                return 'The portal could not read or write its own records just now, so it stopped. Try again shortly.';
            case self::OUTCOME_BUSY:
                return 'Another run is already going for this organisation. Wait a few minutes and try again.';
            case self::OUTCOME_OFF:
                return 'Directory sync is off for this organisation. Turn on "Preview" first.';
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
    public static function whyNotAllowed(string $source, bool $isGlobalAdmin): ?string
    {
        if ($source === self::CREDS_SHARED && $isGlobalAdmin === false) {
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
        $fail = static fn (string $word): array => ['outcome' => $word, 'people' => 0, 'addresses' => []];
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
            if ($parsed['next'] === null) {
                return ['outcome' => self::OUTCOME_DONE, 'people' => $people, 'addresses' => $addresses];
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
     * @return array{mode: string, cap: int, lastSeen: int, lastRunAt: ?string, lastOutcome: ?string, lastSwitchedOff: int, lastWouldSwitchOff: int, lastHeldBack: int}
     */
    public static function stateFor(mysqli $db, int $siteId): array
    {
        $out  = ['mode' => self::MODE_OFF, 'cap' => self::DEFAULT_CAP, 'lastSeen' => 0, 'lastRunAt' => null, 'lastOutcome' => null,
            'lastSwitchedOff' => 0, 'lastWouldSwitchOff' => 0, 'lastHeldBack' => 0];
        $stmt = $db->prepare(
            'SELECT `syncMode`, `switchOffCap`, `lastSeenCount`, `lastRunAt`, `lastOutcome`, `lastSwitchedOff`, `lastWouldSwitchOff`, `lastHeldBack` '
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
    public static function run(mysqli $db, int $siteId, int $actorId, array $settings): array
    {
        $report = [
            'outcome' => self::OUTCOME_OFF, 'mode' => self::MODE_OFF, 'people' => 0, 'listed' => [], 'listedMore' => 0,
            'switchedOff' => [], 'wouldSwitchOff' => [], 'protected' => [], 'keptOn' => 0, 'heldBack' => 0, 'matched' => 0,
        ];
        $claimed = false;
        try {
            $state          = self::stateFor($db, $siteId);
            $report['mode'] = $state['mode'];
            if ($state['mode'] === self::MODE_OFF) {
                return $report;
            }
            $creds = Teams::appCredentials($settings);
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

            $read = self::fetchDirectory($creds);
            if ($read['outcome'] !== self::OUTCOME_DONE) {
                $report['outcome'] = $read['outcome'];
                self::finish($db, $siteId, $report, null);

                return $report;
            }
            $report['people'] = $read['people'];

            $accounts = self::accountsFor($db, $siteId);
            $marks    = self::marksFor($db, $siteId);
            $plan     = self::plan($read['addresses'], $read['people'], $state['lastSeen'], $accounts, $marks, $state['cap']);
            $report['matched'] = $plan['matched'];
            $names = self::namesOf($db, array_merge(
                array_column($plan['candidates'], 'userID'),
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
            // The directory's own count is the benchmark for the next run, even when this run stopped at the cap.
            $seenCount = $read['people'];

            // 📝 Remember who was seen there. In preview only this (it changes nobody's access).
            foreach ($plan['notes'] as $note) {
                if ($note['op'] === self::STATE_SEEN || $state['mode'] === self::MODE_ON) {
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
            . '`lastSwitchedOff` = ?, `lastWouldSwitchOff` = ?, `lastHeldBack` = ?, `lastSeenCount` = COALESCE(?, `lastSeenCount`) WHERE `siteID` = ?'
        );
        $stmt->bind_param('siiiii', $outcome, $switched, $wouldSwitchOff, $held, $seen, $siteId);
        $stmt->execute();
        $stmt->close();
    }

    /** The activity record: fixed words and numbers only, never a name or an address. */
    private static function record(int $actorId, int $siteId, array $report): void
    {
        Logger::activity(
            'DirectorySyncRun',
            'Directory sync in organisation #' . $siteId . ' (' . (string) $report['mode'] . '): ended ' . (string) $report['outcome']
                . '; read ' . (int) $report['people'] . ', matched ' . (int) $report['matched']
                . ', not yet invited ' . (count($report['listed']) + (int) $report['listedMore'])
                . ', switched off ' . count($report['switchedOff'])
                . ', would switch off ' . count($report['wouldSwitchOff'])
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

    /** @return array<int, array{state: string, cause: string}> */
    private static function marksFor(mysqli $db, int $siteId): array
    {
        $stmt = $db->prepare('SELECT `userID`, `syncState`, `cause` FROM `tblDirectorySyncPerson` WHERE `siteID` = ?');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while (($r = $res->fetch_assoc()) !== null) {
            $out[(int) $r['userID']] = ['state' => (string) $r['syncState'], 'cause' => (string) ($r['cause'] ?? '')];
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
        if ($state !== self::STATE_SEEN && $state !== self::STATE_SWITCHED_OFF && $state !== self::STATE_KEPT_ON) {
            return;
        }
        $causeOrNull = $state === self::STATE_SEEN || ($cause !== self::CAUSE_DISABLED && $cause !== self::CAUSE_MISSING) ? null : $cause;
        $stmt = $db->prepare(
            'INSERT INTO `tblDirectorySyncPerson` (`siteID`, `userID`, `syncState`, `cause`) VALUES (?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE `syncState` = VALUES(`syncState`), `cause` = VALUES(`cause`), `changedAt` = CURRENT_TIMESTAMP'
        );
        $stmt->bind_param('iiss', $siteId, $userId, $state, $causeOrNull);
        $stmt->execute();
        $stmt->close();
    }
}
