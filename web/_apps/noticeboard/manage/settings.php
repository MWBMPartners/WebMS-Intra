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
 * A COMBINED board (#1257, P7) uses the same page: its name, who may see it, and which boards it
 * draws from. A board's COLOURS (P6) are a second form on the page, judged as a set by
 * `NoticeboardColours::judge()` (below 3:1 refused, 3:1 to 4.5:1 only with the tick box).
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
use Portal\Core\NoticeboardColours;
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
if ($board === null) {
    NoticeboardManage::notFound();
}
$isCombined = $board['kind'] === 'aggregate';
$esc        = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$self       = Site::url('noticeboard/manage/settings') . '?board=' . $boardId;
$mayPublish = PublicWebsite::mayPublish($mysqli, $userId, $siteId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        NoticeboardManage::flash('The form had expired. Nothing was saved. Please try again.', 'danger');
    } elseif (($_POST['form'] ?? '') === 'colours') {
        // 🎨 Colours: the typed set (a ticked "usual" box means no colour of its own), judged together.
        $typed = [];
        foreach (array_keys(NoticeboardColours::COLUMNS) as $one) {
            $usual = is_array($_POST['usual'] ?? null) === true && array_key_exists($one, $_POST['usual']);
            // A picker moved away from the value the page drew wins over a still-ticked "usual" box: the person
            // changed the colour on purpose, and the box was only ticked because the page drew it so.
            $drawn  = is_array($_POST['was'] ?? null) === true ? ($_POST['was'][$one] ?? null) : null;
            $posted = is_array($_POST['colour'] ?? null) === true ? ($_POST['colour'][$one] ?? null) : null;
            if ($usual === true && is_string($drawn) === true && is_string($posted) === true && strtolower($drawn) !== strtolower($posted)) {
                $usual = false;
            }
            $typed[$one] = $usual === true || is_array($_POST['colour'] ?? null) === false ? '' : ($_POST['colour'][$one] ?? '');
        }
        if (array_key_exists('useBrand', $_POST) === true) {
            // The organisation's own colour is OFFERED for the accent, never applied by itself.
            $brand = NoticeboardColours::fromInput((string) (Site::branding('color') ?? ''));
            if (is_string($brand) === true) {
                $typed['accent'] = $brand;
            }
        }
        $result = NoticeboardManage::setColours($mysqli, $userId, $siteId, $boardId, $typed, ($_POST['acceptLow'] ?? '') === '1', array_key_exists('resetColours', $_POST));
        NoticeboardManage::flash($result['message'], $result['ok'] === true ? 'success' : 'danger');
    } else {
        $roleKeys = is_array($_POST['roles'] ?? null) ? array_values(array_filter($_POST['roles'], 'is_string')) : [];
        $onDoor   = null;
        if (($_POST['doorDrawn'] ?? null) === '1' && $mayPublish === true) {
            $onDoor = array_key_exists('onDoor', $_POST) === true && $_POST['onDoor'] === '1';
        }
        // 🔗 A combined board's sources: read only when the form says it drew them (a missing list is not "none").
        $sources = null;
        if ($isCombined === true && ($_POST['sourcesDrawn'] ?? null) === '1') {
            $sources = [];
            foreach (is_array($_POST['sources'] ?? null) ? $_POST['sources'] : [] as $one) {
                $n = NoticeboardManage::number($one);
                if ($n > 0) {
                    $sources[] = $n;
                }
            }
        }
        $result = NoticeboardManage::updateSettings($mysqli, $userId, $siteId, $boardId, $_POST['name'] ?? null, $_POST['audience'] ?? null, $roleKeys, $onDoor, $sources);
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

$eligible   = $isCombined === true ? NoticeboardManage::eligibleSources($mysqli, $siteId) : [];
$chosenSrc  = $isCombined === true ? NoticeboardBoards::sourcesOf($mysqli, $siteId, $boardId) : [];
$paint      = NoticeboardColours::effective($board);
$chosenCol  = NoticeboardColours::chosen($board);
$brandNow   = NoticeboardColours::fromInput((string) (Site::branding('color') ?? ''));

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
        <?php if ($isCombined === true): ?>
            <fieldset data-board-sources>
                <legend class="h6">Which boards it draws from</legend>
                <input type="hidden" name="sourcesDrawn" value="1">
                <p class="small text-muted mb-1">It shows the notices these boards' managers have <strong>shared out</strong> (the tick on each notice's row) that are on today. Tick none to draw from every board open to every member. A private board's notices are never offered here.</p>
                <?php if ($eligible === []): ?>
                    <p class="small text-muted">There is no other board open to every member yet.</p>
                <?php endif; ?>
                <?php foreach ($eligible as $src): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="sources[]" id="src-<?php echo (int) $src['boardID']; ?>" value="<?php echo (int) $src['boardID']; ?>"<?php echo in_array((int) $src['boardID'], $chosenSrc, true) ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="src-<?php echo (int) $src['boardID']; ?>"><?php echo $esc($src['name']); ?></label>
                    </div>
                <?php endforeach; ?>
            </fieldset>
        <?php endif; ?>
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

    <?php // 🎨 #1257 (P6): the board's colours — a form of their own, so saving the name never touches them and the reverse. ?>
    <hr class="my-4">
    <h2 class="h5" id="colours">Colours</h2>
    <p class="small text-muted">
        A noticeboard looks as it always did until you choose colours here. Each colour you choose must stand out from the wall:
        less than 3 to 1 is refused, and from 3 to 1 up to 4.5 to 1 is allowed only if you tick the box below.
        The eight poster colours cannot be changed.
    </p>
    <div class="rounded p-3 mb-3" data-colour-preview style="background: <?php echo $esc($paint['wall']); ?>;">
        <div class="fw-bold fs-4" style="color: <?php echo $esc($paint['heading']); ?>;"><?php echo $esc($board['name']); ?></div>
        <div class="small text-uppercase" style="color: <?php echo $esc($paint['text']); ?>;">What's on · pinned this week</div>
        <span class="d-inline-block rounded-pill px-3 py-1 mt-2 small fw-semibold" style="background: <?php echo $esc($paint['accent']); ?>; color: <?php echo $esc(NoticeboardColours::onAccent($paint['accent'])); ?>;">All</span>
    </div>
    <form method="post" action="<?php echo $esc($self); ?>" class="vstack gap-3" data-board-colours>
        <input type="hidden" name="csrf_token" value="<?php echo $esc(Auth::csrfToken()); ?>">
        <input type="hidden" name="board" value="<?php echo $boardId; ?>">
        <input type="hidden" name="form" value="colours">
        <?php foreach (NoticeboardColours::LABELS as $one => $label): ?>
            <div class="d-flex flex-wrap align-items-center gap-3">
                <input class="form-control form-control-color" type="color" name="colour[<?php echo $esc($one); ?>]" id="col-<?php echo $esc($one); ?>" value="<?php echo $esc($paint[$one]); ?>" aria-label="<?php echo $esc($label); ?>">
                <input type="hidden" name="was[<?php echo $esc($one); ?>]" value="<?php echo $esc($paint[$one]); ?>">
                <label class="form-label mb-0" for="col-<?php echo $esc($one); ?>"><?php echo $esc($label); ?></label>
                <div class="form-check ms-md-auto">
                    <input class="form-check-input" type="checkbox" name="usual[<?php echo $esc($one); ?>]" value="1" id="usual-<?php echo $esc($one); ?>"<?php echo $chosenCol[$one] === null ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="usual-<?php echo $esc($one); ?>">Keep the usual colour</label>
                </div>
            </div>
        <?php endforeach; ?>
        <div class="form-check">
            <input class="form-check-input" type="checkbox" name="acceptLow" value="1" id="col-low">
            <label class="form-check-label" for="col-low">I know some of these are harder to read (between 3 to 1 and 4.5 to 1) and want them anyway</label>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary">Save the colours</button>
            <?php if (is_string($brandNow) === true): ?>
                <button type="submit" name="useBrand" value="1" class="btn btn-outline-secondary">Use my organisation's colour for the accent</button>
            <?php endif; ?>
            <button type="submit" name="resetColours" value="1" class="btn btn-outline-secondary">Put back the usual look</button>
        </div>
    </form>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
