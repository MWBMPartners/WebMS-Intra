<?php
// Path: public_html/attendance/manage/save.php
/**
 * -----------------------------------------------------------------------------
 * Attendance Tracker — Service Type Save Handler 💾
 * -----------------------------------------------------------------------------
 * Handles create and toggle (activate/deactivate) actions for service types.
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
use Portal\Core\AttendanceRules;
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

// -----------------------------------------------------------------------------
// ➕ Create service type
// -----------------------------------------------------------------------------
if ($action === 'create') {
    $typeName    = trim($_POST['typeName'] ?? '');
    $parentID    = ((int) ($_POST['parentID'] ?? 0)) > 0 ? (int) $_POST['parentID'] : null;
    $description = trim($_POST['description'] ?? '') !== '' ? trim($_POST['description']) : null;
    $sortOrder   = (int) ($_POST['sortOrder'] ?? 0);

    // 🔍 Validation
    if ($typeName === '') {
        $_SESSION['flash_msg']  = 'Type name is required.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('attendance/manage'));
        exit();
    }

    // 🛡️ The parent must be one of THIS organisation's own types (a posted number could name another's)
    if ($parentID !== null) {
        $stmtP = $mysqli->prepare('SELECT 1 FROM `tblAttendanceServiceTypes` WHERE `serviceTypeID` = ? AND `siteID` = ? LIMIT 1');
        $okParent = false;
        if ($stmtP !== false) {
            $stmtP->bind_param('ii', $parentID, $siteId);
            $stmtP->execute();
            $okParent = $stmtP->get_result()->fetch_row() !== null;
            $stmtP->close();
        }
        if ($okParent === false) {
            $backToManage('That parent type was not found.', 'danger');
        }
    }

    // 🏷️ Optional short code
    [$shortCode, $codeProblem] = $checkCode((string) ($_POST['shortCode'] ?? ''), 0);
    if ($codeProblem !== null) {
        $backToManage($codeProblem, 'danger');
    }

    // 🔤 Generate slug from type name
    $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $typeName), '-'));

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
        'INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug, shortCode, description, sortOrder) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    if ($stmt === false) {
        $_SESSION['flash_msg']  = t('error.db_create_service_type');
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('attendance/manage'));
        exit();
    }

    $stmt->bind_param('iissssi', $siteId, $parentID, $typeName, $slug, $shortCode, $description, $sortOrder);
    $stmt->execute();
    $newId = $stmt->insert_id;
    $stmt->close();

    Logger::activity('AttendanceTypeCreated', 'Created service type: ' . $typeName . ' (ID:' . $newId . ')', $userId);

    $_SESSION['flash_msg']  = 'Service type "' . $typeName . '" created successfully.';
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . Site::url('attendance/manage'));
    exit();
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
    Logger::activity('AttendanceTypeToggled', ucfirst($stateLabel) . ' service type: ' . $typeName . ' (ID:' . $serviceTypeID . ')', $userId);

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

// 🚫 Unknown action
$_SESSION['flash_msg']  = 'Unknown action.';
$_SESSION['flash_type'] = 'warning';
header('Location: ' . Site::url('attendance/manage'));
exit();
