<?php
// Path: _apps/noticeboard/suggest.php
/**
 * -----------------------------------------------------------------------------
 * Suggest a notice — a member's plain form (#1257, batch B4; D-274, D-275, D-277)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/suggest?board=N. A member proposes a notice; the board's
 * managers approve it or send it back with a note. Who may do this is decided
 * ONLY by `NoticeboardSuggestions::whyNotPropose()`, here and again under the
 * board's lock when the form is saved. A plain form on purpose: there is no
 * draft saving (D-277). A picture or video sent with it stays private until a
 * manager approves the notice.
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
if (NoticeboardSuggestions::ready($mysqli) === false) {
    NoticeboardManage::notFound();
}
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$board  = NoticeboardManage::boardFrom($mysqli, $siteId, $isPost === true ? $_POST : $_GET, $isPost);
if ($board === null) {
    NoticeboardManage::notFound();
}
$boardId = (int) $board['boardID'];
$here    = Site::url('noticeboard/suggest') . NoticeboardManage::boardQuery($board);
$why     = NoticeboardSuggestions::whyNotPropose($mysqli, $userId, $siteId, $board);
if ($why === 'That noticeboard is not here.') {
    NoticeboardManage::notFound();
}
$esc  = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$cats = NoticeboardBoards::categoryNames($mysqli, $boardId, $siteId);

// 🔁 A returned suggestion is changed and sent again by naming it: ?notice=N.
$editId = NoticeboardManage::number($_GET['notice'] ?? null);
$edit   = null;
foreach (NoticeboardSuggestions::mineOn($mysqli, $userId, $siteId, $board) as $mine) {
    if ((int) $mine['posterID'] === $editId && $mine['suggestState'] === 'returned') {
        $edit = $mine;
    }
}

if ($isPost === true) {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('Your session expired. Please try again.', 'danger');
        header('Location: ' . $here);
        exit;
    }
    $act = is_string($_POST['action'] ?? null) ? (string) $_POST['action'] : '';
    $pid = NoticeboardManage::number($_POST['posterID'] ?? null);
    $rev = NoticeboardManage::number($_POST['revision'] ?? null);
    if ($act === 'withdraw') {
        $out = NoticeboardSuggestions::withdraw($mysqli, $userId, $siteId, $boardId, $pid);
        NoticeboardManage::flash($out['ok'] === true ? 'Your suggestion has been withdrawn.' : $out['message'], $out['ok'] === true ? 'success' : 'danger');
        header('Location: ' . $here);
        exit;
    }
    $judged = NoticeboardSuggestions::judgeForm($_POST, $cats === [] ? null : $cats);
    if (isset($judged['error']) === true) {
        NoticeboardManage::flash($judged['error'], 'danger');
        header('Location: ' . $here . ($pid > 0 ? (str_contains($here, '?') ? '&' : '?') . 'notice=' . $pid : ''));
        exit;
    }
    // 🚦 The rule and the limit come BEFORE any file is stored (#1257 B4 fix 9): a refusal leaves no file behind.
    $notNow = NoticeboardSuggestions::whyNotSendNow($mysqli, $userId, $siteId, $board);
    if ($notNow !== '') {
        NoticeboardManage::flash($notNow, 'danger');
        header('Location: ' . $here);
        exit;
    }
    $upload  = $_FILES['media'] ?? null;
    $hasFile = is_array($upload) === true && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($hasFile === true && $judged['hasVideoLink'] === true) {
        NoticeboardManage::flash('Send a picture or a video link, not both.', 'danger');
        header('Location: ' . $here);
        exit;
    }
    $stored = null;
    if ($hasFile === true) {
        $stored = NoticeboardSuggestions::acceptFile($mysqli, $userId, $siteId, $upload);
        if ($stored['ok'] !== true) {
            NoticeboardManage::flash($stored['error'], 'danger');
            header('Location: ' . $here);
            exit;
        }
    }
    $drop = ($_POST['mediaChoice'] ?? '') === 'remove';
    $out  = NoticeboardSuggestions::submit($mysqli, $userId, $siteId, $boardId, $pid, $rev, $judged['values'], $judged['details'], $judged['altText'], $stored, $drop);
    if ($out['ok'] !== true) {
        if ($stored !== null) {
            NoticeboardSuggestions::discardUpload($mysqli, $siteId, $stored['storedName']);
        }
        NoticeboardManage::flash($out['message'], 'danger');
        header('Location: ' . $here);
        exit;
    }
    if (($out['replaced'] ?? '') !== '') {
        NoticeboardSuggestions::discardUpload($mysqli, $siteId, (string) $out['replaced']);
    }
    NoticeboardSuggestions::notifyManagers($mysqli, $siteId, $boardId, (int) ($out['data'] ?? 0));
    NoticeboardManage::flash('Thank you. A manager will look at your suggestion.', 'success');
    header('Location: ' . $here);
    exit;
}

$mineAll = NoticeboardSuggestions::mineOn($mysqli, $userId, $siteId, $board);
$val     = static fn (string $k): string => $edit !== null ? (string) ($edit[$k] ?? '') : '';
$days    = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
$pageTitle   = 'Suggest a notice';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Suggest a notice' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 46rem;">
    <h1 class="h3 mb-3"><i class="fa-solid fa-lightbulb me-2"></i>Suggest a notice for <?php echo $esc($board['name'] ?? 'the noticeboard'); ?></h1>
    <?php echo NoticeboardManage::takeFlash(); ?>
    <?php if ($mineAll !== []): ?>
        <div class="card mb-4"><div class="card-header">Your suggestions</div><ul class="list-group list-group-flush">
        <?php foreach ($mineAll as $m): ?>
            <li class="list-group-item">
                <strong><?php echo $esc($m['title']); ?></strong>
                <span class="badge text-bg-<?php echo $m['suggestState'] === 'waiting' ? 'secondary' : 'warning'; ?> ms-2"><?php echo $m['suggestState'] === 'waiting' ? 'Waiting for a manager' : 'Sent back to you'; ?></span>
                <?php if ($m['suggestState'] === 'returned'): ?>
                    <p class="small mb-1"><?php echo $esc($m['suggestNote'] ?? ''); ?></p>
                    <a class="btn btn-sm btn-outline-primary" href="<?php echo $esc($here . (str_contains($here, '?') ? '&' : '?') . 'notice=' . (int) $m['posterID']); ?>">Change it and send again</a>
                <?php endif; ?>
                <form method="post" action="<?php echo $esc(Site::url('noticeboard/suggest')); ?>" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                    <input type="hidden" name="board" value="<?php echo $boardId; ?>">
                    <input type="hidden" name="action" value="withdraw">
                    <input type="hidden" name="posterID" value="<?php echo (int) $m['posterID']; ?>">
                    <button class="btn btn-sm btn-outline-danger" type="submit">Withdraw</button>
                </form>
            </li>
        <?php endforeach; ?>
        </ul></div>
    <?php endif; ?>
    <?php if ($why !== ''): ?>
        <div class="alert alert-info"><?php echo $esc($why); ?></div>
    <?php else: ?>
    <form method="post" enctype="multipart/form-data" action="<?php echo $esc(Site::url('noticeboard/suggest')); ?>">
        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
        <input type="hidden" name="board" value="<?php echo $boardId; ?>">
        <input type="hidden" name="posterID" value="<?php echo $edit !== null ? (int) $edit['posterID'] : 0; ?>">
        <input type="hidden" name="revision" value="<?php echo $edit !== null ? (int) $edit['revision'] : 0; ?>">
        <p class="text-muted small">A manager reads every suggestion before anybody else sees it. Your details stay private until it is approved.</p>
        <div class="mb-3"><label class="form-label" for="sg-title">Title</label><input class="form-control" id="sg-title" name="title" maxlength="120" required value="<?php echo $esc($val('title')); ?>"></div>
        <div class="mb-3"><label class="form-label" for="sg-kicker">Short line above the title (optional)</label><input class="form-control" id="sg-kicker" name="kicker" value="<?php echo $esc($val('kicker')); ?>"></div>
        <?php if ($cats !== []): ?>
        <div class="mb-3"><label class="form-label" for="sg-cat">Category</label><select class="form-select" id="sg-cat" name="category">
            <?php foreach ($cats as $c): ?><option<?php echo $val('category') === $c ? ' selected' : ''; ?>><?php echo $esc($c); ?></option><?php endforeach; ?>
        </select></div>
        <?php endif; ?>
        <div class="row g-3 mb-3">
            <div class="col-sm-4"><label class="form-label" for="sg-sched">It happens</label><select class="form-select" id="sg-sched" name="schedule">
                <option value="once"<?php echo $val('scheduleType') !== 'weekly' ? ' selected' : ''; ?>>Once, on a date</option>
                <option value="weekly"<?php echo $val('scheduleType') === 'weekly' ? ' selected' : ''; ?>>Every week</option></select></div>
            <div class="col-sm-4"><label class="form-label" for="sg-date">Date (if once)</label><input class="form-control" type="date" id="sg-date" name="date" value="<?php echo $esc($val('eventDate')); ?>"></div>
            <div class="col-sm-4"><label class="form-label" for="sg-day">Day (if weekly)</label><select class="form-select" id="sg-day" name="weekday"><option value="">—</option>
                <?php foreach ($days as $i => $d): ?><option value="<?php echo $i; ?>"<?php echo $val('weekday') !== '' && (int) $val('weekday') === $i ? ' selected' : ''; ?>><?php echo $esc($d); ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="row g-3 mb-3">
            <div class="col-sm-4"><label class="form-label" for="sg-time">Time</label><input class="form-control" type="time" id="sg-time" name="time" value="<?php echo $esc(substr($val('eventTime'), 0, 5)); ?>"></div>
            <div class="col-sm-8"><label class="form-label" for="sg-loc">Where</label><input class="form-control" id="sg-loc" name="location" value="<?php echo $esc($val('location')); ?>"></div>
        </div>
        <div class="mb-3"><label class="form-label" for="sg-link">A web link (optional)</label><input class="form-control" type="url" id="sg-link" name="link" value="<?php echo $esc($val('link')); ?>"></div>
        <div class="mb-3"><label class="form-label" for="sg-det">Details</label><textarea class="form-control" id="sg-det" name="details" rows="4" maxlength="2000"><?php echo $esc($val('details')); ?></textarea></div>
        <div class="mb-3"><label class="form-label" for="sg-file">A picture or video (optional)</label><input class="form-control" type="file" id="sg-file" name="media" accept="image/*,video/mp4,video/webm">
            <div class="form-text">Only you and the managers see it until the notice is approved. Hidden details such as where a photo was taken are removed from the picture shown on the board.</div></div>
        <div class="mb-3"><label class="form-label" for="sg-alt">Describe the picture for people who cannot see it</label><input class="form-control" id="sg-alt" name="altText" maxlength="255" value="<?php echo $esc($val('altText')); ?>"></div>
        <div class="mb-3"><label class="form-label" for="sg-vid">Or a YouTube or Vimeo video link</label><input class="form-control" id="sg-vid" name="video" value="<?php echo $esc($val('mediaType') === 'video' ? $val('mediaUrl') : ''); ?>"></div>
        <?php if ($edit !== null): ?>
        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="sg-rm" name="mediaChoice" value="remove"><label class="form-check-label" for="sg-rm">Take off the picture I sent before</label></div>
        <?php endif; ?>
        <button class="btn btn-primary" type="submit"><?php echo $edit !== null ? 'Send it again' : 'Send my suggestion'; ?></button>
    </form>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
