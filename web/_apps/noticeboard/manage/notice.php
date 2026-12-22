<?php
// Path: _apps/noticeboard/manage/notice.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — add or change one notice ✏️ (#1257, P3)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/notice?board=<n>[&notice=<n>]. One page, both
 * ways: it draws the form and receives it. It is the PLAIN form for what the
 * board's own editor does (words, a date or weekday, a place, a link, a picture
 * or video address, colour and shape) so a notice can be looked after without
 * the board's script. Every field is judged by `NoticeboardPosters::judge()`
 * with the BOARD's categories; every write is `NoticeboardManage::saveNotice()`,
 * which asks again under the board's lock whether this person may still do it.
 *
 * WHAT IT LEAVES ALONE. A repeat or a run of days is set on the schedule page,
 * and the form says so; a notice that has one keeps it unless the person chooses
 * a one-off date or a weekly day here. A Canva design is kept as it is (type a
 * picture or video address to replace it). Uploading a picture file is the
 * board's own editor's job. The notice's version is carried in the form and
 * must still be the stored one, so two people cannot overwrite each other
 * without being told.
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardEvents;
use Portal\Core\NoticeboardManage;
use Portal\Core\NoticeboardMedia;
use Portal\Core\NoticeboardPosters;
use Portal\Core\NoticeboardSchedule;
use Portal\Core\NoticeboardVideo;
use Portal\Core\Site;

$ctx    = NoticeboardManage::start($mysqli);
$siteId = $ctx['siteId'];
$userId = $ctx['userId'];
$source = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$board  = NoticeboardManage::boardFrom($mysqli, $siteId, $source, $_SERVER['REQUEST_METHOD'] === 'POST'); // a post must name its board: never fall back to the default one by accident
if ($board === null || NoticeboardBoards::mayEditNotices($mysqli, $userId, $siteId, $board) === false) {
    NoticeboardManage::notFound();
}
$boardId  = (int) $board['boardID'];
$zone     = Site::timezone($siteId);
$esc      = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$back     = NoticeboardManage::boardUrl($board);
$self     = Site::url('noticeboard/manage/notice');
$posterId = NoticeboardManage::number($source['notice'] ?? null);

// 📖 The notice being changed, in the shape the board reads (null for a new one).
$stored = null;
if ($posterId > 0) {
    $bw   = NoticeboardBoards::boardWhere('', $board);
    $stmt = $mysqli->prepare(
        'SELECT ' . NoticeboardPosters::COLUMNS . ', ' . NoticeboardPosters::SCHEDULE_COLUMNS . ' FROM `tblNoticeboardPosters` '
        . 'WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0' . $bw['sql']
    );
    $stmt->bind_param('ii' . $bw['types'], $posterId, $siteId, ...$bw['params']);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    // 🔒 #1257 PE: a notice built from an event this board's audience may not see is not opened here.
    if ($row !== null && NoticeboardEvents::forBoardAudience($mysqli, $siteId, [$row])['rows'] === []) {
        $row = null;
    }
    if ($row === null) {
        NoticeboardManage::notFound('Notice');
    }
    $stored = ['row' => $row, 'p' => NoticeboardPosters::shape($row, $zone)];
}
$isRich    = $stored !== null && in_array((string) $stored['row']['scheduleType'], ['rule', 'range'], true);
$cats      = NoticeboardBoards::categoryNames($mysqli, $boardId, $siteId);
$catList   = $cats === [] ? NoticeboardPosters::CATEGORIES : $cats;
$mediaWas  = $stored === null ? '' : ((string) ($stored['p']['videoUrl'] ?? '') !== '' ? (string) $stored['p']['videoUrl'] : (string) $stored['p']['image']);

// ✍️ What the form shows: the stored notice, else blanks; a failed post shows what was typed.
$p = $stored['p'] ?? ['title' => '', 'kicker' => '', 'category' => in_array('Community', $catList, true) ? 'Community' : $catList[0], 'schedule' => 'once',
    'date' => '', 'weekday' => 6, 'time' => '', 'location' => '', 'link' => '', 'colorIndex' => 0, 'aspect' => '4/5', 'serif' => false, 'overlay' => false];
$in = [
    'title' => (string) $p['title'], 'kicker' => (string) $p['kicker'], 'category' => (string) $p['category'],
    'schedule' => $isRich === true ? 'keep' : (string) $p['schedule'], 'date' => (string) $p['date'], 'weekday' => (string) ($p['weekday'] ?? 6),
    'time' => (string) $p['time'], 'location' => (string) $p['location'], 'link' => (string) $p['link'], 'media' => $mediaWas,
    'colorIndex' => (string) $p['colorIndex'], 'aspect' => (string) $p['aspect'], 'serif' => $p['serif'] === true ? '1' : '', 'overlay' => $p['overlay'] === true ? '1' : '',
    'draft' => $stored !== null && (int) $stored['row']['isDraft'] === 1 ? '1' : '',
];
$problem = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $problem = 'The form had expired. Nothing was saved. Please try again.';
    } else {
        foreach (array_keys($in) as $k) {
            $in[$k] = array_key_exists($k, $_POST) === true && is_string($_POST[$k]) === true ? $_POST[$k] : ($k === 'serif' || $k === 'overlay' || $k === 'draft' ? '' : $in[$k]);
        }
        $revision = NoticeboardManage::number($_POST['revision'] ?? null);

        // What the board's judge is given: the stored notice as the board reads it, with the typed fields laid over it.
        $send = $stored['p'] ?? [];
        $send = array_merge($send, [
            'title' => $in['title'], 'kicker' => $in['kicker'], 'category' => $in['category'], 'location' => $in['location'], 'link' => $in['link'],
            'colorIndex' => $in['colorIndex'], 'aspect' => $in['aspect'], 'serif' => $in['serif'] === '1', 'overlay' => $in['overlay'] === '1',
            'date' => $in['date'], 'weekday' => $in['weekday'], 'time' => $in['time'],
        ]);
        if ($isRich === true && $in['schedule'] === 'keep') {
            $send['schedule'] = (string) $stored['row']['scheduleType'];
        } else {
            $send['schedule'] = $in['schedule'] === 'weekly' ? 'weekly' : 'once';
        }
        // Picture or video: unchanged keeps what the notice has (Canva design, its picture, its player); changed replaces all of it.
        if (trim($in['media']) !== trim($mediaWas) || $stored === null) {
            $send['image'] = trim($in['media']);
            $send['canva'] = '';
            $send['thumb'] = '';
            $send['mediaType'] = 'image';
        }
        $judged = NoticeboardPosters::judge($send, $cats === [] ? null : $cats);
        if (isset($judged['error']) === true) {
            $problem = $judged['error'];
        } else {
            $v = $judged['values'];
            $note = '';
            // 🎬 A Vimeo link's picture is looked up HERE, once, never inside the lock (as the board's own save does).
            if ($judged['needsVimeoPicture'] === true) {
                $reuse = '';
                if ($posterId > 0) {
                    $had = $mysqli->prepare('SELECT `mediaUrl`, `thumbUrl` FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ?');
                    $had->bind_param('ii', $posterId, $siteId);
                    $had->execute();
                    $old = $had->get_result()->fetch_assoc();
                    $had->close();
                    if ($old !== null && (string) $old['mediaUrl'] === $v['image'] && NoticeboardVideo::isOwnThumbnail((string) $old['thumbUrl']) === true) {
                        $reuse = (string) $old['thumbUrl'];
                    }
                }
                if ($reuse !== '') {
                    $v['thumb'] = $reuse;
                } else {
                    $video = NoticeboardVideo::parse($v['image']);
                    $found = $video === null ? null : NoticeboardVideo::fetchVimeoThumbnail($video);
                    if ($found !== null) {
                        $v['thumb'] = $found;
                    } else {
                        $note = ' Vimeo did not give a picture for that video, so the card has no picture. Check the video is public.';
                    }
                }
            }
            $result = NoticeboardManage::saveNotice($mysqli, $userId, $siteId, $boardId, $posterId, $revision, $v, $in['draft'] === '1');
            if ($result['ok'] === true) {
                NoticeboardManage::flash($result['message'] . $note, 'success');
                header('Location: ' . $back);
                exit();
            }
            $problem = $result['message'];
        }
    }
}

// 🔗 D-285: the share-link card is drawn only for a saved notice with a picture or video uploaded to this portal, and
//    only once the database upgrade that adds the column has run. The link shown is the stored one; the switch is `act.php`'s.
$shareOffered = $stored !== null
    && in_array((string) $stored['row']['mediaType'], ['image', 'video'], true) === true
    && NoticeboardMedia::extractStoredName((string) $stored['row']['mediaUrl']) !== null
    && NoticeboardMedia::hasShareColumn($mysqli) === true;
$shareLink = '';
if ($shareOffered === true) {
    $shareToken = NoticeboardMedia::shareTokenOf($mysqli, $siteId, $posterId);
    $shareFile  = NoticeboardMedia::extractStoredName((string) $stored['row']['mediaUrl']);
    if ($shareToken !== null && $shareFile !== null) {
        $shareLink = NoticeboardMedia::shareAddress($siteId, $shareFile, $shareToken);
    }
}
$shareAct = Site::url('noticeboard/manage/act');
$weekdays = ['0' => 'Sunday', '1' => 'Monday', '2' => 'Tuesday', '3' => 'Wednesday', '4' => 'Thursday', '5' => 'Friday', '6' => 'Saturday'];
$pageTitle   = $posterId > 0 ? 'Change a notice' : 'Add a notice';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), (string) $board['name'] => $back, $pageTitle => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 46rem;">
    <h1 class="h3 mb-1"><i class="fa-solid fa-pen me-2"></i><?php echo $esc($pageTitle); ?></h1>
    <p class="text-muted small">On <strong><?php echo $esc($board['name']); ?></strong>. To upload a picture file, use the noticeboard's own editor.</p>
    <?php echo NoticeboardManage::takeFlash(); ?>
    <?php if ($problem !== ''): ?><div class="alert alert-danger" role="alert"><?php echo $esc($problem); ?></div><?php endif; ?>

    <form method="post" action="<?php echo $esc($self); ?>" class="vstack gap-3" data-notice-form>
        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
        <input type="hidden" name="board" value="<?php echo $boardId; ?>">
        <input type="hidden" name="notice" value="<?php echo $posterId; ?>">
        <input type="hidden" name="revision" value="<?php echo $stored === null ? 0 : (int) $stored['row']['revision']; ?>">

        <div>
            <label class="form-label" for="f-title">Title</label>
            <input class="form-control" type="text" name="title" id="f-title" maxlength="255" required value="<?php echo $esc($in['title']); ?>">
        </div>
        <div>
            <label class="form-label" for="f-kicker">Sub-label (optional)</label>
            <input class="form-control" type="text" name="kicker" id="f-kicker" maxlength="120" value="<?php echo $esc($in['kicker']); ?>">
        </div>
        <div>
            <label class="form-label" for="f-cat">Category</label>
            <select class="form-select" name="category" id="f-cat">
                <?php $seen = false; foreach ($catList as $c): $seen = $seen || $c === $in['category']; ?>
                    <option value="<?php echo $esc($c); ?>"<?php echo $c === $in['category'] ? ' selected' : ''; ?>><?php echo $esc($c); ?></option>
                <?php endforeach; ?>
                <?php if ($seen === false && $in['category'] !== ''): ?>
                    <option value="<?php echo $esc($in['category']); ?>" selected><?php echo $esc($in['category']); ?> (not offered any more)</option>
                <?php endif; ?>
            </select>
        </div>

        <fieldset>
            <legend class="h6">When</legend>
            <?php if ($isRich === true): ?>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="schedule" id="s-keep" value="keep"<?php echo $in['schedule'] === 'keep' ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="s-keep">Keep its repeat or run of days: <strong><?php echo $esc(NoticeboardSchedule::whenLabel($stored['row'], $zone, ', ')); ?></strong></label>
                </div>
            <?php endif; ?>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="schedule" id="s-once" value="once"<?php echo $in['schedule'] === 'once' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="s-once">One date</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="schedule" id="s-weekly" value="weekly"<?php echo $in['schedule'] === 'weekly' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="s-weekly">Every week on one day</label>
            </div>
            <div class="row g-2 mt-1">
                <div class="col-12 col-md-4"><label class="form-label" for="f-date">The day (one date)</label>
                    <input class="form-control" type="date" name="date" id="f-date" value="<?php echo $esc($in['date']); ?>"></div>
                <div class="col-6 col-md-4"><label class="form-label" for="f-wd">The weekday (every week)</label>
                    <select class="form-select" name="weekday" id="f-wd">
                        <?php foreach ($weekdays as $k => $name): ?><option value="<?php echo $k; ?>"<?php echo $in['weekday'] === (string) $k ? ' selected' : ''; ?>><?php echo $esc($name); ?></option><?php endforeach; ?>
                    </select></div>
                <div class="col-6 col-md-4"><label class="form-label" for="f-time">Starts (optional)</label>
                    <input class="form-control" type="time" name="time" id="f-time" value="<?php echo $esc($in['time']); ?>"></div>
            </div>
            <p class="small text-muted mt-1 mb-0">For a repeat every two weeks, every month, or a run of days, save the notice and then use <strong>Schedule</strong> on the list. Times are on your organisation's own clock (<?php echo $esc($zone); ?>).</p>
        </fieldset>

        <div class="row g-2">
            <div class="col-12 col-md-6"><label class="form-label" for="f-loc">Place (optional)</label>
                <input class="form-control" type="text" name="location" id="f-loc" maxlength="255" value="<?php echo $esc($in['location']); ?>"></div>
            <div class="col-12 col-md-6"><label class="form-label" for="f-link">Link (optional)</label>
                <input class="form-control" type="text" name="link" id="f-link" maxlength="1024" value="<?php echo $esc($in['link']); ?>"></div>
        </div>
        <div>
            <label class="form-label" for="f-media">Picture, video or YouTube / Vimeo link (optional)</label>
            <input class="form-control" type="text" name="media" id="f-media" maxlength="1024" value="<?php echo $esc($in['media']); ?>">
            <?php if ($stored !== null && (string) $stored['p']['canva'] !== '' && (string) ($stored['p']['videoUrl'] ?? '') === ''): ?>
                <div class="form-text">This notice shows a Canva design. It is kept as it is; typing an address here replaces it.</div>
            <?php endif; ?>
        </div>
        <div class="row g-2">
            <div class="col-6 col-md-3"><label class="form-label" for="f-colour">Colour</label>
                <select class="form-select" name="colorIndex" id="f-colour">
                    <?php for ($i = 0; $i < 8; $i++): ?><option value="<?php echo $i; ?>"<?php echo $in['colorIndex'] === (string) $i ? ' selected' : ''; ?>>Colour <?php echo $i + 1; ?></option><?php endfor; ?>
                </select></div>
            <div class="col-6 col-md-3"><label class="form-label" for="f-aspect">Shape</label>
                <select class="form-select" name="aspect" id="f-aspect">
                    <?php $shapes = NoticeboardPosters::ASPECTS; if (in_array($in['aspect'], $shapes, true) === false) { $shapes[] = $in['aspect']; } ?>
                    <?php foreach ($shapes as $a): ?><option value="<?php echo $esc($a); ?>"<?php echo $in['aspect'] === $a ? ' selected' : ''; ?>><?php echo $esc($a); ?></option><?php endforeach; ?>
                </select></div>
            <div class="col-12 col-md-6 d-flex flex-wrap gap-3 align-items-end">
                <div class="form-check"><input class="form-check-input" type="checkbox" name="serif" value="1" id="f-serif"<?php echo $in['serif'] === '1' ? ' checked' : ''; ?>><label class="form-check-label" for="f-serif">Serif lettering</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" name="overlay" value="1" id="f-overlay"<?php echo $in['overlay'] === '1' ? ' checked' : ''; ?>><label class="form-check-label" for="f-overlay">Words over the picture</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" name="draft" value="1" id="f-draft"<?php echo $in['draft'] === '1' ? ' checked' : ''; ?>><label class="form-check-label" for="f-draft">Draft (hidden from readers)</label></div>
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary">Save the notice</button>
            <a class="btn btn-link" href="<?php echo $esc($back); ?>">Back to the list</a>
        </div>
    </form>

    <?php if ($shareOffered === true): ?>
    <section class="card mt-4" id="share-media">
        <div class="card-body">
            <h2 class="h5">Share this notice's picture or video</h2>
            <p class="small text-muted mb-2">Anyone who holds the link can see this notice's picture or video, even if they are not in the board's audience, and even without signing in. Switching the link off, or removing the notice, stops it working at once. Switching it on again makes a new link and the old one stays dead.</p>
            <?php if ($shareLink !== ''): ?>
                <div class="input-group mb-2">
                    <input class="form-control" type="text" readonly value="<?php echo $esc($shareLink); ?>" id="share-link" aria-label="Share link">
                    <button type="button" class="btn btn-outline-secondary" data-copy-share>Copy</button>
                </div>
                <form method="post" action="<?php echo $esc($shareAct); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                    <input type="hidden" name="board" value="<?php echo $boardId; ?>">
                    <input type="hidden" name="notice" value="<?php echo $posterId; ?>">
                    <input type="hidden" name="do" value="mediashareoff">
                    <button type="submit" class="btn btn-outline-danger btn-sm">Switch the link off</button>
                </form>
            <?php else: ?>
                <p class="small mb-2">The share link is off.</p>
                <form method="post" action="<?php echo $esc($shareAct); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                    <input type="hidden" name="board" value="<?php echo $boardId; ?>">
                    <input type="hidden" name="notice" value="<?php echo $posterId; ?>">
                    <input type="hidden" name="do" value="mediashareon">
                    <button type="submit" class="btn btn-outline-primary btn-sm">Switch the link on</button>
                </form>
            <?php endif; ?>
        </div>
    </section>
    <?php if ($shareLink !== ''): ?>
    <script nonce="<?php echo $esc(\Portal\Core\App::cspNonce()); ?>">
    (function () {
        var b = document.querySelector('[data-copy-share]');
        var f = document.getElementById('share-link');
        if (!b || !f) { return; }
        b.addEventListener('click', function () {
            f.select();
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(f.value).then(function () { b.textContent = 'Copied'; }, function () { document.execCommand('copy'); });
            } else { document.execCommand('copy'); b.textContent = 'Copied'; }
        });
    })();
    </script>
    <?php endif; ?>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
