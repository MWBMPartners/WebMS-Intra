<?php
// Path: _core/SchemaAhead.php
/**
 * -----------------------------------------------------------------------------
 * WebMS Intra — is the database AHEAD of the files? ⏩
 * -----------------------------------------------------------------------------
 * The ONE test of that question (#1192). It is asked so that an older package
 * put back over a newer database cannot have its older version recorded, and
 * cannot have old upgrade files run on a newer database.
 *
 * A class with no dependencies on purpose: the installer loads classes by
 * hand, and this one can be loaded with a single require_once.
 *
 * WHAT IS NOT USED AS PROOF, and why. A name in tblMigrations that no file
 * has looks like proof of a newer package and is not: upgrade files have been
 * renamed (270, and 290 to 292) and one was deleted (300_..., in 66ee676b),
 * and an ordinary database keeps their rows for ever.
 *
 * WHAT THIS CANNOT SEE: a newer package with the same version number whose
 * newest upgrade file has the same number as these files' newest (two files
 * sharing a number), and a database whose recorded version and recorded
 * newest file were both never written.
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

final class SchemaAhead
{
    /**
     * Is the database ahead of the files? When both the recorded newest upgrade
     * file and the files' newest have a leading NUMBER, and the numbers differ,
     * they decide: higher is ahead, and LOWER IS NOT, whatever version is
     * recorded (#1193). A database that has not had these files' newest upgrade
     * needs that upgrade, and calling it "ahead" would refuse to run it. With
     * the same number, or either one unknown, a recorded version newer than the
     * files' version is what says ahead.
     *
     * Numbers and never names: two different names with one number prove
     * nothing, and "1000_" sorts before "999_" as text. An empty value never
     * proves anything.
     *
     * @param string      $recordedVersion portal.installed_version, or ''.
     * @param string      $recordedMark    portal.schema_newest, or ''.
     * @param string      $filesVersion    _core/version.php, or ''.
     * @param string|null $filesNewest     Migrator::newestFile(); null when the folder cannot be listed.
     */
    public static function isAhead(string $recordedVersion, string $recordedMark, string $filesVersion, ?string $filesNewest): bool
    {
        if (preg_match('/^(\d+)_/', $recordedMark, $recorded) === 1
            && preg_match('/^(\d+)_/', (string) $filesNewest, $files) === 1
            && (int) $recorded[1] !== (int) $files[1]
        ) {
            return (int) $recorded[1] > (int) $files[1];
        }
        return $recordedVersion !== '' && $filesVersion !== '' && version_compare($recordedVersion, $filesVersion, '>') === true;
    }
}
