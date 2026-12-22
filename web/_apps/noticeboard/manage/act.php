<?php
// Path: _apps/noticeboard/manage/act.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — one row's buttons ⚙️ (#1257, P3)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/act (a form post only). Receives the buttons of a
 * notice's row on the board page: pin, unpin, up, down, and "Save these" (the
 * marks, the first and last day, and the website tick). Draws nothing; every
 * change goes through `NoticeboardManage`, which asks again, under the board's
 * lock, whether this person may still do it (#647). A request that is not a
 * post goes back to the manage index; a refused one says why and changes nothing.
 *
 * A notice's picture or video share link is switched on or off here too (`mediashareon`, `mediashareoff`; D-285).
 *
 * "Save these" applies the ticks the form says it DREW (`drawn`, `websiteDrawn`):
 * an unticked box is sent as nothing, so the marker is what tells "switched off"
 * from "was not on the form" (#677). The website tick is applied only when the
 * form drew it, and is judged again by `PublicWebsite` whoever posts.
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
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('noticeboard/manage'));
    exit();
}
$board = NoticeboardManage::boardFrom($mysqli, $siteId, $_POST, true);
if ($board === null || NoticeboardBoards::mayEditNotices($mysqli, $userId, $siteId, $board) === false) {
    NoticeboardManage::notFound();
}
$boardId = (int) $board['boardID'];
$back    = NoticeboardManage::boardUrl($board);
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    NoticeboardManage::flash('The form had expired. Nothing was changed. Please try again.', 'danger');
    header('Location: ' . $back);
    exit();
}
$posterId = NoticeboardManage::number($_POST['notice'] ?? null);
$do       = is_string($_POST['do'] ?? null) ? (string) $_POST['do'] : '';
$results  = [];

if ($do === 'stopsharing') {
    // 🔗 #1257 (P7): take EVERY notice of this board back from the combined boards at once. Needs no notice number.
    $results[] = NoticeboardManage::stopSharingAll($mysqli, $userId, $siteId, $boardId);
} elseif ($posterId <= 0) {
    $results[] = ['ok' => false, 'message' => 'Choose a notice.'];
} elseif ($do === 'pin' || $do === 'unpin') {
    $results[] = NoticeboardManage::setFlag($mysqli, $userId, $siteId, $boardId, $posterId, 'pinned', $do === 'pin');
} elseif ($do === 'restore') {
    // ↩️ #1257 (B3, item 18): put a removed notice back. Rights are asked again under the board's lock; it returns OFF the public website.
    $results[] = NoticeboardManage::restore($mysqli, $userId, $siteId, $boardId, $posterId);
} elseif ($do === 'up' || $do === 'down') {
    $results[] = NoticeboardManage::move($mysqli, $userId, $siteId, $boardId, $posterId, $do);
} elseif ($do === 'mediashareon' || $do === 'mediashareoff') {
    // 🔗 D-285: switch a notice's picture/video share link on or off. Rights are asked again under the board's lock.
    // The link itself is shown on the notice's own page, so the person is sent back there, not to the board list.
    $results[] = NoticeboardManage::setMediaShare($mysqli, $userId, $siteId, $boardId, $posterId, $do === 'mediashareon');
    $back      = Site::url('noticeboard/manage/notice') . '?board=' . $boardId . '&notice=' . $posterId;
} elseif ($do === 'save') {
    // Switch OFF first, so two marks that must not be on together can never block each other.
    // The row form also sends what the page SHOWED (`was[...]`): only what the person changed is written, and a
    // field somebody else changed meanwhile is refused with words (never silently undone). A post with no
    // `wasDrawn` marker (an older form) is applied as drawn, as before.
    $was    = (($_POST['wasDrawn'] ?? null) === '1' && is_array($_POST['was'] ?? null)) ? $_POST['was'] : null;
    $wasOf  = static fn (string $k): ?string => ($was !== null && is_string($was[$k] ?? null)) ? (string) $was[$k] : null;
    $wanted = [];
    if (($_POST['drawn'] ?? null) === '1') {
        foreach (['shared', 'fallback', 'draft'] as $flag) {
            $on    = array_key_exists($flag, $_POST) === true && $_POST[$flag] === '1';
            $wasOn = $wasOf($flag) === null ? null : $wasOf($flag) === '1';
            if ($wasOn !== null && $wasOn === $on) {
                continue; // not touched by this person
            }
            $wanted[] = [$flag, $on, $wasOn];
        }
        usort($wanted, static fn (array $a, array $b): int => (int) $a[1] <=> (int) $b[1]);
    }
    foreach ($wanted as [$flag, $on, $wasOn]) {
        $results[] = NoticeboardManage::setFlag($mysqli, $userId, $siteId, $boardId, $posterId, $flag, $on, $wasOn);
    }
    if (array_key_exists('showFrom', $_POST) === true && array_key_exists('showUntil', $_POST) === true) {
        $wasDays = ($wasOf('showFrom') !== null && $wasOf('showUntil') !== null) ? ['from' => $wasOf('showFrom'), 'until' => $wasOf('showUntil')] : null;
        $results[] = NoticeboardManage::setDates($mysqli, $userId, $siteId, $boardId, $posterId, $_POST['showFrom'], $_POST['showUntil'], $wasDays);
    }
    if (($_POST['websiteDrawn'] ?? null) === '1') {
        $webOn = array_key_exists('website', $_POST) === true && $_POST['website'] === '1';
        if ($wasOf('website') === null || ($wasOf('website') === '1') !== $webOn) {
            $results[] = NoticeboardManage::setWebsite($mysqli, $userId, $siteId, $boardId, $posterId, $webOn);
        }
    }
    if ($results === []) {
        $results[] = $was !== null
            ? ['ok' => true, 'message' => 'Nothing was different, so nothing changed.']
            : ['ok' => false, 'message' => 'Nothing was sent to save.'];
    }
} else {
    $results[] = ['ok' => false, 'message' => 'That button is not one this page knows.'];
}

// One sentence: what worked, and what did not (and why), so a half-done save is never hidden.
$bad = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] !== true));
if ($bad === []) {
    NoticeboardManage::flash($do === 'save' ? 'Saved.' : (string) $results[0]['message'], 'success');
} else {
    $good = count($results) - count($bad);
    NoticeboardManage::flash(($good > 0 ? 'Some changes were saved, but not all. ' : '') . implode(' ', array_map(static fn (array $r): string => (string) $r['message'], $bad)), 'danger');
}
header('Location: ' . $back);
exit();
