<?php
// Path: _apps/noticeboard/manage/share.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — put a board on a website or a screen 📺 (#1257, P5)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/share?board=<n>. Three cards for ONE board:
 *   1. THE WEBSITE: the line to paste (the script, with the board's number) and
 *      a frame address for a website that forbids scripts, both built by
 *      `PublicDoor::addressFor()` and nothing else, with a Copy button and how
 *      many notices are on the public website today. It says plainly when the
 *      public website is switched off or this board is not on it.
 *   2. THE FOYER SCREEN: this board's own secret link (made and replaced by an
 *      administrator; anybody who manages the board may read it).
 *   3. A SINGLE NOTICE: where a notice's own share link and QR picture are.
 *
 * WHO: whoever may manage this board (`NoticeboardBoards::mayManage()`); anybody
 * else, and a board number that is not this organisation's, gets the same plain
 * "not found". Making or replacing the foyer link needs an administrator
 * (`mayManageBoards()`), asked again under the board's lock by `inBoard()`.
 *
 * Every address is written escaped; nothing here is built from the request's own
 * address. Its one script (the Copy button) carries the page's nonce.
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardFoyer;
use Portal\Core\NoticeboardManage;
use Portal\Core\PortalAddress;
use Portal\Core\PublicDoor;
use Portal\Core\PublicWebsiteSetup;
use Portal\Core\Qr;
use Portal\Core\Site;

$ctx    = NoticeboardManage::start($mysqli);
$siteId = $ctx['siteId'];
$userId = $ctx['userId'];
$source = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$boardId = NoticeboardManage::number($source['board'] ?? null);
$board   = $boardId > 0 ? NoticeboardManage::readBoard($mysqli, $siteId, $boardId, false) : null;
if ($board === null || NoticeboardBoards::mayManage($mysqli, $userId, $siteId, $board) === false) {
    NoticeboardManage::notFound();
}
$mayBoards = NoticeboardBoards::mayManageBoards($mysqli, $userId, $siteId);
$esc       = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$self      = Site::url('noticeboard/manage/share') . '?board=' . $boardId;

// 📺 Make or replace this board's foyer link. Replacing switches off every screen using the old one, so it
//    needs the "yes" box; both are asked again under the board's lock by inBoard().
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('The form had expired. Nothing was changed. Please try again.', 'danger');
    } elseif (($_POST['action'] ?? '') !== 'foyer-link') {
        NoticeboardManage::flash('That button is not one this page knows.', 'danger');
    } else {
        $had = NoticeboardFoyer::tokenFor($mysqli, $siteId, $boardId) !== null;
        if ($had === true && ($_POST['confirmed'] ?? '') !== '1') {
            NoticeboardManage::flash('Tick the box to confirm: every screen using the old link will stop until it is given the new one. Nothing was changed.', 'warning');
        } else {
            $result = NoticeboardManage::inBoard($mysqli, $userId, $siteId, $boardId, 'boards', static function (array $b) use ($mysqli, $siteId, $boardId, $had): array {
                if ((string) $b['audience'] !== 'members' || (int) $b['onPublicDoor'] !== 1) {
                    return ['ok' => false, 'message' => 'A foyer screen link is only for a board that is open to every member and may be shown on the public website. Change that in the board\'s settings first.'];
                }
                NoticeboardFoyer::replaceToken($mysqli, $siteId, $boardId);
                return ['ok' => true, 'message' => $had === true
                    ? 'A new link was made. The old one no longer works: open the new one on the foyer screen.'
                    : 'The foyer screen link was made.'];
            });
            if ($result['ok'] === true) {
                // Numbers only: the link itself is a secret and is never written to the log.
                Logger::activity($had === true ? 'NoticeboardFoyerLinkReplaced' : 'NoticeboardFoyerLinkMade', 'Noticeboard #' . $boardId . ' foyer screen link ' . ($had === true ? 'replaced.' : 'made.'), $userId);
            }
            NoticeboardManage::flash($result['message'], $result['ok'] === true ? 'success' : 'danger');
        }
    }
    header('Location: ' . $self);
    exit();
}

// =============================================================================
// 📖 What to draw
// =============================================================================
$doorState  = PublicWebsiteSetup::doorStateFor($mysqli, $siteId)['state'];
$boardOnDoor = (int) $board['onPublicDoor'] === 1 && (string) $board['audience'] === 'members';
$scriptUrl  = PublicDoor::addressFor($mysqli, $siteId, PublicDoor::SURFACE_SCRIPT);
$pageUrl    = PublicDoor::addressFor($mysqli, $siteId, PublicDoor::SURFACE_PAGE);
$scriptLine = $scriptUrl === '' ? '' : '<script src="' . $scriptUrl . '" data-show="posters" data-board="' . $boardId . '" defer></script>';
$frameLine  = $pageUrl === '' ? '' : '<iframe src="' . $pageUrl . '?show=posters&amp;board=' . $boardId . '" title="' . (string) $board['name'] . '" style="border:0;width:100%;min-height:600px;"></iframe>';
// A name typed by a manager goes into the pasted line, so it is made safe for an attribute here.
if ($frameLine !== '') {
    $frameLine = '<iframe src="' . $pageUrl . '?show=posters&amp;board=' . $boardId . '" title="' . htmlspecialchars((string) $board['name'], ENT_QUOTES, 'UTF-8') . '" style="border:0;width:100%;min-height:600px;"></iframe>';
}
$onToday = null;
if ($boardOnDoor === true && $doorState === 'on') {
    // The door's own reader, asked for THIS board: the number the public sees today.
    $onToday = count(PublicDoor::posters($mysqli, $siteId, 1000, null, $board)['posters']);
}
$whyNoAddress = $scriptUrl === '' ? PublicDoor::whyNoAddress($mysqli, $siteId) : '';

$token     = ($boardOnDoor === true) ? NoticeboardFoyer::tokenFor($mysqli, $siteId, $boardId) : null;
$foyerLink = $token === null ? '' : PortalAddress::forPage('noticeboard/foyer?token=' . $token, $siteId);

// A few of the board's notices, each with the address it is shared at (a public page when it is on the public
// website today, else the members' page, on the notice's OWN board).
$defaultId = NoticeboardBoards::defaultBoardId($mysqli, $siteId);
$today     = (new \DateTimeImmutable('now', new \DateTimeZone(Site::timezone($siteId))))->format('Y-m-d');
$isCombined = (string) $board['kind'] === 'aggregate';
if ($isCombined === true) {
    $rule  = NoticeboardBoards::aggregateWhere('', $board, $siteId, $today);
    $where = 'WHERE 1 = 1' . $rule['sql'];
    $types = $rule['types'];
    $args  = $rule['params'];
} else {
    $rule  = NoticeboardBoards::boardWhere('', $board);
    $read  = NoticeboardBoards::readerWhere('', $today);
    $where = 'WHERE `siteID` = ? AND `isDeleted` = 0' . $rule['sql'] . $read['sql'];
    $types = 'i' . $rule['types'] . $read['types'];
    $args  = array_merge([$siteId], $rule['params'], $read['params']);
}
$stmt = $mysqli->prepare('SELECT `posterID`, `title`, `boardID` FROM `tblNoticeboardPosters` ' . $where . ' ORDER BY `posterID` DESC LIMIT 10');
$stmt->bind_param($types, ...$args);
$stmt->execute();
$notices = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$publicIds = \Portal\Core\NoticeboardSchedule::publicTodayIds($mysqli, $siteId);
$noticeLink = static function (array $n) use ($mysqli, $siteId, $defaultId, $publicIds): array {
    $pid = (int) $n['posterID'];
    if (isset($publicIds[$pid]) === true) {
        $own = PublicDoor::addressFor($mysqli, $siteId, PublicDoor::NOTICE_PREFIX . $pid);
        if ($own !== '') {
            return ['url' => $own, 'public' => true];
        }
    }

    return ['url' => PortalAddress::forPage(NoticeboardBoards::noticeRoute(($n['boardID'] ?? '') === '' ? null : (int) $n['boardID'], $defaultId, $pid), $siteId), 'public' => false];
};

$pageTitle   = 'Put on a website or screen — ' . (string) $board['name'];
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), (string) $board['name'] => '', 'Share' => ''];
$nonce       = App::cspNonce();
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 52rem;">
    <h1 class="h3 mb-1"><i class="fa-solid fa-share-nodes me-2"></i>Put "<?php echo $esc($board['name']); ?>" on a website or screen</h1>
    <p class="text-muted small">Nothing here changes who can see the board inside the portal. Only notices that are ticked for the public website, and today are inside their dates, ever reach a website or a foyer screen.</p>
    <?php echo NoticeboardManage::takeFlash(); ?>

    <div class="card mb-3" data-share-website>
        <div class="card-body">
            <h2 class="h5">On a website</h2>
            <?php if ($doorState !== 'on'): ?>
                <div class="alert alert-warning" role="status" data-share-note="door-off">Your organisation's public website is switched off, so nothing can be shown there yet. An administrator turns it on under Admin, Public website.</div>
            <?php elseif ($boardOnDoor === false): ?>
                <div class="alert alert-warning" role="status" data-share-note="board-off">This noticeboard is not on the public website<?php echo (string) $board['audience'] !== 'members' ? ' (only a board open to every member can be)' : ''; ?>, so the lines below show nothing yet.<?php if ($mayBoards === true): ?> <a href="<?php echo $esc(Site::url('noticeboard/manage/settings') . '?board=' . $boardId); ?>">Change that in the board's settings.</a><?php endif; ?></div>
            <?php endif; ?>
            <?php if ($onToday !== null): ?>
                <p class="mb-2" data-share-count><strong><?php echo (int) $onToday; ?></strong> notice(s) of this board are on the public website today.</p>
            <?php endif; ?>
            <?php if ($scriptLine === ''): ?>
                <p class="text-muted" data-share-note="no-address"><?php echo $esc($whyNoAddress !== '' ? $whyNoAddress : 'There is no public address to build the line from yet.'); ?></p>
            <?php else: ?>
                <p class="mb-1 small">Paste this where the notices should appear (it draws them in place):</p>
                <pre class="border rounded p-2 small mb-1 text-wrap" id="share-script"><?php echo $esc($scriptLine); ?></pre>
                <button type="button" class="btn btn-outline-secondary btn-sm mb-3" data-copy="share-script">Copy</button>
                <p class="mb-1 small">If your website does not allow scripts from other addresses, use a frame instead:</p>
                <pre class="border rounded p-2 small mb-1 text-wrap" id="share-frame"><?php echo $esc($frameLine); ?></pre>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-copy="share-frame">Copy</button>
                <p class="form-text mt-2">The frame only works on websites an administrator has listed under Admin, Public website.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mb-3" data-share-foyer>
        <div class="card-body">
            <h2 class="h5">On a foyer screen</h2>
            <?php if ($boardOnDoor === false): ?>
                <p class="text-muted mb-0">A foyer screen link is only for a board that is open to every member and may be shown on the public website.</p>
            <?php else: ?>
                <?php if ($foyerLink === ''): ?>
                    <p>This board has no foyer screen link yet.</p>
                <?php else: ?>
                    <p class="mb-2"><code class="text-break" id="share-foyer"><?php echo $esc($foyerLink); ?></code></p>
                    <button type="button" class="btn btn-outline-secondary btn-sm mb-2" data-copy="share-foyer">Copy</button>
                    <div><img src="<?php echo $esc(Qr::dataUri($foyerLink)); ?>" alt="QR code for this board's foyer screen link" width="160" height="160" class="mb-2"></div>
                    <p class="small text-muted">Anybody who has this link can see the screen. Keep it to the screens it is for.</p>
                <?php endif; ?>
                <?php if ($mayBoards === true): ?>
                    <form method="post" action="<?php echo $esc($self); ?>" class="d-flex flex-wrap align-items-center gap-2">
                        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
                        <input type="hidden" name="board" value="<?php echo $boardId; ?>">
                        <input type="hidden" name="action" value="foyer-link">
                        <?php if ($foyerLink !== ''): ?>
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="confirmed" value="1" id="share-confirm"><label class="form-check-label" for="share-confirm">Every screen using the old link will stop showing notices until it has the new one</label></div>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-outline-primary btn-sm"><?php echo $foyerLink === '' ? 'Make the link' : 'Make a new link'; ?></button>
                    </form>
                <?php else: ?>
                    <p class="small text-muted mb-0">An administrator makes or replaces this link.</p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mb-3" data-share-notice>
        <div class="card-body">
            <h2 class="h5">A single notice</h2>
            <p class="small">Open a notice on the board and press <strong>Share</strong> to get its link and a QR picture. A notice that is on the public website today is shared at a public page anybody can open; any other notice is shared at the signed-in page. A shared notice on a combined board opens on the board it came from.</p>
            <?php if ($notices === []): ?>
                <p class="text-muted mb-0">There are no notices to show here yet.</p>
            <?php else: ?>
                <ul class="list-unstyled small mb-0">
                    <?php foreach ($notices as $n): ?>
                        <?php $one = $noticeLink($n); ?>
                        <li class="mb-2">
                            <div class="fw-semibold"><?php echo $esc($n['title']); ?> <span class="badge text-bg-<?php echo $one['public'] === true ? 'success' : 'secondary'; ?>"><?php echo $one['public'] === true ? 'public page' : 'members only'; ?></span></div>
                            <code class="text-break"><?php echo $esc($one['url']); ?></code>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
    <p><a href="<?php echo $esc(Site::url('noticeboard/manage')); ?>">Back to Manage noticeboards</a></p>
</div>
<script nonce="<?php echo $esc($nonce); ?>">
  // Copy buttons: put the text of the named element on the clipboard, and say so.
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var src = document.getElementById(b.getAttribute('data-copy'));
      if (!src || !navigator.clipboard) { return; }
      navigator.clipboard.writeText(src.textContent || '').then(function () {
        var was = b.textContent; b.textContent = 'Copied'; setTimeout(function () { b.textContent = was; }, 1500);
      });
    });
  });
</script>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
