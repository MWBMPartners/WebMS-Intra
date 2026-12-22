<?php
// Path: _core/NoticeboardMedia.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — Upload Ledger Helpers 🖼️ (#363)
 * -----------------------------------------------------------------------------
 * Shared logic for tblNoticeboardUploads (PrayerChain-style helper — see
 * _core/PrayerChain.php for the precedent) so noticeboard/api/save.php and
 * noticeboard/api/upload.php don't each reimplement "which token does this
 * poster's mediaUrl point at" / "is this upload still referenced by a live
 * poster".
 *
 * Two responsibilities:
 *   1. linkToPoster()  — called from save.php's upsert loop. When a saved
 *      poster's mediaUrl resolves to one of OUR /noticeboard/media?f=<token>
 *      URLs, stamp that upload row's posterID so the cleanup pass below can
 *      tell "attached" uploads from "abandoned" ones.
 *   2. cleanupOrphans() — called from save.php AFTER its existing
 *      soft-delete step. Deletes the file + row for any upload that is
 *      either (a) still unattached (posterID IS NULL) or (b) attached to a
 *      poster that is now soft-deleted, PROVIDED it is older than a small
 *      grace window (so an in-flight upload/edit never races a delete) AND
 *      no LIVE poster's mediaUrl still references the same storedName
 *      (defensive double-check — belt and braces alongside the posterID
 *      link). Every failure is caught + logged; a cleanup failure must never
 *      break the save request it's piggybacking on.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/363
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

class NoticeboardMedia
{
    /**
     * How long an upload that no notice has claimed yet is left alone. A day,
     * not minutes: somebody filling in the form for a while must not lose their
     * picture because another administrator saved a different notice (#1162).
     */
    private const UNATTACHED_GRACE_HOURS = 24;

    /**
     * How long a REMOVED notice's picture is kept, counted from `deletedAt`
     * (UTC). Removing a notice must not destroy the only copy of its poster the
     * same minute. A notice removed before migration 308 has no `deletedAt`,
     * and nobody knows how long ago it went, so its file is KEPT.
     */
    private const DELETED_KEEP_DAYS = 30;

    /**
     * Extract the storedName token from one of our OWN /noticeboard/media
     * URLs (e.g. "/noticeboard/media?f=<32 hex>.<ext>"). Returns null for
     * anything else (externally-hosted URL, Canva embed, empty string) —
     * those are simply not ours to link/clean up.
     *
     * @param string $mediaUrl The poster's stored mediaUrl (already
     *                         scheme-allowlisted by save.php's $safeUrl).
     *
     * @return string|null The validated `[a-f0-9]{32}\.ext` token, or null.
     */
    public static function extractStoredName(string $mediaUrl): ?string
    {
        if (str_contains($mediaUrl, 'noticeboard/media') === false) {
            return null;
        }
        $query = (string) (parse_url($mediaUrl, PHP_URL_QUERY) ?? '');
        parse_str($query, $params);
        $f = (string) ($params['f'] ?? '');
        if (preg_match('/^[a-f0-9]{32}\.(png|jpe?g|gif|webp|mp4|webm)$/', $f) !== 1) {
            return null;
        }
        return $f;
    }

    /**
     * Stamp tblNoticeboardUploads.posterID for the upload (if any) that this
     * poster's mediaUrl refers to. No-op if the URL isn't one of ours, or no
     * matching (unattached-or-same-poster) upload row exists. Best-effort —
     * caught + logged, never thrown past this method.
     *
     * @param int    $siteId   Current site (tenant scope).
     * @param int    $posterId The poster row this mediaUrl now belongs to.
     * @param string $mediaUrl The poster's stored mediaUrl.
     *
     * @return void
     */
    public static function linkToPoster(int $siteId, int $posterId, string $mediaUrl): void
    {
        $storedName = self::extractStoredName($mediaUrl);
        if ($storedName === null) {
            return;
        }
        try {
            $db   = App::db();
            $stmt = $db->prepare(
                'UPDATE tblNoticeboardUploads SET posterID = ? '
                . 'WHERE siteID = ? AND storedName = ?'
            );
            if ($stmt === false) {
                return;
            }
            $stmt->bind_param('iis', $posterId, $siteId, $storedName);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            Logger::errorPlatform(
                'NoticeboardMedia',
                'Warning',
                'LINK_UPLOAD_FAIL',
                'Failed to link upload to poster #' . $posterId,
                $e->getMessage()
            );
        }
    }

    /**
     * Delete files + rows for uploads that are orphaned: unattached
     * (posterID IS NULL) for more than a day, or attached to a poster that was
     * removed more than 30 days ago (a removal with no recorded moment is kept). A live poster's mediaUrl is re-checked directly
     * before any delete (never remove a file still referenced by a live
     * poster, even if the posterID link is stale for some reason). Every
     * step is best-effort — a failure here is logged, never thrown, so it
     * can't break the save() request it's piggybacking on.
     *
     * @param int $siteId Current site (tenant scope).
     *
     * @return void
     */
    public static function cleanupOrphans(int $siteId): void
    {
        try {
            $db = App::db();

            // 🔍 Candidates: unattached for over a day, or attached to a poster
            //    removed over 30 days ago. `deletedAt IS NULL` never qualifies.
            $stmt = $db->prepare(
                'SELECT u.uploadID, u.storedName '
                . 'FROM tblNoticeboardUploads u '
                . 'LEFT JOIN tblNoticeboardPosters p ON p.posterID = u.posterID '
                . 'WHERE u.siteID = ? '
                . '  AND ((u.posterID IS NULL AND u.createdAt < (NOW() - INTERVAL ' . self::UNATTACHED_GRACE_HOURS . ' HOUR)) '
                . '    OR (p.`isDeleted` = 1 AND p.`deletedAt` IS NOT NULL '
                . '        AND p.`deletedAt` < (UTC_TIMESTAMP() - INTERVAL ' . self::DELETED_KEEP_DAYS . ' DAY)))'
            );
            if ($stmt === false) {
                return;
            }
            $stmt->bind_param('i', $siteId);
            $stmt->execute();
            $res = $stmt->get_result();
            $candidates = [];
            while ($row = $res->fetch_assoc()) {
                $candidates[] = [
                    'uploadID'   => (int) $row['uploadID'],
                    'storedName' => (string) $row['storedName'],
                ];
            }
            $stmt->close();

            if ($candidates === []) {
                return;
            }

            $uploadDir = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard';

            // 🛡️ Never delete a file a LIVE poster still references — checked
            //    directly against mediaUrl (belt-and-braces alongside the
            //    posterID link, in case linkToPoster() ever missed a rename).
            $liveCheck = $db->prepare(
                "SELECT posterID FROM tblNoticeboardPosters "
                . "WHERE siteID = ? AND isDeleted = 0 AND mediaUrl LIKE CONCAT('%', ?, '%') LIMIT 1"
            );

            foreach ($candidates as $c) {
                if ($liveCheck !== false) {
                    $liveCheck->bind_param('is', $siteId, $c['storedName']);
                    $liveCheck->execute();
                    $stillLive = $liveCheck->get_result()->fetch_assoc() !== null;
                    if ($stillLive === true) {
                        continue;
                    }
                }

                // 🗑️ File first (best-effort — a missing file on disk is not
                //    fatal, the row is the source of truth).
                $path = $uploadDir . DIRECTORY_SEPARATOR . $c['storedName'];
                if (is_file($path) === true) {
                    if (@unlink($path) === false) {
                        Logger::errorPlatform(
                            'NoticeboardMedia',
                            'Warning',
                            'CLEANUP_UNLINK_FAIL',
                            'Failed to delete orphaned noticeboard upload file',
                            $path
                        );
                        // Keep the row so we retry next time rather than
                        // losing track of an un-deletable file.
                        continue;
                    }
                }

                // 🧼 The private original kept beside a cleaned picture (D-279) goes with it, so no copy of a
                //    removed picture is left on the disk. Best effort: a missing file is the usual case.
                $original = ImageClean::originalPathFor($c['storedName']);
                //    If it cannot be deleted the row is KEPT (as for the served file) so the next pass tries again:
                //    deleting the row would leave a private original, with its hidden location details, orphaned for ever.
                //    The log line names no file and holds nothing from the picture.
                if (is_file($original) === true && @unlink($original) === false) {
                    Logger::errorPlatform(
                        'NoticeboardMedia',
                        'Warning',
                        'CLEANUP_ORIGINAL_UNLINK_FAIL',
                        'Failed to delete the private original of an orphaned noticeboard upload',
                        'upload #' . (int) $c['uploadID']
                    );
                    continue;
                }

                $del = $db->prepare('DELETE FROM tblNoticeboardUploads WHERE uploadID = ?');
                if ($del !== false) {
                    $del->bind_param('i', $c['uploadID']);
                    $del->execute();
                    $del->close();
                }
            }
            if ($liveCheck !== false) {
                $liveCheck->close();
            }
        } catch (\Throwable $e) {
            Logger::errorPlatform(
                'NoticeboardMedia',
                'Warning',
                'CLEANUP_FAIL',
                'Noticeboard upload cleanup pass failed',
                $e->getMessage()
            );
        }
    }

    // =========================================================================
    // 🔒 Who may fetch a file (D-285, #1257)
    // =========================================================================

    /** @var array<string,bool> Whether `mediaShareToken` exists, per connection, for this request. */
    private static array $shareColumnCache = [];

    /** The shape of a share link and of a foyer link: 48 lower-case hex characters. */
    private const TOKEN_PATTERN = '/^[a-f0-9]{48}$/';

    /**
     * Has migration 505 added the share-link column? Asked once a request; before it the share branch is
     * skipped and everything else still answers.
     */
    public static function hasShareColumn(\mysqli $db): bool
    {
        $key = (string) spl_object_id($db);
        if (isset(self::$shareColumnCache[$key]) === true) {
            return self::$shareColumnCache[$key];
        }
        $has = false;
        try {
            $r = $db->query("SHOW COLUMNS FROM `tblNoticeboardPosters` LIKE 'mediaShareToken'");
            $has = $r !== false && $r->num_rows > 0;
        } catch (\Throwable $e) {
            $has = false;
        }
        self::$shareColumnCache[$key] = $has;

        return $has;
    }

    /** A new share token: 48 hex characters from the system's random source. */
    public static function newShareToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    /** True when `$token` has the shape of a share or foyer token (nothing is asked of the database yet). */
    public static function isTokenShape(mixed $token): bool
    {
        return is_string($token) === true && preg_match(self::TOKEN_PATTERN, $token) === 1;
    }

    /**
     * The whole address of one file with a share token, for a manager to copy. `PortalAddress` gives an address
     * that works in an e-mail.
     */
    public static function shareAddress(int $siteId, string $stored, string $token): string
    {
        return PortalAddress::forPage('noticeboard/media', $siteId) . '?f=' . rawurlencode($stored) . '&token=' . rawurlencode($token);
    }

    /**
     * The share token a notice holds now, or null (none, or the column is not there yet).
     */
    public static function shareTokenOf(\mysqli $db, int $siteId, int $posterId): ?string
    {
        if (self::hasShareColumn($db) === false) {
            return null;
        }
        $stmt = $db->prepare('SELECT `mediaShareToken` FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ?');
        $stmt->bind_param('ii', $posterId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row !== null && $row['mediaShareToken'] !== null ? (string) $row['mediaShareToken'] : null;
    }

    /**
     * May this request fetch this stored file? THE one place the question is decided; `media.php` asks it and
     * keeps nothing of its own. Anything but a clear yes is no, and the caller answers the same 404 an unknown
     * file gets, so a refusal never says a file exists. Order:
     *   1. the upload must be this organisation's;
     *   2. a file waiting for approval: only `mayReadPending()`, no token ever opens it;
     *   3. a token in the address: a notice's share link (for that notice's own file), or the foyer screen's link
     *      (for a file the screen shows);
     *   4. the signed-in viewer: any notice naming the file that the viewer may see (managers, the board's
     *      audience, or the member who suggested it);
     *   5. a file no notice names yet: its uploader, or a manager of boards;
     *   6. before migration 496: any member of the organisation.
     *
     * @param string|null $token The `token` parameter of the address, or null.
     */
    public static function mayServe(\mysqli $db, int $siteId, string $stored, int $viewerId, ?string $token): bool
    {
        try {
            // 1️⃣ The upload row, and its organisation.
            $stmt = $db->prepare('SELECT `siteID`, `posterID`, `createdByID` FROM `tblNoticeboardUploads` WHERE `storedName` = ? LIMIT 1');
            $stmt->bind_param('s', $stored);
            $stmt->execute();
            $up = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($up === null || (int) $up['siteID'] !== $siteId || $siteId <= 0) {
                return false;
            }

            // 2️⃣ A file waiting for approval is never opened by a link.
            if (NoticeboardSuggestions::ready($db) === true) {
                $pend = $db->prepare('SELECT `isPending` FROM `tblNoticeboardUploads` WHERE `storedName` = ? LIMIT 1');
                $pend->bind_param('s', $stored);
                $pend->execute();
                $pr = $pend->get_result()->fetch_assoc();
                $pend->close();
                if ($pr !== null && (int) $pr['isPending'] === 1) {
                    return NoticeboardSuggestions::mayReadPending($db, $viewerId, $siteId, $stored);
                }
            }

            // 3️⃣ A link in the address.
            if ($token !== null && self::isTokenShape($token) === true) {
                if (self::shareLinkOpens($db, $siteId, $stored, $token) === true
                    || self::foyerLinkOpens($db, $siteId, $stored, $token) === true) {
                    return true;
                }
                // A token that opens nothing falls through: a member with a dead link still sees what they may.
            }

            // 6️⃣ Before migration 496 there is one members' board.
            if (NoticeboardBoards::ready($db) === false) {
                return $viewerId > 0 && Site::isOwnOrganisation($viewerId, $siteId, $db) === true;
            }

            // 4️⃣ and 5️⃣ need a signed-in person.
            if ($viewerId <= 0) {
                return false;
            }
            if (self::viewerMaySeeANoticeNaming($db, $siteId, $stored, (int) $up['posterID'], $viewerId) === true) {
                return true;
            }
            if (self::anyNoticeNames($db, $siteId, $stored, (int) $up['posterID']) === false) {
                return ($up['createdByID'] !== null && (int) $up['createdByID'] === $viewerId)
                    || NoticeboardBoards::mayManageBoards($db, $viewerId, $siteId) === true;
            }

            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Does a live notice of this organisation hold this share token AND name this very file? */
    private static function shareLinkOpens(\mysqli $db, int $siteId, string $stored, string $token): bool
    {
        if (self::hasShareColumn($db) === false) {
            return false;
        }
        $stmt = $db->prepare(
            'SELECT `mediaShareToken`, `mediaUrl`, `thumbUrl` FROM `tblNoticeboardPosters` '
            . 'WHERE `siteID` = ? AND `mediaShareToken` = ? AND `isDeleted` = 0 LIMIT 1'
        );
        $stmt->bind_param('is', $siteId, $token);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null || hash_equals((string) $row['mediaShareToken'], $token) === false) {
            return false;
        }

        return self::namesFile($row, $stored);
    }

    /** Does the foyer screen this token belongs to show a notice naming this file, for this organisation? */
    private static function foyerLinkOpens(\mysqli $db, int $siteId, string $stored, string $token): bool
    {
        $found = NoticeboardFoyer::boardForToken($db, $token);
        if ($found === null || (int) $found['siteId'] !== $siteId) {
            return false;
        }
        foreach (NoticeboardFoyer::posters($db, $siteId, $found['board']) as $poster) {
            if (self::namesFile($poster, $stored) === true) {
                return true;
            }
        }

        return false;
    }

    /** Does this notice's own picture or thumbnail address name exactly this stored file? */
    private static function namesFile(array $notice, string $stored): bool
    {
        return self::extractStoredName((string) ($notice['mediaUrl'] ?? '')) === $stored
            || self::extractStoredName((string) ($notice['thumbUrl'] ?? '')) === $stored;
    }

    /**
     * The notices of this organisation that name the file: the one the upload row points at and any other whose
     * address holds the name (one upload may sit on several notices), each confirmed by exact name.
     *
     * @return list<array<string,mixed>>
     */
    private static function noticesNaming(\mysqli $db, int $siteId, string $stored, int $linkedPosterId): array
    {
        $like = '%f=' . $stored . '%';
        $stmt = $db->prepare(
            'SELECT `posterID`, `boardID`, `isDeleted`, `isDraft`, `showFrom`, `showUntil`, `suggestedByID`, `mediaUrl`, `thumbUrl`, '
            . '(`deletedAt` IS NOT NULL AND `deletedAt` >= (UTC_TIMESTAMP() - INTERVAL ' . NoticeboardManage::PUT_BACK_DAYS . ' DAY)) AS `recentlyRemoved` '
            . 'FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND (`posterID` = ? OR `mediaUrl` LIKE ? OR `thumbUrl` LIKE ?) LIMIT 1000'
        );
        $stmt->bind_param('iiss', $siteId, $linkedPosterId, $like, $like);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return array_values(array_filter($rows, static fn (array $r): bool => self::namesFile($r, $stored)));
    }

    private static function anyNoticeNames(\mysqli $db, int $siteId, string $stored, int $linkedPosterId): bool
    {
        return self::noticesNaming($db, $siteId, $stored, $linkedPosterId) !== [];
    }

    /** Step 4: may this signed-in person see at least one notice that names the file? */
    private static function viewerMaySeeANoticeNaming(\mysqli $db, int $siteId, string $stored, int $linkedPosterId, int $viewerId): bool
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone(Site::timezone($siteId))))->format('Y-m-d');
        foreach (self::noticesNaming($db, $siteId, $stored, $linkedPosterId) as $n) {
            // A member's own suggestion, whatever state it is in (but not one that was removed).
            if ($n['suggestedByID'] !== null && (int) $n['suggestedByID'] === $viewerId && (int) $n['isDeleted'] === 0) {
                return true;
            }
            $boardId = $n['boardID'] === null ? NoticeboardBoards::defaultBoardId($db, $siteId) : (int) $n['boardID'];
            // Managers of the board see drafts, archived boards and notices removed within the last 30 days.
            if ($boardId !== null) {
                $any = NoticeboardManage::readBoard($db, $siteId, $boardId, false, true);
                if ($any !== null && NoticeboardBoards::mayEditNotices($db, $viewerId, $siteId, $any) === true
                    && ((int) $n['isDeleted'] === 0 || (int) $n['recentlyRemoved'] === 1)) {
                    return true;
                }
            }
            // Everybody else: the board's audience, a live notice inside its days.
            if ((int) $n['isDeleted'] !== 0 || (int) $n['isDraft'] !== 0) {
                continue;
            }
            if (($n['showFrom'] !== null && (string) $n['showFrom'] > $today) || ($n['showUntil'] !== null && (string) $n['showUntil'] < $today)) {
                continue;
            }
            $board = NoticeboardBoards::boardOfNotice($db, $siteId, $n['boardID']);
            if ($board !== null && (int) ($board['isArchived'] ?? 0) === 0 && NoticeboardBoards::maySee($db, $viewerId, $siteId, $board) === true) {
                return true;
            }
        }

        return false;
    }
}
