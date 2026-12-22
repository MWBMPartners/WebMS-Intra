<?php
// Path: _apps/noticeboard/manage/events.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — events on noticeboards 📅 (#1257, package PE, D-278)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/events. Three cards, each shown only to the people
 * who may use it:
 *   - the whole installation's limits (a global administrator of the installation):
 *     the loosest "who may send an event" rule an organisation may choose, and
 *     whether boards may carry events by themselves at all;
 *   - this organisation's choices (an administrator of the organisation): the rule
 *     within that limit, whether an event with no picture gets a plain card, and
 *     whether its boards may carry events automatically;
 *   - each board's own automatic events (an administrator, or a holder of "Manage
 *     every noticeboard"): which event categories it carries.
 * Every write is `NoticeboardEvents`, which refuses with the reason and never
 * quietly changes what was typed (#668).
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\EventVisibility;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardEvents;
use Portal\Core\NoticeboardManage;
use Portal\Core\Site;

$ctx    = NoticeboardManage::start($mysqli);
$siteId = $ctx['siteId'];
$userId = $ctx['userId'];
$mayBoards = NoticeboardBoards::mayManageBoards($mysqli, $userId, $siteId);
if ($mayBoards === false) {
    NoticeboardManage::notFound();
}
$isOrgAdmin  = EventVisibility::isAdminOfSite($mysqli, $userId, $siteId);
$isRootAdmin = App::isRootAdmin() === true;
$self = Site::url('noticeboard/manage/events');
$esc  = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('The form had expired. Nothing was changed. Please try again.', 'danger');
        header('Location: ' . $self);
        exit();
    }
    $do = is_string($_POST['do'] ?? null) ? $_POST['do'] : '';
    if ($do === 'installation') {
        $out = NoticeboardEvents::saveInstallation($mysqli, ['limit' => $_POST['limit'] ?? null, 'auto' => $_POST['auto'] ?? '0'], $isRootAdmin);
    } elseif ($do === 'organisation') {
        if ($isOrgAdmin === false) {
            $out = ['ok' => false, 'message' => 'Only an administrator of this organisation can change these choices. Nothing was saved.'];
        } else {
            // Only what the form drew is written (#677): an unticked box is not sent, so its marker says it was there.
            $posted = [];
            if (array_key_exists('rule', $_POST) === true) {
                $posted['rule'] = $_POST['rule'];
            }
            if (array_key_exists('card', $_POST) === true) {
                $posted['card'] = $_POST['card'];
            }
            if (($_POST['autoDrawn'] ?? '') === '1') {
                $posted['auto'] = $_POST['auto'] ?? '0';
            }
            $out = NoticeboardEvents::saveOrganisation($mysqli, $siteId, $posted);
        }
    } elseif ($do === 'board') {
        $boardId = NoticeboardManage::number($_POST['board'] ?? null);
        $ids = [];
        foreach ((is_array($_POST['categories'] ?? null) ? $_POST['categories'] : []) as $c) {
            if (is_string($c) === true && preg_match('/^\d{1,9}$/', $c) === 1) {
                $ids[] = (int) $c;
            }
        }
        $out = NoticeboardEvents::saveBoardAuto($mysqli, $userId, $siteId, $boardId, ($_POST['auto'] ?? '') === '1', $ids);
    } else {
        $out = ['ok' => false, 'message' => 'That request was not recognised. Nothing was saved.'];
    }
    NoticeboardManage::flash($out['message'], $out['ok'] === true ? 'success' : 'danger');
    header('Location: ' . $self);
    exit();
}

$rule      = NoticeboardEvents::chosenRule($mysqli, $siteId);
$effective = NoticeboardEvents::effectiveRule($mysqli, $siteId);
$offered   = NoticeboardEvents::rulesOffered($mysqli);
$limit     = NoticeboardEvents::ruleLimit($mysqli);
$cardMode  = NoticeboardEvents::cardMode($mysqli, $siteId);
$autoOk    = NoticeboardEvents::autoAllowed($mysqli, $siteId);
$cats      = NoticeboardEvents::eventCategories($mysqli, $siteId);
$boards    = array_values(array_filter(NoticeboardManage::allBoardsWithArchived($mysqli, $siteId), static fn (array $b): bool => (int) $b['isArchived'] === 0 && (string) $b['kind'] === 'board'));
$csrf      = Auth::csrfToken();

$pageTitle   = 'Events on noticeboards';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), 'Events' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 48rem;">
    <h1 class="h3 mb-3"><i class="fa-solid fa-calendar-days me-2"></i>Events on noticeboards</h1>
    <?php echo NoticeboardManage::takeFlash(); ?>
    <p>An event can be put on a noticeboard with the <strong>Send to noticeboard</strong> button on the event. The notice follows the event: changed details, "Cancelled" and the end of the event all carry across by themselves.</p>

    <?php if ($isRootAdmin === true): ?>
    <form method="post" action="<?php echo $esc($self); ?>" class="card card-body mb-4">
        <input type="hidden" name="csrf_token" value="<?php echo $esc($csrf); ?>">
        <input type="hidden" name="do" value="installation">
        <h2 class="h6">Limits for the whole installation</h2>
        <p class="small text-muted mb-2">Each organisation may choose this rule or a stricter one, never a looser one.</p>
        <?php foreach (array_keys(NoticeboardEvents::STRICTNESS) as $r): ?>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="limit" id="limit-<?php echo $esc($r); ?>" value="<?php echo $esc($r); ?>"<?php echo $r === $limit ? ' checked' : ''; ?>>
                <label class="form-check-label" for="limit-<?php echo $esc($r); ?>">Loosest rule allowed: <?php echo $esc(NoticeboardEvents::ruleWords($r)); ?></label>
            </div>
        <?php endforeach; ?>
        <div class="form-check mt-2">
            <input type="hidden" name="auto" value="0">
            <input class="form-check-input" type="checkbox" name="auto" id="inst-auto" value="1"<?php echo NoticeboardEvents::installationAutoAllowed($mysqli) === true ? ' checked' : ''; ?>>
            <label class="form-check-label" for="inst-auto">Noticeboards may carry events of chosen categories by themselves</label>
        </div>
        <div class="mt-3"><button type="submit" class="btn btn-primary btn-sm">Save the installation's limits</button></div>
    </form>
    <?php endif; ?>

    <?php if ($isOrgAdmin === true): ?>
    <form method="post" action="<?php echo $esc($self); ?>" class="card card-body mb-4">
        <input type="hidden" name="csrf_token" value="<?php echo $esc($csrf); ?>">
        <input type="hidden" name="do" value="organisation">
        <input type="hidden" name="autoDrawn" value="1">
        <h2 class="h6">Who may send an event to a noticeboard</h2>
        <?php foreach ($offered as $r): ?>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="rule" id="rule-<?php echo $esc($r); ?>" value="<?php echo $esc($r); ?>"<?php echo $r === $effective ? ' checked' : ''; ?>>
                <label class="form-check-label" for="rule-<?php echo $esc($r); ?>"><?php echo $esc(ucfirst(NoticeboardEvents::ruleWords($r))); ?></label>
            </div>
        <?php endforeach; ?>
        <?php if ($effective !== $rule): ?>
            <p class="small text-muted mt-2 mb-0">You chose "<?php echo $esc(NoticeboardEvents::ruleWords($rule)); ?>", but this installation does not allow anything looser than "<?php echo $esc(NoticeboardEvents::ruleWords($limit)); ?>", so that is the rule in force.</p>
        <?php endif; ?>
        <h2 class="h6 mt-3">An event with no picture</h2>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="card" id="card-g" value="generated"<?php echo $cardMode === 'generated' ? ' checked' : ''; ?>>
            <label class="form-check-label" for="card-g">Make a plain card from its name, date, time and place</label>
        </div>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="card" id="card-n" value="needs-poster"<?php echo $cardMode === 'needs-poster' ? ' checked' : ''; ?>>
            <label class="form-check-label" for="card-n">Do not put it on a noticeboard until it has a picture</label>
        </div>
        <div class="form-check mt-3">
            <input type="hidden" name="auto" value="0">
            <input class="form-check-input" type="checkbox" name="auto" id="org-auto" value="1"<?php echo $autoOk === true ? ' checked' : ''; ?>>
            <label class="form-check-label" for="org-auto">This organisation's noticeboards may carry events of chosen categories by themselves</label>
        </div>
        <div class="mt-3"><button type="submit" class="btn btn-primary btn-sm">Save</button></div>
    </form>
    <?php endif; ?>

    <h2 class="h5">Events carried automatically, board by board</h2>
    <?php if ($autoOk === false): ?>
        <div class="alert alert-info" role="status">Automatic events are switched off for this organisation, so no board carries events by itself. A notice already made stays until it is removed.</div>
    <?php endif; ?>
    <?php foreach ($boards as $b):
        $auto = NoticeboardEvents::autoSettingsOf($mysqli, $siteId, (int) $b['boardID']) ?? ['on' => false, 'categories' => []]; ?>
        <form method="post" action="<?php echo $esc($self); ?>" class="card card-body mb-3">
            <input type="hidden" name="csrf_token" value="<?php echo $esc($csrf); ?>">
            <input type="hidden" name="do" value="board">
            <input type="hidden" name="board" value="<?php echo (int) $b['boardID']; ?>">
            <h3 class="h6"><?php echo $esc($b['name']); ?></h3>
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" name="auto" id="auto-<?php echo (int) $b['boardID']; ?>" value="1"<?php echo $auto['on'] === true ? ' checked' : ''; ?><?php echo $autoOk === false && $auto['on'] === false ? ' disabled' : ''; ?>>
                <label class="form-check-label" for="auto-<?php echo (int) $b['boardID']; ?>">Carry events of these categories by itself</label>
            </div>
            <?php if ($cats === []): ?>
                <p class="small text-muted mb-0">This organisation has no event categories yet.</p>
            <?php else: ?>
                <div class="d-flex flex-wrap gap-3 mb-2">
                    <?php foreach ($cats as $cid => $cname): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="categories[]" id="cat-<?php echo (int) $b['boardID'] . '-' . (int) $cid; ?>" value="<?php echo (int) $cid; ?>"<?php echo in_array($cid, $auto['categories'], true) === true ? ' checked' : ''; ?>>
                            <label class="form-check-label" for="cat-<?php echo (int) $b['boardID'] . '-' . (int) $cid; ?>"><?php echo $esc($cname); ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div><button type="submit" class="btn btn-outline-primary btn-sm">Save this board</button></div>
            <?php endif; ?>
        </form>
    <?php endforeach; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
