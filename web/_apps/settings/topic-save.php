<?php
/**
 * web/_apps/settings/topic-save.php
 *
 * Saves one topic page of the Settings area (#1240).
 *
 * The rules, in order:
 *   - an administrator, or somebody this topic page has been handed to
 *     (SettingsAccess), a POST and a valid form token;
 *   - only the settings that are questions on the posted topic are looked at,
 *     whatever else the form carries. For somebody who is not an
 *     administrator that is narrower still, the page's hand-out list, and a
 *     form naming any other setting is refused outright and recorded;
 *   - a question the person did not change is not written at all, so a Save
 *     of an untouched page writes nothing;
 *   - if somebody else changed a question after this page was drawn, nothing
 *     is saved and the person is told;
 *   - the row written is this organisation's own where it has one, otherwise
 *     the whole installation's, which only a global administrator may change
 *     (SettingsRowRule). The one exception to "otherwise": a setting on a
 *     hand-out list, saved by anybody who is not a global administrator,
 *     gets a row of its own for this organisation. The installation's row is
 *     not touched. No other setting can gain an organisation's row here: the
 *     general editor refuses that for a setting the installation holds, and
 *     this page must not be a way round it;
 *   - every value is checked by SettingSchema before anything is written, and
 *     either all the changes are stored or none are.
 *
 * @package Portal
 * @author  MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AppRegistry;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\SecretSettings;
use Portal\Core\SettingSchema;
use Portal\Core\SettingsAccess;
use Portal\Core\SettingsRowRule;
use Portal\Core\Site;

$isAdmin = App::isAdmin();
$slug    = is_string($_POST['topic'] ?? null) === true ? $_POST['topic'] : '';
if ($isAdmin === false && (SettingSchema::page($slug) === null || SettingsAccess::mayOpen($slug) === false)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        Logger::activity('SettingsUpdateRefused', 'Refused: a settings page that has not been handed to this person', $_SESSION['user_id'] ?? null);
    }
    Router::renderError(403);
    return;
}

$settingsUrl = Site::url('settings');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $settingsUrl);
    exit();
}

if (SettingSchema::page($slug) === null || $slug === 'advanced') {
    $slug = 'church';
}
$page = SettingSchema::page($slug);
$back = $settingsUrl . '?topic=' . rawurlencode($slug);

$finish = static function (string $message, string $type) use ($back): void {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $back);
    exit();
};

if (Auth::verifyCsrf(is_string($_POST['csrf_token'] ?? null) === true ? $_POST['csrf_token'] : '') === false) {
    $finish('This page had been open for a while, so nothing was saved. Please try again.', 'danger');
}

$values = is_array($_POST['v'] ?? null) === true ? $_POST['v'] : [];
$was    = is_array($_POST['was'] ?? null) === true ? $_POST['was'] : [];
$same   = is_array($_POST['same'] ?? null) === true ? $_POST['same'] : [];

// The questions this topic really shows, for this person, now.
$fields = [];
foreach ($page['sections'] as $section) {
    $app = (string) ($section['app'] ?? '');
    if ($app !== '' && AppRegistry::isEnabled($app) === false) {
        continue;
    }
    foreach (($section['fields'] ?? []) as $field) {
        if ($isAdmin === false && SettingsAccess::mayAnswer($slug, (string) $field['key']) === false) {
            continue;
        }
        $fields[(string) $field['key']] = (string) $field['q'];
    }
}

// A page somebody was handed only ever posts its own questions. Anything else
// in the form was put there by hand, so nothing at all is saved.
if ($isAdmin === false) {
    $beyond = array_diff(array_map('strval', array_merge(array_keys($values), array_keys($was), array_keys($same))), array_keys($fields));
    if ($beyond !== [] || $same !== []) {
        Logger::activity('SettingsUpdateRefused', 'Refused: the ' . $slug . ' settings page was posted with a setting that has not been handed to this person', $_SESSION['user_id'] ?? null);
        $finish('That includes a setting you have not been asked to look after, so nothing was saved.', 'danger');
    }
}

$db     = App::db();
$siteId = Site::id();
$isRoot = App::isRootAdmin();

$read = $db->prepare(
    'SELECT `settingID`, `settingKey`, `settingValue`, `isSensitive`, `siteID` FROM `tblSettings` '
    . 'WHERE `settingKey` = ? AND (`siteID` = ? OR `siteID` IS NULL) FOR UPDATE'
);

$errors  = [];
$writes  = [];   // key => [settingID or 0, new value, create this organisation's own row?]
$deletes = [];   // key => settingID of this organisation's own row
$typed   = [];   // key => what the person sent, for drawing the page again
$outcome = null;

$db->begin_transaction();
try {
    foreach ($fields as $key => $question) {
        if (is_string($values[$key] ?? null) === false) {
            continue;
        }
        // A browser posts every line break as CR LF, whatever was drawn, so
        // line breaks are made the same before anything is compared or stored.
        $new   = trim(str_replace("\r\n", "\n", $values[$key]));
        $drawn = is_string($was[$key] ?? null) === true ? trim(str_replace("\r\n", "\n", $was[$key])) : null;
        $typed[$key] = $new;
        $wantsSame = ($same[$key] ?? '') === '1';
        if ($drawn !== null && $new === $drawn && $wantsSame === false) {
            continue;
        }

        $read->bind_param('si', $key, $siteId);
        $read->execute();
        $own = null;
        $all = null;
        $result = $read->get_result();
        while ($row = $result->fetch_assoc()) {
            if ($row['siteID'] === null) {
                $all = $row;
            } else {
                $own = $row;
            }
        }
        $target = $own ?? $all;

        if ($target !== null && SecretSettings::isMarked($target['isSensitive']) === true) {
            $errors[$key] = 'This one is kept secret and cannot be changed on this page.';
            continue;
        }
        $storedNow = $target === null ? '' : trim(str_replace("\r\n", "\n", (string) $target['settingValue']));
        if ($drawn === null || $storedNow !== $drawn) {
            $errors[$key] = 'Somebody else changed this while you had the page open. Reload the page and look at it again.';
            continue;
        }

        if ($wantsSame === true) {
            if ($isRoot !== true || $own === null || $all === null) {
                $errors[$key] = 'Only a global administrator can remove an organisation\'s own answer.';
                continue;
            }
            $deletes[$key] = (int) $own['settingID'];
            continue;
        }

        $storedKey = $target === null ? $key : (string) $target['settingKey'];
        // A hand-out-able setting with no answer of this organisation's own
        // gets one, unless a global administrator is saving (who changes the
        // installation's answer, as before).
        $newOwn  = $own === null && $isRoot !== true && SettingsAccess::mayAnswer($slug, $key) === true;
        $refusal = SettingsRowRule::whyNotChangeable($storedKey, $own === null && $newOwn === false, $isRoot);
        if ($refusal !== null) {
            $errors[$key] = SettingsRowRule::refusalWords($refusal);
            continue;
        }

        $check = SettingSchema::check($key, $new, $own !== null || $newOwn === true);
        if ($check['ok'] !== true) {
            $errors[$key] = $check['problem'];
            continue;
        }
        // 🔎 A setting that names roles, people or a venue must name real ones
        //    of this organisation. The auto-suggest box is only a courtesy.
        $pointsAt = \Portal\Core\SettingPickers::whyRefused($db, $key, $check['value'], ($own === null && $newOwn === false) ? null : $siteId);
        if ($pointsAt !== '') {
            $errors[$key] = $pointsAt;
            continue;
        }
        $problem = SettingSchema::crossCheck($key, $check['value'], static function (string $other) use ($values, $fields): string {
            if (isset($fields[$other]) === true && is_string($values[$other] ?? null) === true && $other !== 'payments.test_mode') {
                return trim($values[$other]);
            }
            return (string) (App::settings($other) ?? '');
        }, false);
        if ($problem !== '') {
            $errors[$key] = $problem;
            continue;
        }
        if ($check['value'] === $storedNow) {
            continue;
        }
        $writes[$key] = [$target === null || $newOwn === true ? 0 : (int) $target['settingID'], $check['value'], $newOwn];
    }

    if ($errors === []) {
        $update = $db->prepare('UPDATE `tblSettings` SET `settingValue` = ?, `updatedAt` = NOW() WHERE `settingID` = ?');
        $insert = $db->prepare('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `isSensitive`, `updatedAt`) VALUES (NULL, ?, ?, 0, NOW())');
        $insertOwn = $db->prepare('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `isSensitive`, `updatedAt`) VALUES (?, ?, ?, 0, NOW())');
        $remove = $db->prepare('DELETE FROM `tblSettings` WHERE `settingID` = ? AND `siteID` IS NOT NULL');
        foreach ($writes as $key => [$id, $value, $newOwn]) {
            if ($newOwn === true) {
                $insertOwn->bind_param('iss', $siteId, $key, $value);
                $insertOwn->execute();
            } elseif ($id > 0) {
                $update->bind_param('si', $value, $id);
                $update->execute();
            } else {
                $insert->bind_param('ss', $key, $value);
                $insert->execute();
            }
        }
        foreach ($deletes as $id) {
            $remove->bind_param('i', $id);
            $remove->execute();
        }
        $db->commit();
    } else {
        $db->rollback();
    }
} catch (\Throwable $e) {
    $db->rollback();
    $outcome = 'Nothing was saved, because the database did not accept the change. Please try again.';
    Logger::activity('SettingsUpdateFailed', 'The ' . $slug . ' settings page could not save', $_SESSION['user_id'] ?? null);
}

if ($outcome !== null) {
    $finish($outcome, 'danger');
}
if ($errors !== []) {
    $_SESSION['settings_topic_retry'] = ['topic' => $slug, 'values' => $typed, 'errors' => $errors];
    Logger::activity('SettingsUpdateRefused', 'Refused: the ' . $slug . ' settings page was not saved (' . implode(', ', array_keys($errors)) . ')', $_SESSION['user_id'] ?? null);
    $finish(count($errors) === 1 ? 'Nothing was saved. Please look at the message in red below.' : 'Nothing was saved. Please look at the messages in red below.', 'danger');
}

$changed = array_merge(array_keys($writes), array_keys($deletes));
if ($changed === []) {
    $finish('Nothing had changed, so nothing was saved.', 'info');
}
Logger::activity('SettingsUpdate', 'Updated on the ' . $slug . ' settings page: ' . implode(', ', $changed), $_SESSION['user_id'] ?? null);
$finish('Saved.', 'success');
