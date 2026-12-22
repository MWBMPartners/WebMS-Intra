<?php
// Path: _core/NoticeboardComingUp.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — "coming up" strip for the Dashboard 📌 (#1257, item 8)
 * -----------------------------------------------------------------------------
 * The next few DATED notices a member may see, soonest first, for the home page.
 * It decides nothing of its own about who may see what or what is live:
 *
 *  - which boards: `NoticeboardBoards::seeableBy()` (which asks `maySee()`), then
 *    only ORDINARY boards (`kind = 'board'`). A combined board holds no notices of
 *    its own, so its notices are shown under their own board, once;
 *  - which notices: `NoticeboardSchedule::liveRows()` as a reader — not a draft,
 *    inside its show days, not ended, a repeat as ONE notice. A filler (fallback)
 *    notice never counts as "coming up": it has no date of its own to look
 *    forward to;
 *  - the organisation: only this organisation's rows are ever read.
 *
 * At most three are returned. A notice with no date (an open-ended repeat, a
 * notice with no day) is not "coming up" and is left out.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardComingUp
{
    /** How many the strip shows, at most. */
    public const LIMIT = 3;

    /**
     * @return list<array{posterID:int, title:string, when:string, boardID:int, boardName:string, nextAt:string}>
     *         Soonest first; empty when the boards are not set up or the member may see nothing.
     */
    public static function forMember(\mysqli $db, int $userId, int $siteId, ?string $now = null): array
    {
        if ($userId <= 0 || $siteId <= 0 || NoticeboardBoards::ready($db) === false) {
            return [];
        }
        try {
            $boards = [];
            foreach (NoticeboardBoards::seeableBy($db, $userId, $siteId) as $b) {
                if ((string) $b['kind'] === 'board') {
                    $boards[(int) $b['boardID']] = $b;
                }
            }
            if ($boards === []) {
                return [];
            }
            $defaultId = NoticeboardBoards::defaultBoardId($db, $siteId);
            $zone      = Site::timezone($siteId);

            // Every notice of this organisation that is not removed and not a draft. The live rule below
            // does the day and "ended" judging, so this query stays plain.
            $stmt = $db->prepare(
                'SELECT ' . NoticeboardPosters::columnsFor($db) . ' FROM `tblNoticeboardPosters` '
                . 'WHERE `siteID` = ? AND `isDeleted` = 0 AND `isDraft` = 0'
            );
            $stmt->bind_param('i', $siteId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            // Keep the notices of boards this member may see; a notice with no board is the default board's.
            // The live rule groups ALL of an organisation's boards together, so it is given only these.
            $mine = [];
            foreach ($rows as $r) {
                $bid = $r['boardID'] === null || $r['boardID'] === '' ? (int) $defaultId : (int) $r['boardID'];
                if (isset($boards[$bid]) === true) {
                    $mine[] = $r;
                }
            }

            $mine = NoticeboardEvents::visibleTo($db, $userId, $siteId, $mine);
            $live = NoticeboardSchedule::liveRows($mine, $zone, NoticeboardSchedule::VIEW_READER, ' · ', $now, $defaultId);

            $out = [];
            foreach ($live as $r) {
                if ($r['_fallback'] === true || (string) $r['_nextAt'] === '') {
                    continue;
                }
                $bid = $r['boardID'] === null || $r['boardID'] === '' ? (int) $defaultId : (int) $r['boardID'];
                $out[] = [
                    'posterID'  => (int) $r['posterID'],
                    'title'     => (string) $r['title'],
                    'when'      => (string) $r['_when'],
                    'boardID'   => $bid,
                    'boardName' => (string) $boards[$bid]['name'],
                    'nextAt'    => (string) $r['_nextAt'],
                ];
            }
            usort($out, static fn (array $a, array $b): int => [$a['nextAt'], $a['posterID']] <=> [$b['nextAt'], $b['posterID']]);

            return array_slice($out, 0, self::LIMIT);
        } catch (\Throwable $e) {
            // A strip on the home page must never stop the home page.
            return [];
        }
    }
}
