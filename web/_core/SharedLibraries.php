<?php
// Path: _core/SharedLibraries.php
/**
 * -----------------------------------------------------------------------------
 * Shared libraries: the SharePoint libraries and Google shared drives an administrator names 📚
 * -----------------------------------------------------------------------------
 * D-259, stage 1. The ONE place that judges, stores and lists the libraries an
 * organisation links files from. Stage 1 only RECORDS them: this class contacts
 * nobody, so a library listed here is not yet checked against Microsoft or
 * Google (the next stage signs in and browses).
 *
 * WHAT IS ACCEPTED, and why it is strict:
 *  - Microsoft: the address of a SharePoint SITE (`https://name.sharepoint.com/sites/x`
 *    or `/teams/x`), plus the document library on it (default "Documents"). An
 *    address on a `-my.sharepoint.com` host is somebody's personal OneDrive and
 *    is REFUSED, because the owner ruled personal accounts out (D-259). Nothing
 *    else is kept from a typed address: no query, fragment, port or sign-in part.
 *  - Google: the shared drive's ID (or the `drive.google.com/drive/folders/<ID>`
 *    address of its top level, from which the ID is taken).
 *
 * WHO MAY CHANGE THEM: the page and handler allow administrators only. A library
 * belongs to ONE organisation; another organisation's list is never read or
 * changed (every statement carries the organisation number).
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

final class SharedLibraries
{
    public const MICROSOFT = 'microsoft';
    public const GOOGLE    = 'google';
    public const PROVIDERS = [self::MICROSOFT => 'SharePoint library', self::GOOGLE => 'Google shared drive'];

    public const SIGN_IN_MODES = ['service' => 'One service account (recommended)', 'admin' => 'An administrator\'s own connected account'];
    public const ACCESS_LEVELS = ['read' => 'Read only', 'write' => 'Read and write (for backups and recordings, later)'];

    /** The most libraries one organisation may name. */
    public const MAX_LIBRARIES = 25;

    /** The library a SharePoint site has by default. */
    public const DEFAULT_LIBRARY = 'Documents';

    /**
     * Judge a typed library address or ID. Returns the stored form, or null.
     */
    public static function normaliseRef(string $provider, string $typed): ?string
    {
        $typed = trim($typed);
        if ($typed === '' || strlen($typed) > 300 || preg_match('/[\x00-\x20\x7F\\\\]/', $typed) === 1) {
            return null;
        }
        if ($provider === self::MICROSOFT) {
            if (preg_match('#^https://([a-z0-9][a-z0-9-]{0,60})\.sharepoint\.com/(sites|teams)/([A-Za-z0-9._~-]{1,128})/?$#i', $typed, $m) !== 1) {
                return null;
            }
            if (str_ends_with(strtolower($m[1]), '-my') === true) {
                return null;
            }

            return 'https://' . strtolower($m[1]) . '.sharepoint.com/' . strtolower($m[2]) . '/' . $m[3];
        }
        if ($provider === self::GOOGLE) {
            if (preg_match('#^https://drive\.google\.com/drive/(?:u/\d{1,2}/)?folders/([A-Za-z0-9_-]{10,64})/?$#', $typed, $m) === 1) {
                return $m[1];
            }

            return preg_match('/^[A-Za-z0-9_-]{10,64}$/', $typed) === 1 ? $typed : null;
        }

        return null;
    }

    /** Words saying why a typed reference was refused. */
    public static function refusalWords(string $provider, string $typed): string
    {
        if ($provider === self::MICROSOFT) {
            if (preg_match('#^https://[a-z0-9-]+-my\.sharepoint\.com/#i', trim($typed)) === 1) {
                return 'That is a personal OneDrive address. Shared libraries are SharePoint sites that belong to the organisation; personal accounts are not used. Nothing was saved.';
            }

            return 'That is not a SharePoint site address. It looks like https://yourcompany.sharepoint.com/sites/Team (the address of the site, not of a file or a page). Nothing was saved.';
        }

        return 'That is not a Google shared drive ID. Open the shared drive in Google Drive and copy the long code at the end of its address. Nothing was saved.';
    }

    /** The document library name as stored: Microsoft only, tidy, or the default. */
    public static function normaliseLibraryName(string $provider, string $typed): ?string
    {
        if ($provider !== self::MICROSOFT) {
            return '';
        }
        $typed = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $typed) ?? '');
        if ($typed === '') {
            return self::DEFAULT_LIBRARY;
        }
        if (mb_strlen($typed) > 100 || preg_match('#[/\\\\:*?"<>|]#', $typed) === 1) {
            return null;
        }

        return $typed;
    }

    /**
     * @return list<array{libraryID:int, provider:string, label:string, libraryRef:string, libraryName:string, signInMode:string, access:string}>
     */
    public static function listFor(mysqli $db, int $siteId): array
    {
        $stmt = $db->prepare('SELECT `libraryID`, `provider`, `label`, `libraryRef`, `libraryName`, `signInMode`, `access` FROM `tblSharedLibrary` WHERE `siteID` = ? ORDER BY `libraryID`');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while (($row = $res->fetch_row()) !== null) {
            $out[] = [
                'libraryID' => (int) $row[0], 'provider' => (string) $row[1], 'label' => (string) $row[2], 'libraryRef' => (string) $row[3],
                'libraryName' => (string) $row[4], 'signInMode' => (string) $row[5], 'access' => (string) $row[6],
            ];
        }
        $stmt->close();

        return $out;
    }

    /**
     * Add one library to an organisation.
     *
     * @return array{ok:bool, why:string}
     */
    public static function add(mysqli $db, int $siteId, string $provider, string $label, string $ref, string $libraryName, string $signInMode, string $access, int $actorId): array
    {
        if (isset(self::PROVIDERS[$provider]) === false) {
            return ['ok' => false, 'why' => 'Nothing was saved: that is not one of the library types offered.'];
        }
        if (isset(self::SIGN_IN_MODES[$signInMode]) === false || isset(self::ACCESS_LEVELS[$access]) === false) {
            return ['ok' => false, 'why' => 'Nothing was saved: that is not one of the choices offered.'];
        }
        $key = self::normaliseRef($provider, $ref);
        if ($key === null) {
            return ['ok' => false, 'why' => self::refusalWords($provider, $ref)];
        }
        $name = self::normaliseLibraryName($provider, $libraryName);
        if ($name === null) {
            return ['ok' => false, 'why' => 'The library name is too long or holds a character SharePoint does not allow in a name. Nothing was saved.'];
        }
        $label = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $label) ?? ''), 0, 100);
        if ($label === '') {
            return ['ok' => false, 'why' => 'Give the library a name of your own, so people can tell it apart. Nothing was saved.'];
        }

        $db->begin_transaction();
        try {
            // The organisation's own row is the lock: two administrators adding at once are made to take turns, so the limit holds.
            $lock = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? FOR UPDATE');
            $lock->bind_param('i', $siteId);
            $lock->execute();
            $lock->get_result();
            $lock->close();

            $count = $db->prepare('SELECT COUNT(*) FROM `tblSharedLibrary` WHERE `siteID` = ?');
            $count->bind_param('i', $siteId);
            $count->execute();
            $have = (int) ($count->get_result()->fetch_row()[0] ?? 0);
            $count->close();
            if ($have >= self::MAX_LIBRARIES) {
                $db->rollback();

                return ['ok' => false, 'why' => 'This organisation already names ' . self::MAX_LIBRARIES . ' libraries, which is the most it can hold. Nothing was saved.'];
            }
            $stmt = $db->prepare('INSERT INTO `tblSharedLibrary` (`siteID`, `provider`, `label`, `libraryRef`, `libraryName`, `signInMode`, `access`, `createdByID`) VALUES (?, ?, ?, ?, ?, ?, ?, NULLIF(?, 0))');
            $stmt->bind_param('issssssi', $siteId, $provider, $label, $key, $name, $signInMode, $access, $actorId);
            $stmt->execute();
            $stmt->close();
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            if ($e instanceof \mysqli_sql_exception && (int) $e->getCode() === 1062) {
                return ['ok' => false, 'why' => 'That library is already on the list. Nothing was saved.'];
            }
            error_log('[WebMS-Intra] SharedLibraries::add failed: ' . get_class($e));

            return ['ok' => false, 'why' => 'The library could not be saved. Nothing was changed.'];
        }
        Logger::activity('SharedLibraryAdded', 'A ' . $provider . ' shared library was named in organisation #' . $siteId, $actorId);

        return ['ok' => true, 'why' => ''];
    }

    /**
     * Take one library off the list (of THIS organisation only).
     *
     * @return array{ok:bool, why:string}
     */
    public static function remove(mysqli $db, int $siteId, int $libraryId, int $actorId): array
    {
        try {
            $stmt = $db->prepare('DELETE FROM `tblSharedLibrary` WHERE `libraryID` = ? AND `siteID` = ?');
            $stmt->bind_param('ii', $libraryId, $siteId);
            $stmt->execute();
            $gone = $stmt->affected_rows;
            $stmt->close();
        } catch (\Throwable $e) {
            error_log('[WebMS-Intra] SharedLibraries::remove failed: ' . get_class($e));

            return ['ok' => false, 'why' => 'The library could not be removed. Nothing was changed.'];
        }
        if ($gone < 1) {
            return ['ok' => false, 'why' => 'That library is not on the list any more. Nothing was changed.'];
        }
        Logger::activity('SharedLibraryRemoved', 'A shared library was taken off the list in organisation #' . $siteId, $actorId);

        return ['ok' => true, 'why' => ''];
    }
}
