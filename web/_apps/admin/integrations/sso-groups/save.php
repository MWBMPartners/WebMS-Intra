<?php
// Path: _apps/admin/integrations/sso-groups/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — sign-in groups: save 💾
 * -----------------------------------------------------------------------------
 * One handler for the things the Sign-in groups page can do, named by the
 * posted `action`: `set_mode` (off, preview or on, for Microsoft), `set_absent`
 * (what a sign-in with no group list means), `add_mapping` and
 * `delete_mapping`, and the two Google ones (D-260): `set_mode_google` and
 * `add_mapping_google`. A Google rule names the group by its e-mail address.
 * With the installation's SHARED Google key only a global administrator may
 * switch Google groups on (same rule, same reason as directory sync, D-013).
 *
 * Any administrator of the open organisation may do all four: the settings are
 * the organisation's OWN rows (never the installation's), and a mapping can
 * only ever name a role that `SsoGroupRoles::whyRoleNotMappable()` allows —
 * never one that opens the public-website set-up (D-093), an erasure review or
 * account merging, and never a global administrator (not a role at all).
 *
 * Every refusal is told in words and nothing is saved. Activity records carry
 * fixed words and numbers only: a group's typed name and a role's label are
 * never written there.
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
use Portal\Core\GoogleDirectory;
use Portal\Core\InstallationSettings;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\SsoGroupRoles;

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

$redirect = Site::url('admin/integrations/sso-groups');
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

// 🏢 The installation's own say (D-263). Only a GLOBAL administrator may change
//    it; while it says no, an organisation may still switch its own groups OFF
//    but never to preview or on (the reading side, `modeFor()`, agrees).
if ($action === 'set_installation_allowed') {
    if (App::isRootAdmin() === false) {
        $finish('Nothing was saved. Only a global administrator can change this.', 'warning');
    }
    $allow = $field('allowed') === '1';
    SsoGroupRoles::saveInstallationAllowed($db, $allow);
    Logger::activity('SsoGroupRolesInstallationChoice', 'Sign-in groups ' . ($allow === true ? 'allowed' : 'forbidden') . ' for every organisation on this installation', $actorId > 0 ? $actorId : null);
    $finish($allow === true
        ? 'Saved. Each organisation may use sign-in groups if its own administrator turns them on.'
        : 'Saved. No organisation can use sign-in groups now. Roles already given stay as they are, and each organisation\'s own choice is kept for if you allow it again.', 'success');
}
if (($action === 'set_mode' || $action === 'set_mode_google') && SsoGroupRoles::installationAllows() === false
    && in_array($field('mode'), [SsoGroupRoles::MODE_PREVIEW, SsoGroupRoles::MODE_ON], true) === true) {
    $finish('Nothing was saved. The administrator of the whole installation has switched sign-in groups off for every organisation.', 'warning');
}

if ($action === 'set_mode') {
    $mode = $field('mode');
    if ($mode !== SsoGroupRoles::MODE_OFF && $mode !== SsoGroupRoles::MODE_PREVIEW && $mode !== SsoGroupRoles::MODE_ON) {
        $finish('Nothing was saved: that is not one of the choices offered.', 'warning');
    }
    SsoGroupRoles::saveOwnSetting($db, $siteId, SsoGroupRoles::KEY_MODE, $mode);
    // A new choice makes any earlier "would change" list out of date.
    $clear = $db->prepare("DELETE FROM `tblSsoGroupRoleGrant` WHERE `siteID` = ? AND `state` IN ('would_add', 'would_remove')");
    $clear->bind_param('i', $siteId);
    $clear->execute();
    $clear->close();
    Logger::activity(
        'SsoGroupRolesModeChanged',
        'Sign-in groups for organisation #' . $siteId . ' set to ' . $mode,
        $actorId > 0 ? $actorId : null
    );
    if ($mode === SsoGroupRoles::MODE_ON) {
        $finish('Saved. From now on, each person\'s roles are lined up with their Microsoft groups when they sign in with Microsoft.', 'success');
    }
    if ($mode === SsoGroupRoles::MODE_PREVIEW) {
        $finish('Saved. Preview is on: as people sign in with Microsoft the portal writes down what it WOULD change, and changes nothing.', 'success');
    }
    $finish('Saved. Sign-in groups are off. Roles already given by a group stay as they are until you turn this on again or remove them yourself.', 'success');
}

// 🔑👥 Google (D-260): its own mode and its own rules, in the same tables with provider 'google'.
if ($action === 'set_mode_google' || $action === 'add_mapping_google') {
    $gSource = GoogleDirectory::credentialSource(is_array($SETTINGS ?? null) === true ? $SETTINGS : [], InstallationSettings::layer());
    $gRefusal = DirectorySync::whyNotAllowed($gSource, App::isRootAdmin(), DirectorySync::PROVIDER_GOOGLE);
    if ($gRefusal !== null) {
        $finish('Nothing was saved. ' . $gRefusal, 'warning');
    }
}

if ($action === 'set_mode_google') {
    $mode = $field('mode');
    if ($mode !== SsoGroupRoles::MODE_OFF && $mode !== SsoGroupRoles::MODE_PREVIEW && $mode !== SsoGroupRoles::MODE_ON) {
        $finish('Nothing was saved: that is not one of the choices offered.', 'warning');
    }
    if ($mode !== SsoGroupRoles::MODE_OFF && GoogleDirectory::credentials(is_array($SETTINGS ?? null) === true ? $SETTINGS : []) === null) {
        $finish('Nothing was saved: the Google service account is not set up yet. Do that first on Admin, Integrations, Google directory.', 'warning');
    }
    SsoGroupRoles::saveOwnSetting($db, $siteId, SsoGroupRoles::KEY_MODE_GOOGLE, $mode);
    // Only Google's own "would change" notes are out of date now.
    $clear = $db->prepare("DELETE FROM `tblSsoGroupRoleGrant` WHERE `siteID` = ? AND `provider` = ? AND `state` IN ('would_add', 'would_remove')");
    $gp = SsoGroupRoles::PROVIDER_GOOGLE;
    $clear->bind_param('is', $siteId, $gp);
    $clear->execute();
    $clear->close();
    Logger::activity(
        'SsoGroupRolesModeChanged',
        'Sign-in groups (Google) for organisation #' . $siteId . ' set to ' . $mode,
        $actorId > 0 ? $actorId : null
    );
    if ($mode === SsoGroupRoles::MODE_ON) {
        $finish('Saved. From now on, each person\'s roles are lined up with their Google groups when they sign in with Google.', 'success');
    }
    if ($mode === SsoGroupRoles::MODE_PREVIEW) {
        $finish('Saved. Preview is on: as people sign in with Google the portal writes down what it WOULD change, and changes nothing.', 'success');
    }
    $finish('Saved. Google groups are off. Roles already given by a Google group stay as they are until you turn this on again or remove them yourself.', 'success');
}

if ($action === 'set_absent') {
    $value = $field('absentMeansNone') === '1' ? '1' : '0';
    SsoGroupRoles::saveOwnSetting($db, $siteId, SsoGroupRoles::KEY_ABSENT, $value);
    Logger::activity(
        'SsoGroupRolesModeChanged',
        'Sign-in groups for organisation #' . $siteId . ': a sign-in with no group list ' . ($value === '1' ? 'now means the person is in no group' : 'now changes nothing'),
        $actorId > 0 ? $actorId : null
    );
    $finish('Saved.', 'success');
}

if ($action === 'add_mapping' || $action === 'add_mapping_google') {
    $isGoogle = $action === 'add_mapping_google';
    $groupRaw = $field('groupRef');
    $roleKey  = $field('roleKey');
    $label    = $field('groupLabel') ?? '';
    if ($groupRaw === null || $roleKey === null) {
        $finish('Nothing was saved: the group and the role are both needed.', 'warning');
    }
    $groupRef = $isGoogle === true ? GoogleDirectory::normaliseGroupRef($groupRaw) : SsoGroupRoles::normaliseGroupId($groupRaw);
    if ($groupRef === '' && $isGoogle === true) {
        $finish('Nothing was saved: that does not look like a group address. Use the group\'s e-mail address as Google shows it, like finance-team@yourdomain.org '
            . '(open the group in the Google Admin console, Directory, Groups).', 'warning');
    }
    if ($groupRef === '') {
        $finish('Nothing was saved: that does not look like a group ID. A group ID is made of letters and numbers in groups separated by dashes, '
            . 'like 0a1b2c3d-1111-2222-3333-444455556666. Open the group in Microsoft Entra and copy its "Object ID" (not its name).', 'warning');
    }
    $why = SsoGroupRoles::whyRoleNotMappable($db, $actorId, $siteId, $roleKey);
    if ($why !== '') {
        Logger::activity(
            'SsoGroupRolesRefused',
            'Refused: a sign-in group mapping to a role that may not be given automatically, in organisation #' . $siteId,
            $actorId > 0 ? $actorId : null
        );
        $finish('Nothing was saved. ' . $why, 'danger');
    }
    // A label is for the administrator's own memory: plain text, short, no control characters.
    $label = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $label));
    if (mb_strlen($label) > 150) {
        $label = mb_substr($label, 0, 150);
    }
    $labelOrNull = $label === '' ? null : $label;
    $prov        = $isGoogle === true ? SsoGroupRoles::PROVIDER_GOOGLE : SsoGroupRoles::PROVIDER_MS;
    $key         = \Portal\Core\Roles::normaliseKey($roleKey);

    $db->begin_transaction();
    try {
        $count = $db->prepare('SELECT COUNT(*) AS n FROM `tblSsoGroupRoleMap` WHERE `siteID` = ? FOR UPDATE');
        $count->bind_param('i', $siteId);
        $count->execute();
        $n = (int) ($count->get_result()->fetch_assoc()['n'] ?? 0);
        $count->close();
        if ($n >= SsoGroupRoles::MAX_MAPPINGS) {
            $db->rollback();
            $finish('Nothing was saved: this organisation already has the most rules it can keep (' . SsoGroupRoles::MAX_MAPPINGS . '). Remove one first.', 'warning');
        }
        $dup = $db->prepare('SELECT 1 FROM `tblSsoGroupRoleMap` WHERE `siteID` = ? AND `provider` = ? AND `groupRef` = ? AND `roleKey` = ? LIMIT 1');
        $dup->bind_param('isss', $siteId, $prov, $groupRef, $key);
        $dup->execute();
        $exists = $dup->get_result()->fetch_assoc() !== null;
        $dup->close();
        if ($exists === true) {
            $db->rollback();
            $finish('That group already gives that role here. Nothing was changed.', 'info');
        }
        $ins = $db->prepare(
            'INSERT INTO `tblSsoGroupRoleMap` (`siteID`, `provider`, `groupRef`, `groupLabel`, `roleKey`, `createdByID`) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $by = $actorId > 0 ? $actorId : null;
        $ins->bind_param('issssi', $siteId, $prov, $groupRef, $labelOrNull, $key, $by);
        $ins->execute();
        $ins->close();
        $db->commit();
    } catch (\Throwable $e) {
        try {
            $db->rollback();
        } catch (\Throwable $ignored) {
            // The connection is gone.
        }
        $finish('Nothing was saved: the rule could not be stored just now. Try again shortly.', 'danger');
    }
    Logger::activity(
        'SsoGroupRolesMappingAdded',
        'Added a sign-in group rule' . ($isGoogle === true ? ' (Google)' : '') . ' in organisation #' . $siteId,
        $actorId > 0 ? $actorId : null
    );
    $finish('Saved. Anybody in that group who signs in with ' . ($isGoogle === true ? 'Google' : 'Microsoft') . ' will be given the role, once sign-in groups are switched on for it.', 'success');
}

if ($action === 'delete_mapping') {
    $mapId = (int) ($field('mapID') ?? 0);
    if ($mapId <= 0) {
        $finish('Nothing was removed: that rule was not found.', 'warning');
    }
    $del = $db->prepare('DELETE FROM `tblSsoGroupRoleMap` WHERE `mapID` = ? AND `siteID` = ?');
    $del->bind_param('ii', $mapId, $siteId);
    $del->execute();
    $gone = $del->affected_rows;
    $del->close();
    if ($gone < 1) {
        $finish('Nothing was removed: that rule was not found.', 'warning');
    }
    Logger::activity(
        'SsoGroupRolesMappingRemoved',
        'Removed a sign-in group rule in organisation #' . $siteId,
        $actorId > 0 ? $actorId : null
    );
    $finish('Removed. Roles that rule already gave are taken away the next time each person signs in with Microsoft (when sign-in groups are on).', 'success');
}

$finish('Nothing was saved: the form did not say what to do.', 'warning');
