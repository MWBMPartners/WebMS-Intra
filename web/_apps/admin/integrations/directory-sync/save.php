<?php
// Path: _apps/admin/integrations/directory-sync/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Directory sync: save 💾
 * -----------------------------------------------------------------------------
 * Named by the posted `action`: `set_mode` (off, preview or on), `set_create` (whether a run's report may offer to make accounts), `set_grace` (hours to wait before a switch-off), `set_cap` (the
 * most people one run may switch off, 1 to the maximum), `set_provider` (which
 * company directory: Microsoft or Google, D-260) and `set_nightly` (also run by
 * itself every night, D-260; read only when the form's marker arrived, because an
 * unticked box sends nothing and "nothing" must never be read as "off"). Any
 * administrator of the open organisation may do both: the choices are this
 * organisation's OWN row. A refusal is told in words and nothing is saved.
 * Activity records carry fixed words and numbers only.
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
use Portal\Core\DirectorySync;
use Portal\Core\InstallationSettings;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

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

$redirect = Site::url('admin/integrations/directory-sync');
$actorId  = isset($_SESSION['user_id']) === true ? (int) $_SESSION['user_id'] : 0;
$siteId   = Site::id();
$db       = App::db();

/** Back to the page with a message. */
$finish = static function (string $message, string $type) use ($redirect): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $redirect, true, 302);
    exit();
};

/** Only a string that ARRIVED counts (a list sent as a field is refused, never read as empty). */
$field = static function (string $name): ?string {
    return (array_key_exists($name, $_POST) === true && is_string($_POST[$name]) === true) ? $_POST[$name] : null;
};

$action = $field('action') ?? '';

// 🔐 With shared installation-wide details only a global administrator may change this.
//    Which details: the directory the organisation uses now, or, when choosing a
//    different one, the one being chosen.
$stateNow = DirectorySync::stateFor($db, $siteId);
$provider = $stateNow['provider'];
if ($action === 'set_provider') {
    $chosen = $field('provider');
    if ($chosen === DirectorySync::PROVIDER_MS || $chosen === DirectorySync::PROVIDER_GOOGLE) {
        $provider = $chosen;
    }
}
$source = DirectorySync::sourceFor($provider, is_array($SETTINGS ?? null) === true ? $SETTINGS : [], InstallationSettings::layer());
$refusal = DirectorySync::whyNotAllowed($source, App::isRootAdmin(), $provider);
if ($refusal !== null) {
    $finish('Nothing was saved. ' . $refusal, 'warning');
}

if ($action === 'set_mode') {
    $mode = $field('mode');
    if ($mode === null || DirectorySync::saveMode($db, $siteId, $mode) === false) {
        $finish('Nothing was saved: that is not one of the choices offered.', 'warning');
    }
    Logger::activity(
        'DirectorySyncModeChanged',
        'Directory sync for organisation #' . $siteId . ' set to ' . $mode,
        $actorId > 0 ? $actorId : null
    );
    if ($mode === DirectorySync::MODE_ON) {
        $finish('Saved. Directory sync is on. Nothing happens until you press Run now (a night-time run only acts after you have done that once), and then people the directory says are switched off are switched off here, up to your limit.', 'success');
    }
    if ($mode === DirectorySync::MODE_PREVIEW) {
        $finish('Saved. Preview is on: Run now reads your people list and shows what it WOULD do, and changes nobody\'s access.', 'success');
    }
    $finish('Saved. Directory sync is off. People already switched off by it stay switched off until you switch them back on in Admin, Users.', 'success');
}

if ($action === 'set_provider') {
    $chosen = $field('provider');
    if ($chosen === null || DirectorySync::saveProvider($db, $siteId, $chosen) === false) {
        $finish('Nothing was saved: that is not one of the choices offered.', 'warning');
    }
    Logger::activity(
        'DirectorySyncProviderChanged',
        'Directory sync for organisation #' . $siteId . ' now compares with ' . $chosen,
        $actorId > 0 ? $actorId : null
    );
    $finish('Saved. This sync now compares with ' . DirectorySync::providerName($chosen) . '. If you changed it, the sync has forgotten who it had seen, and an On sync is back on Preview: press Run now to see the first read.', 'success');
}

if ($action === 'set_nightly') {
    // An unticked box sends nothing at all, so only a form that says it was drawn may switch it off.
    if ($field('nightlyShown') !== '1') {
        $finish('Nothing was saved: the form did not say what to do.', 'warning');
    }
    $on = $field('nightly') === '1';
    DirectorySync::saveNightly($db, $siteId, $on);
    Logger::activity(
        'DirectorySyncNightlyChanged',
        'Directory sync for organisation #' . $siteId . ': the nightly run is now ' . ($on === true ? 'on' : 'off'),
        $actorId > 0 ? $actorId : null
    );
    $finish($on === true
        ? 'Saved. While the sync is on Preview or On it also runs by itself every night, once your host\'s scheduler calls the job (Admin, Scheduled jobs).'
        : 'Saved. The sync no longer runs by itself at night. You can still press Run now.', 'success');
}

if ($action === 'set_grace') {
    $hours = DirectorySync::graceFrom($field('graceHours') ?? '');
    if ($hours === null) {
        $finish('Nothing was saved: the waiting time must be a whole number of hours from 0 to ' . DirectorySync::MAX_GRACE_HOURS . '.', 'warning');
    }
    DirectorySync::saveGrace($db, $siteId, $hours);
    Logger::activity(
        'DirectorySyncGraceChanged',
        'Directory sync waiting time for organisation #' . $siteId . ' set to ' . $hours . ' hours',
        $actorId > 0 ? $actorId : null
    );
    $finish($hours === 0
        ? 'Saved. Somebody the directory says is gone is now switched off by the next run that sees it.'
        : 'Saved. Somebody the directory says is gone is switched off only after runs in On mode have seen them gone for ' . $hours . ' hours.', 'success');
}

if ($action === 'set_create') {
    // An unticked box sends nothing at all, so only a form that says it was drawn may switch it off.
    if ($field('createShown') !== '1') {
        $finish('Nothing was saved: the form did not say what to do.', 'warning');
    }
    $on = $field('createAccounts') === '1';
    DirectorySync::saveCreateAccounts($db, $siteId, $on);
    Logger::activity(
        'DirectorySyncCreateChanged',
        'Directory sync for organisation #' . $siteId . ': the Create accounts button is now ' . ($on === true ? 'on' : 'off'),
        $actorId > 0 ? $actorId : null
    );
    $finish($on === true
        ? 'Saved. After a hand run, the report offers a "Create accounts" button for the people in your directory who have no account anywhere on the portal. Nothing is made until a person presses it.'
        : 'Saved. The report no longer offers to create accounts.', 'success');
}

if ($action === 'set_cap') {
    $cap = DirectorySync::capFrom($field('cap') ?? '');
    if ($cap === null) {
        $finish('Nothing was saved: the limit must be a whole number from 1 to ' . DirectorySync::MAX_CAP . '.', 'warning');
    }
    DirectorySync::saveCap($db, $siteId, $cap);
    Logger::activity(
        'DirectorySyncCapChanged',
        'Directory sync limit for organisation #' . $siteId . ' set to ' . $cap,
        $actorId > 0 ? $actorId : null
    );
    $finish('Saved. One run will switch off at most ' . $cap . ' people.', 'success');
}

$finish('Nothing was saved: the form did not say what to do.', 'warning');
