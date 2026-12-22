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
use Portal\Core\OutsideServices;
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
        // 📍 B6: the tick is only a statement; NoticeboardSuggestions::approve() judges it under the lock.
        $out = NoticeboardSuggestions::approve($mysqli, $userId, $siteId, $boardId, $pid, $rev, ($_POST['locationOk'] ?? '') === '1');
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
            <?php
            // 📍 B6: for an uploaded VIDEO FILE, what the file itself says about where and when it was filmed (read now, not stored).
            $hid = $r['suggestState'] === 'waiting' ? NoticeboardSuggestions::hiddenDetailsOf($r) : ['isVideoFile' => false, 'hasLocation' => false, 'needsTick' => false, 'meta' => null, 'stored' => ''];
            $vm  = $hid['meta'];
            ?>
            <?php if ($hid['isVideoFile'] === true && is_array($vm) === true): ?>
                <div class="border rounded p-2 mb-2 small <?php echo $hid['needsTick'] === true ? 'border-warning bg-warning-subtle' : 'bg-body-tertiary'; ?>" data-hidden-details>
                    <p class="fw-semibold mb-1"><i class="fa-solid fa-circle-info me-1"></i>Hidden details in this video</p>
                    <p class="mb-1"><a href="<?php echo $esc(Site::url('noticeboard/media') . '?f=' . rawurlencode($hid['stored'])); ?>" target="_blank" rel="noopener">Watch the video (opens in a new tab)</a></p>
                    <?php if ($vm['readable'] !== true): ?>
                        <p class="mb-0" data-hidden-none>No hidden details found. <?php echo $esc($vm['reason']); ?> This means none were READ, not that none exist.</p>
                        <p class="mb-0 mt-1 text-danger fw-semibold" data-hidden-unread-warning>This video could not be fully read, so it may hold a filming location. Approving makes whatever it holds public.</p>
                    <?php else: ?>
                        <ul class="mb-1 ps-3">
                            <?php if ($hid['hasLocation'] === true): ?>
                                <li data-hidden-location><strong>Filmed at:</strong> latitude <?php echo $esc(number_format((float) $vm['latitude'], 5, '.', '')); ?>, longitude <?php echo $esc(number_format((float) $vm['longitude'], 5, '.', '')); ?>
                                    <?php
                                    // 🗺️ D-284: a plain link, shown only where the maps rule allows it for THIS manager. Nothing is
                                    //    loaded from the map company when the page is drawn; it hears from the browser only on a click.
                                    $placeUrl = OutsideServices::allowsVideoPlaceLink() === true
                                        ? OutsideServices::videoPlacePageUrl((float) $vm['latitude'], (float) $vm['longitude'])
                                        : null;
                                    ?>
                                    <?php if ($placeUrl !== null): ?>
                                        <a href="<?php echo $esc($placeUrl); ?>" target="_blank" rel="noopener noreferrer" data-hidden-location-map>View this place on a map</a>
                                        <span class="text-muted">(opens a map company's page in a new tab only if you click; nothing is sent to them until then)</span>
                                    <?php else: ?>
                                        <span class="text-muted">(these numbers can be looked up on any map; no map is drawn here, so nothing is sent to an outside company)</span>
                                    <?php endif; ?></li>
                            <?php endif; ?>
                            <?php if ($vm['createdAt'] !== null): ?><li><strong>Filmed on:</strong> <?php echo $esc($vm['createdAt']); ?></li><?php endif; ?>
                            <?php if ($vm['make'] !== null || $vm['model'] !== null): ?><li><strong>Device:</strong> <?php echo $esc(trim((string) $vm['make'] . ' ' . (string) $vm['model'])); ?></li><?php endif; ?>
                            <?php if ($vm['durationSeconds'] !== null): ?><li><strong>Length:</strong> <?php echo $esc(number_format((float) $vm['durationSeconds'], 1)); ?> seconds</li><?php endif; ?>
                        </ul>
                        <?php if ($hid['hasLocation'] === false): ?>
                            <p class="mb-0" data-hidden-none>No hidden location found. This means none was READ: only common MP4 and MOV details are understood, so it does not prove there is none.</p>
                        <?php else: ?>
                            <p class="mb-0 text-danger fw-semibold" data-hidden-warning>Approving makes this video, including where it was filmed, public on the board.</p>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($r['suggestState'] === 'returned'): ?>
                <p class="small">Your note: <?php echo $esc($r['suggestNote'] ?? ''); ?></p>
            <?php else: ?>
            <form method="post" action="<?php echo $esc(Site::url('noticeboard/manage/suggestions')); ?>" class="d-flex flex-wrap gap-2 align-items-start">
                <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                <input type="hidden" name="board" value="<?php echo $boardId; ?>">
                <input type="hidden" name="posterID" value="<?php echo (int) $r['posterID']; ?>">
                <input type="hidden" name="revision" value="<?php echo (int) $r['revision']; ?>">
                <?php if ($hid['needsTick'] === true): ?>
                    <div class="form-check w-100 small"><input class="form-check-input" type="checkbox" name="locationOk" value="1" id="loc<?php echo (int) $r['posterID']; ?>">
                        <label class="form-check-label" for="loc<?php echo (int) $r['posterID']; ?>"><?php echo $hid['hasLocation'] === true ? 'I understand the filming location will be public' : 'I understand what this video holds will be public'; ?></label></div>
                <?php endif; ?>
                <button class="btn btn-success btn-sm" name="action" value="approve" type="submit">Approve</button>
                <input class="form-control form-control-sm w-auto flex-grow-1" name="note" maxlength="500" placeholder="Why it is sent back (needed)" aria-label="Why it is sent back">
                <button class="btn btn-outline-secondary btn-sm" name="action" value="return" type="submit">Send back</button>
            </form>
            <?php endif; ?>
        </div></div>
    <?php endforeach; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
