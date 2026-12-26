<?php
// Path: _apps/our-place/index.php
/**
 * -----------------------------------------------------------------------------
 * Our place in the church: what members see ⛪ (D-298)
 * -----------------------------------------------------------------------------
 * The chain the administrator ACCEPTED, top first, ours last. It reads the
 * accepted copy only (`ChurchList::memberPage()`), never the live list and
 * never the outside service. Official names are never translated; the kind
 * words are.
 *
 * It answers "not found" unless the list may be used now, a choice has been
 * accepted and the administrator ticked "Show members this page". An
 * administrator who may set it up is shown a sentence and a link instead.
 *
 * @package   Portal\OurPlace
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\ChurchList;
use Portal\Core\ConnectionSwitch;
use Portal\Core\EventVisibility;
use Portal\Core\I18n;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
$db     = $mysqli;
$siteId = Site::id();
$esc    = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$page   = ChurchList::memberPage($db, $siteId);

if ($page === null) {
    $why = ChurchList::whyNotAllowed($db, $siteId);
    if (($why !== null && $why !== ConnectionSwitch::WHY_OFF)
        || EventVisibility::isAdminOfSite($db, (int) ($_SESSION['user_id'] ?? 0), $siteId) !== true) {
        Router::renderError(404);
        return;
    }
}

$pageTitle   = I18n::t('ourplace.title');
$pageSection = 'our-place';
$breadcrumbs = ['Dashboard' => Site::url(''), $pageTitle => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-sitemap me-2" aria-hidden="true"></i><?php echo $esc($pageTitle); ?></h1>

<?php if ($page === null): ?>
    <p data-our-place="setup"><?php echo $esc(I18n::t('ourplace.setup')); ?>
        <a href="<?php echo $esc(Site::url('admin/integrations/church-list')); ?>"><?php echo $esc(I18n::t('ourplace.setup_link')); ?></a></p>
<?php else: ?>
    <p><?php echo $esc(I18n::t($page['self'] === true ? 'ourplace.intro_self' : 'ourplace.intro_belongs')); ?></p>
    <ol class="mb-4" data-our-place="chain" style="overflow-wrap:anywhere">
        <?php
        $last = count($page['chain']) - 1;
        foreach ($page['chain'] as $i => $step):
            $label = I18n::t('ourplace.kind.' . $step['kind']);
            // An unknown kind shows the name with no label.
            $label = str_starts_with($label, 'ourplace.') === true ? '' : $label;
            $ours  = $page['self'] === true && $i === $last;
            ?>
            <li class="mb-2">
                <strong><?php echo $esc($step['name']); ?></strong>
                <?php if ($label !== ''): ?><span class="text-secondary">&mdash; <?php echo $esc($label); ?></span><?php endif; ?>
                <?php if ($ours === true): ?><span class="badge bg-primary ms-1"><?php echo $esc(I18n::t('ourplace.thatisus')); ?></span><?php endif; ?>
            </li>
        <?php endforeach; ?>
        <?php if ($page['self'] === false): ?>
            <li class="mb-2">
                <strong><?php echo $esc($page['ourName']); ?></strong>
                <span class="badge bg-primary ms-1"><?php echo $esc(I18n::t('ourplace.thatisus')); ?></span>
            </li>
        <?php endif; ?>
    </ol>
    <p class="small text-secondary" data-our-place="source">
        <?php
        if ($page['lastSuccessUtc'] !== null) {
            $local = (new DateTimeImmutable($page['lastSuccessUtc'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(Site::timezone()));
            echo $esc(I18n::t('ourplace.source', ['date' => I18n::formatDate($local->format('Y-m-d'), 'long')]));
        }
        if ($page['stale'] === true) {
            echo ' ' . $esc(I18n::t('ourplace.stale'));
        }
        ?>
    </p>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
