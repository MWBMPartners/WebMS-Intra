<?php
// Path: _apps/noticeboard/manage/archive.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — archive a board, or bring it back 🗄️ (#1257, P4)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/archive?board=<n>. Archiving hides a board from
 * everybody and keeps all its notices; it is asked on a page of its own (not a
 * pop-up). The default board cannot be archived. A POST with `action=restore`
 * (from the list of archived boards) brings one back without a question. Only
 * an administrator or a holder of "Manage every noticeboard" may do either; the
 * writes are `NoticeboardManage::setBoardArchived()`, under the board's lock.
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
if (NoticeboardBoards::mayManageBoards($mysqli, $userId, $siteId) === false) {
    NoticeboardManage::notFound();
}
$source  = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$boardId = NoticeboardManage::number($source['board'] ?? null);
$board   = $boardId > 0 ? NoticeboardManage::readBoard($mysqli, $siteId, $boardId, false, true) : null;
if ($board === null) {
    NoticeboardManage::notFound();
}
$esc  = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$home = Site::url('noticeboard/manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('The form had expired. Nothing was changed. Please try again.', 'danger');
    } else {
        $restore = ($_POST['action'] ?? '') === 'restore';
        $result  = NoticeboardManage::setBoardArchived($mysqli, $userId, $siteId, $boardId, $restore === false);
        NoticeboardManage::flash($result['message'], $result['ok'] === true ? 'success' : 'danger');
    }
    header('Location: ' . $home);
    exit();
}
if ($board['isArchived'] === 1 || $board['isDefault'] === 1) {
    NoticeboardManage::flash($board['isDefault'] === 1 ? 'The default noticeboard cannot be archived.' : 'That noticeboard is archived already.', 'warning');
    header('Location: ' . $home);
    exit();
}

$pageTitle   = 'Archive a noticeboard';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => $home, 'Archive' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 40rem;">
    <h1 class="h3 mb-3"><i class="fa-solid fa-box-archive me-2"></i>Archive "<?php echo $esc($board['name']); ?>"?</h1>
    <p>An archived noticeboard disappears for everybody, including its managers. Its notices, categories and managers are kept, and you can bring it back from <strong>Manage noticeboards</strong>.</p>
    <form method="post" action="<?php echo $esc(Site::url('noticeboard/manage/archive')); ?>" class="d-flex flex-wrap gap-2" data-archive-form>
        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
        <input type="hidden" name="board" value="<?php echo (int) $board['boardID']; ?>">
        <input type="hidden" name="action" value="archive">
        <button type="submit" class="btn btn-danger">Yes, archive it</button>
        <a class="btn btn-outline-secondary" href="<?php echo $esc($home); ?>">No, leave it</a>
    </form>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
