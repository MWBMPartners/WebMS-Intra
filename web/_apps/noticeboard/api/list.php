<?php
// Path: _apps/noticeboard/api/list.php
/**
 * GET /api/noticeboard/list
 * Returns all (non-deleted) posters for the current site as the JSON array the
 * board expects. Any authenticated user may read.
 *
 * @package   Portal\Apps\Noticeboard
 */

declare(strict_types=1);

use Portal\Core\ApiAuth;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ApiResponse;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardEvents;
use Portal\Core\NoticeboardMedia;
use Portal\Core\NoticeboardPosters;
use Portal\Core\NoticeboardSchedule;
use Portal\Core\NoticeboardSuggestions;
use Portal\Core\PortalAddress;
use Portal\Core\PublicDoor;
use Portal\Core\PublicWebsite;
use Portal\Core\PublicWebsiteSetup;
use Portal\Core\Site;

Auth::ensureSession();
ApiAuth::requireRead('noticeboard:read');
// api.noticeboard.list.enabled is already gated per-site by
// ApiRouter::resolveEnabledFlag before this handler runs (#323 Phase 2); a
// second handler-level check via App::settings() would read the frozen
// host-site snapshot and could wrongly 403 a valid bearer request.

$db     = App::db();
$siteId = Site::id();

// 🔗 #1257: which notices are on the PUBLIC website today (the one rule,
//    NoticeboardSchedule::publicTodayIds(): the website's ticks and days, then the live rule) and so have a public address. Empty when the
//    door is off or has no address: every link is then the members' page.
$publicIds = NoticeboardSchedule::publicTodayIds($db, $siteId);
$timezone  = Site::timezone($siteId);
$today     = (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->format('Y-m-d');

// 📌 #1257: which board. `?board=` names one; none means the organisation's default board,
//    so every old caller gets what it always got. A board that is not this organisation's
//    is "not here" (the same answer as one that does not exist). A signed-in person must be
//    allowed to open it; an API key reads any board of its organisation (its scope is its
//    authority, as for every other noticeboard endpoint). Before migration 496 there is one
//    board and none of this applies.
$boardSql    = '';
$boardTypes  = '';
$boardParams = [];
$board = NoticeboardBoards::boardFor($db, $siteId, $_GET['board'] ?? null);
$mayManageHere = false;
if (NoticeboardBoards::ready($db) === true) {
    if ($board === null
        || (ApiAuth::source() === 'session' && NoticeboardBoards::maySee($db, (int) ApiAuth::actorUserId(), $siteId, $board) === false)
    ) {
        ApiResponse::error('That noticeboard is not here.', 404);
    }
    $mayManageHere = ApiAuth::source() === 'session'
        && NoticeboardBoards::mayManage($db, (int) ApiAuth::actorUserId(), $siteId, $board) === true;
    if ($board['kind'] === 'aggregate') {
        $agg = NoticeboardBoards::aggregateWhere('', $board, $siteId, $today);
        // aggregateWhere() also names the organisation; the query below already does, so reuse it whole.
        $boardSql    = $agg['sql'];
        $boardTypes  = $agg['types'];
        $boardParams = $agg['params'];
    } else {
        $bw = NoticeboardBoards::boardWhere('', $board);
        $boardSql    = $bw['sql'];
        $boardTypes  = $bw['types'];
        $boardParams = $bw['params'];
        // A reader sees no draft and nothing outside its show-from and show-until days. The
        // board's managers see everything of it, and an API key reads as a reader does not:
        // a key is not a person who manages, so it too sees only what is live.
        if ($mayManageHere === false) {
            $rw = NoticeboardBoards::readerWhere('', $today);
            $boardSql    .= $rw['sql'];
            $boardTypes  .= $rw['types'];
            $boardParams  = array_merge($boardParams, $rw['params']);
        }
    }
}

$rows = [];
$defaultBoardId = NoticeboardBoards::defaultBoardId($db, $siteId);
$stmt = $db->prepare(
    'SELECT ' . NoticeboardPosters::columnsFor($db)
    . ' FROM `tblNoticeboardPosters` WHERE ' . ($board !== null && $board['kind'] === 'aggregate' ? '1 = 1' : '`siteID` = ? AND `isDeleted` = 0')
    . $boardSql . (NoticeboardSuggestions::ready($db) === true ? ' AND `suggestState` IS NULL' : '') . ' ORDER BY `sortOrder` ASC, `eventDate` ASC, `posterID` ASC'
);
if ($stmt !== false) {
    if ($board !== null && $board['kind'] === 'aggregate') {
        $stmt->bind_param($boardTypes, ...$boardParams);
    } else {
        $stmt->bind_param('i' . $boardTypes, $siteId, ...$boardParams);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $found = $res->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $stmt = false;
    // ⏰ #1257 (PS, PF): the ONE live rule. A reader sees live notices only (not a draft, inside its
    //    days, not ended) and the board's filler notices only while nothing else is live; the board's
    //    managers also see drafts and out-of-window notices, and the ended ones when they ask with
    //    `?ended=1` (the manage section does). A combined board is always read as a reader: its
    //    notices belong to other boards. Before migration 496 nothing here applies.
    if (NoticeboardBoards::ready($db) === true) {
        $view = NoticeboardSchedule::VIEW_READER;
        if ($mayManageHere === true && ($board === null || $board['kind'] !== 'aggregate')) {
            $view = (string) ($_GET['ended'] ?? '') === '1' ? NoticeboardSchedule::VIEW_MANAGER_WITH_ENDED : NoticeboardSchedule::VIEW_MANAGER;
        }
        // 📅 #1257 PE: a notice built from an event shows only to somebody who may see that event (an API key sees none of them).
        $found = NoticeboardEvents::visibleTo($db, ApiAuth::source() === 'session' ? (int) ApiAuth::actorUserId() : 0, $siteId, $found);
        $found = NoticeboardSchedule::liveRows($found, $timezone, $view, ' · ', null, $board !== null ? NoticeboardBoards::defaultBoardId($db, $siteId) : null);
    }
    foreach ($found as $row) {
        // One place turns a row into the board's JSON; save.php uses it too.
        $shaped = NoticeboardPosters::shape($row, NoticeboardBoards::ready($db) === true ? $timezone : null);
        $pid    = (int) $row['posterID'];
        $public = '';
        if (isset($publicIds[$pid]) === true) {
            // A test copy that answers only signed-in testers has no public
            // address that works for anybody: name the /w/{name}/ one there.
            $public = PublicDoor::noticeAddressFor($db, $siteId, $pid);
        }
        $shaped['share'] = $public !== ''
            ? ['url' => $public, 'isPublic' => true]
            // 📌 #1257 (P7): a members' link opens the notice on ITS OWN board (a combined board's shared notice
            //    comes from another board, in that board's colours), never on whichever board is open.
            : ['url' => PortalAddress::forPage(NoticeboardBoards::noticeRoute(($row['boardID'] ?? '') === '' ? null : (int) $row['boardID'], $defaultBoardId, $pid), $siteId), 'isPublic' => false];
        $rows[] = $shaped;
    }
}

// 🖼️ #1257 (B3, item 18): a notice put back after the 30-day clear-out may point at one of OUR uploads whose file is gone.
//    One question for the whole list: which of the stored names the notices point at still have a row. A notice whose
//    picture is gone says so (`pictureGone`), and the board shows "Picture no longer available" in its place.
$pointsAt = [];
foreach ($rows as $i => $one) {
    $name = NoticeboardMedia::extractStoredName((string) ($one['image'] ?? ''));
    if ($name !== null) {
        $pointsAt[$i] = $name;
    }
}
if ($pointsAt !== []) {
    $have  = [];
    $names = array_values(array_unique($pointsAt));
    $q = $db->prepare('SELECT `storedName` FROM `tblNoticeboardUploads` WHERE `siteID` = ? AND `storedName` IN (' . implode(',', array_fill(0, count($names), '?')) . ')');
    if ($q !== false) {
        $q->bind_param('i' . str_repeat('s', count($names)), $siteId, ...$names);
        $q->execute();
        foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $u) {
            $have[(string) $u['storedName']] = true;
        }
        $q->close();
        foreach ($pointsAt as $i => $name) {
            if (isset($have[$name]) === false) {
                $rows[$i]['pictureGone'] = true;
            }
        }
    }
}

ApiResponse::success($rows);
