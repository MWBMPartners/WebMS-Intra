<?php
// Path: _apps/admin/integrations/church-list/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — the church organisation list: every button ⛪ (D-298)
 * -----------------------------------------------------------------------------
 * WHO may press what: an administrator of THIS organisation, for their own
 * organisation only; `withhold` and `release` a global administrator (they
 * decide for everybody). The accepted chain is built by the server from its own
 * copy, never from the form. The activity log carries the body's code and a
 * fixed word only.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ChurchList;
use Portal\Core\EventVisibility;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
$db     = $mysqli;
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
if (EventVisibility::isAdminOfSite($db, $userId, $siteId) !== true) {
    Router::renderError(403);
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$back = Site::url('admin/integrations/church-list');
$done = static function (string $text, string $type) use ($back): never {
    $_SESSION['flash_msg']  = $text;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $back, true, 302);
    exit();
};
$post   = static fn (string $k): string => is_string($_POST[$k] ?? null) === true ? (string) $_POST[$k] : '';
$action = $post('action');

/** What a check said, in words. */
$checkWords = static function (string $word): array {
    return match ($word) {
        'ok'          => ['The list was fetched.', 'success'],
        'too-soon'    => ['The list was asked for less than an hour ago, so it was not asked again.', 'info'],
        'not-allowed' => ['The list cannot be used here now, so nothing was asked.', 'danger'],
        default       => ['The list could not be fetched just now. The earlier copy, if any, is kept, and it is asked again later.', 'warning'],
    };
};

if ($action === 'enable' || $action === 'disable') {
    $result = ChurchList::setEnabled($db, $siteId, $action === 'enable');
    if ($result === 'withheld') {
        Logger::activity('ChurchList', 'refused: withheld', $userId);
        $done('Whoever runs this installation has withheld this list, so it cannot be switched on here. Nothing was changed.', 'danger');
    }
    if ($result === 'not-church') {
        Logger::activity('ChurchList', 'refused: not a church', $userId);
        $done('This list is offered to churches only, and this organisation is set up as another kind. Nothing was changed.', 'danger');
    }
    if ($result !== 'saved') {
        $done('That could not be saved, so nothing was changed.', 'danger');
    }
    Logger::activity('ChurchList', $action === 'enable' ? 'switched on' : 'switched off', $userId);
    if ($action === 'disable') {
        $done('The list is off for this organisation. Your choice is kept until you remove it.', 'success');
    }
    // With no copy yet, ask at once (rule 4).
    $state = ChurchList::state($db);
    if ($state !== null && $state['count'] === 0) {
        [$text, $type] = $checkWords(ChurchList::checkNow($db, $siteId));
        $done('The list is on for this organisation. ' . $text, $type);
    }
    $done('The list is on for this organisation.', 'success');
}

if ($action === 'withhold' || $action === 'release') {
    if (App::isRootAdmin() === false) {
        Logger::activity('ChurchList', 'refused: only a global administrator may withhold', $userId);
        $done('That applies to every organisation on this installation, so only a global administrator can do it. Nothing was changed.', 'danger');
    }
    if (ChurchList::setWithheld($db, $action === 'withhold') !== true) {
        $done('That could not be saved, so nothing was changed.', 'danger');
    }
    Logger::activity('ChurchList', $action === 'withhold' ? 'withheld' : 'released', $userId);
    $done($action === 'withhold' ? 'The list is withheld: no organisation here can use it.' : 'The list is no longer withheld. Each organisation still chooses for itself.', 'success');
}

if ($action === 'check-now') {
    $word = ChurchList::checkNow($db, $siteId);
    Logger::activity('ChurchList', 'check: ' . $word, $userId);
    [$text, $type] = $checkWords($word);
    $done($text, $type);
}

if ($action === 'accept') {
    $code   = $post('code');
    $result = ChurchList::accept($db, $siteId, $code, $post('kind'));
    if ($result !== 'saved') {
        Logger::activity('ChurchList', 'choice refused: ' . $result, $userId);
        $done(match ($result) {
            'not-allowed' => 'The list cannot be used here now, so nothing was changed.',
            'not-self'    => 'Only a conference, union or similar body can be "us". Nothing was changed.',
            default       => 'That choice is not in the list, so nothing was changed.',
        }, 'danger');
    }
    // The code is six letters or digits: chainFor() has already proved that.
    Logger::activity('ChurchList', 'chose ' . $code, $userId);
    // Choosing again keeps the "Show members" tick, so say which is true.
    $done((ChurchList::match($db, $siteId)['showMembers'] ?? false) === true
        ? 'Saved. Members can see the page, so they see this choice now.'
        : 'Saved. Members see nothing until you press "Show members this page".', 'success');
}

if ($action === 'keep-ours') {
    $result = ChurchList::keepOurs($db, $siteId);
    if ($result !== 'saved') {
        $done('There was nothing to keep, so nothing was changed.', 'danger');
    }
    Logger::activity('ChurchList', 'kept our choice', $userId);
    $done('Kept. You will be asked again if the list changes differently.', 'success');
}

if ($action === 'show-members' || $action === 'hide-members') {
    $result = ChurchList::setShowMembers($db, $siteId, $action === 'show-members');
    if ($result !== 'saved') {
        $done('That could not be done: choose where you belong first, and check the list is on.', 'danger');
    }
    Logger::activity('ChurchList', $action === 'show-members' ? 'shown to members' : 'hidden from members', $userId);
    $done($action === 'show-members' ? 'Members can now see the page.' : 'Members can no longer see the page.', 'success');
}

if ($action === 'remove') {
    if (ChurchList::remove($db, $siteId) !== 'saved') {
        $done('That could not be removed.', 'danger');
    }
    Logger::activity('ChurchList', 'removed our choice', $userId);
    $done('Your choice was removed.', 'success');
}

$done('That request was not understood. Nothing was changed.', 'danger');
