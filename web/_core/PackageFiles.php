<?php
// Path: _core/PackageFiles.php
/**
 * -----------------------------------------------------------------------------
 * Have all the files of an installation package arrived? (#1248)
 * -----------------------------------------------------------------------------
 * A package built by tools/package/build.sh carries `_core/package-files.sha256`:
 * a first line `# version X.Y.Z`, then one `<sha256>  <path>` line for every
 * file of the portal that the package holds, with paths as they are in the zip
 * (the web folder is `public_html/`), and a last line `# end N`, N being the
 * number of those file lines (#1282: without it a list cut off at a line end
 * looks like a whole list of fewer files). Somebody upgrading uploads those files
 * over the old ones, often one at a time over several minutes. The portal may
 * only start an upgrade by itself once EVERY listed file is there with the
 * listed contents, and this class is the one place that is asked.
 *
 * WHY THE CONTENTS AND NOT ONLY THE NAMES. During an upload nearly every name
 * already exists, holding the old file, or the first half of the new one.
 *
 * WHAT IS NOT LISTED, on purpose (build.sh decides): the list itself;
 * `.htaccess` files, which hosting panels rewrite (a PHP version handler, for
 * one); and the documents at the top of the zip, which need not be uploaded.
 *
 * WHAT IT CANNOT DO: notice an EXTRA file left behind by an older version. The
 * one kind of extra file that could do harm, a database change nobody listed,
 * is what lists() is for.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1248
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class PackageFiles
{
    public const NAME = 'package-files.sha256';

    /** Where the list is, on this installation. */
    public static function path(): string
    {
        return PORTAL_CORE . DIRECTORY_SEPARATOR . self::NAME;
    }

    /**
     * The list file's own contents as one short value, or '' when there is
     * none. It tells one upload's list from another's of the SAME version
     * (#1282).
     */
    public static function fingerprint(): string
    {
        $file = self::path();
        clearstatcache(true, $file);
        $hash = is_file($file) === true ? @hash_file('sha256', $file) : false;
        return is_string($hash) === true ? $hash : '';
    }

    /**
     * Is there a list that cannot be used: cut short, not a list, or written
     * for another version (#1282)? Such a list cannot say what is missing, so
     * nothing is run until it is put right. No list at all is not "bad": a
     * copy from git has none.
     */
    public static function listIsBad(): bool
    {
        $state = self::read()['state'];
        return $state === 'unreadable' || $state === 'other-version';
    }

    /**
     * Read the list without opening any of the files it names.
     *
     * @return array{state: string, files: array<string, string>} state is one of
     *   'none' (no list: a copy from git, or an older package), 'other-version'
     *   (a list for a version that is not these files'), 'unreadable' (cut
     *   short or not a list), or 'ok'. files maps a path as listed to its sha256.
     */
    public static function read(): array
    {
        $file = self::path();
        clearstatcache(true, $file);
        if (is_file($file) === false) {
            return ['state' => 'none', 'files' => []];
        }
        $text = @file_get_contents($file);
        // An FTP program in "text" mode changes line endings on the way (#1277).
        $text = is_string($text) === true ? str_replace("\r\n", "\n", $text) : $text;
        if (is_string($text) === false || str_ends_with($text, "\n") === false) {
            return ['state' => 'unreadable', 'files' => []];
        }
        $lines = explode("\n", rtrim($text, "\n"));
        $first = (string) array_shift($lines);
        if (preg_match('/^# version (\S+)$/', $first, $m) !== 1) {
            return ['state' => 'unreadable', 'files' => []];
        }
        if ($m[1] !== (string) PORTAL_VERSION) {
            return ['state' => 'other-version', 'files' => []];
        }
        // Checked after the version, so an old list still reads as old (#1282).
        if (preg_match('/^# end (\d+)$/', (string) array_pop($lines), $end) !== 1) {
            return ['state' => 'unreadable', 'files' => []];
        }
        $files = [];
        foreach ($lines as $line) {
            if (preg_match('/^([0-9a-f]{64})  ([^\0]+)$/', $line, $parts) !== 1
                || str_contains($parts[2], '..') === true || str_starts_with($parts[2], '/') === true
            ) {
                return ['state' => 'unreadable', 'files' => []];
            }
            $files[$parts[2]] = $parts[1];
        }
        return $files === [] || count($files) !== (int) $end[1] ? ['state' => 'unreadable', 'files' => []] : ['state' => 'ok', 'files' => $files];
    }

    /** Where a listed path is on this server. The web folder may have another name here. */
    public static function onDisk(string $listed): string
    {
        $native = str_replace('/', DIRECTORY_SEPARATOR, $listed);
        if (str_starts_with($listed, 'public_html/') === true) {
            return PORTAL_WEBROOT . DIRECTORY_SEPARATOR . substr($native, strlen('public_html/'));
        }
        return PORTAL_ROOT . DIRECTORY_SEPARATOR . $native;
    }

    /**
     * Is what is on disk the listed file? A text file whose line endings were
     * changed in the upload (FTP "text" mode) still is: it runs the same, and
     * uploading it again the same way could never make it match. A file cut
     * short still does not match.
     */
    private static function isListedFile(string $path, string $listed, string $sha): bool
    {
        if (is_file($path) === false) {
            return false;
        }
        if (@hash_file('sha256', $path) === $sha) {
            return true;
        }
        if (preg_match('/\.(php|sql|js|mjs|css|html|json|md|txt|xml|svg|htaccess)$/i', $listed) !== 1) {
            return false;
        }
        $text = @file_get_contents($path);
        return is_string($text) === true && hash('sha256', str_replace("\r\n", "\n", $text)) === $sha;
    }

    /**
     * The listed files that are missing, or are not the listed file yet.
     * Reads and hashes every one, so it is asked only while an upgrade is owed,
     * by the one request holding the upgrade lock or by the Upgrade page.
     *
     * @param array<string, string> $files From read().
     * @return list<string> Paths as listed.
     */
    public static function notReady(array $files): array
    {
        $notReady = [];
        foreach ($files as $listed => $sha) {
            $path = self::onDisk((string) $listed);
            clearstatcache(true, $path);
            if (self::isListedFile($path, (string) $listed, $sha) === false) {
                $notReady[] = (string) $listed;
            }
        }
        return $notReady;
    }

    /**
     * Listed database changes that have not arrived. A run while any is missing
     * would record a newer one and never come back for it (D-303). Empty when
     * there is no usable list to judge by.
     *
     * @return list<string>
     */
    public static function databaseChangesNotReady(): array
    {
        $list = self::read();
        if ($list['state'] !== 'ok') {
            return [];
        }
        $changes = array_filter($list['files'], static fn (string $name): bool => str_starts_with($name, '_sql/'), ARRAY_FILTER_USE_KEY);
        return self::notReady($changes);
    }

    /** @param array<string, string> $files From read(). */
    public static function countNotReady(array $files): int
    {
        return count(self::notReady($files));
    }

    /**
     * Has the list, or any file on it, been written at or since this moment?
     * Uses the file system's change time, which unpacking sets even where it
     * keeps the file's own older date. Reads no listed file. The same second
     * counts, because the change time holds whole seconds only (#1282).
     */
    public static function changedSince(int $moment): bool
    {
        $paths = [self::path()];
        foreach (array_keys(self::read()['files']) as $listed) {
            $paths[] = self::onDisk((string) $listed);
        }
        clearstatcache();
        foreach ($paths as $path) {
            if (is_file($path) === true && (int) @filectime($path) >= $moment) {
                return true;
            }
        }
        return false;
    }

    /**
     * Is every waiting database change one of the package's own? A change left
     * in _sql by an older test build is not, and must not run unattended.
     *
     * @param array<string, string> $files   From read().
     * @param list<string>          $waiting File names, without a folder.
     */
    public static function lists(array $files, array $waiting): bool
    {
        foreach ($waiting as $name) {
            if (isset($files['_sql/' . $name]) === false) {
                return false;
            }
        }
        return true;
    }
}
