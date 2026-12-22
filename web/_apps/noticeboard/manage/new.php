<?php
// Path: _apps/noticeboard/manage/new.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard manage section — make a noticeboard ➕ (#1257, P4)
 * -----------------------------------------------------------------------------
 * Address: /noticeboard/manage/new. Draws a small form (a name and who may see
 * it) and receives it. Only an administrator, or a holder of "Manage every
 * noticeboard", may make a board (`NoticeboardBoards::mayManageBoards()`): a
 * board's own manager may not, or they could make boards for themselves.
 * The new board starts with the nine usual categories and no managers, and
 * `NoticeboardManage::createBoard()` asks the question again under a lock on
 * the organisation's own row, so two people at once cannot pass the ceiling
 * or make two boards with one name. Anybody else gets "not found".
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
if (NoticeboardBoards::mayManageBoards($mysqli, $userId, $siteId) === false) {
    NoticeboardManage::notFound();
}
$esc     = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$self    = Site::url('noticeboard/manage/new');
$problem = '';
$name    = '';
$audience = 'members';
$kind     = 'board';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name     = is_string($_POST['name'] ?? null) ? (string) $_POST['name'] : '';
    $audience = is_string($_POST['audience'] ?? null) ? (string) $_POST['audience'] : 'members';
    $kind     = ($_POST['kind'] ?? '') === 'aggregate' ? 'aggregate' : 'board';
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $problem = 'The form had expired. Nothing was made. Please try again.';
    } else {
        $result = NoticeboardManage::createBoard($mysqli, $userId, $siteId, $name, $audience, $kind);
        if ($result['ok'] === true) {
            NoticeboardManage::flash($result['message'], 'success');
            // A combined board has no managers to name: it goes straight to its settings, where its sources are chosen.
            header('Location: ' . Site::url($kind === 'aggregate' ? 'noticeboard/manage/settings' : 'noticeboard/manage/managers') . '?board=' . (int) $result['data']);
            exit();
        }
        $problem = $result['message'];
    }
}
$pageTitle   = 'Make a noticeboard';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => Site::url('noticeboard'), 'Manage' => Site::url('noticeboard/manage'), 'Make a noticeboard' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width: 38rem;">
    <h1 class="h3 mb-3"><i class="fa-solid fa-plus me-2"></i>Make a noticeboard</h1>
    <?php if ($problem !== ''): ?><div class="alert alert-danger" role="alert"><?php echo $esc($problem); ?></div><?php endif; ?>
    <form method="post" action="<?php echo $esc($self); ?>" class="vstack gap-3" data-new-board>
        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
        <div>
            <label class="form-label" for="f-name">Name</label>
            <input class="form-control" type="text" name="name" id="f-name" maxlength="80" required value="<?php echo $esc($name); ?>">
            <div class="form-text">For example "Youth notices". Members see this name.</div>
        </div>
        <fieldset>
            <legend class="form-label fs-6">What kind of noticeboard</legend>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="kind" id="kind-board" value="board"<?php echo $kind === 'board' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="kind-board">An ordinary noticeboard, with notices of its own</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="kind" id="kind-agg" value="aggregate"<?php echo $kind === 'aggregate' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="kind-agg">A combined noticeboard: it holds no notices of its own and shows the ones other boards' managers have chosen to share out</label>
            </div>
        </fieldset>
        <div>
            <label class="form-label" for="f-aud">Who may see it</label>
            <select class="form-select" name="audience" id="f-aud">
                <option value="members"<?php echo $audience === 'members' ? ' selected' : ''; ?>>Every member of the organisation</option>
                <option value="managers"<?php echo $audience === 'managers' ? ' selected' : ''; ?>>Only the board's managers (a private board)</option>
            </select>
            <div class="form-text">You can choose particular roles later, in the board's settings.</div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary">Make the noticeboard</button>
            <a class="btn btn-link" href="<?php echo $esc(Site::url('noticeboard/manage')); ?>">Cancel</a>
        </div>
    </form>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
