<?php
// Path: _core/Photos.php
/**
 * -----------------------------------------------------------------------------
 * Photo gallery helpers 📸
 * -----------------------------------------------------------------------------
 * Approval queue, EXIF-aware streaming, tiered role visibility.
 *
 *   Tier ladder: public < volunteers < staff < admin_only
 *
 * Since #1264 an upload is stored as a copy with its hidden details (where it
 * was taken, the phone) already removed. Photos stored before that keep them
 * on disk. Only the UPLOADER is sent a stored file as it is; everyone else,
 * administrators included, is sent a cleaned copy or nothing (D-301). A photo
 * whose uploader has been erased has no uploader.
 *
 * @package   Portal\Core
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/236
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

class Photos
{
    public const VISIBILITY_LEVELS = ['public', 'volunteers', 'staff', 'admin_only'];

    /** The most photos one upload form post may carry (M18). */
    public const MAX_PER_POST = 20;

    /**
     * Filesystem root for photo uploads. Files NEVER live under the
     * webroot — every access goes through /photos/serve which enforces
     * visibility.
     */
    public static function uploadDir(): string
    {
        $dir = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'photos';
        if (is_dir($dir) === false) {
            mkdir($dir, 0755, true);
        }
        return $dir;
    }

    public static function queueDir(): string
    {
        $dir = self::uploadDir() . DIRECTORY_SEPARATOR . 'queue';
        if (is_dir($dir) === false) {
            mkdir($dir, 0755, true);
        }
        return $dir;
    }

    public static function albumDir(int $albumId): string
    {
        $dir = self::uploadDir() . DIRECTORY_SEPARATOR . 'album-' . $albumId;
        if (is_dir($dir) === false) {
            mkdir($dir, 0755, true);
        }
        return $dir;
    }

    /**
     * Resolve the effective visibility — photo override wins, falls back
     * to album, falls back to site default. Returned as a tier rank
     * (higher = more restricted) for easy comparison.
     */
    public static function effectiveTier(array $photo, ?array $album): string
    {
        $v = (string) ($photo['visibility'] ?? 'inherit');
        if ($v === 'inherit' || $v === '') {
            $v = (string) ($album['visibility'] ?? (App::settings()['photos']['defaultVisibility'] ?? 'staff'));
        }
        if (in_array($v, self::VISIBILITY_LEVELS, true) === false) {
            $v = 'staff';
        }
        return $v;
    }

    /**
     * Tier-to-rank map for ordering checks.
     */
    public static function tierRank(string $tier): int
    {
        return match ($tier) {
            'public'      => 0,
            'volunteers'  => 1,
            'staff'       => 2,
            'admin_only'  => 3,
            default       => 2,
        };
    }

    /**
     * Can the current request see this photo? Anonymous viewers are
     * limited to `public`. Logged-in users gain tier access by role.
     */
    public static function canView(array $photo, ?array $album): bool
    {
        $tier = self::effectiveTier($photo, $album);
        $rank = self::tierRank($tier);
        if ($rank === 0) {
            return true;
        }
        if (Auth::check() === false) {
            return false;
        }
        if (App::isAdmin() === true) {
            return true;
        }
        $userRank = self::userTierRank();
        return $userRank >= $rank;
    }

    /**
     * Map the current user's roles to the highest tier they have.
     *
     * 🚪 #739: the staff rung was `App::hasRole('staff')`, the role key
     *    written into this file. It is now the `photos.staff` capability,
     *    which an organisation may point at roles of its own on the Roles
     *    page. It SHIPS pointing at `staff` and falls open for a global
     *    administrator, so on an installation that has never opened that page
     *    this answers exactly what it answered before — and in any case an
     *    administrator has already been given rank 3 two lines above, so the
     *    global-administrator half of either test is unreachable here.
     *
     *    🙋 THE VOLUNTEER RUNG IS REAL NOW, AND THAT IS A BEHAVIOUR CHANGE
     *       (the owner, 4 November 2026 — D-047; #756). It used to return 1
     *       and the fall-through below it returned 1 as well, for every
     *       signed-in member — deliberately, "to keep portals where role
     *       rollout is partial functional" — so holding the `volunteer` role
     *       changed nothing for anybody, and had not since `8625b9e`. The
     *       comment beside the fall-through said access was granted "ONLY if
     *       you've explicitly granted them — the role check above gates
     *       that", which was UNTRUE IN THE REASSURING DIRECTION: the line
     *       immediately below it gave every member the same tier.
     *
     *       Asked which of the two was intended, the owner chose the comment.
     *       So the fall-through returns 0 and the rung became real — and a
     *       real rung is a capability (D-017), so it is
     *       `Capabilities::PHOTOS_VOLUNTEER`, shipping pointing at
     *       `volunteer`.
     *
     *       ⚠️ THIS TAKES PHOTOS AWAY FROM PEOPLE WHO CAN SEE THEM TODAY.
     *          Every signed-in member reaches the volunteer tier before this
     *          change; afterwards only those holding the role (or whatever
     *          role the organisation points the capability at) do. It is the
     *          one part of the capability conversion that changes what
     *          somebody sees, and the owner was told that before deciding.
     *
     *       What rank 0 means for a signed-in member with no tier: exactly
     *       what a stranger sees. `canView()` lets a `public` photo through
     *       before it asks about rank at all, so nothing public is lost —
     *       checked rather than assumed, in that method and in the three
     *       pages that read this one (`photos/index.php`, `photos/album.php`,
     *       and `canView()` for `view.php` and `serve.php`).
     */
    public static function userTierRank(): int
    {
        if (Auth::check() === false) {
            return 0;
        }
        if (App::isAdmin() === true) {
            return 3;
        }
        if (App::can(Capabilities::PHOTOS_STAFF) === true) {
            return 2;
        }
        if (App::can(Capabilities::PHOTOS_VOLUNTEER) === true) {
            return 1;
        }
        // 🚪 SIGNED IN, AND NO TIER. This used to `return 1` — the same number
        //    the branch above returns — so the branch above decided nothing.
        //    See this method's docblock: the owner settled which of the two was
        //    intended (D-047), and it was the gate.
        //
        //    0 is "no tier", the same answer a stranger gets, and that is
        //    deliberate rather than a sentinel: `canView()` lets a `public`
        //    photo through before it asks about rank, so a member with no tier
        //    still sees everything shared with everybody.
        return 0;
    }

    /**
     * ⏮️⏭️ The photo before and after this one in its album (M18), in the same
     * order the album page lists them (`takenAt` newest first, then newest
     * upload), counting only photos that are APPROVED and that THIS viewer may
     * see (`canView()`, the one rule). A photo the viewer may not see is
     * skipped over, never offered and never named, so the buttons cannot be
     * used to find out that a photo exists. A photo with no album has no
     * neighbours.
     *
     * @param array<string,mixed>      $photo
     * @param array<string,mixed>|null $album
     *
     * @return array{prev:?int,next:?int} photo numbers, or null at either end
     */
    public static function neighbours(\mysqli $db, array $photo, ?array $album): array
    {
        $none = ['prev' => null, 'next' => null];
        if ($album === null || $photo['albumID'] === null) {
            return $none;
        }
        $albumId = (int) $photo['albumID'];
        $siteId  = (int) $photo['siteID'];
        $stmt = $db->prepare(
            'SELECT * FROM tblPhoto WHERE albumID = ? AND siteID = ? AND status = "approved" '
            . 'ORDER BY takenAt DESC, photoID DESC LIMIT 2000'
        );
        if ($stmt === false) {
            return $none;
        }
        $stmt->bind_param('ii', $albumId, $siteId);
        $stmt->execute();
        $result = $stmt->get_result();
        $seen = [];
        while ($row = $result->fetch_assoc()) {
            if (self::canView($row, $album) === true || (int) $row['photoID'] === (int) $photo['photoID']) {
                $seen[] = (int) $row['photoID'];
            }
        }
        $stmt->close();
        $at = array_search((int) $photo['photoID'], $seen, true);
        if ($at === false) {
            return $none;
        }

        return [
            'prev' => $seen[$at - 1] ?? null,
            'next' => $seen[$at + 1] ?? null,
        ];
    }

    /**
     * May this viewer be sent the stored file itself, hidden details and all?
     * ONLY the person who uploaded it (#1264). A stored photo may still carry
     * where it was taken (everything uploaded before #1264 does), and that is
     * the uploader's to see; an administrator is another person, and is sent a
     * cleaned copy like anybody else.
     */
    public static function viewerMayKeepExif(array $photo): bool
    {
        if (Auth::check() === false) {
            return false;
        }
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        return $uid > 0 && $uid === (int) ($photo['uploadedByUserID'] ?? 0);
    }

    /**
     * Where a photo's file is. `filePath` is `queue/<name>` or
     * `album-<n>/<name>`; anything else is read as a bare name, so no stored
     * value can reach outside the photo folder. (Until #1264 the folder part
     * was thrown away, so no photo could be found to be shown.)
     */
    public static function storedPath(array $photo): string
    {
        $rel  = str_replace('\\', '/', (string) ($photo['filePath'] ?? ''));
        $name = basename($rel);
        if (preg_match('#^(queue|album-\d+)/#', $rel, $m) === 1) {
            $name = $m[1] . DIRECTORY_SEPARATOR . $name;
        }
        return self::uploadDir() . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * Stream a photo. With `$stripExif` the bytes sent are a copy made by
     * `ImageClean` (no hidden details; right way up and at most 2000 pixels
     * where this server can open the picture, else as stripped, full size);
     * the stored file is never rewritten. Where no clean copy can be made (no
     * GD, too large, damaged, animated) NOTHING is sent and false is answered:
     * a missing picture, never somebody's location (#1264).
     */
    public static function stream(array $photo, bool $stripExif): bool
    {
        $path = self::storedPath($photo);
        if (is_file($path) === false || is_readable($path) === false) {
            return false;
        }
        $mime  = (string) ($photo['mimeType'] ?? 'application/octet-stream');
        $bytes = null;
        if ($stripExif === true) {
            $clean = ImageClean::clean($path, $mime);
            if ($clean['status'] !== ImageClean::CLEANED || $clean['bytes'] === null) {
                return false;
            }
            $bytes = $clean['bytes'];
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . ($bytes === null ? filesize($path) : strlen($bytes)));
        header('Cache-Control: private, max-age=3600');
        header('X-Content-Type-Options: nosniff');
        if ($bytes === null) {
            readfile($path);
        } else {
            echo $bytes;
        }
        return true;
    }

    /**
     * Read EXIF for admin / uploader review.
     */
    public static function readExif(array $photo): array
    {
        if (function_exists('exif_read_data') === false) {
            return [];
        }
        $path = self::storedPath($photo);
        if (is_file($path) === false) {
            return [];
        }
        $raw = @exif_read_data($path, 'ANY_TAG', true);
        return is_array($raw) === true ? $raw : [];
    }

    /**
     * Best-effort EXIF date extraction for `takenAt`.
     */
    public static function exifTakenAt(string $path): ?string
    {
        if (function_exists('exif_read_data') === false || is_file($path) === false) {
            return null;
        }
        $exif = @exif_read_data($path);
        if (is_array($exif) === false) {
            return null;
        }
        $candidates = ['DateTimeOriginal', 'DateTimeDigitized', 'DateTime'];
        foreach ($candidates as $k) {
            if (isset($exif[$k]) === true) {
                $ts = strtotime(str_replace(':', '-', substr((string) $exif[$k], 0, 10)) . substr((string) $exif[$k], 10));
                if ($ts !== false) {
                    return date('Y-m-d H:i:s', $ts);
                }
            }
        }
        return null;
    }

    /**
     * Move a photo's file into album-N/ on approval. Returns the new relative
     * filename, or null when the file could not be moved: the caller must then
     * record nothing, or the row would point where no file is.
     */
    public static function moveToAlbum(string $relPath, int $albumId): ?string
    {
        $base = basename($relPath);
        $src  = self::storedPath(['filePath' => $relPath]); // queue/ or the album it is already in
        $dst  = self::albumDir($albumId) . DIRECTORY_SEPARATOR . $base;
        if (is_file($src) === false || ($src !== $dst && @rename($src, $dst) === false)) {
            return null;
        }
        return 'album-' . $albumId . DIRECTORY_SEPARATOR . $base;
    }
}
