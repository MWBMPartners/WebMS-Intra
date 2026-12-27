<?php
// Path: _apps/admin/integrations/uk-services/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — UK government services 🇬🇧 (D-291, D-292; plan U2)
 * -----------------------------------------------------------------------------
 * One page for the UK government services this portal can ask: what each is for
 * HERE, who contacts it, what is sent, what it costs, its limits, and a switch.
 * Every sentence about a service comes from the library's own catalogue
 * (`MWBM\UkServices\Catalogue`); this page writes none of its own about them.
 *
 * WHO. `App::isAdmin()`, like the Mailercloud page beside it. No new capability:
 * it decides what leaves the portal, which D-017 does not ask to be handed out.
 * Withholding a service for the whole installation, and letting organisations
 * use the installation's paid key, need a global administrator.
 *
 * OPENING THIS PAGE CONTACTS NOBODY. Only a button on it does, and only with
 * fixed public example data.
 *
 * KEYS. The Ordnance Survey key is kept on the Geocoding page (`OsKey`, sealed,
 * never shown again). This page says WHOSE key would be used and never shows it.
 *
 * We are not part of the government, and none of this is needed for the portal
 * to work. Nothing here may look official.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/291-uk-government-services-connection-area.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use MWBM\UkServices\Catalogue;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ConnectionSwitch;
use Portal\Core\OsKey;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\UkGovServices;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$db     = $mysqli;
$siteId = Site::id();
$isRoot = App::isRootAdmin() === true;
$esc    = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$csrf   = $esc(Auth::csrfToken());
$saveTo = Site::url('admin/integrations/uk-services/save');
$testTo = Site::url('admin/integrations/uk-services/test');
$sharesKey = UkGovServices::sharesKey($db) === true;

$pageTitle   = 'UK government services';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'UK government services' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-landmark me-2" aria-hidden="true"></i>UK government services</h1>
<p class="text-secondary">
    We are not part of the government, and none of this is needed for the portal to work. Every service
    below is <strong>off</strong> until an administrator of this organisation switches it on, and whoever runs
    this installation can withhold any of them for everybody. Opening this page contacts nobody; only the
    &ldquo;Try it&rdquo; buttons do, and they use a fixed public example, never this organisation&rsquo;s details.
    None of the services below is sent a member&rsquo;s details. The two Ordnance Survey services are sent this
    organisation&rsquo;s postcode, and only when somebody presses a button for it. If the organisation is run from
    somebody&rsquo;s home, that is the postcode of that home.
</p>
<p class="small text-secondary">
    Ordnance Survey keys are kept on the <a href="<?php echo $esc(Site::url('admin/integrations/geocoding#os-key')); ?>">Geocoding page</a>.
    These services have not yet been tried against the real government services from this installation: if
    &ldquo;Try it&rdquo; fails, the page says so plainly and nothing is kept.
</p>

<?php foreach (Catalogue::FAMILIES as $family): ?>
    <h2 class="h5 mt-4 mb-3"><?php echo $esc($family); ?></h2>
    <?php foreach (Catalogue::SERVICES as $key => $service): ?>
        <?php
        if ($service['family'] !== $family) {
            continue;
        }
        $facts = [
            ['What it does here', $service['usedFor']],
            ['What is sent', $service['sends']],
            ['About people', $service['aboutPeople']],
            ['Cost', $service['cost']],
            ['Limits', $service['limits']],
        ];
        $forms = [];
        $note  = '';
        if ($service['built'] !== true) {
            $card = [
                'id' => $key, 'name' => $service['name'], 'badge' => 'secondary',
                'state' => UkGovServices::stateWords(UkGovServices::STATE_NOT_BUILT),
                'facts' => [['Why not', $service['whyNot']], ['More', $service['detail']]],
                'note' => '', 'forms' => [],
            ];
            require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'connection-card.php';
            continue;
        }
        $state = UkGovServices::state($db, $siteId, $key);
        $why   = UkGovServices::whyNotAllowed($db, $siteId, $key);
        $isOn  = $why === null;
        if ($isOn === true) {
            $forms[] = ['action' => $saveTo, 'fields' => ['service' => $key, 'action' => 'disable'], 'label' => 'Switch off', 'class' => 'btn-outline-secondary'];
        } elseif ($why === ConnectionSwitch::WHY_OFF) {
            $forms[] = ['action' => $saveTo, 'fields' => ['service' => $key, 'action' => 'enable'], 'label' => 'Switch on for this organisation', 'class' => 'btn-primary'];
        }
        if ($service['needsKey'] === true) {
            $owner = UkGovServices::keyOwnerFor($db, $siteId, $key);
            $ownerWords = [
                OsKey::WHOSE_OWN          => 'This organisation\'s own key would be used.',
                OsKey::WHOSE_INSTALLATION => 'This installation\'s key would be used.',
                OsKey::WHOSE_PROBLEM      => 'This organisation\'s own key is stored but cannot be read. It is not replaced by the installation\'s key.',
                OsKey::WHOSE_NONE         => $key === 'osPlaces'
                    ? 'No key to use. This paid service uses only this organisation\'s own key' . ($sharesKey === true ? ' or the installation\'s shared key.' : ', unless the installation lets organisations use its key.')
                    : 'No key is set, here or for the installation.',
            ];
            $facts[] = ['Key', $ownerWords[$owner]];
        }
        if ($key === 'osPlaces') {
            $note = 'Asked only by a button, and at most ' . UkGovServices::OS_PLACES_PER_DAY . ' times a day for this organisation. Ordnance Survey\'s own page has its current price; check it before relying on the figure above.';
        }
        $forms[] = [
            'action' => $testTo, 'fields' => ['service' => $key], 'label' => 'Try it', 'class' => 'btn-outline-primary',
            'help' => $key === 'osPlaces'
                ? 'Asks about a fixed public example postcode, never this organisation\'s. This costs about 3p and counts towards today\'s ' . UkGovServices::OS_PLACES_PER_DAY . '.'
                : ($service['needsKey'] === true
                    ? 'Asks about a fixed public example postcode, never this organisation\'s.'
                    : 'Asks for a fixed public example. Nothing about this organisation is sent.'),
        ];
        if ($isRoot === true) {
            $withheld = ConnectionSwitch::isWithheld($db, UkGovServices::FAMILY, $key) === true;
            $forms[] = [
                'action' => $saveTo, 'fields' => ['service' => $key, 'action' => $withheld === true ? 'release' : 'withhold'],
                'label' => $withheld === true ? 'Stop withholding (every organisation may choose)' : 'Withhold from every organisation',
                'class' => 'btn-outline-danger',
            ];
            if ($key === 'osPlaces') {
                $forms[] = [
                    'action' => $saveTo, 'fields' => ['service' => $key, 'action' => $sharesKey === true ? 'share-off' : 'share-on'],
                    'label' => $sharesKey === true ? 'Stop sharing the installation\'s key for this service' : 'Let organisations use the installation\'s key for this service',
                    'class' => 'btn-outline-danger',
                    'help' => 'This service is paid for by whoever holds the key.',
                ];
            }
        }
        $badge = match ($state) {
            UkGovServices::STATE_ON => 'success',
            UkGovServices::STATE_NO_KEY => 'warning text-dark',
            UkGovServices::STATE_WITHHELD => 'danger',
            default => 'secondary',
        };
        $card = ['id' => $key, 'name' => $service['name'], 'badge' => $badge, 'state' => UkGovServices::stateWords($state), 'facts' => $facts, 'note' => $note, 'forms' => $forms];
        require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'connection-card.php';
        ?>
    <?php endforeach; ?>
<?php endforeach; ?>

<p class="small text-secondary">
    Contains public sector information licensed under the Open Government Licence v3.0. Ordnance Survey data
    would carry &ldquo;Contains OS data &copy; Crown copyright and database rights&rdquo; beside each result.
</p>
<a href="<?php echo $esc(Site::url('admin/integrations')); ?>" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i>Integrations</a>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
