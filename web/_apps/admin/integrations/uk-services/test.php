<?php
// Path: _apps/admin/integrations/uk-services/test.php
/**
 * -----------------------------------------------------------------------------
 * Admin — UK government services: "Try it" 🧪 (D-291, plan U2)
 * -----------------------------------------------------------------------------
 * Calls the real library once, with a FIXED public example (an example postcode,
 * a fixed search), never this organisation's details, and flashes one sentence.
 * It is for an administrator of this organisation and is refused while the
 * service is switched off for it or withheld by the installation (nothing is
 * sent to an outside company unless the service is on).
 * The result is a sentence: no answer, key, postcode or address is shown, kept
 * or logged. If a real call fails, the sentence says so plainly.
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

$service = is_string($_POST['service'] ?? null) === true ? (string) $_POST['service'] : '';
$result  = UkGovServices::test($mysqli, Site::id(), $service);

// Only the service name (checked against the built list inside test()) and one word.
$logName = UkGovServices::isSwitchable($service) === true ? $service : 'unknown';
Logger::activity('UkServiceTried', $logName . ': ' . $result['word']);

$_SESSION['flash_msg']  = $result['sentence'];
$_SESSION['flash_type'] = $result['ok'] === true ? 'success' : 'danger';
header('Location: ' . Site::url('admin/integrations/uk-services') . '#svc-' . ($logName === 'unknown' ? '' : $logName), true, 302);
exit();
