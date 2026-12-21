<?php
// Path: _apps/noticeboard/manage/settings.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — one board's settings ⚙️ (#1257, P4)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/settings?board=<n>. The board's name, who may
 * see it (every member / its managers only / chosen roles) and, for somebody
 * who may also choose what is on the public website, whether the board may be
 * shown there. Only an administrator or a holder of "Manage every noticeboard"
 * (`NoticeboardBoards::mayManageBoards()`): a board's own manager may change
 * its notices but not who sees it. The write is
 * `NoticeboardManage::updateSettings()`, under the board's lock, which asks
 * again.
 *
 * The website switch is drawn only for somebody who may publish, and is written
 * only when the form says it drew it (`doorDrawn`): a disabled or absent box is
 * not "off" (#677).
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
use Portal\Core\PublicWebsite;
use Portal\Core\Site;

$ctx    = NoticeboardManage::start($mysqli);
$siteId = $ctx['siteId'];
$userId = $ctx['userId'];
if (NoticeboardBoards::mayManageBoards($mysqli, $userId, $siteId) === false) {
    NoticeboardManage::notFound();
}
$source  = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$boardId = NoticeboardManage::number($source['board'] ?? null);
$board   = $boardId > 0 ? NoticeboardManage::readBoard($mysqli, $siteId, $boardId, false) : null;
if ($board === null || $board['kind'] !== 'board') {
    NoticeboardManage::notFound();
}
$esc        = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$self       = Site::url('noticeboard/manage/settings') . '?board=' . $boardId;
$mayPublish = PublicWebsite::mayPublish($mysqli, $userId, $siteId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('The form had expired. Nothing was saved. Please try again.', 'danger');
    } else {
        $roleKeys = is_array($_POST['roles'] ?? null) ? array_values(array_filter($_POST['roles'], 'is_string')) : [];
        $onDoor   = null;
        if (($_POST['doorDrawn'] ?? null) === '1' && $mayPublish === true) {
            $onDoor = array_key_exists('onDoor', $_POST) === true && $_POST['onDoor'] === '1';
        }
        $result = NoticeboardManage::updateSettings($mysqli, $userId, $siteId, $boardId, $_POST['name'] ?? null, $_POST['audience'] ?? null, $roleKeys, $onDoor);
        NoticeboardManage::flash($result['message'], $result['ok'] === true ? 'success' : 'danger');
    }
    header('Location: ' . $self);
    exit();
}

$roles = $mysqli->prepare('SELECT `roleKey`, `roleName` FROM `tblRoles` WHERE `siteID` = ? ORDER BY `roleName` ASC');
$roles->bind_param('i', $siteId);
$roles->execute();
$allRoles = $roles->get_result()->fetch_all(MYSQLI_ASSOC);
$roles->close();
$chosen = $mysqli->prepare('SELECT `roleKey` FROM `tblNoticeboardAudienceRoles` WHERE `boardID` = ? AND `siteID` = ?');
$chosen->bind_param('ii', $boardId, $siteId);
$chosen->execute();
$chosenKeys = array_map(static fn (array $r): string => (string) $r['roleKey'], $chosen->get_result()->fetch_all(MYSQLI_ASSOC));
$chosen->close();

$pageTitle   = 'Settings — ' . (string) $board['name'];
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), (string) $board['name'] => NoticeboardManage::boardUrl($board), 'Settings' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 42rem;">
    <h1 class="h3 mb-3"><i class="fa-solid fa-gear me-2"></i>Settings</h1>
    <?php echo NoticeboardManage::takeFlash(); ?>
    <form method="post" action="<?php echo $esc($self); ?>" class="vstack gap-3" data-board-settings>
        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
        <input type="hidden" name="board" value="<?php echo $boardId; ?>">
        <div>
            <label class="form-label" for="f-name">Name</label>
            <input class="form-control" type="text" name="name" id="f-name" maxlength="80" required value="<?php echo $esc($board['name']); ?>">
        </div>
        <fieldset>
            <legend class="h6">Who may see this noticeboard</legend>
            <?php foreach (['members' => 'Every member of the organisation', 'managers' => 'Only its managers (a private board)', 'roles' => 'People holding the roles chosen below'] as $k => $label): ?>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="audience" id="aud-<?php echo $k; ?>" value="<?php echo $k; ?>"<?php echo $board['audience'] === $k ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="aud-<?php echo $k; ?>"><?php echo $esc($label); ?></label>
                </div>
            <?php endforeach; ?>
            <div class="mt-2 small text-muted">Administrators and the board's managers always see it.<?php if ((int) $board['isDefault'] === 1): ?> <strong>This is the default noticeboard:</strong> narrowing who sees it takes the Noticeboard page away from everybody else.<?php endif; ?></div>
            <div class="mt-2">
                <div class="form-label mb-1">Roles (used only when "chosen roles" is picked)</div>
                <?php foreach ($allRoles as $r): ?>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="checkbox" name="roles[]" id="role-<?php echo $esc($r['roleKey']); ?>" value="<?php echo $esc($r['roleKey']); ?>"<?php echo in_array((string) $r['roleKey'], $chosenKeys, true) ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="role-<?php echo $esc($r['roleKey']); ?>"><?php echo $esc($r['roleName']); ?></label>
                    </div>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <?php if ($mayPublish === true): ?>
            <div class="form-check">
                <input type="hidden" name="doorDrawn" value="1">
                <input class="form-check-input" type="checkbox" name="onDoor" value="1" id="f-door"<?php echo (int) $board['onPublicDoor'] === 1 ? ' checked' : ''; ?>>
                <label class="form-check-label" for="f-door">This noticeboard may be shown on the public website</label>
                <div class="form-text">Only for a board open to every member. Each notice still needs its own "on the public website" tick.</div>
            </div>
        <?php endif; ?>
        <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary">Save the settings</button>
            <a class="btn btn-link" href="<?php echo $esc(Site::url('noticeboard/manage')); ?>">Back</a>
        </div>
    </form>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
