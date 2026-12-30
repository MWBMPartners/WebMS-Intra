<?php
// Path: _core/RecordedBy.php
/**
 * -----------------------------------------------------------------------------
 * Portal Core — whose name a safeguarding record shows as its recorder 🧾
 * -----------------------------------------------------------------------------
 * Care cases, care contacts, DBS checks and children's check-ins keep both the
 * worker's account number and the name written at the time (#703, D-016). Every
 * page that names that worker (#928) asks here, so the rule cannot differ
 * between them.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class RecordedBy
{
    /**
     * SQL that is true when the worker's account row no longer stands for them:
     * gone, emptied by an erasure, or merged into another. The row then reads
     * "[Deleted User]" or "Merged account", which says nothing about who did
     * the work.
     *
     * @param string $alias Alias of a LEFT JOINed tblUsers row. Written in code.
     */
    private static function goneSql(string $alias): string
    {
        return '(' . $alias . '.userID IS NULL'
            . ' OR ' . GdprEraser::emptiedAccountSql($alias)
            . ' OR ' . AccountMerge::mergedAwaySql($alias) . ')';
    }

    /**
     * SQL for the name to show, or NULL when nobody is recorded: the account's
     * CURRENT name while it still stands for that person, so a changed name is
     * not shown under the old one; otherwise the name KEPT on the record.
     *
     * Both arguments are written in code, never taken from a request.
     *
     * @param string $alias      Alias of a LEFT JOINed tblUsers row for the worker.
     * @param string $keptColumn The record's own name column, e.g. 'c.openedByName'.
     */
    public static function nameSql(string $alias, string $keptColumn): string
    {
        return 'CASE WHEN ' . self::goneSql($alias)
            . ' THEN ' . $keptColumn . ' ELSE ' . $alias . '.fullName END';
    }
}
