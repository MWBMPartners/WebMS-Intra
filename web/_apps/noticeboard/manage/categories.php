<?php
// Path: _apps/noticeboard/manage/categories.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — one board's categories 🏷️ (#1257, P3)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/categories?board=<n>. Lists the words a board
 * offers for sorting its notices, how many live notices use each, and lets a
 * manager add one, rename one (every notice carrying the old word moves to the
 * new one in the same step), or archive one (refused while a notice still uses
 * it). It draws the page and receives its forms; the writes are
 * `NoticeboardManage::addCategory()`, `renameCategory()` and
 * `setCategoryArchived()`, each under the board's lock.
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
use Portal\Core\NoticeboardPosters;
use Portal\Core\Site;

$ctx    = NoticeboardManage::start($mysqli);
$siteId = $ctx['siteId'];
$userId = $ctx['userId'];
$source = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$board  = NoticeboardManage::boardFrom($mysqli, $siteId, $source, $_SERVER['REQUEST_METHOD'] === 'POST');
if ($board === null || NoticeboardBoards::mayEditNotices($mysqli, $userId, $siteId, $board) === false) {
    NoticeboardManage::notFound();
}
$boardId = (int) $board['boardID'];
$self    = Site::url('noticeboard/manage/categories') . '?board=' . $boardId;
$esc     = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('The form had expired. Nothing was changed. Please try again.', 'danger');
    } else {
        $action = is_string($_POST['action'] ?? null) ? (string) $_POST['action'] : '';
        $catId  = NoticeboardManage::number($_POST['category'] ?? null);
        $result = match ($action) {
            'add'     => NoticeboardManage::addCategory($mysqli, $userId, $siteId, $boardId, $_POST['name'] ?? null),
            'rename'  => NoticeboardManage::renameCategory($mysqli, $userId, $siteId, $boardId, $catId, $_POST['name'] ?? null),
            'archive' => NoticeboardManage::setCategoryArchived($mysqli, $userId, $siteId, $boardId, $catId, true),
            'restore' => NoticeboardManage::setCategoryArchived($mysqli, $userId, $siteId, $boardId, $catId, false),
            default   => ['ok' => false, 'message' => 'That button is not one this page knows.'],
        };
        NoticeboardManage::flash($result['message'], $result['ok'] === true ? 'success' : 'danger');
    }
    header('Location: ' . $self);
    exit();
}

$rows = NoticeboardManage::categoryRows($mysqli, $siteId, $board);
$pageTitle   = 'Categories — ' . (string) $board['name'];
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), (string) $board['name'] => NoticeboardManage::boardUrl($board), 'Categories' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$token = Auth::csrfToken();
?>
<div class="container py-3" style="max-width: 50rem;">
    <h1 class="h3 mb-1"><i class="fa-solid fa-tags me-2"></i>Categories</h1>
    <p class="text-muted small">The words <strong><?php echo $esc($board['name']); ?></strong> uses to sort its notices. Renaming one moves every notice that carries it. A category a notice still uses cannot be archived.</p>
    <?php echo NoticeboardManage::takeFlash(); ?>

    <?php if ($rows === []): ?>
        <p class="text-muted">This noticeboard has not saved a list of its own yet, so it offers the usual nine: <?php echo $esc(implode(', ', NoticeboardPosters::CATEGORIES)); ?>. Adding a category saves them all and adds yours.</p>
    <?php endif; ?>
    <div class="portal-data-list">
        <?php foreach ($rows as $c): ?>
            <div class="portal-data-row" data-category="<?php echo (int) $c['categoryID']; ?>">
                <form method="post" action="<?php echo $esc($self); ?>" class="d-flex flex-wrap gap-2 align-items-end m-0">
                    <input type="hidden" name="csrf_token" value="<?php echo $esc($token); ?>">
                    <input type="hidden" name="board" value="<?php echo $boardId; ?>">
                    <input type="hidden" name="category" value="<?php echo (int) $c['categoryID']; ?>">
                    <div class="flex-grow-1">
                        <label class="form-label small mb-0" for="cat-<?php echo (int) $c['categoryID']; ?>">Name <span class="text-muted">(<?php echo (int) $c['inUse']; ?> notice<?php echo $c['inUse'] === 1 ? '' : 's'; ?><?php echo $c['isArchived'] === 1 ? ', archived' : ''; ?>)</span></label>
                        <input class="form-control form-control-sm" type="text" name="name" id="cat-<?php echo (int) $c['categoryID']; ?>" maxlength="40" value="<?php echo $esc($c['name']); ?>">
                    </div>
                    <button type="submit" name="action" value="rename" class="btn btn-outline-secondary btn-sm">Rename</button>
                    <?php if ($c['isArchived'] === 1): ?>
                        <button type="submit" name="action" value="restore" class="btn btn-outline-secondary btn-sm">Bring back</button>
                    <?php else: ?>
                        <button type="submit" name="action" value="archive" class="btn btn-outline-danger btn-sm">Archive</button>
                    <?php endif; ?>
                </form>
            </div>
        <?php endforeach; ?>
    </div>

    <form method="post" action="<?php echo $esc($self); ?>" class="d-flex flex-wrap gap-2 align-items-end mt-4" data-category-add>
        <input type="hidden" name="csrf_token" value="<?php echo $esc($token); ?>">
        <input type="hidden" name="board" value="<?php echo $boardId; ?>">
        <input type="hidden" name="action" value="add">
        <div class="flex-grow-1">
            <label class="form-label" for="cat-new">Add a category</label>
            <input class="form-control" type="text" name="name" id="cat-new" maxlength="40" required>
        </div>
        <button type="submit" class="btn btn-primary">Add</button>
    </form>
    <p class="mt-3"><a href="<?php echo $esc(NoticeboardManage::boardUrl($board)); ?>">Back to the notices</a></p>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
