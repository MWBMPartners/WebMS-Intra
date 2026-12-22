<?php
// Path: _apps/noticeboard/ics.php
/**
 * -----------------------------------------------------------------------------
 * A notice's calendar file (.ics), for a signed-in member (#1257, batch B1; D-280)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/ics?notice=p12 (or 12). For a notice that is NOT on the public
 * website this is the only way to have the file, and only a signed-in member who may see the
 * notice gets it (`NoticeFiles::memberNotice()`: its board open to them and the notice live by
 * the one live rule). A notice that IS public is served from the public door's own page; this
 * address answers for it too, to a signed-in member, because the rule is the same.
 *
 * EVERY failure is the SAME answer — the portal's ordinary 404 — whether the number is
 * malformed, names nothing, is another organisation's, is a draft, has ended, sits on a board
 * the person cannot open, or the file cannot be made (no calendar date; dompdf not installed).
 * A page that is asked for a notice cannot be used to find out which of those it was.
 * Reading only: nothing here changes any data, so no form token is involved.
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\NoticeFiles;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardCounts;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$raw = $_GET['notice'] ?? '';
$id  = is_string($raw) === true && preg_match('/^p?([1-9][0-9]{0,8})$/D', $raw, $m) === 1 ? (int) $m[1] : 0;
$db     = App::db();
$siteId = Site::id();
$notice = $id > 0 ? NoticeFiles::memberNotice($db, NoticeboardBoards::sessionViewerId(), $siteId, $id) : null;
if ($notice === null) {
    Router::renderError(404);
    return;
}
$zone    = Site::timezone($siteId);
$address = NoticeFiles::addressOf($db, $siteId, $notice);
$stmt    = $db->prepare('SELECT `siteName` FROM `tblSites` WHERE `siteID` = ? LIMIT 1');
$stmt->bind_param('i', $siteId);
$stmt->execute();
$org = trim((string) ($stmt->get_result()->fetch_assoc()['siteName'] ?? ''));
$stmt->close();
$body = NoticeFiles::ics($notice, $siteId, $zone, $org, $address);
$leaf = NoticeFiles::fileName((string) $notice['title'], 'ics');
$type = 'text/calendar; charset=utf-8';
if ($body === null || $body === false || $body === '') {
    Router::renderError(404);
    return;
}
// A members-only notice's file is private to the person who asked: never kept by a shared cache.
// 🔢 #1257 (B3, D-279): one more on today's calendar-and-PDF downloads for this notice. A number only; nobody is recorded.
NoticeboardCounts::bump($db, $siteId, (int) $notice['posterID'], 'ics');
header('Content-Type: ' . $type);
header('Content-Disposition: attachment; filename="' . $leaf . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . (string) strlen($body));
echo $body;
exit();
