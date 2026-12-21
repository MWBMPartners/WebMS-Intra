<?php
// Path: _apps/noticeboard/manage/suggestions.php
/**
 * -----------------------------------------------------------------------------
 * Suggested notices — approve, or send back with a note (#1257, batch B4)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/suggestions?board=N. Only managers of THAT board
 * (and administrators) may open it. Approving and sending back both re-ask the
 * right under the board's lock inside `NoticeboardSuggestions`.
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
use Portal\Core\NoticeboardSuggestions;
use Portal\Core\Site;

$ctx    = NoticeboardManage::start($mysqli);
$siteId = $ctx['siteId'];
$userId = $ctx['userId'];
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$board  = NoticeboardManage::boardFrom($mysqli, $siteId, $isPost === true ? $_POST : $_GET, $isPost);
if ($board === null || NoticeboardSuggestions::ready($mysqli) === false
    || NoticeboardBoards::mayEditNotices($mysqli, $userId, $siteId, $board) === false) {
    NoticeboardManage::notFound();
}
$boardId = (int) $board['boardID'];
$here    = Site::url('noticeboard/manage/suggestions') . '?board=' . $boardId;
if ($isPost === true) {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('Your session expired. Please try again.', 'danger');
        header('Location: ' . $here);
        exit;
    }
    $pid = NoticeboardManage::number($_POST['posterID'] ?? null);
    $rev = NoticeboardManage::number($_POST['revision'] ?? null);
    if (($_POST['action'] ?? '') === 'approve') {
        $out = NoticeboardSuggestions::approve($mysqli, $userId, $siteId, $boardId, $pid, $rev);
        NoticeboardManage::flash($out['ok'] === true ? 'Approved. It is on the board now.' : $out['message'], $out['ok'] === true ? 'success' : 'danger');
    } elseif (($_POST['action'] ?? '') === 'return') {
        $out = NoticeboardSuggestions::returnToMember($mysqli, $userId, $siteId, $boardId, $pid, $rev, $_POST['note'] ?? '');
        NoticeboardManage::flash($out['ok'] === true ? 'Sent back to the member with your note.' : $out['message'], $out['ok'] === true ? 'success' : 'danger');
    }
    header('Location: ' . $here);
    exit;
}
$esc  = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$rows = NoticeboardSuggestions::forManagers($mysqli, $siteId, $board);
$pageTitle   = 'Suggested notices';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), 'Suggestions' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 52rem;">
    <h1 class="h3 mb-3"><i class="fa-solid fa-inbox me-2"></i>Suggested notices on <?php echo $esc($board['name'] ?? ''); ?></h1>
    <?php echo NoticeboardManage::takeFlash(); ?>
    <?php if ($rows === []): ?><p class="text-muted">Nobody has suggested a notice.</p><?php endif; ?>
    <?php foreach ($rows as $r): ?>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h5"><?php echo $esc($r['title']); ?>
                <span class="badge text-bg-<?php echo $r['suggestState'] === 'waiting' ? 'primary' : 'warning'; ?>"><?php echo $r['suggestState'] === 'waiting' ? 'Waiting' : 'Sent back'; ?></span></h2>
            <p class="small text-muted mb-1"><?php echo $esc($r['category'] ?? ''); ?> · <?php echo $esc($r['location'] ?? ''); ?></p>
            <?php if (($r['details'] ?? '') !== ''): ?><p style="white-space: pre-line;"><?php echo $esc($r['details']); ?></p><?php endif; ?>
            <?php if ($r['suggestState'] === 'returned'): ?>
                <p class="small">Your note: <?php echo $esc($r['suggestNote'] ?? ''); ?></p>
            <?php else: ?>
            <form method="post" action="<?php echo $esc(Site::url('noticeboard/manage/suggestions')); ?>" class="d-flex flex-wrap gap-2 align-items-start">
                <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                <input type="hidden" name="board" value="<?php echo $boardId; ?>">
                <input type="hidden" name="posterID" value="<?php echo (int) $r['posterID']; ?>">
                <input type="hidden" name="revision" value="<?php echo (int) $r['revision']; ?>">
                <button class="btn btn-success btn-sm" name="action" value="approve" type="submit">Approve</button>
                <input class="form-control form-control-sm w-auto flex-grow-1" name="note" maxlength="500" placeholder="Why it is sent back (needed)" aria-label="Why it is sent back">
                <button class="btn btn-outline-secondary btn-sm" name="action" value="return" type="submit">Send back</button>
            </form>
            <?php endif; ?>
        </div></div>
    <?php endforeach; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
