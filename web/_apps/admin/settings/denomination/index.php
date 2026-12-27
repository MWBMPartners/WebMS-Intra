<?php
// Path: _apps/admin/settings/denomination/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Denomination ⛪ (D-294, D-295)
 * -----------------------------------------------------------------------------
 * A church-type organisation chooses its denomination here, then ticks what it
 * would like set up for it. Choosing alone changes NOTHING but one stored word;
 * every offer has its own tick box (all unticked), and the first press lists
 * what is "already there" and what "will be added", the second press adds.
 * Changing or clearing the choice later never removes anything.
 *
 * The choice is this organisation's OWN row (org.denomination); there is no
 * installation-wide row, so another organisation on the installation is never
 * affected. All the rules live in Portal\Core\Denominations.
 *
 * Shown only for a church-type organisation (Denominations::isChurchOrganisation()):
 * for any other type the page says why it is not offered and its save is refused.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Denominations;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$siteId   = Site::id();
$isChurch = Denominations::isChurchOrganisation();
$chosen   = Denominations::chosen($mysqli, $siteId);
$csrf     = htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8');
$h        = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

// A preview left by the save page: the offers whose "already there / will be
// added" lists are shown. Taken out of the session so a reload does not repeat it.
$previewIds = [];
if (isset($_SESSION['denomination_preview']) === true && is_array($_SESSION['denomination_preview']) === true) {
    foreach ($_SESSION['denomination_preview'] as $id) {
        if (is_string($id) === true) {
            $previewIds[] = $id;
        }
    }
}
unset($_SESSION['denomination_preview']);

$offers = $isChurch === true ? Denominations::offersFor($chosen) : [];
$day    = Denominations::worshipDay($mysqli, $siteId);

$pageTitle   = 'Denomination';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Denomination' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-church me-2"></i>Denomination</h1>

<?php if ($isChurch === false): ?>
    <div class="alert alert-info" data-denomination-not-church>
        This installation is set up for a different kind of organisation, so there is no denomination to choose.
        If that is a mistake, ask whoever runs the installation to change the organisation type.
    </div>
<?php else: ?>
    <p class="text-secondary">
        Tell the portal which kind of church you are and it can offer to set up a few things for you.
        Choosing a denomination changes nothing by itself. You decide below what, if anything, is added, and
        changing or clearing your choice later never removes anything that has been added.
    </p>

    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h5 mb-3">Your organisation's denomination</h2>
            <form method="post" action="<?php echo $h(Site::url('admin/settings/denomination/save')); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <input type="hidden" name="action" value="choose">
                <?php foreach (Denominations::offered() as $key => $d): ?>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="denomination" id="den_<?php echo $h((string) $key); ?>"
                               value="<?php echo $h((string) $key); ?>" <?php echo $chosen === $key ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="den_<?php echo $h((string) $key); ?>">
                            <strong><?php echo $h((string) $d['name']); ?></strong>
                            <?php if ((string) $d['about'] !== ''): ?>
                                <span class="d-block small text-muted"><?php echo $h((string) $d['about']); ?></span>
                            <?php endif; ?>
                        </label>
                    </div>
                <?php endforeach; ?>
                <button type="submit" class="btn btn-primary mt-2"><i class="fa-solid fa-floppy-disk me-1"></i>Save</button>
            </form>
            <p class="small text-muted mt-3 mb-0">
                Day of worship set for your organisation:
                <strong data-worship-day><?php echo $day === null ? 'not set' : $h(Denominations::dayName($day)); ?></strong>.
            </p>
        </div>
    </div>

    <?php if (count($offers) > 0): ?>
        <div class="card mb-4" data-denomination-offers>
            <div class="card-body">
                <h2 class="h5 mb-1">What we can set up for you</h2>
                <p class="small text-muted">
                    Nothing here is ticked. Tick what you want and press the button: you will see what is already there
                    and what would be added, and then confirm. Anything you already have is left exactly as it is.
                </p>
                <form method="post" action="<?php echo $h(Site::url('admin/settings/denomination/save')); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                    <input type="hidden" name="action" value="preview">
                    <?php foreach ($offers as $offerId => $offer): ?>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="offers[]" id="off_<?php echo $h((string) $offerId); ?>"
                                   value="<?php echo $h((string) $offerId); ?>">
                            <label class="form-check-label" for="off_<?php echo $h((string) $offerId); ?>">
                                <?php echo $h((string) $offer['label']); ?>
                            </label>
                        </div>
                    <?php endforeach; ?>
                    <button type="submit" class="btn btn-outline-primary mt-2">Show me what would be added</button>
                </form>
            </div>
        </div>

        <?php if (count($previewIds) > 0): ?>
            <div class="card mb-4 border-primary" data-denomination-preview>
                <div class="card-body">
                    <h2 class="h5 mb-3">This is what would happen</h2>
                    <form method="post" action="<?php echo $h(Site::url('admin/settings/denomination/save')); ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="action" value="apply">
                        <?php $anythingToAdd = false; ?>
                        <?php foreach ($previewIds as $offerId):
                            if (array_key_exists($offerId, $offers) === false) {
                                continue;
                            }
                            $p = Denominations::preview($mysqli, $siteId, $chosen, $offerId);
                            if (count($p['missing']) > 0) {
                                $anythingToAdd = true;
                            } ?>
                            <input type="hidden" name="offers[]" value="<?php echo $h($offerId); ?>">
                            <h3 class="h6"><?php echo $h($p['label']); ?></h3>
                            <p class="mb-1 small"><strong>Already there:</strong>
                                <?php echo count($p['present']) > 0 ? $h(implode(', ', $p['present'])) : 'nothing'; ?></p>
                            <p class="mb-3 small"><strong>Will be added:</strong>
                                <?php echo count($p['missing']) > 0 ? $h(implode(', ', $p['missing'])) : 'nothing'; ?></p>
                        <?php endforeach; ?>
                        <?php if ($anythingToAdd === true): ?>
                            <button type="submit" class="btn btn-primary">Add these now</button>
                        <?php else: ?>
                            <p class="mb-0">You already have everything these would add, so there is nothing to do.</p>
                        <?php endif; ?>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($chosen === 'catholic'): ?>
        <p class="small text-muted">
            A calendar of Catholic feast days, for five countries, is set up separately and stays off until you choose it:
            <a href="<?php echo $h(Site::url('admin/calendar/liturgical')); ?>">Admin, Calendar, Catholic liturgical calendar</a>.
        </p>
    <?php endif; ?>

    <?php if ($chosen === 'sda'): ?>
        <p class="small text-muted">
            The church's own list of its organisations can show where this church sits. It stays off until you choose it:
            <a href="<?php echo $h(Site::url('admin/integrations/church-list')); ?>">Admin, Integrations, Church list</a>.
        </p>
        <p class="small text-muted">
            Sabbath quiet hours (no messages from Friday to Saturday sunset) are one switch for the whole installation,
            so they are never switched on from here. They are set at
            <a href="<?php echo $h(Site::url('admin/settings/sabbath')); ?>">Admin, Settings, Sabbath</a>.
        </p>
    <?php endif; ?>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
