<?php
/**
 * web/_apps/settings/topic-access.php
 *
 * Saves the "Who can change these?" card of one topic page of Settings (#1240).
 *
 * Administrators only. Somebody who was handed a page can never hand it on.
 * The rules, in order:
 *   - an administrator of the organisation that is open, a POST, a valid form
 *     token, and a page that can be handed out at all;
 *   - where the installation has reserved the page, only a global
 *     administrator may change who has it;
 *   - "Remove" takes one named person off and does nothing else. Otherwise the
 *     ticked roles replace the organisation's set for this page, and the
 *     person chosen under "Add a person", if any, is added.
 *
 * Capabilities does all the storing and writes the activity records.
 *
 * @package Portal
 * @author  MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\InstallationSettings;
use Portal\Core\Logger;
use Portal\Core\Roles;
use Portal\Core\Router;
use Portal\Core\SettingsAccess;
use Portal\Core\Site;

if (App::isAdmin() === false) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        Logger::activity('SettingsAccessRefused', 'Refused: somebody who is not an administrator tried to change who can change settings', $_SESSION['user_id'] ?? null);
    }
    Router::renderError(403);
    return;
}

$settingsUrl = Site::url('settings');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $settingsUrl);
    exit();
}

$slug       = is_string($_POST['topic'] ?? null) === true ? $_POST['topic'] : '';
$capability = SettingsAccess::CAPABILITY[$slug] ?? null;
$back       = $capability === null ? $settingsUrl : $settingsUrl . '?topic=' . rawurlencode($slug);

$finish = static function (string $message, string $type) use ($back): void {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $back);
    exit();
};

if (Auth::verifyCsrf(is_string($_POST['csrf_token'] ?? null) === true ? $_POST['csrf_token'] : '') === false) {
    $finish('This page had been open for a while, so nothing was saved. Please try again.', 'danger');
}
if ($capability === null) {
    Logger::activity('SettingsAccessRefused', 'Refused: an attempt to hand out a part of Settings that cannot be handed out', $_SESSION['user_id'] ?? null);
    $finish('That page of Settings cannot be handed to anybody else. Nothing was changed.', 'danger');
}

$db      = App::db();
$siteId  = Site::id();
$actorId = (int) ($_SESSION['user_id'] ?? 0);
// A global administrator is not held by the installation's own reservation,
// so they are judged against a layer that reserves nothing.
$layer = App::isRootAdmin() === true ? [] : InstallationSettings::layerOrNull();

$whyNot = Capabilities::whyNotChangeable($capability, $layer);
if ($whyNot !== '') {
    Logger::activity('SettingsAccessRefused', 'Refused: capability "' . $capability . '" is reserved by the installation', $actorId);
    $finish($whyNot . ' Nothing was changed.', 'danger');
}
if (Capabilities::storageExists($db) === false) {
    $finish('The portal\'s database has not been upgraded yet, so this cannot be saved. A global administrator can run the upgrade from Admin, Upgrade.', 'danger');
}

$failed = 'That could not be saved. Please try again. If it keeps happening, check that the database upgrade has been run.';

if (isset($_POST['remove']) === true) {
    $outcome = Capabilities::revokeFromUser($db, $siteId, $capability, (int) (is_string($_POST['remove']) === true ? $_POST['remove'] : 0), $actorId, $layer);
    if ($outcome === 'ok') {
        $finish('Removed. They can no longer change these settings, unless one of their roles is ticked.', 'success');
    }
    $finish($outcome === 'unchanged' ? 'That person was not on the list, so nothing was changed.' : $failed, $outcome === 'unchanged' ? 'info' : 'danger');
}

// The ticked roles. A box that is not ticked is not sent, so no boxes at all
// means no roles, which for these pages is where they started.
$wanted = [];
foreach (is_array($_POST['roles'] ?? null) === true ? $_POST['roles'] : [] as $raw) {
    if (is_string($raw) === true && trim($raw) !== '') {
        $wanted[] = Roles::normaliseKey($raw);
    }
}
$wanted = array_values(array_unique($wanted));
sort($wanted);
$inForce = Capabilities::roleKeysInForce($db, $siteId, $capability);
sort($inForce);

if ($wanted !== $inForce) {
    $outcome = $wanted === []
        ? Capabilities::forget($db, $siteId, $capability, $actorId, $layer)
        : Capabilities::save($db, $siteId, $capability, $wanted, $actorId, $layer);
    if ($outcome === 'bad_role') {
        $finish('One of those roles is not one of ours, so nothing was changed. Reload the page and try again.', 'danger');
    }
    if ($outcome !== 'ok' && $outcome !== 'unchanged') {
        $finish($failed, 'danger');
    }
}

$add = is_string($_POST['add'] ?? null) === true ? (int) $_POST['add'] : 0;
if ($add > 0) {
    $outcome = Capabilities::grantToUser($db, $siteId, $capability, $add, $actorId, $layer);
    if ($outcome === 'not_a_member') {
        $finish('That person is not an active member here, so they were not added.', 'danger');
    }
    if ($outcome !== 'ok' && $outcome !== 'unchanged') {
        $finish($failed, 'danger');
    }
}

$finish('Saved.', 'success');
