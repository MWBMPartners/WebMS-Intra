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
use Portal\Core\NoticeboardPosters;
use Portal\Core\Site;

Auth::ensureSession();
ApiAuth::requireRead('noticeboard:read');
// api.noticeboard.list.enabled is already gated per-site by
// ApiRouter::resolveEnabledFlag before this handler runs (#323 Phase 2); a
// second handler-level check via App::settings() would read the frozen
// host-site snapshot and could wrongly 403 a valid bearer request.

$db     = App::db();
$siteId = Site::id();

$rows = [];
$stmt = $db->prepare(
    'SELECT ' . NoticeboardPosters::COLUMNS
    . ' FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 '
    . 'ORDER BY `sortOrder` ASC, `eventDate` ASC, `posterID` ASC'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        // One place turns a row into the board's JSON; save.php uses it too.
        $rows[] = NoticeboardPosters::shape($row);
    }
    $stmt->close();
}

ApiResponse::success($rows);
