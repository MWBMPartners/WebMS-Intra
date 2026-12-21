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
//    PublicWebsite::posterWhere()) and so have a public address. Empty when the
//    door is off or has no address: every link is then the members' page.
$publicIds = [];
$timezone  = Site::timezone($siteId);
$today     = (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->format('Y-m-d');
$pw        = PublicWebsite::posterWhere('p', $today);
$pubStmt   = $db->prepare('SELECT p.`posterID` FROM `tblNoticeboardPosters` p WHERE p.`siteID` = ?' . $pw['sql']);
if ($pubStmt !== false) {
    $pubStmt->bind_param('i' . $pw['types'], ...array_merge([$siteId], $pw['params']));
    $pubStmt->execute();
    foreach ($pubStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $one) {
        $publicIds[(int) $one['posterID']] = true;
    }
    $pubStmt->close();
}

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
        $shaped = NoticeboardPosters::shape($row);
        $pid    = (int) $row['posterID'];
        $public = '';
        if (isset($publicIds[$pid]) === true) {
            // A test copy that answers only signed-in testers has no public
            // address that works for anybody: name the /w/{name}/ one there.
            $public = PublicWebsiteSetup::testCopyDoorRule($db, $siteId) === PublicWebsiteSetup::DOOR_TEST_TESTERS
                ? PublicDoor::nameAddressFor($db, $siteId, PublicDoor::NOTICE_PREFIX . $pid)
                : PublicDoor::addressFor($db, $siteId, PublicDoor::NOTICE_PREFIX . $pid);
        }
        $shaped['share'] = $public !== ''
            ? ['url' => $public, 'isPublic' => true]
            : ['url' => PortalAddress::forPage('noticeboard?notice=p' . $pid, $siteId), 'isPublic' => false];
        $rows[] = $shaped;
    }
    $stmt->close();
}

ApiResponse::success($rows);
