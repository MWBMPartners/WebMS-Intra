<?php
// Path: _apps/noticeboard/manage/remove.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — remove a notice, after asking 🗑️ (#1257, P3)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/remove?board=<n>&notice=<n>. A page of its own
 * rather than a pop-up question (`confirm()`), so it works for everybody and
 * says plainly what removal does. The page carries the notice's version; the
 * removal is refused if somebody has changed the notice since. The removal
 * itself is `NoticeboardManage::remove()`: exactly what the board's own remove
 * does (off the board AND the public website, the version moved).
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardManage;
use Portal\Core\Site;

$ctx    = NoticeboardManage::start($mysqli);
$siteId = $ctx['siteId'];
$userId = $ctx['userId'];
$source = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$board  = NoticeboardManage::boardFrom($mysqli, $siteId, $source, true);
if ($board === null || NoticeboardBoards::mayEditNotices($mysqli, $userId, $siteId, $board) === false) {
    NoticeboardManage::notFound();
}
$boardId  = (int) $board['boardID'];
$posterId = NoticeboardManage::number($source['notice'] ?? null);
$back     = NoticeboardManage::boardUrl($board);
$esc      = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$bw   = NoticeboardBoards::boardWhere('', $board);
$stmt = $mysqli->prepare('SELECT `title`, `category`, `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0' . $bw['sql']);
$stmt->bind_param('ii' . $bw['types'], $posterId, $siteId, ...$bw['params']);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($posterId <= 0 || $row === null) {
    NoticeboardManage::notFound('Notice');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('The form had expired. Nothing was removed. Please try again.', 'danger');
    } else {
        $result = NoticeboardManage::remove($mysqli, $userId, $siteId, $boardId, $posterId, NoticeboardManage::number($_POST['revision'] ?? null));
        NoticeboardManage::flash($result['message'], $result['ok'] === true ? 'success' : 'danger');
    }
    header('Location: ' . $back);
    exit();
}

$pageTitle   = 'Remove a notice';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), (string) $board['name'] => $back, 'Remove' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 40rem;">
    <h1 class="h3 mb-3"><i class="fa-solid fa-trash me-2"></i>Remove this notice?</h1>
    <div class="card mb-3"><div class="card-body">
        <div class="fw-semibold"><?php echo $esc($row['title']); ?></div>
        <div class="small text-muted"><?php echo $esc($row['category']); ?> &middot; on <?php echo $esc($board['name']); ?></div>
    </div></div>
    <p>This takes the notice off the noticeboard <strong>and</strong> off the public website. For the next <?php echo (int) NoticeboardManage::PUT_BACK_DAYS; ?> days you can put it back from "Recently removed" on this board's notices page (it returns off the public website).</p>
    <form method="post" action="<?php echo $esc(Site::url('noticeboard/manage/remove')); ?>" class="d-flex flex-wrap gap-2" data-remove-form>
        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
        <input type="hidden" name="board" value="<?php echo $boardId; ?>">
        <input type="hidden" name="notice" value="<?php echo $posterId; ?>">
        <input type="hidden" name="revision" value="<?php echo (int) $row['revision']; ?>">
        <button type="submit" class="btn btn-danger">Yes, remove it</button>
        <a class="btn btn-outline-secondary" href="<?php echo $esc($back); ?>">No, keep it</a>
    </form>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
