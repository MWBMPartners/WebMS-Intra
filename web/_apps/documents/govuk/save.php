<?php
// Path: _apps/documents/govuk/save.php
/**
 * -----------------------------------------------------------------------------
 * Documents — add the chosen GOV.UK page 🇬🇧 (D-291, D-292; package U3)
 * -----------------------------------------------------------------------------
 * Receives only a path (and an optional category). `GovUkDocuments::add()` asks
 * GOV.UK about that path and takes the title, description and date from GOV.UK's
 * own answer: nothing the form carries is stored as GOV.UK's words. An
 * administrator only, a form token, and the same on/off rule as every other use of
 * the service. Only the fact that a page was added is logged: never its address,
 * title or what was typed.
 *
 * @package   Portal\Documents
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
use Portal\Core\GovUkDocuments;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() !== true) {
    Router::renderError(403);
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$path       = is_string($_POST['path'] ?? null) === true ? (string) $_POST['path'] : '';
$categoryId = is_string($_POST['categoryID'] ?? null) === true && ctype_digit((string) $_POST['categoryID']) === true && (string) $_POST['categoryID'] !== '' ? (int) $_POST['categoryID'] : null;
$result     = GovUkDocuments::add($mysqli, Site::id(), (int) ($_SESSION['user_id'] ?? 0), $path, $categoryId);

if ($result['ok'] === true) {
    Logger::activity('DocumentLinked', 'Added a GOV.UK page to the library', (int) ($_SESSION['user_id'] ?? 0));
} else {
    Logger::activity('DocumentLinkRefused', 'A GOV.UK page was not added to the library');
}
$_SESSION['flash_msg']  = $result['sentence'];
$_SESSION['flash_type'] = $result['ok'] === true ? 'success' : 'danger';
header('Location: ' . Site::url($result['ok'] === true ? 'documents' : 'documents/govuk'), true, 302);
exit();
