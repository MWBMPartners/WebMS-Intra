<?php
// Path: _apps/noticeboard/manage/board.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — the notices of one board 📋 (#1257, P3)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/board?board=<number>. One row per notice, with
 * everything the board's own editor has no room for: pin and order, the first
 * and last day it is shown, "offer to the combined board", "fallback" and
 * "draft" marks, and (for somebody who may choose what is on the public
 * website) the website tick. Each row is ONE form; the buttons inside it post
 * to `act.php`, which hands every change to `NoticeboardManage`.
 *
 * A notice whose last date has passed is listed here marked "ended": it has
 * come off the board by itself and is kept so it can be copied or re-dated.
 *
 * WHO: whoever may add and change notices on this board
 * (`NoticeboardBoards::mayEditNotices()`); anybody else, and any board number
 * that is not this organisation's, gets the same plain "not found".
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardCounts;
use Portal\Core\NoticeboardEvents;
use Portal\Core\NoticeboardManage;
use Portal\Core\NoticeboardPosters;
use Portal\Core\NoticeboardSchedule;
use Portal\Core\PublicWebsite;
use Portal\Core\Site;

$ctx    = NoticeboardManage::start($mysqli);
$siteId = $ctx['siteId'];
$userId = $ctx['userId'];
$board  = NoticeboardManage::boardFrom($mysqli, $siteId, $_GET, false);
if ($board === null || NoticeboardBoards::mayEditNotices($mysqli, $userId, $siteId, $board) === false) {
    NoticeboardManage::notFound();
}
$boardId    = (int) $board['boardID'];
$mayPublish = PublicWebsite::mayPublish($mysqli, $userId, $siteId);
$mayBoards  = NoticeboardBoards::mayManageBoards($mysqli, $userId, $siteId);
$zone       = Site::timezone($siteId);
$esc        = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// 📖 Every live notice of the board (removed ones are not listed anywhere).
$bw   = NoticeboardBoards::boardWhere('', $board);
$stmt = $mysqli->prepare(
    'SELECT ' . NoticeboardPosters::COLUMNS . ', ' . NoticeboardPosters::SCHEDULE_COLUMNS . ', `sharedOut`, `showOnWebsite` '
    . 'FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0' . $bw['sql'] . ' ORDER BY `sortOrder` ASC, `posterID` ASC'
);
$stmt->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
// 🔒 #1257 PE: a notice built from an event this board's audience may not see is not listed (and is counted below).
$unseen = NoticeboardEvents::forBoardAudience($mysqli, $siteId, $rows);
$rows   = $unseen['rows'];

// 🔢 #1257 (B3, D-279): how often each notice has been looked at, as rough daily totals (numbers only, nobody is recorded).
$countOf = NoticeboardCounts::totalsFor($mysqli, $siteId, array_map(static fn (array $r): int => (int) $r['posterID'], $rows));
// 🗑️↩️ #1257 (B3, item 18): the notices removed in the last 30 days, each with a "Put back".
$removedRecently = NoticeboardManage::recentlyRemoved($mysqli, $siteId, $board);

$pinned = $live = $fallbacks = $ended = [];
foreach ($rows as $row) {
    $st = NoticeboardSchedule::state($row, $zone);
    $row['_ended'] = $st['ended'] === true;
    $row['_next']  = $st['nextAt'];
    $row['_when']  = NoticeboardSchedule::whenLabel($row, $zone, ', ');
    if ((int) $row['isFallback'] === 1) {
        $fallbacks[] = $row;
    } elseif ($row['_ended'] === true) {
        $ended[] = $row;
    } elseif (NoticeboardManage::isVisiblyPinned($row, $zone) === true) {
        $pinned[] = $row;
    } else {
        $live[] = $row;
    }
}
// Pinned notices keep their chosen order (the query's); the rest follow their next date, undated last.
usort($live, static fn (array $a, array $b): int => [$a['_next'] === '' ? 1 : 0, $a['_next'], (int) $a['sortOrder']] <=> [$b['_next'] === '' ? 1 : 0, $b['_next'], (int) $b['sortOrder']]);
$groups = [
    'Pinned (shown first, in this order)' => $pinned,
    'On the board' => $live,
    'Fallback notices (shown only when nothing else is live)' => $fallbacks,
    'Ended (off the board by themselves; kept here)' => $ended,
];
$self = Site::url('noticeboard/manage/board') . '?board=' . $boardId;
$act  = Site::url('noticeboard/manage/act');
$pinCount = count($pinned);

$pageTitle   = 'Notices — ' . (string) $board['name'];
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), (string) $board['name'] => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 70rem;">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h1 class="h3 mb-0"><i class="fa-solid fa-list-check me-2"></i><?php echo $esc($board['name']); ?></h1>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-primary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/notice') . '?board=' . $boardId); ?>"><i class="fa-solid fa-plus me-1"></i>Add a notice</a>
            <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/categories') . '?board=' . $boardId); ?>">Categories</a>
            <?php if ($mayBoards === true): ?>
                <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/settings') . '?board=' . $boardId); ?>">Settings</a>
                <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/managers') . '?board=' . $boardId); ?>">Managers</a>
            <?php endif; ?>
            <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard') . NoticeboardManage::boardQuery($board)); ?>">Open the board</a>
            <a class="btn btn-outline-primary btn-sm" data-share-button href="<?php echo $esc(Site::url('noticeboard/manage/share') . '?board=' . $boardId); ?>"><i class="fa-solid fa-share-nodes me-1"></i>Put this board on a website or screen</a>
        </div>
    </div>
    <p class="small text-muted">
        Only <strong>pinned</strong> notices have an order you choose; the others follow their dates. Days are on your organisation's own calendar (<?php echo $esc($zone); ?>).
        "Offer to the combined board" lets a combined noticeboard show the notice; it does nothing on a board with no combined board.
    </p>
    <?php echo NoticeboardManage::takeFlash(); ?>
    <?php if ($unseen['hidden'] > 0): ?>
        <p class="small text-muted">Hidden: <?php echo (int) $unseen['hidden']; ?> notice(s) built from an event this board's audience may not see.</p>
    <?php endif; ?>
    <?php // 🔗 #1257 (P7): withdraw everything this board has offered the combined boards, in one press. ?>
    <form method="post" action="<?php echo $esc($act); ?>" class="mb-3" data-stop-sharing>
        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
        <input type="hidden" name="board" value="<?php echo $boardId; ?>">
        <button type="submit" name="do" value="stopsharing" class="btn btn-outline-secondary btn-sm">Stop sharing every notice from this board with the combined boards</button>
    </form>

    <?php foreach ($groups as $heading => $list): ?>
        <?php if ($list === []) { continue; } ?>
        <?php $pinnedGroup = $list === $pinned; // up and down belong to the visible pinned group only ?>
        <h2 class="h6 mt-4"><?php echo $esc($heading); ?></h2>
        <div class="portal-data-list">
            <?php foreach ($list as $i => $n): ?>
                <?php $pid = (int) $n['posterID']; ?>
                <form method="post" action="<?php echo $esc($act); ?>" class="portal-data-row" data-notice="<?php echo $pid; ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                    <input type="hidden" name="board" value="<?php echo $boardId; ?>">
                    <input type="hidden" name="notice" value="<?php echo $pid; ?>">
                    <input type="hidden" name="drawn" value="1">
                    <?php // What this page SHOWED, so "Save these" writes only what the person changed (a stale page never undoes another manager's change). ?>
                    <input type="hidden" name="wasDrawn" value="1">
                    <input type="hidden" name="was[shared]" value="<?php echo (int) $n['sharedOut'] === 1 ? '1' : '0'; ?>">
                    <input type="hidden" name="was[fallback]" value="<?php echo (int) $n['isFallback'] === 1 ? '1' : '0'; ?>">
                    <input type="hidden" name="was[draft]" value="<?php echo (int) $n['isDraft'] === 1 ? '1' : '0'; ?>">
                    <input type="hidden" name="was[showFrom]" value="<?php echo $esc((string) ($n['showFrom'] ?? '')); ?>">
                    <input type="hidden" name="was[showUntil]" value="<?php echo $esc((string) ($n['showUntil'] ?? '')); ?>">
                    <input type="hidden" name="was[website]" value="<?php echo (int) $n['showOnWebsite'] === 1 ? '1' : '0'; ?>">
                    <?php if ($mayPublish === true): ?><input type="hidden" name="websiteDrawn" value="1"><?php endif; ?>
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <div>
                            <a class="fw-semibold" href="<?php echo $esc(Site::url('noticeboard/manage/notice') . '?board=' . $boardId . '&notice=' . $pid); ?>"><?php echo $esc($n['title']); ?></a>
                            <?php if ((int) $n['isPinned'] === 1): ?><span class="badge text-bg-warning ms-1">Pinned</span><?php endif; ?>
                            <?php if ((int) $n['isDraft'] === 1): ?><span class="badge text-bg-secondary ms-1">Draft</span><?php endif; ?>
                            <?php if ((int) $n['isFallback'] === 1): ?><span class="badge text-bg-info ms-1">Fallback</span><?php endif; ?>
                            <?php if ($n['_ended'] === true): ?><span class="badge text-bg-dark ms-1">Ended</span><?php endif; ?>
                            <div class="small text-muted"><?php echo $esc($n['category']); ?><?php echo $n['_when'] !== '' ? ' &middot; ' . $esc($n['_when']) : ''; ?></div>
                            <?php $cn = $countOf[$pid] ?? null; ?>
                            <?php if ($cn !== null): ?>
                                <div class="small text-muted" data-notice-counts="<?php echo $pid; ?>">Looked at, last 30 days (rough figures): opened on the board <?php echo (int) $cn['last30']['open']; ?> &middot; public page <?php echo (int) $cn['last30']['page']; ?> &middot; QR scans <?php echo (int) $cn['last30']['scan']; ?> &middot; event link <?php echo (int) $cn['last30']['link']; ?> &middot; calendar or PDF <?php echo (int) $cn['last30']['ics']; ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex flex-wrap gap-1 align-items-start">
                            <?php if ($pinnedGroup === true): ?>
                                <button type="submit" name="do" value="up" class="btn btn-outline-secondary btn-sm" aria-label="Move up"<?php echo $i === 0 ? ' disabled' : ''; ?>><i class="fa-solid fa-arrow-up"></i></button>
                                <button type="submit" name="do" value="down" class="btn btn-outline-secondary btn-sm" aria-label="Move down"<?php echo $i === $pinCount - 1 ? ' disabled' : ''; ?>><i class="fa-solid fa-arrow-down"></i></button>
                                <button type="submit" name="do" value="unpin" class="btn btn-outline-secondary btn-sm">Unpin</button>
                            <?php elseif ((int) $n['isPinned'] === 1): ?>
                                <?php // Pinned, but listed under another heading (ended or fallback): no order to change here. ?>
                                <button type="submit" name="do" value="unpin" class="btn btn-outline-secondary btn-sm">Unpin</button>
                            <?php else: ?>
                                <button type="submit" name="do" value="pin" class="btn btn-outline-secondary btn-sm">Pin</button>
                            <?php endif; ?>
                            <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc(Site::url('noticeboard/schedule') . '?notice=' . $pid); ?>">Schedule</a>
                            <a class="btn btn-outline-danger btn-sm" href="<?php echo $esc(Site::url('noticeboard/manage/remove') . '?board=' . $boardId . '&notice=' . $pid); ?>">Remove</a>
                        </div>
                    </div>
                    <div class="row g-2 mt-1 align-items-end">
                        <div class="col-6 col-md-2">
                            <label class="form-label small mb-0" for="from-<?php echo $pid; ?>">Show from</label>
                            <input class="form-control form-control-sm" type="date" name="showFrom" id="from-<?php echo $pid; ?>" value="<?php echo $esc((string) ($n['showFrom'] ?? '')); ?>">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small mb-0" for="until-<?php echo $pid; ?>">Show until</label>
                            <input class="form-control form-control-sm" type="date" name="showUntil" id="until-<?php echo $pid; ?>" value="<?php echo $esc((string) ($n['showUntil'] ?? '')); ?>">
                        </div>
                        <div class="col-12 col-md-6 d-flex flex-wrap gap-3">
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="shared" value="1" id="sh-<?php echo $pid; ?>"<?php echo (int) $n['sharedOut'] === 1 ? ' checked' : ''; ?>><label class="form-check-label small" for="sh-<?php echo $pid; ?>">Offer to the combined board</label></div>
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="fallback" value="1" id="fb-<?php echo $pid; ?>"<?php echo (int) $n['isFallback'] === 1 ? ' checked' : ''; ?>><label class="form-check-label small" for="fb-<?php echo $pid; ?>">Fallback poster</label></div>
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="draft" value="1" id="dr-<?php echo $pid; ?>"<?php echo (int) $n['isDraft'] === 1 ? ' checked' : ''; ?>><label class="form-check-label small" for="dr-<?php echo $pid; ?>">Draft (hidden from readers)</label></div>
                            <?php if ($mayPublish === true): ?>
                                <div class="form-check"><input class="form-check-input" type="checkbox" name="website" value="1" id="ws-<?php echo $pid; ?>"<?php echo (int) $n['showOnWebsite'] === 1 ? ' checked' : ''; ?>><label class="form-check-label small" for="ws-<?php echo $pid; ?>">On the public website</label></div>
                            <?php endif; ?>
                        </div>
                        <div class="col-12 col-md-2 text-md-end">
                            <button type="submit" name="do" value="save" class="btn btn-primary btn-sm">Save these</button>
                        </div>
                    </div>
                </form>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
    <p class="small text-muted mt-3" data-counts-note>The figures under each notice are <strong>rough</strong> daily totals: how many times it was opened, its public page viewed, its QR code scanned, its event link followed and its calendar file or PDF downloaded. They count looks, not people (nothing about who looked is kept), and are kept for 13 months.</p>
    <?php if ($removedRecently !== []): ?>
        <h2 class="h6 mt-4" id="recently-removed">Recently removed (the last <?php echo (int) NoticeboardManage::PUT_BACK_DAYS; ?> days)</h2>
        <p class="small text-muted">A notice put back returns as it was, but is <strong>not</strong> on the public website until you tick it there again. Its picture may no longer be available once <?php echo (int) NoticeboardManage::PUT_BACK_DAYS; ?> days have passed.</p>
        <div class="portal-data-list" data-recently-removed>
            <?php foreach ($removedRecently as $gone): ?>
                <form method="post" action="<?php echo $esc($act); ?>" class="portal-data-row d-flex flex-wrap justify-content-between align-items-center gap-2" data-removed-notice="<?php echo (int) $gone['posterID']; ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                    <input type="hidden" name="board" value="<?php echo $boardId; ?>">
                    <input type="hidden" name="notice" value="<?php echo (int) $gone['posterID']; ?>">
                    <div>
                        <span class="fw-semibold"><?php echo $esc($gone['title']); ?></span>
                        <?php if ((int) $gone['isDraft'] === 1): ?><span class="badge text-bg-secondary ms-1">Draft</span><?php endif; ?>
                        <div class="small text-muted"><?php echo $esc($gone['category']); ?> &middot; removed <?php echo $esc(substr((string) $gone['deletedAt'], 0, 16)); ?> (UTC)</div>
                    </div>
                    <button type="submit" name="do" value="restore" class="btn btn-outline-primary btn-sm">Put back</button>
                </form>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($rows === []): ?>
        <p class="text-muted mt-3">There are no notices on this noticeboard yet. <a href="<?php echo $esc(Site::url('noticeboard/manage/notice') . '?board=' . $boardId); ?>">Add the first one.</a></p>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
