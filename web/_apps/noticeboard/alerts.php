<?php
// Path: _apps/noticeboard/alerts.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard alert choices — saves a member's opt-ins (#1257, batch B4)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/alerts (POST only). The one writer of a member's choices
 * is `NoticeboardAlerts::saveFromPost()`, which changes only the boards the form
 * marked as drawn (#667) and re-asks whether the member may see each board.
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\NoticeboardAlerts;
use Portal\Core\NoticeboardManage;
use Portal\Core\Site;

$ctx = NoticeboardManage::start($mysqli);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || NoticeboardAlerts::ready($mysqli) === false) {
    NoticeboardManage::notFound();
}
$back = Site::url('noticeboard');
if (is_string($_POST['board'] ?? null) && preg_match('/^\d{1,9}$/', $_POST['board']) === 1) {
    $back .= '?board=' . (int) $_POST['board'];
}
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    NoticeboardManage::flash('Your session expired. Please try again.', 'danger');
} else {
    NoticeboardAlerts::saveFromPost($mysqli, $ctx['userId'], $ctx['siteId'], $_POST);
    NoticeboardManage::flash('Your alert choices are saved.', 'success');
}
header('Location: ' . $back);
exit;
