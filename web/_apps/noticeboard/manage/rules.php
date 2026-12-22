<?php
// Path: _apps/noticeboard/manage/rules.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard suggestion rule and alert timing (#1257, batch B4; D-274, D-275)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/rules. An administrator of the organisation picks
 * who may suggest notices and when alerts go out; a global administrator also
 * sets the installation's limits. Every save goes through the two classes, which
 * refuse a choice looser than the installation allows, with the reason (#668).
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
use Portal\Core\NoticeboardAlerts;
use Portal\Core\NoticeboardManage;
use Portal\Core\NoticeboardSuggestions;
use Portal\Core\Site;

$ctx    = NoticeboardManage::start($mysqli);
$siteId = $ctx['siteId'];
$userId = $ctx['userId'];
$isRoot = App::isRootAdmin() === true;
if (NoticeboardSuggestions::ready($mysqli) === false || NoticeboardAlerts::ready($mysqli) === false
    || ($isRoot === false && EventVisibility::isAdminOfSite($mysqli, $userId, $siteId) === false)) {
    NoticeboardManage::notFound();
}
$here = Site::url('noticeboard/manage/rules');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('Your session expired. Please try again.', 'danger');
    } else {
        $which = (string) ($_POST['card'] ?? '');
        $out   = ['ok' => false, 'message' => 'Nothing was saved.'];
        if ($which === 'org-rule') {
            $out = NoticeboardSuggestions::saveOrganisation($mysqli, $siteId, $_POST['rule'] ?? null);
        } elseif ($which === 'org-mode') {
            $out = NoticeboardAlerts::saveOrganisation($mysqli, $siteId, $_POST['mode'] ?? null);
        } elseif ($which === 'inst') {
            $out = NoticeboardSuggestions::saveInstallation($mysqli, $_POST['limit'] ?? null, $isRoot);
            if ($out['ok'] === true) {
                $out = NoticeboardAlerts::saveInstallation($mysqli, $_POST['mode'] ?? null, ($_POST['locked'] ?? '') === '1', $isRoot);
            }
        }
        NoticeboardManage::flash($out['message'], $out['ok'] === true ? 'success' : 'danger');
    }
    header('Location: ' . $here);
    exit;
}
$esc    = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$rule   = NoticeboardSuggestions::chosenRule($mysqli, $siteId);
$mode   = NoticeboardAlerts::effectiveMode($mysqli, $siteId);
$locked = NoticeboardAlerts::isLocked($mysqli);
$token  = '<input type="hidden" name="csrf_token" value="' . $esc(Auth::csrfToken()) . '">';
$pageTitle   = 'Suggestions and alerts';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), 'Suggestions and alerts' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 46rem;">
    <h1 class="h3 mb-3">Suggestions and alerts</h1>
    <?php echo NoticeboardManage::takeFlash(); ?>
    <form method="post" action="<?php echo $esc($here); ?>" class="card card-body mb-3">
        <?php echo $token; ?><input type="hidden" name="card" value="org-rule">
        <h2 class="h5">Who may suggest notices</h2>
        <?php foreach (NoticeboardSuggestions::rulesOffered($mysqli) as $r): ?>
            <div class="form-check"><input class="form-check-input" type="radio" name="rule" id="r-<?php echo $esc($r); ?>" value="<?php echo $esc($r); ?>"<?php echo $r === $rule ? ' checked' : ''; ?>>
            <label class="form-check-label" for="r-<?php echo $esc($r); ?>"><?php echo $esc(ucfirst(NoticeboardSuggestions::ruleWords($r))); ?></label></div>
        <?php endforeach; ?>
        <div><button class="btn btn-primary btn-sm mt-2" type="submit">Save</button></div>
    </form>
    <form method="post" action="<?php echo $esc($here); ?>" class="card card-body mb-3">
        <?php echo $token; ?><input type="hidden" name="card" value="org-mode">
        <h2 class="h5">When alerts go out</h2>
        <?php if ($locked === true): ?><p class="text-muted small">This installation chooses this for every organisation.</p><?php endif; ?>
        <?php foreach ([NoticeboardAlerts::MODE_A, NoticeboardAlerts::MODE_B, NoticeboardAlerts::MODE_C] as $m): ?>
            <div class="form-check"><input class="form-check-input" type="radio" name="mode" id="m-<?php echo $esc($m); ?>" value="<?php echo $esc($m); ?>"<?php echo $m === $mode ? ' checked' : ''; ?><?php echo $locked === true ? ' disabled' : ''; ?>>
            <label class="form-check-label" for="m-<?php echo $esc($m); ?>"><?php echo $esc(NoticeboardAlerts::modeWords($m)); ?></label></div>
        <?php endforeach; ?>
        <?php if ($locked === false): ?><div><button class="btn btn-primary btn-sm mt-2" type="submit">Save</button></div><?php endif; ?>
    </form>
    <?php if ($isRoot === true): ?>
    <form method="post" action="<?php echo $esc($here); ?>" class="card card-body">
        <?php echo $token; ?><input type="hidden" name="card" value="inst">
        <h2 class="h5">Whole installation</h2>
        <label class="form-label" for="i-limit">Loosest suggestion rule an organisation may choose</label>
        <select class="form-select mb-2" id="i-limit" name="limit">
            <?php foreach (['members', 'permission', 'nobody'] as $l): ?><option value="<?php echo $l; ?>"<?php echo NoticeboardSuggestions::ruleLimit($mysqli) === $l ? ' selected' : ''; ?>><?php echo $esc($l); ?></option><?php endforeach; ?>
        </select>
        <label class="form-label" for="i-mode">Alert timing</label>
        <select class="form-select mb-2" id="i-mode" name="mode">
            <?php foreach ([NoticeboardAlerts::MODE_A, NoticeboardAlerts::MODE_B, NoticeboardAlerts::MODE_C] as $m): ?><option value="<?php echo $esc($m); ?>"<?php echo NoticeboardAlerts::installationMode($mysqli) === $m ? ' selected' : ''; ?>><?php echo $esc($m . ' — ' . NoticeboardAlerts::modeWords($m)); ?></option><?php endforeach; ?>
        </select>
        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="i-lock" name="locked" value="1"<?php echo $locked === true ? ' checked' : ''; ?>><label class="form-check-label" for="i-lock">Organisations may not change the alert timing</label></div>
        <div><button class="btn btn-primary btn-sm" type="submit">Save</button></div>
    </form>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
