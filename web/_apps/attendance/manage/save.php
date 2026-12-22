<?php
// Path: public_html/attendance/manage/save.php
/**
 * -----------------------------------------------------------------------------
 * Attendance Tracker — Service Type Save Handler 💾
 * -----------------------------------------------------------------------------
 * Handles create, edit, move (re-order), set-code, toggle (activate/deactivate) and
 * add-suggested for service types, at any depth of nesting (D-295, D-296).
 * Admin-only endpoint.
 *
 * @package   Portal\Attendance
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.3.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\AttendanceClasses;
use Portal\Core\AttendanceRules;
use Portal\Core\Denominations;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

// 🛡️ Admin access check
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// 🛡️ Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('attendance/manage'));
    exit();
}

if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('attendance/manage'));
    exit();
}

$action = $_POST['action'] ?? '';
$userId = $_SESSION['user_id'] ?? null;

// 🌐 Multi-site scope
$siteId = Site::id();


// 🏷️ Short code checks shared by create and set-code (D-296). Returns the text to store (null = none
//    entered) or a plain-English refusal. A code may be used by only one type of this organisation.
$checkCode = function (string $typed, int $exceptTypeId) use ($mysqli, $siteId): array {
    $code = AttendanceRules::cleanEnteredCode($typed);
    if ($code === null) {
        return [null, 'A short code can use letters, numbers, dots and hyphens only, up to ' . AttendanceRules::CODE_MAX . ' characters.'];
    }
    if ($code === '') {
        return [null, null];
    }
    $stmt = $mysqli->prepare('SELECT `typeName` FROM `tblAttendanceServiceTypes` WHERE `siteID` = ? AND `shortCode` = ? AND `serviceTypeID` <> ? LIMIT 1');
    if ($stmt === false) {
        return [null, 'The short code could not be checked. Please try again.'];
    }
    $stmt->bind_param('isi', $siteId, $code, $exceptTypeId);
    $stmt->execute();
    $clash = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($clash !== null) {
        return [null, 'The short code "' . $code . '" is already used by "' . $clash['typeName'] . '". Please choose a different one.'];
    }

    return [$code, null];
};
$backToManage = function (string $msg, string $type) {
    $_SESSION['flash_msg']  = $msg;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . Site::url('attendance/manage'));
    exit();
};

// 📝 When a form is refused, what was typed is kept here for the page to put back (and to open the
//    same form), so nobody has to type it all again. The page reads it once and clears it.
$refuseForm = function (string $msg, string $form, int $typeId, array $typed) use ($backToManage) {
    $_SESSION['att_types_kept'] = ['form' => $form, 'id' => $typeId, 'typed' => $typed];
    $backToManage($msg, 'danger');
};

// 📖 The type fields a create or an edit may carry, read once. Nothing here is trusted: every value is
//    judged below (names and lengths here, the tree and the lists by AttendanceClasses::judgeType()).
$readTypeFields = function (): array {
    $parent = (int) ($_POST['parentID'] ?? 0);
    return [
        'typeName'      => trim((string) ($_POST['typeName'] ?? '')),
        'description'   => array_key_exists('description', $_POST) ? trim((string) $_POST['description']) : null,
        'sortOrder'     => array_key_exists('sortOrder', $_POST) ? (int) $_POST['sortOrder'] : null,
        'parentID'      => $parent > 0 ? $parent : null,
        'shortCode'     => array_key_exists('shortCode', $_POST) ? (string) $_POST['shortCode'] : null,
        'ageGroup'      => array_key_exists('ageGroup', $_POST) ? trim((string) $_POST['ageGroup']) : null,
        'splitWho'      => array_key_exists('splitWho', $_POST) ? (string) $_POST['splitWho'] : null,
        'recordingMode' => array_key_exists('recordingMode', $_POST) ? (string) $_POST['recordingMode'] : null,
    ];
};
// 📏 The plain-English length checks shared by create and edit.
$lengthProblem = function (array $f): ?string {
    if ($f['typeName'] === '') {
        return 'Type name is required.';
    }
    if (mb_strlen($f['typeName']) > 150) {
        return 'The name can be up to 150 characters.';
    }
    if (mb_strlen((string) $f['description']) > 500) {
        return 'The description can be up to 500 characters.';
    }
    if ($f['splitWho'] !== null && in_array($f['splitWho'], ['0', '1'], true) === false) {
        return 'Counting by who must be on or off.';
    }
    return null;
};

// -----------------------------------------------------------------------------
// ➕ Create service type (at any depth, under any of THIS organisation's types)
// -----------------------------------------------------------------------------
if ($action === 'create') {
    $f = $readTypeFields();
    $f['description'] ??= '';
    $f['sortOrder']   ??= 0;
    $f['shortCode']   ??= '';
    $typed = $f;

    $problem = $lengthProblem($f);
    if ($problem !== null) {
        $refuseForm($problem, 'create', 0, $typed);
    }

    // Age group and "who" only mean something on a class (a type with a parent); recording choice
    // starts as "a session per class", which is what the portal always did.
    $ageGroup = $f['parentID'] !== null && ($f['ageGroup'] ?? '') !== '' ? $f['ageGroup'] : null;
    $splitWho = $f['parentID'] !== null && $f['splitWho'] === '1' ? 1 : 0;
    $mode     = $f['recordingMode'] ?? 'per-class';

    // ⚖️ The tree, the lists and the organisation are judged in ONE place.
    $verdict = AttendanceClasses::judgeType($mysqli, $siteId, null, $f['parentID'], $ageGroup, $splitWho, $mode);
    if ($verdict['ok'] === false) {
        $refuseForm(implode(' ', $verdict['errors']), 'create', 0, $typed);
    }

    // 🏷️ Optional short code
    [$shortCode, $codeProblem] = $checkCode($f['shortCode'], 0);
    if ($codeProblem !== null) {
        $refuseForm($codeProblem, 'create', 0, $typed);
    }

    $typeName    = $f['typeName'];
    $parentID    = $f['parentID'];
    $description = $f['description'] !== '' ? $f['description'] : null;
    $sortOrder   = $f['sortOrder'];

    // 🔤 Generate slug from type name
    $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $typeName), '-'));
    if ($slug === '') {
        $slug = 'type';
    }
    // The mark column holds 100 letters while a name may be 150, and a number
    // may be added below to keep marks apart: cut the mark short (the name is
    // kept whole) so a long name saves instead of failing with a server error.
    $slug = rtrim(substr($slug, 0, 90), '-');
    if ($slug === '') {
        $slug = 'type';
    }

    // 🔍 Ensure slug is unique
    $originalSlug = $slug;
    $counter = 1;
    while (true) {
        $stmt = $mysqli->prepare('SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE typeSlug = ? AND siteID = ? LIMIT 1');
        if ($stmt !== false) {
            $stmt->bind_param('si', $slug, $siteId);
            $stmt->execute();
            $exists = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($exists === null) {
                break;
            }
        }
        $slug = $originalSlug . '-' . $counter;
        $counter++;
    }

    $stmt = $mysqli->prepare(
        'INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug, shortCode, description, sortOrder, recordingMode, ageGroup, splitWho) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    if ($stmt === false) {
        $refuseForm(t('error.db_create_service_type'), 'create', 0, $typed);
    }

    $stmt->bind_param('iissssissi', $siteId, $parentID, $typeName, $slug, $shortCode, $description, $sortOrder, $mode, $ageGroup, $splitWho);
    $stmt->execute();
    $newId = $stmt->insert_id;
    $stmt->close();

    // Numbers and fixed words only: a type's name is never copied into the activity log.
    Logger::activity('AttendanceTypeCreated', 'Created service type ID:' . $newId . ($parentID !== null ? ' under ID:' . $parentID : ' at the top level'), $userId);

    $backToManage('Service type "' . $typeName . '" created successfully.', 'success');
}

// -----------------------------------------------------------------------------
// ✏️ Edit a type: name, description, order, parent, age group, "who" split, recording choice, short code.
//    The internal mark (slug) NEVER changes, so addresses and imports that use it keep working, and
//    nothing already recorded is touched: only what the forms offer from now on changes.
// -----------------------------------------------------------------------------
if ($action === 'edit') {
    $typeId = (int) ($_POST['serviceTypeID'] ?? 0);
    $map    = AttendanceClasses::typeMap($mysqli, $siteId);
    if ($typeId <= 0 || isset($map[$typeId]) === false) {
        $backToManage('Service type not found.', 'danger');
    }
    $cur = $map[$typeId];
    $f = $readTypeFields();
    // A control the form did not send keeps what is stored (ask whether it ARRIVED, never what it holds).
    $storedRow = ['description' => null, 'sortOrder' => 0, 'shortCode' => null];
    $stmt = $mysqli->prepare('SELECT `description`, `sortOrder`, `shortCode` FROM `tblAttendanceServiceTypes` WHERE `serviceTypeID` = ? AND `siteID` = ? LIMIT 1');
    if ($stmt !== false) {
        $stmt->bind_param('ii', $typeId, $siteId);
        $stmt->execute();
        $storedRow = $stmt->get_result()->fetch_assoc() ?: $storedRow;
        $stmt->close();
    }
    $f['description'] ??= (string) ($storedRow['description'] ?? '');
    $f['sortOrder']   ??= (int) $storedRow['sortOrder'];
    $f['shortCode']   ??= (string) ($storedRow['shortCode'] ?? '');
    $typed = $f;

    $problem = $lengthProblem($f);
    if ($problem !== null) {
        $refuseForm($problem, 'edit', $typeId, $typed);
    }

    $parentID = $f['parentID'];
    $ageGroup = $parentID === null ? null : ($f['ageGroup'] === null ? $cur['ageGroup'] : ($f['ageGroup'] === '' ? null : $f['ageGroup']));
    $splitWho = $parentID === null ? 0 : ($f['splitWho'] === null ? ($cur['splitWho'] === true ? 1 : 0) : ($f['splitWho'] === '1' ? 1 : 0));
    $mode     = $f['recordingMode'] ?? $cur['recordingMode'];

    $verdict = AttendanceClasses::judgeType($mysqli, $siteId, $typeId, $parentID, $ageGroup, $splitWho, $mode);
    if ($verdict['ok'] === false) {
        $refuseForm(implode(' ', $verdict['errors']), 'edit', $typeId, $typed);
    }
    [$shortCode, $codeProblem] = $checkCode($f['shortCode'], $typeId);
    if ($codeProblem !== null) {
        $refuseForm($codeProblem, 'edit', $typeId, $typed);
    }

    $typeName    = $f['typeName'];
    $description = $f['description'] !== '' ? $f['description'] : null;
    $sortOrder   = $f['sortOrder'];
    $stmt = $mysqli->prepare(
        'UPDATE `tblAttendanceServiceTypes` SET `typeName` = ?, `description` = ?, `sortOrder` = ?, `parentID` = ?, `shortCode` = ?, '
        . '`recordingMode` = ?, `ageGroup` = ?, `splitWho` = ? WHERE `serviceTypeID` = ? AND `siteID` = ?'
    );
    if ($stmt === false) {
        $refuseForm('The changes could not be saved. Please try again.', 'edit', $typeId, $typed);
    }
    $stmt->bind_param('ssiisssiii', $typeName, $description, $sortOrder, $parentID, $shortCode, $mode, $ageGroup, $splitWho, $typeId, $siteId);
    $stmt->execute();
    $stmt->close();

    Logger::activity('AttendanceTypeEdited', 'Edited service type ID:' . $typeId, $userId);
    $backToManage('Service type "' . $typeName . '" saved. Attendance already recorded was not changed.', 'success');
}

// -----------------------------------------------------------------------------
// ↕️ Move a type up or down among the types with the same parent
// -----------------------------------------------------------------------------
if ($action === 'move') {
    $typeId = (int) ($_POST['serviceTypeID'] ?? 0);
    $dir    = (string) ($_POST['direction'] ?? '');
    $map    = AttendanceClasses::typeMap($mysqli, $siteId);
    if ($typeId <= 0 || isset($map[$typeId]) === false || in_array($dir, ['up', 'down'], true) === false) {
        $backToManage('Service type not found.', 'danger');
    }
    $parent = $map[$typeId]['parentID'];

    // The neighbours, in the order the page shows them. They are renumbered 1, 2, 3 … so equal numbers
    // (everything starts at 0) can still be told apart and swapped.
    $siblings = [];
    $stmt = $mysqli->prepare(
        'SELECT `serviceTypeID` FROM `tblAttendanceServiceTypes` WHERE `siteID` = ? AND `parentID` <=> ? '
        . 'ORDER BY `sortOrder`, `typeName`, `serviceTypeID`'
    );
    if ($stmt === false) {
        $backToManage('The order could not be changed. Please try again.', 'danger');
    }
    $stmt->bind_param('ii', $siteId, $parent);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_row()) {
        $siblings[] = (int) $r[0];
    }
    $stmt->close();

    $pos  = array_search($typeId, $siblings, true);
    $swap = $dir === 'up' ? $pos - 1 : $pos + 1;
    if ($pos === false || $swap < 0 || $swap >= count($siblings)) {
        $backToManage('It is already at the ' . ($dir === 'up' ? 'top' : 'bottom') . ' of its list.', 'warning');
    }
    [$siblings[$pos], $siblings[$swap]] = [$siblings[$swap], $siblings[$pos]];

    $mysqli->begin_transaction();
    $stmt = $mysqli->prepare('UPDATE `tblAttendanceServiceTypes` SET `sortOrder` = ? WHERE `serviceTypeID` = ? AND `siteID` = ?');
    foreach ($siblings as $i => $id) {
        $n = $i + 1;
        $stmt->bind_param('iii', $n, $id, $siteId);
        $stmt->execute();
    }
    $stmt->close();
    $mysqli->commit();

    Logger::activity('AttendanceTypeMoved', 'Moved service type ID:' . $typeId . ' ' . $dir, $userId);
    $backToManage('Order changed.', 'success');
}

// -----------------------------------------------------------------------------
// 🏷️ Set or clear a type's short code (D-296). Empty = work it out from the name.
// -----------------------------------------------------------------------------
if ($action === 'set-code') {
    $serviceTypeID = (int) ($_POST['serviceTypeID'] ?? 0);
    $stmt = $mysqli->prepare('SELECT `typeName` FROM `tblAttendanceServiceTypes` WHERE `serviceTypeID` = ? AND `siteID` = ? LIMIT 1');
    $row  = null;
    if ($stmt !== false) {
        $stmt->bind_param('ii', $serviceTypeID, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    if ($row === null) {
        $backToManage('Service type not found.', 'danger');
    }
    [$shortCode, $codeProblem] = $checkCode((string) ($_POST['shortCode'] ?? ''), $serviceTypeID);
    if ($codeProblem !== null) {
        $backToManage($codeProblem, 'danger');
    }
    $stmt = $mysqli->prepare('UPDATE `tblAttendanceServiceTypes` SET `shortCode` = ? WHERE `serviceTypeID` = ? AND `siteID` = ?');
    if ($stmt === false) {
        $backToManage('The short code could not be saved. Please try again.', 'danger');
    }
    $stmt->bind_param('sii', $shortCode, $serviceTypeID, $siteId);
    $stmt->execute();
    $stmt->close();
    Logger::activity('AttendanceTypeCodeSet', 'Changed the short code of service type ID:' . $serviceTypeID, $userId);
    $backToManage($shortCode === null
        ? 'Short code cleared for "' . $row['typeName'] . '"; it is now worked out from the name.'
        : 'Short code for "' . $row['typeName'] . '" set to ' . $shortCode . '.', 'success');
}

// -----------------------------------------------------------------------------
// 🔄 Toggle active/inactive
// -----------------------------------------------------------------------------
if ($action === 'toggle') {
    $serviceTypeID = (int) ($_POST['serviceTypeID'] ?? 0);
    if ($serviceTypeID <= 0) {
        $_SESSION['flash_msg']  = 'Invalid service type ID.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('attendance/manage'));
        exit();
    }

    // 📋 Get current state
    $currentActive = null;
    $typeName = '';
    $stmt = $mysqli->prepare('SELECT isActive, typeName FROM tblAttendanceServiceTypes WHERE serviceTypeID = ? AND siteID = ? LIMIT 1');
    if ($stmt !== false) {
        $stmt->bind_param('ii', $serviceTypeID, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if ($row !== null) {
            $currentActive = (int) $row['isActive'];
            $typeName = $row['typeName'];
        }
        $stmt->close();
    }

    if ($currentActive === null) {
        $_SESSION['flash_msg']  = 'Service type not found.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('attendance/manage'));
        exit();
    }

    $newActive = $currentActive === 1 ? 0 : 1;
    $stmt = $mysqli->prepare('UPDATE tblAttendanceServiceTypes SET isActive = ? WHERE serviceTypeID = ? AND siteID = ?');
    if ($stmt !== false) {
        $stmt->bind_param('iii', $newActive, $serviceTypeID, $siteId);
        $stmt->execute();
        $stmt->close();
    }

    $stateLabel = $newActive === 1 ? 'activated' : 'deactivated';
    Logger::activity('AttendanceTypeToggled', ucfirst($stateLabel) . ' service type ID:' . $serviceTypeID, $userId);

    $_SESSION['flash_msg']  = 'Service type "' . $typeName . '" ' . $stateLabel . '.';
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . Site::url('attendance/manage'));
    exit();
}

// -----------------------------------------------------------------------------
// ✨ Add the usual service types this organisation does not have yet (#1221)
// -----------------------------------------------------------------------------
// The list is fixed here: nothing about what is added comes from the request.
// A type counts as already there if ANY of this organisation's types has the
// name (the database compares ignoring capitals) or the slug, switched off ones
// included, so a type somebody deliberately deactivated is not brought back and
// a second press adds nothing.
if ($action === 'add-suggested') {
    $suggested = [
        'morning-service'    => 'Morning Service',
        'evening-service'    => 'Evening Service',
        'communion-service'  => 'Communion Service',
        'prayer-meeting'     => 'Prayer Meeting',
        'bible-study'        => 'Bible Study',
        'youth-meeting'      => 'Youth Meeting',
        'childrens-service'  => "Children's Service",
    ];
    $added = 0;
    $stmt = $mysqli->prepare(
        'INSERT INTO `tblAttendanceServiceTypes` (`siteID`, `typeName`, `typeSlug`) '
        . 'SELECT ?, ?, ? FROM DUAL WHERE NOT EXISTS ('
        . 'SELECT 1 FROM `tblAttendanceServiceTypes` WHERE `siteID` = ? AND (`typeName` = ? OR `typeSlug` = ?))'
    );
    foreach ($suggested as $slug => $typeName) {
        $stmt->bind_param('ississ', $siteId, $typeName, $slug, $siteId, $typeName, $slug);
        $stmt->execute();
        $added += max(0, (int) $stmt->affected_rows);
    }
    $stmt->close();

    if ($added > 0) {
        Logger::activity('AttendanceTypeCreated', 'Added ' . $added . ' suggested service type(s)', $userId);
        $_SESSION['flash_msg'] = $added === 1
            ? 'One suggested service type was added. You can switch off any you do not use.'
            : $added . ' suggested service types were added. You can switch off any you do not use.';
    } else {
        $_SESSION['flash_msg'] = 'You already have all the suggested service types, so nothing was added.';
    }
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . Site::url('attendance/manage'));
    exit();
}

// -----------------------------------------------------------------------------
// 🎁 Add the missing Sabbath School classes (D-294, D-295). Allowed only where the page offers it
//    (a church-type organisation whose own choice offers them), through the ONE implementation
//    (Denominations::applyOffer → AttendanceClasses::addDefaults): adds only what is missing, never
//    renames, moves or switches on, and a second press adds nothing.
// -----------------------------------------------------------------------------
if ($action === 'add-classes') {
    if (Denominations::offersAttendanceClasses($mysqli, $siteId) === false) {
        $backToManage('That is not offered for your organisation, so nothing was added.', 'warning');
    }
    try {
        $r = Denominations::applyOffer($mysqli, $siteId, Denominations::chosen($mysqli, $siteId), 'attendanceClasses');
    } catch (\Throwable $e) {
        $backToManage('The classes could not be added, and nothing was changed.', 'danger');
    }
    $n = count($r['added']);
    if ($n > 0) {
        Logger::activity('AttendanceTypeCreated', 'Added ' . $n . ' Sabbath School class type(s) from the denomination offer', $userId);
        $backToManage($n === 1 ? 'One class was added.' : $n . ' classes were added.', 'success');
    }
    $backToManage('You already have all of these, so nothing was added.', 'success');
}

// 🚫 Unknown action
$_SESSION['flash_msg']  = 'Unknown action.';
$_SESSION['flash_type'] = 'warning';
header('Location: ' . Site::url('attendance/manage'));
exit();
