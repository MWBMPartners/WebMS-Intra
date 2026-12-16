<?php
// Path: _apps/admin/settings/privacy-contact/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Save who is responsible for personal data 💾 (#1236)
 * -----------------------------------------------------------------------------
 * Writes privacy.controllerName, privacy.contactPerson and privacy.contactEmail
 * at the installation level, for a global administrator only: the same rule
 * the general Settings page applies to an installation-wide row.
 *
 * Everything is checked before anything is written, and a field that did not
 * ARRIVE is left alone rather than read as empty (#677). The three writes are
 * one transaction, so a refusal or a fault leaves all three as they were.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1236
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\PrivacyContact;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

if (App::isRootAdmin() === false) {
    Router::renderError(403);
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$back   = Site::url('admin/settings/privacy-contact');
$reject = static function (string $message) use ($back): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . $back, true, 302);
    exit();
};

$text = static function (string $field) use ($reject): ?string {
    if (array_key_exists($field, $_POST) === false) {
        return null;
    }
    $value = $_POST[$field];
    if (is_string($value) === false || mb_check_encoding($value, 'UTF-8') === false) {
        $reject('That could not be read, so nothing was saved. Please try again.');
    }

    return trim((string) preg_replace('/\s+/u', ' ', $value));
};

$writes = [];

$controllerName = $text('controllerName');
if ($controllerName !== null) {
    if (mb_strlen($controllerName) > 255) {
        $reject('The organisation\'s name is too long (255 characters at most). Nothing was saved.');
    }
    $writes['privacy.controllerName'] = $controllerName;
}

$email = $text('contactEmail');
if ($email !== null) {
    if ($email !== '' && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
        $reject('That does not look like an e-mail address, so nothing was saved. Check it, or leave the box empty.');
    }
    $writes['privacy.contactEmail'] = $email;
}

$siteId = Site::id();
$person = $text('contactPerson');
if ($person !== null && $person !== 'keep') {
    if ($person === 'none') {
        $writes[PrivacyContact::SETTING] = '';
    } elseif ($person === 'name') {
        $name = $text('contactName') ?? '';
        if ($name === '' || mb_strlen($name) > 150) {
            $reject('Type the contact person\'s name (150 characters at most), or choose another option. Nothing was saved.');
        }
        $writes[PrivacyContact::SETTING] = 'name:' . $name;
    } elseif (preg_match('/^(role|user):([1-9]\d{0,9})\z/', $person, $m) === 1) {
        // Only something this organisation's own form could have offered.
        $choices = PrivacyContact::choicesFor($mysqli, $siteId);
        $list    = $m[1] === 'role' ? $choices['roles'] : $choices['users'];
        if (in_array((int) $m[2], array_column($list, 'id'), true) === false) {
            $reject('That role or person is not one of this organisation\'s, so nothing was saved. Please choose again.');
        }
        $writes[PrivacyContact::SETTING] = $m[1] . ':' . $siteId . ':' . (int) $m[2];
    } else {
        $reject('Please choose a contact person from the list, or "Nobody by name". Nothing was saved.');
    }
}

$mysqli->begin_transaction();
try {
    foreach ($writes as $key => $value) {
        $find = $mysqli->prepare('SELECT `settingID` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL LIMIT 1 FOR UPDATE');
        $find->bind_param('s', $key);
        $find->execute();
        $row = $find->get_result()->fetch_assoc();
        $find->close();
        if ($row !== null) {
            $id   = (int) $row['settingID'];
            $stmt = $mysqli->prepare('UPDATE `tblSettings` SET `settingValue` = ?, `updatedAt` = NOW() WHERE `settingID` = ?');
            $stmt->bind_param('si', $value, $id);
        } else {
            $stmt = $mysqli->prepare('INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`, `updatedAt`) VALUES (?, ?, 0, NULL, NOW())');
            $stmt->bind_param('ss', $key, $value);
        }
        $stmt->execute();
        $stmt->close();
    }
    $mysqli->commit();
} catch (\Throwable $e) {
    $mysqli->rollback();
    $reject('The portal could not save that just now, so nothing was changed. Please try again.');
}

// Fixed words only: the record must not carry anybody's name or address.
Logger::activity('SettingsUpdated', 'Personal data contact details saved');

$_SESSION['flash_msg']  = 'Saved. The Privacy page now shows these details.';
$_SESSION['flash_type'] = 'success';
header('Location: ' . $back, true, 302);
exit();
