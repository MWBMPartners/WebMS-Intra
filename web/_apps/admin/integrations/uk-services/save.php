<?php
// Path: _apps/admin/integrations/uk-services/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — UK government services: the switches 🇬🇧 (D-291, plan U2)
 * -----------------------------------------------------------------------------
 * One handler for every button on the page. WHO may press what:
 *   enable, disable       an administrator, for THEIR OWN organisation only
 *   withhold, release,
 *   share-on, share-off   a global administrator (they decide for everybody)
 * A service marked not built is refused whatever is posted. Switching a service ON
 * is refused while the installation withholds it, and the refusal is recorded.
 * The activity log carries the service name and a word, never a postcode, a key
 * or anything typed.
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

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\UkGovServices;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$back = Site::url('admin/integrations/uk-services');
$done = static function (string $text, string $type) use ($back): never {
    $_SESSION['flash_msg']  = $text;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $back, true, 302);
    exit();
};

$service = is_string($_POST['service'] ?? null) === true ? (string) $_POST['service'] : '';
$action  = is_string($_POST['action'] ?? null) === true ? (string) $_POST['action'] : '';
$db      = $mysqli;

// A name that is not a built service is refused before anything else, so a made-up key never reaches a setting.
if (UkGovServices::isSwitchable($service) !== true) {
    Logger::activity('UkServiceRefused', 'Refused: a service that is not available was asked for');
    $done('That service is not available, so nothing was changed.', 'danger');
}

if ($action === 'enable' || $action === 'disable') {
    $result = UkGovServices::setEnabled($db, Site::id(), $service, $action === 'enable');
    if ($result === 'withheld') {
        Logger::activity('UkServiceRefused', 'Refused: ' . $service . ' is withheld by the installation');
        $done('Whoever runs this installation has withheld this service, so it cannot be switched on here. Nothing was changed.', 'danger');
    }
    if ($result !== 'saved') {
        $done('That could not be saved, so nothing was changed.', 'danger');
    }
    Logger::activity('UkServiceSwitched', $service . ' switched ' . ($action === 'enable' ? 'on' : 'off') . ' for organisation ' . Site::id());
    $done($action === 'enable' ? 'The service is on for this organisation.' : 'The service is off for this organisation.', 'success');
}

if ($action === 'withhold' || $action === 'release' || $action === 'share-on' || $action === 'share-off') {
    if (App::isRootAdmin() === false) {
        Logger::activity('UkServiceRefused', 'Refused: only a global administrator may withhold a service or share a key');
        $done('That applies to every organisation on this installation, so only a global administrator can do it. Nothing was changed.', 'danger');
    }
    if ($action === 'share-on' || $action === 'share-off') {
        if ($service !== 'osPlaces') {
            $done('That request was not understood. Nothing was changed.', 'danger');
        }
        if (UkGovServices::setSharesKey($db, $action === 'share-on') !== true) {
            $done('That could not be saved, so nothing was changed.', 'danger');
        }
        Logger::activity('UkServiceKeySharing', 'The installation\'s key for ' . $service . ' is now ' . ($action === 'share-on' ? 'shared' : 'not shared'));
        $done($action === 'share-on' ? 'Organisations without their own key may now use the installation\'s key for this paid service.' : 'This paid service now uses only each organisation\'s own key.', 'success');
    }
    if (UkGovServices::setWithheld($db, $service, $action === 'withhold') !== true) {
        $done('That could not be saved, so nothing was changed.', 'danger');
    }
    Logger::activity('UkServiceWithheld', $service . ' is now ' . ($action === 'withhold' ? 'withheld from' : 'open to') . ' every organisation');
    $done($action === 'withhold' ? 'The service is withheld: no organisation here can use it.' : 'The service is no longer withheld. Each organisation still chooses for itself.', 'success');
}

$done('That request was not understood. Nothing was changed.', 'danger');
