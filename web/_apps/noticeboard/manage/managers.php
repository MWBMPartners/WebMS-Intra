<?php
// Path: _apps/noticeboard/manage/managers.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — who manages one board 👥 (#1257, P4)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/managers?board=<n>. Names the people who may
 * add, change, pin and remove THIS board's notices (and nothing else). Only an
 * administrator or a holder of "Manage every noticeboard" may choose managers
 * (`NoticeboardBoards::mayManageBoards()`): a board's own manager cannot, or
 * they could name themselves manager of every board (D-268).
 *
 * Taking away the last named manager is allowed and is said out loud, because
 * administrators and holders of the capability can still manage the board:
 * "this leaves nobody" would be untrue and "nobody can manage it" worse.
 * Both writes are `NoticeboardManage::addManager()` / `removeManager()`, under
 * the board's lock; the people offered are active members of THIS organisation.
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
$board   = $boardId > 0 ? NoticeboardManage::readBoard($mysqli, $siteId, $boardId, false) : null;
if ($board === null || $board['kind'] !== 'board') {
    NoticeboardManage::notFound();
}
$esc  = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$self = Site::url('noticeboard/manage/managers') . '?board=' . $boardId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('The form had expired. Nothing was changed. Please try again.', 'danger');
    } else {
        $target = NoticeboardManage::number($_POST['person'] ?? null);
        $action = is_string($_POST['action'] ?? null) ? (string) $_POST['action'] : '';
        $result = match ($action) {
            'add'    => NoticeboardManage::addManager($mysqli, $userId, $siteId, $boardId, $target),
            'remove' => NoticeboardManage::removeManager($mysqli, $userId, $siteId, $boardId, $target),
            default  => ['ok' => false, 'message' => 'That button is not one this page knows.'],
        };
        NoticeboardManage::flash($result['message'], $result['ok'] === true ? ($action === 'remove' && ($result['data'] ?? 1) === 0 ? 'warning' : 'success') : 'danger');
    }
    header('Location: ' . $self);
    exit();
}

$lists = NoticeboardManage::managerLists($mysqli, $siteId, $boardId);
$pageTitle   = 'Managers — ' . (string) $board['name'];
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), (string) $board['name'] => NoticeboardManage::boardUrl($board), 'Managers' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$token = Auth::csrfToken();
?>
<div class="container py-3" style="max-width: 46rem;">
    <h1 class="h3 mb-1"><i class="fa-solid fa-users me-2"></i>Managers of <?php echo $esc($board['name']); ?></h1>
    <p class="text-muted small">A manager can add, change, pin and remove this board's notices and its categories. They cannot change who sees it or who manages it. Administrators and anybody holding "Manage every noticeboard" can always manage every board.</p>
    <?php echo NoticeboardManage::takeFlash(); ?>

    <?php if ($lists['managers'] === []): ?>
        <div class="alert alert-warning" data-no-managers>This noticeboard has no named managers. Administrators and anybody holding "Manage every noticeboard" can still manage it.</div>
    <?php else: ?>
        <div class="portal-data-list" data-manager-list>
            <?php foreach ($lists['managers'] as $m): ?>
                <form method="post" action="<?php echo $esc($self); ?>" class="portal-data-row d-flex justify-content-between align-items-center gap-2 m-0">
                    <input type="hidden" name="csrf_token" value="<?php echo $esc($token); ?>">
                    <input type="hidden" name="board" value="<?php echo $boardId; ?>">
                    <input type="hidden" name="person" value="<?php echo (int) $m['userID']; ?>">
                    <input type="hidden" name="action" value="remove">
                    <span><?php echo $esc($m['fullName']); ?></span>
                    <button type="submit" class="btn btn-outline-danger btn-sm">Remove</button>
                </form>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form method="post" action="<?php echo $esc($self); ?>" class="d-flex flex-wrap gap-2 align-items-end mt-4" data-manager-add>
        <input type="hidden" name="csrf_token" value="<?php echo $esc($token); ?>">
        <input type="hidden" name="board" value="<?php echo $boardId; ?>">
        <input type="hidden" name="action" value="add">
        <div class="flex-grow-1">
            <label class="form-label" for="f-person">Add a manager</label>
            <select class="form-select" name="person" id="f-person" required>
                <option value="">Choose a member…</option>
                <?php foreach ($lists['candidates'] as $c): ?><option value="<?php echo (int) $c['userID']; ?>"><?php echo $esc($c['fullName']); ?></option><?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-primary">Add</button>
    </form>
    <p class="mt-3"><a href="<?php echo $esc(Site::url('noticeboard/manage')); ?>">Back to Manage noticeboards</a></p>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
