<?php
// Path: _core/Mailercloud.php
/**
 * -----------------------------------------------------------------------------
 * Mailercloud list syncing 📬
 * -----------------------------------------------------------------------------
 * Keeps ONE Mailercloud list in step with the members who ticked the
 * newsletter choice. This is the ONE place anything about Mailercloud's
 * contact service is decided or sent (the sending route is the ordinary SMTP
 * route and is described on the e-mail page, not here).
 *
 * WHO GOES (the owner, 18 December 2026): only a member with a stored,
 * explicit `tblNewsletterSubscription.optedIn = 1` row, whose account is
 * active, who still belongs to the organisation and has an address, and who
 * has not been merged away. The newsletter itself treats "no choice made" as
 * opted in; this deliberately does NOT, because here the details leave the
 * portal for an outside company and a default is not a choice.
 *
 * WHAT GOES: the e-mail address and the list's identifier. No name, no
 * telephone number, nothing else.
 *
 * HOW: `sweep()` is one step of the mail job (`cron/mail-queue`). It compares
 * who SHOULD be on the list with who has been sent (`tblMailercloudMember`),
 * removes the ones who should not be and adds the ones who are missing. A
 * removal is a `DELETE /contacts/{address}` (Mailercloud accepts the address
 * in place of its own number); an add is `POST /contacts/upsert`. Both go
 * through `SafeFetch`, HTTPS only, and the key travels in a header, is kept
 * scrambled by `SecretSettings` and is never printed or logged.
 *
 * WHAT IT CANNOT DO (said plainly): Mailercloud's own unsubscribe link
 * is not read back. Its campaign webhook's payload is not documented, so
 * nothing here guesses it; a person who unsubscribes there stays opted in
 * HERE until they untick the choice in the portal. Removing a contact from
 * the list is a hard delete of that contact at Mailercloud. Nothing here has
 * been run against a real Mailercloud account.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class Mailercloud
{
    /** The company's host, the ONLY one this class sends to. */
    public const HOST = 'cloudapi.mailercloud.com';

    /** Where the contact service lives (documented at the company's developer site). */
    public const BASE = 'https://cloudapi.mailercloud.com/v1';

    /** Most requests one sweep makes for one organisation (shared hosting runs short). */
    public const CALLS_PER_SWEEP = 40;

    /** What an administrator is told about the last attempt. */
    public const RESULT_WORDS = [
        ''            => 'Nothing has been sent yet.',
        'ok'          => 'The last run worked.',
        'bad-key'     => 'Mailercloud did not accept the key. Check it was copied whole.',
        'bad-list'    => 'Mailercloud did not accept the list. Check the list identifier.',
        'rate-limit'  => 'Mailercloud asked us to slow down; the portal will carry on at the next run.',
        'unreachable' => 'Mailercloud could not be reached; the portal will try again.',
        'too-slow'    => 'Mailercloud was too slow to answer; the portal will try again.',
        'failed'      => 'A request failed. The portal will try again.',
    ];

    /** @var (\Closure(string, string, string, string): array{ok: bool, status?: int, reason?: string})|null */
    private static ?\Closure $transport = null;

    /** TEST ONLY: stands in for the web request (method, address, body, key). */
    public static function useTransportForTests(?\Closure $transport): void
    {
        self::$transport = $transport;
    }

    /** @return array{ok: bool, key: string, reason: string} */
    public static function checkKey(string $typed): array
    {
        $key = trim($typed);
        if (preg_match('/^[A-Za-z0-9._~+\/=:-]{16,300}$/', $key) !== 1) {
            return ['ok' => false, 'key' => '', 'reason' => 'That does not look like a Mailercloud key. Copy the whole key from Mailercloud, Settings, API.'];
        }

        return ['ok' => true, 'key' => $key, 'reason' => ''];
    }

    /** @return array{ok: bool, listId: string, reason: string} */
    public static function checkListId(string $typed): array
    {
        $id = trim($typed);
        if (preg_match('/^[A-Za-z0-9_-]{3,60}$/', $id) !== 1) {
            return ['ok' => false, 'listId' => '', 'reason' => 'That does not look like a Mailercloud list identifier (letters, numbers, dashes and underscores only).'];
        }

        return ['ok' => true, 'listId' => $id, 'reason' => ''];
    }

    /**
     * One request. Never throws; answers a RESULT_WORDS key, and for a
     * removal also whether the contact was already gone.
     *
     * @return array{word: string, gone: bool}
     */
    public static function call(string $method, string $path, string $body, string $key): array
    {
        $url = self::BASE . $path;
        try {
            if (self::$transport !== null) {
                $answer = (self::$transport)($method, $url, $body, $key);
            } else {
                $headers = ['Authorization: ' . $key, 'Content-Type: application/json', 'User-Agent: WebMS-Intra-Mailercloud/1.0'];
                $opts    = ['timeoutSeconds' => 10, 'connectTimeoutSeconds' => 5, 'httpsOnly' => true, 'maxBytes' => 8192];
                $answer  = $method === 'DELETE'
                    ? SafeFetch::delete($url, $headers, $opts)
                    : SafeFetch::post($url, $body, $headers, $opts);
            }
        } catch (\Throwable) {
            // Nothing from the exception is kept: its words can quote the key.
            return ['word' => 'failed', 'gone' => false];
        }
        if (($answer['ok'] ?? false) === true) {
            return ['word' => 'ok', 'gone' => false];
        }
        $status = (int) ($answer['status'] ?? 0);
        if ($method === 'DELETE' && $status === 404) {
            return ['word' => 'ok', 'gone' => true];
        }
        if ($status === 401 || $status === 403) {
            return ['word' => 'bad-key', 'gone' => false];
        }
        if ($status === 429) {
            return ['word' => 'rate-limit', 'gone' => false];
        }
        if ($status === 400 || $status === 404 || $status === 422) {
            return ['word' => 'bad-list', 'gone' => false];
        }

        return ['word' => match ((string) ($answer['reason'] ?? '')) {
            'unreachable' => 'unreachable',
            'too-slow'    => 'too-slow',
            default       => 'failed',
        }, 'gone' => false];
    }

    /** Add (or update) one address on the list. */
    public static function addContact(string $key, string $listId, string $email): string
    {
        $body = (string) json_encode(['email' => $email, 'list_id' => $listId], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::call('POST', '/contacts/upsert', $body, $key)['word'];
    }

    /** Remove one address from Mailercloud. An address already gone counts as removed. */
    public static function removeContact(string $key, string $email): string
    {
        return self::call('DELETE', '/contacts/' . rawurlencode($email), '', $key)['word'];
    }

    /** The "check the key" request: asks for the first page of the account's lists. */
    public static function checkConnection(string $key): string
    {
        $body = (string) json_encode(['limit' => 10, 'list_type' => 1, 'page' => 1]);

        return self::call('POST', '/lists/search', $body, $key)['word'];
    }

    /**
     * The organisation's setup, key opened. Null when none is stored.
     *
     * @return array{isActive: bool, key: string, listId: string}|null
     */
    public static function setupFor(\mysqli $db, int $siteId): ?array
    {
        $stmt = $db->prepare('SELECT isActive, apiKeySealed, listId FROM tblMailercloudSetup WHERE siteID = ? LIMIT 1');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return null;
        }
        $key = $row['apiKeySealed'] === null ? null : SecretSettings::open((string) $row['apiKeySealed']);

        return ['isActive' => (int) $row['isActive'] === 1, 'key' => (string) ($key ?? ''), 'listId' => (string) $row['listId']];
    }

    /**
     * Members who should be on the list: a map userID => address.
     *
     * @return array<int, string>
     */
    public static function wanted(\mysqli $db, int $siteId): array
    {
        $sql = 'SELECT u.userID, u.emailAddress FROM tblUsers u '
            . 'INNER JOIN tblUserSites us ON us.userID = u.userID AND us.siteID = ? AND us.isActive = 1 '
            . 'INNER JOIN tblNewsletterSubscription s ON s.userID = u.userID AND s.siteID = us.siteID AND s.optedIn = 1 '
            . 'WHERE u.isActive = 1 AND u.emailAddress IS NOT NULL AND u.emailAddress <> \'\' '
            . 'AND NOT ' . AccountMerge::mergedAwaySql('u');
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $out = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $out[(int) $r['userID']] = (string) $r['emailAddress'];
        }
        $stmt->close();

        return $out;
    }

    /**
     * One pass for every organisation that has Mailercloud switched on. Never
     * throws. Numbers only.
     *
     * @return array{ran: int, added: int, removed: int, failed: int}
     */
    public static function sweep(\mysqli $db): array
    {
        $totals = ['ran' => 0, 'added' => 0, 'removed' => 0, 'failed' => 0];
        try {
            $sites = $db->query('SELECT siteID FROM tblMailercloudSetup WHERE isActive = 1 OR siteID IN (SELECT siteID FROM tblMailercloudMember)')->fetch_all(MYSQLI_ASSOC);
        } catch (\Throwable) {
            $totals['failed'] = 1;

            return $totals;
        }
        foreach ($sites as $s) {
            $one = self::sweepSite($db, (int) $s['siteID'], self::CALLS_PER_SWEEP);
            $totals['ran']++;
            $totals['added']   += $one['added'];
            $totals['removed'] += $one['removed'];
            $totals['failed']  += $one['failed'];
        }

        return $totals;
    }

    /**
     * One organisation's pass. Removals first (a person who withdrew must go
     * before somebody new is added), then additions, at most `$calls` requests
     * in all. Stops at the first answer that means "later" (rate limit,
     * unreachable) or "wrong setup" (key, list).
     *
     * @return array{added: int, removed: int, failed: int, word: string}
     */
    public static function sweepSite(\mysqli $db, int $siteId, int $calls): array
    {
        $out = ['added' => 0, 'removed' => 0, 'failed' => 0, 'word' => 'ok'];
        try {
            $setup = self::setupFor($db, $siteId);
            // Switched OFF means nobody is wanted: everybody already sent is
            // removed, so turning it off really takes the members back out.
            if ($setup === null || $setup['key'] === '' || ($setup['isActive'] === true && $setup['listId'] === '')) {
                $out['word'] = '';

                return $out;
            }
            $wanted = $setup['isActive'] === true ? self::wanted($db, $siteId) : [];
            $stmt = $db->prepare('SELECT userID, emailSent FROM tblMailercloudMember WHERE siteID = ?');
            $stmt->bind_param('i', $siteId);
            $stmt->execute();
            $held = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                $held[(int) $r['userID']] = (string) $r['emailSent'];
            }
            $stmt->close();

            $stop = static fn (string $w): bool => $w !== 'ok';
            // 1️⃣ Removals: not wanted any more, or the address changed.
            foreach ($held as $uid => $sent) {
                if ($calls <= 0) {
                    break;
                }
                if (isset($wanted[$uid]) === true && strcasecmp($wanted[$uid], $sent) === 0) {
                    continue;
                }
                $calls--;
                $w = self::removeContact($setup['key'], $sent);
                if ($w !== 'ok') {
                    $out['failed']++;
                    $out['word'] = $w;
                    if ($stop($w) === true) {
                        break;
                    }
                    continue;
                }
                self::forgetRow($db, $siteId, $uid);
                unset($held[$uid]);
                $out['removed']++;
            }
            // 2️⃣ Additions: wanted and not held (including a changed address).
            if ($out['word'] === 'ok') {
                foreach ($wanted as $uid => $email) {
                    if ($calls <= 0) {
                        break;
                    }
                    if (isset($held[$uid]) === true) {
                        continue;
                    }
                    $calls--;
                    $w = self::addContact($setup['key'], $setup['listId'], $email);
                    if ($w !== 'ok') {
                        $out['failed']++;
                        $out['word'] = $w;
                        break;
                    }
                    $ins = $db->prepare(
                        'INSERT INTO tblMailercloudMember (siteID, userID, emailSent) VALUES (?, ?, ?) '
                        . 'ON DUPLICATE KEY UPDATE emailSent = VALUES(emailSent), sentAt = UTC_TIMESTAMP()'
                    );
                    $ins->bind_param('iis', $siteId, $uid, $email);
                    $ins->execute();
                    $ins->close();
                    $out['added']++;
                }
            }
            self::recordResult($db, $siteId, $out['word']);
        } catch (\Throwable) {
            $out['failed']++;
            $out['word'] = 'failed';
        }

        return $out;
    }

    private static function forgetRow(\mysqli $db, int $siteId, int $userId): void
    {
        $stmt = $db->prepare('DELETE FROM tblMailercloudMember WHERE siteID = ? AND userID = ?');
        $stmt->bind_param('ii', $siteId, $userId);
        $stmt->execute();
        $stmt->close();
    }

    /** Keep one word and the time, UTC, for the admin page. */
    public static function recordResult(\mysqli $db, int $siteId, string $word): void
    {
        if (array_key_exists($word, self::RESULT_WORDS) === false) {
            $word = 'failed';
        }
        $stmt = $db->prepare('UPDATE tblMailercloudSetup SET lastResult = ?, lastRunAt = UTC_TIMESTAMP() WHERE siteID = ?');
        $stmt->bind_param('si', $word, $siteId);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * 🧹 An erasure: remove these accounts from Mailercloud NOW, before their
     * rows are deleted. THROWS when a removal fails for any reason but "already
     * gone", so the erasure stops and is run again (an erased person must
     * not stay in an outside company's list because a request was lost).
     *
     * @param list<int> $userIds
     * @return int Contacts removed.
     */
    public static function removeNowForErasure(\mysqli $db, array $userIds): int
    {
        $removed = 0;
        foreach (array_values(array_unique(array_map('intval', $userIds))) as $uid) {
            $stmt = $db->prepare('SELECT siteID, emailSent FROM tblMailercloudMember WHERE userID = ?');
            $stmt->bind_param('i', $uid);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            foreach ($rows as $r) {
                $site  = (int) $r['siteID'];
                $setup = self::setupFor($db, $site);
                if ($setup === null || $setup['key'] === '') {
                    throw new \RuntimeException('a Mailercloud contact could not be removed: the key cannot be read');
                }
                if (self::removeContact($setup['key'], (string) $r['emailSent']) !== 'ok') {
                    throw new \RuntimeException('a Mailercloud contact could not be removed');
                }
                self::forgetRow($db, $site, $uid);
                $removed++;
            }
        }

        return $removed;
    }
}
