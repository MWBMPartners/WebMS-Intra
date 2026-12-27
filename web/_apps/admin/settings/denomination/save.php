<?php
// Path: _apps/admin/settings/denomination/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Save the denomination, preview and apply its offers 💾 (D-294, D-295)
 * -----------------------------------------------------------------------------
 * Three actions, all for this organisation only:
 *   choose   store (or, for "Not specified", remove) the denomination word.
 *            Nothing else happens, and nothing already added is removed.
 *   preview  leave a list of the ticked offers for the page to show as
 *            "already there / will be added". Writes nothing.
 *   apply    add what is missing for each ticked offer, through
 *            Denominations::applyOffer(). A second press adds nothing.
 *
 * Order: administrator, POST, form token, church-type organisation, then the
 * action. A posted offer is judged against the STORED denomination's own offers
 * (never against what the form says), so nothing outside the list can be applied.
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
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$back = Site::url('admin/settings/denomination');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $back);
    exit();
}

if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    $_SESSION['flash_msg']  = 'Invalid or expired form token. Nothing was changed. Please try again.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . $back);
    exit();
}

if (Denominations::isChurchOrganisation() === false) {
    $_SESSION['flash_msg']  = 'This installation is not set up as a church, so no denomination can be chosen. Nothing was changed.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . $back);
    exit();
}

$siteId = Site::id();
$userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
$action = is_string($_POST['action'] ?? null) ? (string) $_POST['action'] : '';

if ($action === 'choose') {
    $word = is_string($_POST['denomination'] ?? null) ? (string) $_POST['denomination'] : '';
    $r    = Denominations::choose($mysqli, $siteId, $word);
    if ($r['ok'] === true) {
        Logger::activity('DenominationChosen', 'The organisation\'s denomination was set to ' . $word, $userId);
    }
    $_SESSION['flash_msg']  = $r['message'];
    $_SESSION['flash_type'] = $r['ok'] === true ? 'success' : 'danger';
    header('Location: ' . $back);
    exit();
}

if ($action === 'preview' || $action === 'apply') {
    $chosen = Denominations::chosen($mysqli, $siteId);
    $known  = Denominations::offersFor($chosen);
    // Only ids the stored choice really offers, each once; anything else is dropped.
    $ids = [];
    $raw = $_POST['offers'] ?? [];
    foreach (is_array($raw) === true ? $raw : [] as $id) {
        if (is_string($id) === true && array_key_exists($id, $known) === true && in_array($id, $ids, true) === false) {
            $ids[] = $id;
        }
    }
    if (count($ids) === 0) {
        $_SESSION['flash_msg']  = 'Nothing was ticked, so nothing was changed.';
        $_SESSION['flash_type'] = 'warning';
        header('Location: ' . $back);
        exit();
    }

    if ($action === 'preview') {
        $_SESSION['denomination_preview'] = $ids;
        header('Location: ' . $back);
        exit();
    }

    $added = [];
    try {
        foreach ($ids as $id) {
            $r     = Denominations::applyOffer($mysqli, $siteId, $chosen, $id);
            $added = array_merge($added, $r['added']);
        }
    } catch (\Throwable $e) {
        $_SESSION['flash_msg']  = 'That could not be added, and what you ticked was not completed. Nothing already there was changed.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . $back);
        exit();
    }
    Logger::activity('DenominationOffersApplied', 'Added ' . count($added) . ' item(s) from the denomination offers', $userId);
    $_SESSION['flash_msg']  = count($added) > 0
        ? 'Added: ' . implode(', ', $added) . '.'
        : 'You already had everything these would add, so nothing was added.';
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . $back);
    exit();
}

$_SESSION['flash_msg']  = 'Unknown action.';
$_SESSION['flash_type'] = 'danger';
header('Location: ' . $back);
exit();
