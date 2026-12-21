<?php
// Path: _apps/noticeboard/manage/index.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — the boards you look after 📌 (#1257, P3 and P4)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage. Lists every noticeboard of this organisation
 * that this person may manage, with the links that matter for each. Anybody
 * who manages nothing gets the same plain "not found" an unknown address gets.
 *
 * Who sees what (all decided by `NoticeboardBoards`, never here):
 *   - an administrator, or a holder of "Manage every noticeboard": every board,
 *     and also "Make a noticeboard", each board's settings and managers, and the
 *     archived boards;
 *   - a person named as a manager of a board: that board only, its notices and
 *     its categories.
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

$ctx      = NoticeboardManage::start($mysqli);
$siteId   = $ctx['siteId'];
$userId   = $ctx['userId'];
$boards   = NoticeboardBoards::manageableBy($mysqli, $userId, $siteId);
if ($boards === []) {
    NoticeboardManage::notFound();
}
$mayBoards = NoticeboardBoards::mayManageBoards($mysqli, $userId, $siteId);
$archived  = [];
if ($mayBoards === true) {
    foreach (NoticeboardManage::allBoardsWithArchived($mysqli, $siteId) as $one) {
        if ($one['isArchived'] === 1) {
            $archived[] = $one;
        }
    }
}
$esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

/** How many live notices a board holds (not removed). */
$countFor = static function (array $board) use ($mysqli, $siteId): int {
    $bw   = NoticeboardBoards::boardWhere('', $board);
    $stmt = $mysqli->prepare('SELECT COUNT(*) AS `n` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0' . $bw['sql']);
    $stmt->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
    $stmt->execute();
    $n = (int) $stmt->get_result()->fetch_assoc()['n'];
    $stmt->close();
    return $n;
};
$audienceWords = ['members' => 'Every member', 'managers' => 'Its managers only', 'roles' => 'Chosen roles'];

$pageTitle   = 'Manage noticeboards';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 62rem;">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="h3 mb-0"><i class="fa-solid fa-thumbtack me-2"></i>Manage noticeboards</h1>
        <?php if ($mayBoards === true): ?>
            <span class="d-flex flex-wrap gap-2">
                <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/rules')); ?>"><i class="fa-solid fa-bell me-1"></i>Suggestions and alerts</a>
                <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/events')); ?>"><i class="fa-solid fa-calendar-days me-1"></i>Events on noticeboards</a>
                <a class="btn btn-primary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/new')); ?>"><i class="fa-solid fa-plus me-1"></i>Make a noticeboard</a>
            </span>
        <?php endif; ?>
    </div>
    <p class="text-muted small">
        A noticeboard is a wall of notices. Your organisation can have several, each with its own notices, categories and managers.
        <a href="<?php echo $esc(Site::url('help/noticeboard')); ?>#manage">How this works</a>.
    </p>
    <?php echo NoticeboardManage::takeFlash(); ?>
    <?php $nbWaiting = \Portal\Core\NoticeboardSuggestions::waitingFor($mysqli, $userId, $siteId);
    if ($nbWaiting['total'] > 0): ?>
        <div class="alert alert-info"><?php echo (int) $nbWaiting['total']; ?> suggested notice<?php echo $nbWaiting['total'] === 1 ? '' : 's'; ?> waiting:
        <?php foreach ($nbWaiting['boards'] as $nbRow): ?><a class="ms-2" href="<?php echo $esc(Site::url('noticeboard/manage/suggestions') . '?board=' . $nbRow['boardID']); ?>"><?php echo $esc($nbRow['name']); ?> (<?php echo (int) $nbRow['waiting']; ?>)</a><?php endforeach; ?></div>
    <?php endif; ?>

    <div class="portal-data-list" data-manage-boards>
        <?php foreach ($boards as $b): ?>
            <?php $isDefault = (int) $b['isDefault'] === 1; ?>
            <div class="portal-data-row d-flex flex-wrap justify-content-between align-items-center gap-2" data-board="<?php echo (int) $b['boardID']; ?>">
                <div>
                    <div class="fw-semibold">
                        <a href="<?php echo $esc(NoticeboardManage::boardUrl($b)); ?>"><?php echo $esc($b['name']); ?></a>
                        <?php if ($isDefault === true): ?><span class="badge text-bg-secondary ms-1">Default</span><?php endif; ?>
                        <?php if ($b['kind'] === 'aggregate'): ?><span class="badge text-bg-info ms-1">Combined</span><?php endif; ?>
                    </div>
                    <div class="small text-muted">
                        <?php echo $countFor($b); ?> notice(s) &middot; seen by: <?php echo $esc($audienceWords[$b['audience']] ?? $b['audience']); ?>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard') . NoticeboardManage::boardQuery($b)); ?>">Open the board</a>
                    <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/share') . '?board=' . (int) $b['boardID']); ?>">Put on a website or screen</a>
                    <?php if ($b['kind'] === 'board'): ?>
                        <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(NoticeboardManage::boardUrl($b)); ?>">Notices</a>
                        <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/categories') . '?board=' . (int) $b['boardID']); ?>">Categories</a>
                    <?php endif; ?>
                    <?php if ($mayBoards === true): ?>
                        <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/settings') . '?board=' . (int) $b['boardID']); ?>">Settings</a>
                        <?php if ($b['kind'] === 'board'): ?>
                        <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/managers') . '?board=' . (int) $b['boardID']); ?>">Managers</a>
                        <?php endif; ?>
                        <?php if ($isDefault === false): ?>
                            <a class="btn btn-outline-danger btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/archive') . '?board=' . (int) $b['boardID']); ?>">Archive</a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($archived !== []): ?>
        <h2 class="h6 mt-4">Archived noticeboards</h2>
        <p class="small text-muted">Hidden from everybody. Their notices are kept, and an archived board can be brought back.</p>
        <div class="portal-data-list" data-manage-archived>
            <?php foreach ($archived as $b): ?>
                <div class="portal-data-row d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span><?php echo $esc($b['name']); ?></span>
                    <form method="post" action="<?php echo $esc(Site::url('noticeboard/manage/archive')); ?>" class="m-0">
                        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                        <input type="hidden" name="board" value="<?php echo (int) $b['boardID']; ?>">
                        <input type="hidden" name="action" value="restore">
                        <button type="submit" class="btn btn-outline-secondary btn-sm">Bring it back</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
