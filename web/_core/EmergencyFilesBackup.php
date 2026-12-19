<?php
// Path: web/_core/EmergencyFilesBackup.php
/**
 * -----------------------------------------------------------------------------
 * A copy of the installation's FILES, taken at the start of an emergency 📦
 * -----------------------------------------------------------------------------
 * When a global administrator takes the portal offline from the Admin button
 * they may ask for a copy of the database (DbBackup::snapshot()) AND a copy of
 * the files on the server. This class makes the second: one .zip of everything
 * under the portal's folder, so that whoever investigates has the code and
 * uploads exactly as they were found.
 *
 * LEFT OUT, ON PURPOSE, and said on the page:
 *   - `_backups`  — the copies themselves (a backup of backups grows without end);
 *   - `_auth_keys` — the installation's encryption keys. A zip is NOT encrypted,
 *     and a readable copy of the keys beside a readable copy of the data would
 *     undo the point of having keys.
 * Symbolic links are skipped (a link could point out of the folder).
 *
 * WHAT IT CANNOT DO: finish on a very large installation if the host stops the
 * request (shared hosting limits the time). It then removes the half-written
 * file and says so, rather than leaving something that looks like a backup.
 * It needs PHP's zip extension; without it, it says so and writes nothing.
 * The zip sits in `_backups`, which the web server does not serve, and is
 * readable by the web server's own user only (0640).
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class EmergencyFilesBackup
{
    /** Top-level folders never copied. See the class note. */
    public const SKIPPED_FOLDERS = ['_backups', '_auth_keys'];

    /** Is the top-level folder name one we leave out? Pure, so a test can drive it. */
    public static function isSkipped(string $firstSegment): bool
    {
        return in_array($firstSegment, self::SKIPPED_FOLDERS, true);
    }

    /** A copy is removed by itself after this many days (the owner, 19 December 2026, #1252). */
    public const EXPIRES_AFTER_DAYS = 7;

    /** The only name a copy has: the same shape create() writes. Nothing else is ever listed or deleted. */
    public const NAME_PATTERN = '/^emergency-files-\d{8}-\d{6}-[0-9a-f]{8}\.zip$/';

    /** Is this the name of one of our copies? */
    public static function isCopyName(mixed $name): bool
    {
        return is_string($name) === true && preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * The copies on the server, newest first. A copy holds uploaded files
     * (receipts, safeguarding documents), is NOT encrypted, and is not part of
     * a database backup, so the Backup page lists each one and can remove it.
     *
     * @return array<int, array{name: string, bytes: int, madeAt: int, expiresAt: int}>
     */
    public static function listCopies(): array
    {
        $folder = rtrim(PORTAL_ROOT, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '_backups';
        $found  = [];
        foreach (glob($folder . DIRECTORY_SEPARATOR . 'emergency-files-*.zip') ?: [] as $path) {
            $name = basename($path);
            if (self::isCopyName($name) === false || is_link($path) === true || is_file($path) === false) {
                continue;
            }
            $madeAt  = (int) (filemtime($path) ?: 0);
            $found[] = [
                'name'      => $name,
                'bytes'     => (int) (filesize($path) ?: 0),
                'madeAt'    => $madeAt,
                'expiresAt' => $madeAt + self::EXPIRES_AFTER_DAYS * 86400,
            ];
        }
        usort($found, static fn (array $x, array $y): int => $y['madeAt'] <=> $x['madeAt']);

        return $found;
    }

    /** Remove one copy by name. A link is never followed and any other name is refused. */
    public static function deleteCopy(string $name): bool
    {
        if (self::isCopyName($name) === false) {
            return false;
        }
        $path = rtrim(PORTAL_ROOT, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '_backups' . DIRECTORY_SEPARATOR . $name;
        if (is_file($path) === false && is_link($path) === false) {
            return false;
        }

        return @unlink($path);
    }

    /** Remove every copy older than EXPIRES_AFTER_DAYS. Returns how many went. */
    public static function pruneExpired(?int $now = null): int
    {
        $now  = $now ?? time();
        $gone = 0;
        foreach (self::listCopies() as $copy) {
            if ($copy['expiresAt'] <= $now && self::deleteCopy($copy['name']) === true) {
                $gone++;
            }
        }

        return $gone;
    }

    /**
     * @return array{success: bool, file: string, files: int, bytes: int, error: string}
     */
    public static function create(): array
    {
        $fail = static fn (string $why): array => ['success' => false, 'file' => '', 'files' => 0, 'bytes' => 0, 'error' => $why];
        if (class_exists(\ZipArchive::class) === false) {
            return $fail('This server\'s PHP has no zip support, so a copy of the files could not be made. Ask your hosting company to switch on the zip extension, or copy the folder over SFTP.');
        }
        $root   = rtrim(PORTAL_ROOT, DIRECTORY_SEPARATOR);
        $folder = $root . DIRECTORY_SEPARATOR . '_backups';
        if (is_dir($folder) === false && @mkdir($folder, 0750, true) === false && is_dir($folder) === false) {
            return $fail('The backups folder could not be created.');
        }
        if (function_exists('set_time_limit') === true) {
            @set_time_limit(0);
        }
        $target = $folder . DIRECTORY_SEPARATOR . 'emergency-files-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            return $fail('The copy of the files could not be started.');
        }
        $count = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iterator as $info) {
                if ($info->isLink() === true || $info->isFile() === false || $info->isReadable() === false) {
                    continue;
                }
                $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($info->getPathname(), strlen($root) + 1));
                $first    = explode('/', $relative, 2)[0];
                if (self::isSkipped($first) === true) {
                    continue;
                }
                if ($zip->addFile($info->getPathname(), $relative) === true) {
                    $count++;
                }
            }
            // ZipArchive writes everything at close(); its answer is the one that matters.
            if ($zip->close() !== true) {
                @unlink($target);

                return $fail('The copy of the files could not be finished (the disk may be full), so none was kept.');
            }
        } catch (\Throwable $e) {
            @unlink($target);

            return $fail('The copy of the files failed part-way, so none was kept.');
        }
        @chmod($target, 0640);
        $bytes = (int) (filesize($target) ?: 0);

        return ['success' => true, 'file' => basename($target), 'files' => $count, 'bytes' => $bytes, 'error' => ''];
    }
}
