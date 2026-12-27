<?php
// Path: _apps/documents/govuk/recheck.php
/**
 * -----------------------------------------------------------------------------
 * Documents — "Check for changes" on a GOV.UK page 🇬🇧 (D-291, D-292; package U3)
 * -----------------------------------------------------------------------------
 * Asks GOV.UK again about ONE stored GOV.UK page and keeps the answer
 * (`GovUkDocuments::recheck()`): unchanged, changed, withdrawn, moved, or no
 * longer there. A check that fails keeps the old details. Pressed by an
 * administrator only; nothing does it by itself. Only the document's number is
 * logged, with one word.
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

$documentId = is_string($_POST['documentID'] ?? null) === true && ctype_digit((string) $_POST['documentID']) === true ? (int) $_POST['documentID'] : 0;
$result     = GovUkDocuments::recheck($mysqli, Site::id(), $documentId);

Logger::activity('GovUkPageChecked', 'Checked GOV.UK page ' . $documentId . ': ' . ($result['state'] === '' ? 'no answer' : $result['state']));
$_SESSION['flash_msg']  = $result['sentence'];
$_SESSION['flash_type'] = $result['ok'] === true ? ($result['state'] === GovUkDocuments::STATE_LIVE ? 'success' : 'warning') : 'danger';
header('Location: ' . Site::url('documents'), true, 302);
exit();
