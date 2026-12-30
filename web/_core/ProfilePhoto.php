<?php
// Path: _core/ProfilePhoto.php
/**
 * -----------------------------------------------------------------------------
 * A member's own profile photo (#798, D-304)
 * -----------------------------------------------------------------------------
 * THE ONE PLACE a member's own photo is stored, replaced, removed, and judged
 * (who may see it). `tblUsers.displayPhoto` holds the file's path under
 * `_uploads/`; `tblUsers.visibilityPhoto` holds who sees it ('private', the
 * start, or 'members'). `avatarPath` is NOT used: a Microsoft or Google sign-in
 * overwrites it every time, so an own photo kept there would vanish.
 *
 * Only a copy with its hidden details removed is ever stored (a phone photo
 * records where it was taken): `ImageClean` must answer CLEANED, or the picture
 * is refused. So the file on disk is safe to show to whoever may see the photo.
 *
 * WHO MAY SEE IT (`mayView()`, the one rule, taking facts so a list page and
 * `account/photo` cannot disagree):
 *   - an account that is switched off (which includes erased and merged-away)
 *     shows none, to anybody;
 *   - the person themself; an administrator of an organisation the person
 *     belongs to (global administrators too);
 *   - a signed-in member of an organisation they share, only when the person
 *     chose "Other members" AND has not hidden their name. The name rule is
 *     the directory's: somebody hidden there must not be found by face.
 *   - nobody signed out, whatever is chosen.
 * ('public' is read as "members" and 'team' as "only me", as the directory
 * does; nothing here ever writes either.)
 *
 * WHAT IT CANNOT DO: a file whose deletion fails stays on disk with nothing
 * pointing at it (recorded in the error log in fixed words). The portal's
 * database backups do not hold photo files.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/798
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class ProfilePhoto
{
    /** The folder under `_uploads/`. */
    public const FOLDER = 'profile-photos';

    /** The most this portal takes, whatever the server allows. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    /**
     * The longest side, in pixels, of the stored picture. The one file is also
     * the small picture in the top bar of every page and is never cached
     * (`private, no-store`), so a phone's full-size original would be fetched
     * again on each page.
     */
    public const STORED_EDGE = 512;

    public const CHOICE_PRIVATE = 'private';
    public const CHOICE_MEMBERS = 'members';

    /** File type by the portal's own reading of the content => ending. */
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Where the files live: outside the web folder, so no address reaches them. */
    public static function folder(): string
    {
        return PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . self::FOLDER;
    }

    /**
     * Is this stored value a photo THIS class wrote? Anything else (a path put
     * there by hand or by an import) is never served or deleted from here.
     */
    public static function isOwnValue(mixed $value): bool
    {
        return is_string($value) === true
            && preg_match('#^' . self::FOLDER . '/[0-9a-f]{32}\.(?:jpg|png|webp)\z#D', $value) === 1;
    }

    /** A stored or posted choice, as one of the two the portal offers. */
    public static function choice(mixed $stored): string
    {
        return ($stored === self::CHOICE_MEMBERS || $stored === 'public') ? self::CHOICE_MEMBERS : self::CHOICE_PRIVATE;
    }

    /** Has the member shown their name in the directory? Without that, no other member sees their photo. */
    public static function nameShown(mixed $visibilityName): bool
    {
        return $visibilityName === 'members' || $visibilityName === 'public';
    }

    /** Who sees this member's photo, in words. A choice of "Other members" means nothing while the name is hidden. */
    public static function seenByWords(mixed $choice, mixed $visibilityName): string
    {
        if (self::choice($choice) !== self::CHOICE_MEMBERS) {
            return 'Only you (and administrators) can see your photo.';
        }

        return self::nameShown($visibilityName) === true
            ? 'Other members can see your photo.'
            : 'You chose "Other members", but your name is hidden in the Member Directory, so other members do not see your photo. Only you (and administrators) can.';
    }

    /** The largest upload this server and this portal take, in bytes. */
    public static function limitBytes(): int
    {
        $limit = self::MAX_BYTES;
        foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
            $bytes = ExpenseRules::postLimitBytes((string) ini_get($setting));
            if ($bytes > 0 && $bytes < $limit) {
                $limit = $bytes;
            }
        }

        return $limit;
    }

    public static function limitWords(): string
    {
        return ExpenseRules::sizeInWords(self::limitBytes(), ExpenseRules::SIZE_DOWN);
    }

    /**
     * May this viewer see this person's photo?
     *
     * @param array{viewerId:int, ownerId:int, hasPhoto:bool, ownerActive:bool,
     *   choice:mixed, nameShown:bool, sharesOrganisation:bool, viewerIsAdminOfOwner:bool} $facts
     */
    public static function mayView(array $facts): bool
    {
        if ($facts['viewerId'] <= 0 || $facts['ownerId'] <= 0
            || $facts['hasPhoto'] !== true || $facts['ownerActive'] !== true) {
            return false;
        }
        if ($facts['viewerId'] === $facts['ownerId'] || $facts['viewerIsAdminOfOwner'] === true) {
            return true;
        }

        return $facts['sharesOrganisation'] === true
            && $facts['nameShown'] === true
            && self::choice($facts['choice']) === self::CHOICE_MEMBERS;
    }

    /** The address of a person's photo. The `v` part only makes a new photo a new address. */
    public static function url(int $userId, string $value): string
    {
        return Site::url('account/photo') . '?id=' . $userId . '&v=' . substr(basename($value), 0, 8);
    }

    /**
     * The address a member list draws for one row, or null when this viewer may
     * not see it. The caller's query has already joined the person to the open
     * organisation as an active member, and the viewer passed that
     * organisation's gate, so they share it.
     *
     * @param array<string,mixed> $row userID, isActive, displayPhoto, visibilityPhoto, visibilityName
     */
    public static function listAddress(array $row, int $viewerId, bool $viewerIsAdmin): ?string
    {
        $value = $row['displayPhoto'] ?? null;
        $owner = (int) ($row['userID'] ?? 0);
        $may   = self::mayView([
            'viewerId'             => $viewerId,
            'ownerId'              => $owner,
            'hasPhoto'             => self::isOwnValue($value),
            'ownerActive'          => (int) ($row['isActive'] ?? 0) === 1,
            'choice'               => $row['visibilityPhoto'] ?? null,
            'nameShown'            => self::nameShown($row['visibilityName'] ?? null),
            'sharesOrganisation'   => true,
            'viewerIsAdminOfOwner' => $viewerIsAdmin,
        ]);

        return $may === true ? self::url($owner, (string) $value) : null;
    }

    /**
     * The stored file this viewer may be sent, or null. Every "no" is the same
     * null, so the address never tells anybody whether a person or a photo
     * exists.
     *
     * @return array{path:string, mime:string}|null
     */
    public static function fileFor(\mysqli $db, int $ownerId, int $viewerId): ?array
    {
        if ($ownerId <= 0 || $viewerId <= 0) {
            return null;
        }
        // "Merged away" is read from the merge's own record, so it still holds
        // if somebody switches the closed account back on. An erased account
        // needs no question of its own here: an erasure switches it off and
        // empties `displayPhoto`.
        $stmt = $db->prepare(
            'SELECT `u`.`isActive`, `u`.`displayPhoto`, `u`.`visibilityPhoto`, `u`.`visibilityName`, '
            . AccountMerge::mergedAwaySql('u') . ' AS `isMerged` '
            . 'FROM `tblUsers` `u` WHERE `u`.`userID` = ?'
        );
        $stmt->bind_param('i', $ownerId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null || self::isOwnValue($row['displayPhoto']) === false) {
            return null;
        }

        $sharesOrganisation = false;
        $adminOfOwner       = App::isRootAdmin();
        if ($ownerId !== $viewerId) {
            $stmt = $db->prepare('SELECT `siteID` FROM `tblUserSites` WHERE `userID` = ? AND `isActive` = 1');
            $stmt->bind_param('i', $ownerId);
            $stmt->execute();
            $theirs = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'siteID'));
            $stmt->close();
            foreach ($theirs as $siteId) {
                if (Site::isOwnOrganisation($viewerId, $siteId, $db) === true) {
                    $sharesOrganisation = true;
                    break;
                }
            }
            // An administrator of the organisation that is open sees the photo
            // of its own members, and nobody else's.
            if (App::isAdmin() === true && in_array(Site::id(), $theirs, true) === true) {
                $adminOfOwner = true;
            }
        }

        $may = self::mayView([
            'viewerId'             => $viewerId,
            'ownerId'              => $ownerId,
            'hasPhoto'             => true,
            'ownerActive'          => (int) $row['isActive'] === 1 && (int) $row['isMerged'] !== 1,
            'choice'               => $row['visibilityPhoto'],
            'nameShown'            => self::nameShown($row['visibilityName']),
            'sharesOrganisation'   => $sharesOrganisation,
            'viewerIsAdminOfOwner' => $adminOfOwner,
        ]);

        return $may === true ? self::fileOf((string) $row['displayPhoto']) : null;
    }

    /**
     * The file a stored value names, or null. The path is built from the
     * stored name only, never from anything a browser sent.
     *
     * @return array{path:string, mime:string}|null
     */
    public static function fileOf(mixed $value): ?array
    {
        if (self::isOwnValue($value) === false) {
            return null;
        }
        $path = self::folder() . DIRECTORY_SEPARATOR . basename((string) $value);
        clearstatcache(true, $path);
        if (is_link($path) === true || is_file($path) === false) {
            return null;
        }
        $mime = (string) array_search(pathinfo($path, PATHINFO_EXTENSION), self::TYPES, true);

        return ['path' => $path, 'mime' => $mime];
    }

    /**
     * Store a new photo, replacing any before it. The new file is written
     * first, the database changed second, and the old file deleted only after
     * the change is committed.
     *
     * @param string      $tmp    An uploaded file (the caller checked `is_uploaded_file`).
     * @param string|null $choice Who sees it; null when the form did not say (kept as it is).
     *
     * @return array{ok:bool, message:string}
     */
    public static function store(\mysqli $db, int $userId, string $tmp, int $size, ?string $choice): array
    {
        $no = static fn (string $why): array => ['ok' => false, 'message' => $why];

        if ($size > self::limitBytes()) {
            return $no('That photo is larger than ' . self::limitWords() . ', which is the largest this portal can take. Nothing was changed. Choose a smaller copy.');
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo !== false ? (string) finfo_file($finfo, $tmp) : '';
        if (array_key_exists($mime, self::TYPES) === false || @getimagesize($tmp) === false) {
            return $no('Only a JPEG, PNG or WebP picture can be used. Nothing was changed.');
        }
        // Without GD nothing can be made smaller, whatever picture is chosen.
        if (function_exists('imagecreatefromstring') === false) {
            return $no('Nothing was changed: this server cannot process pictures, so a photo cannot be saved. Tell an administrator.');
        }
        $clean = ImageClean::clean($tmp, $mime);
        if ($clean['status'] !== ImageClean::CLEANED || $clean['bytes'] === null) {
            return $no('Nothing was changed, because the hidden details in that picture (such as where it was taken) could not be removed. '
                . ($mime === 'image/jpeg' ? 'The file may be damaged. Save it again and try the new copy.'
                    : 'It may be too large, animated or damaged. Save it as a JPEG and try that.'));
        }

        $small = self::shrink($clean['bytes'], $mime);
        if ($small === null) {
            return $no('Nothing was changed: that picture is too large for this server to make smaller. Choose a smaller picture, or save a smaller copy of this one, and try that.');
        }

        $folder = self::folder();
        if (is_dir($folder) === false && @mkdir($folder, 0750, true) === false && is_dir($folder) === false) {
            return $no('The photo could not be saved on the server. Nothing was changed. Tell an administrator.');
        }
        $value = self::FOLDER . '/' . bin2hex(random_bytes(16)) . '.' . self::TYPES[$mime];
        $path  = $folder . DIRECTORY_SEPARATOR . basename($value);
        if (@file_put_contents($path, $small['bytes']) !== strlen($small['bytes'])) {
            @unlink($path);

            return $no('The photo could not be saved on the server. Nothing was changed. Please try again.');
        }
        @chmod($path, 0640);

        $old     = null;
        $sent    = false;
        $wanted  = $choice === null ? null : self::choice($choice);
        try {
            $db->begin_transaction();
            $old = self::lockedValue($db, $userId);
            if ($old === false) {
                $db->rollback();
                @unlink($path);

                return $no('Nothing was changed: this account can no longer be changed.');
            }
            $stmt = $db->prepare('UPDATE `tblUsers` SET `displayPhoto` = ?, `visibilityPhoto` = COALESCE(?, `visibilityPhoto`) WHERE `userID` = ?');
            $stmt->bind_param('ssi', $value, $wanted, $userId);
            $stmt->execute();
            $stmt->close();
            $sent = true;
            $db->commit();
        } catch (\Throwable $e) {
            // Once the commit has been sent the database may have taken it,
            // so the new file must stay (the rule of #649).
            if ($sent === true) {
                Logger::errorPlatform('MySQL', 'Error', 'PHOTO_SAVE_UNCONFIRMED', 'A profile photo change could not be confirmed; the new file was kept', '');

                return $no('We could not confirm that your photo was saved. Reload this page to see which photo is held.');
            }
            try {
                $db->rollback();
            } catch (\Throwable $e2) {
                // The connection is gone; nothing was committed.
            }
            @unlink($path);
            Logger::errorPlatform('MySQL', 'Error', 'PHOTO_SAVE_FAIL', 'A profile photo could not be saved', '');

            return $no('The photo could not be saved. Nothing was changed. Please try again.');
        }
        self::deleteOldFile($db, $old);

        return ['ok' => true, 'message' => 'Your photo has been saved, with its hidden details removed.'
            . ($small['shrunk'] === true ? ' It was made smaller, to ' . self::STORED_EDGE . ' pixels on its longest side.' : '')];
    }

    /**
     * The cleaned picture at no more than STORED_EDGE on its longest side, or
     * null when this server cannot open it to do that.
     *
     * A JPEG `ImageClean` could not open keeps an EXIF "which way up" mark (it
     * strips without decoding). Drawing that one again here would lose the
     * mark and store it on its side, so it is refused like one too large.
     *
     * @return array{bytes:string, shrunk:bool}|null
     */
    private static function shrink(string $bytes, string $mime): ?array
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false || ($mime === 'image/jpeg' && str_contains(substr($bytes, 0, 64), "Exif\0\0") === true)) {
            return null;
        }
        [$w, $h] = [(int) $size[0], (int) $size[1]];
        if ($w <= 0 || $h <= 0) {
            return null;
        }
        if (max($w, $h) <= self::STORED_EDGE) {
            return ['bytes' => $bytes, 'shrunk' => false];
        }
        if ($w * $h > ImageClean::MAX_PIXELS || ImageClean::memoryAllows(ImageClean::neededBytes($w, $h, 1)) === false) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        $scale = self::STORED_EDGE / max($w, $h);
        $small = $image === false ? false : ImageClean::scaled($image, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        if ($small === false) {
            return null;
        }
        if ($mime !== 'image/jpeg') {
            imagealphablending($small, false);
            imagesavealpha($small, true);
        }
        ob_start();
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($small, null, 85),
            'image/png'  => imagepng($small),
            default      => imagewebp($small, null, 85),
        };
        $out = (string) ob_get_clean();

        return $ok === true && $out !== '' ? ['bytes' => $out, 'shrunk' => true] : null;
    }

    /**
     * Change who sees the photo. False when there is no photo, the account can
     * no longer be changed, or it could not be saved.
     */
    public static function setChoice(\mysqli $db, int $userId, string $choice): bool
    {
        $wanted = self::choice($choice);
        try {
            $db->begin_transaction();
            $old = self::lockedValue($db, $userId);
            if ($old === false || self::isOwnValue($old) === false) {
                $db->rollback();

                return false;
            }
            $stmt = $db->prepare('UPDATE `tblUsers` SET `visibilityPhoto` = ? WHERE `userID` = ?');
            $stmt->bind_param('si', $wanted, $userId);
            $stmt->execute();
            $stmt->close();
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $e2) {
                // Nothing to undo if the connection is gone.
            }
            Logger::errorPlatform('MySQL', 'Error', 'PHOTO_CHOICE_FAIL', 'A profile photo choice could not be saved', '');

            return false;
        }

        return true;
    }

    /**
     * Remove the photo: empty the column, then delete the file. The choice goes
     * back to "only me", so a photo that arrives later (a new one, or one moved
     * here by joining two accounts) is never shown without being asked for.
     *
     * @return bool False when there was no photo to remove or it could not be done.
     */
    public static function remove(\mysqli $db, int $userId): bool
    {
        try {
            $db->begin_transaction();
            $old = self::lockedValue($db, $userId);
            if ($old === false || self::isOwnValue($old) === false) {
                $db->rollback();

                return false;
            }
            $stmt = $db->prepare("UPDATE `tblUsers` SET `displayPhoto` = NULL, `visibilityPhoto` = 'private' WHERE `userID` = ?");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $e2) {
                // Nothing to undo if the connection is gone.
            }
            Logger::errorPlatform('MySQL', 'Error', 'PHOTO_REMOVE_FAIL', 'A profile photo could not be removed', '');

            return false;
        }
        self::deleteOldFile($db, $old);

        return true;
    }

    /**
     * The stored value, with the account row locked until the transaction ends.
     * False when the account may not be changed: switched off, erased or merged
     * away (so a request already on its way cannot put a photo back on one).
     */
    private static function lockedValue(\mysqli $db, int $userId): string|null|false
    {
        $stmt = $db->prepare('SELECT `isActive`, `displayPhoto` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null || (int) $row['isActive'] !== 1
            || AccountMerge::mergedAwayUnderLock($db, $userId) === true
            || GdprEraser::accountIsEmptied($db, $userId) === true) {
            return false;
        }

        return $row['displayPhoto'];
    }

    /** Delete a replaced or removed file, only if it is one of ours and nobody else's. */
    private static function deleteOldFile(\mysqli $db, mixed $old): void
    {
        if (self::isOwnValue($old) === false) {
            return;
        }
        try {
            $gone = GdprEraser::deleteUnusedProfileImage($db, (string) $old);
        } catch (\Throwable $e) {
            $gone = false;
        }
        if ($gone === false) {
            Logger::errorPlatform('Portal', 'Warning', 'PHOTO_FILE_LEFT', 'An old profile photo file could not be deleted and is still in the profile-photos folder', '');
        }
    }
}
