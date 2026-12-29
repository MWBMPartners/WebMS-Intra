<?php
// Path: public_html/attendance/record/save.php
/**
 * -----------------------------------------------------------------------------
 * Attendance Tracker — Save Handler 💾
 * -----------------------------------------------------------------------------
 * Handles create and update POST actions for attendance sessions.
 * Validates input, saves session to tblAttendanceSessions, and saves
 * headcount breakdown rows to tblAttendanceCounts.
 *
 * @package   Portal\Attendance
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.3.1
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AttendanceAccess;
use Portal\Core\AttendanceClasses;
use Portal\Core\AttendanceRules;
use Portal\Core\Auth;
use Portal\Core\EventVisibility;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

// 🛡️ Auth check
if (Auth::check() === false) {
    Router::renderError(403);
    return;
}

// 🛡️ Only this organisation's own people may record or delete a head count
//    (12 October 2026). The sign-in test above used to be the only test, and
//    the rows written here are tied to the organisation in the ADDRESS. So a
//    member of another organisation, signed in and on this organisation's
//    address, could add, change and delete its head counts.
//
//    Now: an administrator, or an active member of this organisation.
//    AttendanceAccess::viewerIsMember() is the ONE membership test; the
//    attendance report page asks it too, inside mayViewTotals(). Do not write
//    a second copy of it here. WHICH members may record a NEW session is not
//    narrowed: any active member still may (the owner's decision). The same
//    test is in record.php, record/save.php and record/delete.php; change all
//    three together.
if (App::isAdmin() === false
    && AttendanceAccess::viewerIsMember($mysqli, (int) ($_SESSION['user_id'] ?? 0), Site::id()) === false) {
    Router::renderError(403);
    return;
}

// 🛡️ Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('attendance/record'));
    exit();
}

// 🛡️ A request chooses the TYPE of what it sends as well as the value (#509):
//    `sessionDate[]=x` made trim() throw and the answer was a 500. The form
//    sends text for every one of these, so anything else is a bad request.
foreach (['csrf_token', 'action', 'sessionID', 'loadedVersion', 'serviceTypeID', 'sessionDate', 'sessionTime', 'eventID', 'notes', 'confirmDuplicate', 'duplicateOf'] as $field) {
    if (isset($_POST[$field]) === true && is_string($_POST[$field]) === false) {
        Router::renderError(400);
        return;
    }
}
foreach (['groups', 'counts'] as $field) {
    if (isset($_POST[$field]) === false) {
        continue;
    }
    if (is_array($_POST[$field]) === false
        || count(array_filter($_POST[$field], static fn ($v): bool => is_string($v) === false)) > 0) {
        Router::renderError(400);
        return;
    }
}

// 🏫 The class boxes (D-295): `classCount[<class id>]` is one number for a class,
//    `classWho[<class id>][members|leaders|helpers]` the split, and
//    `ownWho[...]` the split of a class's OWN session. Same rule as the rest:
//    wrong kind of thing is a bad request, never a 500.
foreach (['classCount', 'ownWho'] as $field) {
    if (isset($_POST[$field]) === false) {
        continue;
    }
    if (is_array($_POST[$field]) === false
        || count(array_filter($_POST[$field], static fn ($v): bool => is_string($v) === false)) > 0) {
        Router::renderError(400);
        return;
    }
}
if (isset($_POST['classWho']) === true) {
    if (is_array($_POST['classWho']) === false) {
        Router::renderError(400);
        return;
    }
    foreach ($_POST['classWho'] as $perClass) {
        if (is_array($perClass) === false
            || count(array_filter($perClass, static fn ($v): bool => is_string($v) === false)) > 0) {
            Router::renderError(400);
            return;
        }
    }
}

// 📝 A refusal keeps what was typed, once, so a steward on a phone does not
//    re-type every count. record.php reads this and removes it. A refused
//    EDIT goes back to that session's edit form; it used to go to the empty
//    create form, where pressing Save again would have made a second session.
$postedSessionId = ($_POST['action'] ?? '') === 'update' ? (int) ($_POST['sessionID'] ?? 0) : 0;
$refuse = static function (string $message, string $duplicateKey = '', string $type = 'danger', bool $stale = false) use ($postedSessionId): never {
    $_SESSION['attendance_old'] = [
        'sessionID'     => $postedSessionId,
        'serviceTypeID' => (int) ($_POST['serviceTypeID'] ?? 0),
        'sessionDate'   => (string) ($_POST['sessionDate'] ?? ''),
        'sessionTime'   => (string) ($_POST['sessionTime'] ?? ''),
        'eventID'       => (int) ($_POST['eventID'] ?? 0),
        'notes'         => (string) ($_POST['notes'] ?? ''),
        'groups'        => array_slice(array_values($_POST['groups'] ?? []), 0, 100),
        'counts'        => array_slice(array_values($_POST['counts'] ?? []), 0, 100),
        'classCount'    => array_slice($_POST['classCount'] ?? [], 0, 200, true),
        'classWho'      => array_slice($_POST['classWho'] ?? [], 0, 200, true),
        'ownWho'        => array_slice($_POST['ownWho'] ?? [], 0, 3, true),
        'duplicateKey'  => $duplicateKey,
        // The version the refused page was drawn from. The redraw prints THIS one
        // again (never today's), so a refusal for some other reason cannot make an
        // old page look current and let the next Save overwrite somebody's changes.
        'loadedVersion' => (string) ($_POST['loadedVersion'] ?? ''),
        // After a "somebody else changed this" refusal the page shows the saved
        // numbers and lays nothing typed over them.
        'stale'         => $stale,
    ];
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . Site::url('attendance/record') . ($postedSessionId > 0 ? '?edit=' . $postedSessionId : ''));
    exit();
};

if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    $refuse('Invalid or expired form token. Please try again.');
}

$action = $_POST['action'] ?? '';
$userId = $_SESSION['user_id'] ?? null;

// 🌐 Multi-site scope
$siteId = Site::id();

// -----------------------------------------------------------------------------
// 📋 Collect form data
// -----------------------------------------------------------------------------
$serviceTypeID = (int) ($_POST['serviceTypeID'] ?? 0);
$sessionDate   = trim($_POST['sessionDate'] ?? '');
$sessionTime   = trim($_POST['sessionTime'] ?? '') !== '' ? trim($_POST['sessionTime']) : null;
$eventID       = ((int) ($_POST['eventID'] ?? 0)) > 0 ? (int) $_POST['eventID'] : null;
$notes         = trim($_POST['notes'] ?? '') !== '' ? trim($_POST['notes']) : null;

// 🔍 Validate the posted eventID before it is ever stored (#514, #1273). The
// attendance list shows the linked event's name, so a posted number must be an
// event the form could have offered this person: this organisation's own, not
// imported, published, and one they may see. A draft's number used to be stored,
// and its title then showed in the list. The event a session ALREADY holds is
// kept, so correcting an old record does not unlink an event since cancelled.
// Anything else is silently dropped to NULL, as a number that does not exist is.
if ($eventID !== null) {
    $visibility = EventVisibility::where('e', EventVisibility::MODE_SESSION, EventVisibility::sessionViewerId(), date('Y-m-d'));
    $heldSessionId = $postedSessionId;
    $eventCheck = $mysqli->prepare(
        'SELECT e.eventID FROM tblEvents e WHERE e.eventID = ? AND e.siteID = ? AND e.isDeleted = 0 AND e.externalFeedID IS NULL '
        . "AND ((e.status = 'published' " . $visibility['sql'] . ') OR EXISTS (SELECT 1 FROM tblAttendanceSessions s '
        . 'WHERE s.sessionID = ? AND s.siteID = e.siteID AND s.eventID = e.eventID AND s.isDeleted = 0))'
    );
    $eventValid = false;
    if ($eventCheck !== false) {
        $checkParams = array_merge([$eventID, $siteId], $visibility['params'], [$heldSessionId]);
        $eventCheck->bind_param('ii' . $visibility['types'] . 'i', ...$checkParams);
        $eventCheck->execute();
        $eventValid = $eventCheck->get_result()->fetch_assoc() !== null;
        $eventCheck->close();
    }
    if ($eventValid === false) {
        $eventID = null;
    }
}

// 🔢 Collect count rows
$groups = $_POST['groups'] ?? [];
$counts = $_POST['counts'] ?? [];

// 🔍 Validation
if ($serviceTypeID <= 0 || $sessionDate === '') {
    $refuse('Service type and date are required.');
}

// 🔍 Validate service type exists
$typeValid = false;
$stmt = $mysqli->prepare('SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE serviceTypeID = ? AND isActive = 1 AND siteID = ? LIMIT 1');
if ($stmt !== false) {
    $stmt->bind_param('ii', $serviceTypeID, $siteId);
    $stmt->execute();
    $typeValid = ($stmt->get_result()->fetch_assoc() !== null);
    $stmt->close();
}
if ($typeValid === false) {
    $refuse('Invalid service type selected.');
}

// 📝 A type such as "Other" has no name that says what the gathering was, so its
//    Notes are required (AttendanceRules is the ONE place that decides).
//    Spaces alone count as empty. Applies to creating AND editing.
if (AttendanceRules::typeIdNeedsNote($mysqli, $serviceTypeID, $siteId) === true
    && AttendanceRules::noteIsMissing($notes) === true) {
    $refuse(AttendanceRules::NOTE_REQUIRED_MESSAGE . ' Nothing was saved.');
}

// 🔍 Validate date format
$dateObj = DateTime::createFromFormat('Y-m-d', $sessionDate);
if ($dateObj === false || $dateObj->format('Y-m-d') !== $sessionDate) {
    $refuse('Invalid date format.');
}

// 🕰️ The time is a reading on the organisation's clock (#777): checked as text.
if ($sessionTime !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $sessionTime) !== 1) {
    $refuse('The time is not a time on a clock (for example 11:00). Nothing was saved.');
}

// 🔍 Validate count rows. A count that is not a whole number of 0 or more
//    refuses the WHOLE save: it used to be dropped, or read as 0, while the
//    other groups were saved, so the total was wrong and nobody was told.
//    Typed groups first, then the class boxes (D-295). A class box left EMPTY
//    means "not counted" and stores no line; a typed 0 is stored as 0.
$postedLines = [];   // every line to judge and store, in order
if (is_array($groups) === true && is_array($counts) === true) {
    $groups = array_values($groups);
    $counts = array_values($counts);
    $groupCount = max(count($groups), count($counts));
    for ($i = 0; $i < $groupCount; $i++) {
        $label = trim((string) ($groups[$i] ?? ''));
        $raw   = trim((string) ($counts[$i] ?? ''));
        if ($label === '' && $raw === '') {
            continue;
        }
        if ($label === '') {
            $refuse('One of the counts has no group name beside it. Nothing was saved.');
        }
        if (mb_strlen($label) > AttendanceClasses::LABEL_MAX) {
            $refuse('The group name "' . mb_substr($label, 0, 40) . '..." is longer than ' . AttendanceClasses::LABEL_MAX . ' letters. Nothing was saved.');
        }
        if (preg_match('/^\d{1,7}$/', $raw) !== 1) {
            $refuse('The count for "' . mb_substr($label, 0, 100) . '" must be a whole number, 0 or more. Nothing was saved.');
        }
        $postedLines[] = ['classTypeID' => null, 'who' => null, 'groupLabel' => $label, 'headcount' => (int) $raw, 'sortOrder' => 0];
    }
}
// 🏫 Class boxes. Whether a class or a "who" is ALLOWED is not decided here:
//    AttendanceClasses::resolveLines() judges it for the page and the API alike.
$classLines = [];
$boxNumber = static function (string $raw, string $what) use ($refuse): ?int {
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^\d{1,7}$/', $raw) !== 1) {
        $refuse('The count for ' . $what . ' must be a whole number, 0 or more. Nothing was saved.');
    }
    return (int) $raw;
};
foreach (($_POST['classCount'] ?? []) as $classKey => $raw) {
    $n = $boxNumber((string) $raw, 'a class');
    if ($n !== null) {
        $classLines[] = ['classTypeID' => (string) $classKey, 'who' => null, 'groupLabel' => '', 'headcount' => $n, 'sortOrder' => 0];
    }
}
foreach (($_POST['classWho'] ?? []) as $classKey => $perClass) {
    foreach ($perClass as $who => $raw) {
        $n = $boxNumber((string) $raw, 'a class');
        if ($n !== null) {
            $classLines[] = ['classTypeID' => (string) $classKey, 'who' => (string) $who, 'groupLabel' => '', 'headcount' => $n, 'sortOrder' => 0];
        }
    }
}
foreach (($_POST['ownWho'] ?? []) as $who => $raw) {
    $n = $boxNumber((string) $raw, 'a group of people');
    if ($n !== null) {
        $classLines[] = ['classTypeID' => null, 'who' => (string) $who, 'groupLabel' => '', 'headcount' => $n, 'sortOrder' => 0];
    }
}
$postedLines = array_merge($classLines, $postedLines);
foreach ($postedLines as $i => $l) {
    $postedLines[$i]['sortOrder'] = $i;
}

if (count($postedLines) === 0) {
    $refuse('At least one headcount group is required.');
}

$staleWords = 'This record was changed after you opened it (perhaps by somebody else, or by you a moment ago). The page now shows what is saved. '
    . 'It shows the saved service type, event, date, time, notes and counts, so please check them and enter yours again. Nothing was saved.';

// 🔒 Who may change an EXISTING session is decided BEFORE anything about it is read
//    or said (D-109, #917): overwriting a session's counts is for the people who
//    may see them (AttendanceAccess::mayViewTotals(), the same rule as the edit
//    form), and the session must be this organisation's. Anybody else is answered
//    exactly as for a session that does not exist, so no refusal below (which names
//    a class a record holds) can tell them the session is there.
if ($action === 'update') {
    if (AttendanceAccess::mayViewTotals($mysqli, (int) ($_SESSION['user_id'] ?? 0), $siteId, App::isAdmin(), App::isRootAdmin()) === false) {
        $_SESSION['flash_msg']  = 'Attendance session not found.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('attendance'));
        exit();
    }
    if ((int) ($_POST['sessionID'] ?? 0) <= 0) {
        $_SESSION['flash_msg']  = 'Invalid session ID.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('attendance'));
        exit();
    }
    // 🛡️ The session belongs to this site, BEFORE touching tblAttendanceCounts
    //     (which has no siteID column of its own and is keyed only by sessionID).
    $ownStmt = $mysqli->prepare('SELECT 1 FROM tblAttendanceSessions WHERE sessionID = ? AND isDeleted = 0 AND siteID = ?');
    $ownsSession = false;
    if ($ownStmt !== false) {
        $ownSessionId = (int) $_POST['sessionID'];
        $ownStmt->bind_param('ii', $ownSessionId, $siteId);
        $ownStmt->execute();
        $ownsSession = ($ownStmt->get_result()->fetch_row() !== null);
        $ownStmt->close();
    }
    if ($ownsSession === false) {
        $_SESSION['flash_msg']  = 'Attendance session not found.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('attendance'));
        exit();
    }
}

// 🏫 What an edit already holds, read BEFORE anything is deleted, so the class
//    and who of every line survive the rewrite (and a switched-off class that
//    is already on the record stays allowed).
$existing = null;
if ($action === 'update') {
    $existing = AttendanceClasses::existingLines($mysqli, $siteId, (int) ($_POST['sessionID'] ?? 0));
    if ($existing !== null) {
        $whyType = AttendanceClasses::whyTypeChangeRefused($mysqli, $siteId, $serviceTypeID, $existing);
        if ($whyType !== null) {
            $refuse($whyType . ' Nothing was saved.');
        }
    }
}
// 🔒 Two people editing one record: a page older than somebody else's save is told
//    so first, in plain words, before any narrower refusal below can speak (the
//    saved numbers are the ones to start from). Checked again under the row lock
//    in the transaction that writes.
if ($existing !== null && isset($_POST['loadedVersion']) === true && $_POST['loadedVersion'] !== '') {
    $seenVersion = AttendanceClasses::versionOf($mysqli, $siteId, (int) ($_POST['sessionID'] ?? 0));
    if ($seenVersion === null || hash_equals($seenVersion, (string) $_POST['loadedVersion']) === false) {
        $refuse($staleWords, '', 'warning', true);
    }
}
// 🛡️ A class or who line this record already holds must come back in the posted
//    FIELDS. An empty box is a choice (not counted), but a box that was never
//    sent at all means the form was drawn without it, and saving would delete
//    that count without anybody deciding to. This holds when the service type
//    is CHANGED too: the new type's boxes must carry every count the record
//    holds (the edit page draws them filled), or the move would drop them.
if ($existing !== null) {
    $typeChanged = $existing['typeId'] !== $serviceTypeID;
    foreach ($existing['lines'] as $held) {
        $heldClass = $held['classTypeID'];
        $heldWho   = $held['who'];
        if ($heldClass !== null && $heldWho === null) {
            $sent = isset($_POST['classCount']) === true && array_key_exists((string) $heldClass, $_POST['classCount']);
        } elseif ($heldClass !== null) {
            $sent = isset($_POST['classWho'][(string) $heldClass]) === true && array_key_exists((string) $heldWho, $_POST['classWho'][(string) $heldClass]);
        } else {
            $sent = isset($_POST['ownWho']) === true && array_key_exists((string) $heldWho, $_POST['ownWho']);
        }
        if ($sent === false) {
            if ($typeChanged === true) {
                $refuse('This record holds a count (' . $held['groupLabel'] . ') that the form for the service type you chose has no box for, so moving it would delete that count. Nothing was saved. Please open the record again and re-check the counts.');
            }
            $refuse('This record holds a count (' . $held['groupLabel'] . ') that the form did not send back, so saving would delete it. Nothing was saved. Please open the record again and re-check the counts.');
        }
    }
}
$resolved = AttendanceClasses::resolveLines($mysqli, $siteId, $serviceTypeID, $postedLines, $existing);
if ($resolved['ok'] === false) {
    $refuse(implode(' ', $resolved['errors']) . ' Nothing was saved.');
}
$validGroups = [];
foreach ($resolved['rows'] as $row) {
    $validGroups[] = ['label' => $row['groupLabel'], 'count' => $row['headcount'], 'sort' => $row['sortOrder'], 'class' => $row['classTypeID'], 'who' => $row['who']];
}

// -----------------------------------------------------------------------------
// ➕ Create session
// -----------------------------------------------------------------------------
if ($action === 'create') {
    // 👥 The same service recorded twice doubles every total, and two door
    //    stewards on two phones is how it happens. The first press stops and
    //    says who recorded it; "Record anyway" goes through. Never refused
    //    outright: two sessions of one type at one time can be real.
    //    The warning names the person and NEVER a count (D-109).
    //    The confirmation is good only for the type, date and time it was
    //    given about, so changing the date and pressing it asks again.
    //    Two presses at the very same moment can both pass this look-up.
    $duplicateKey = $serviceTypeID . '|' . $sessionDate . '|' . substr((string) $sessionTime, 0, 5);
    // Both warnings below can apply to one save (a class and its service on one
    // date, and a second session of that class at the same time). The hidden
    // field therefore carries EVERY confirmation given so far, joined by ";",
    // so confirming one never un-confirms the other (that used to loop for ever).
    $confirmedKeys = [];
    if (($_POST['confirmDuplicate'] ?? '') === '1') {
        $confirmedKeys = array_values(array_filter(explode(';', (string) ($_POST['duplicateOf'] ?? '')), static fn (string $k): bool => $k !== ''));
    }
    $confirmed = in_array($duplicateKey, $confirmedKeys, true);
    if ($confirmed === false) {
        $dup = $mysqli->prepare(
            'SELECT `u`.`fullName` FROM `tblAttendanceSessions` `s` '
            . 'LEFT JOIN `tblUsers` `u` ON `u`.`userID` = `s`.`createdByID` '
            . 'WHERE `s`.`siteID` = ? AND `s`.`serviceTypeID` = ? AND `s`.`sessionDate` = ? '
            . 'AND `s`.`sessionTime` <=> CAST(? AS TIME) AND `s`.`isDeleted` = 0 ORDER BY `s`.`sessionID` LIMIT 1'
        );
        $dup->bind_param('iiss', $siteId, $serviceTypeID, $sessionDate, $sessionTime);
        $dup->execute();
        $earlier = $dup->get_result()->fetch_assoc();
        $dup->close();
        if ($earlier !== null) {
            $by = trim((string) ($earlier['fullName'] ?? ''));
            $refuse(
                'This service is already recorded' . ($by !== '' ? ' by ' . $by : '') . '. Nothing has been saved yet. '
                . 'If it is a second count of the same service, there is no need to record it. '
                . 'If it really is another session, press "Record anyway".',
                implode(';', array_merge($confirmedKeys, [$duplicateKey])),
                'warning'
            );
        }
    }

    // 🏫 Counted twice? A session for a class and a session for the service it
    //    belongs to, on the same day, may be the same people. The portal cannot
    //    know, so it ADDS what is recorded and says so first (D-295); it never
    //    takes one away. The confirmation is good only for this type and date.
    $bothKey = 'both|' . $serviceTypeID . '|' . $sessionDate;
    if (in_array($bothKey, $confirmedKeys, true) === false) {
        $typeMap = AttendanceClasses::typeMap($mysqli, $siteId);
        $related = array_merge(AttendanceClasses::ancestorIds($typeMap, $serviceTypeID), AttendanceClasses::descendantIds($typeMap, $serviceTypeID));
        if (count($related) > 0) {
            $marks = implode(',', array_fill(0, count($related), '?'));
            $bothStmt = $mysqli->prepare(
                "SELECT COUNT(*) FROM `tblAttendanceSessions` WHERE `siteID` = ? AND `sessionDate` = ? AND `isDeleted` = 0 AND `serviceTypeID` IN ({$marks})"
            );
            $bothStmt->bind_param('is' . str_repeat('i', count($related)), $siteId, $sessionDate, ...$related);
            $bothStmt->execute();
            $bothN = (int) ($bothStmt->get_result()->fetch_row()[0] ?? 0);
            $bothStmt->close();
            if ($bothN > 0) {
                $refuse(
                    'A session for a class of this service, or for the service this is a class of, is already recorded on this date. '
                    . 'They may count the same people, and the totals will add both. Nothing has been saved yet. '
                    . 'If they are different people, press "Record anyway".',
                    implode(';', array_merge($confirmedKeys, [$bothKey])),
                    'warning'
                );
            }
        }
    }

    $mysqli->begin_transaction();

    $stmt = $mysqli->prepare(
        'INSERT INTO tblAttendanceSessions '
        . '(siteID, serviceTypeID, eventID, sessionDate, sessionTime, notes, createdByID, updatedByID) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    if ($stmt === false) {
        $mysqli->rollback();
        $_SESSION['flash_msg']  = t('error.db_create_session');
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('attendance/record'));
        exit();
    }

    $stmt->bind_param('iiisssii', $siteId, $serviceTypeID, $eventID, $sessionDate, $sessionTime, $notes, $userId, $userId);
    $stmt->execute();
    $newSessionId = $stmt->insert_id;
    $stmt->close();

    // 🔢 Insert count rows
    $stmtCount = $mysqli->prepare(
        'INSERT INTO tblAttendanceCounts (sessionID, groupLabel, headcount, sortOrder, classTypeID, who) VALUES (?, ?, ?, ?, ?, ?)'
    );
    if ($stmtCount !== false) {
        foreach ($validGroups as $g) {
            $stmtCount->bind_param('isiiis', $newSessionId, $g['label'], $g['count'], $g['sort'], $g['class'], $g['who']);
            $stmtCount->execute();
        }
        $stmtCount->close();
    }

    $mysqli->commit();

    $totalCount = array_sum(array_column($validGroups, 'count'));
    Logger::activity(
        'AttendanceRecorded',
        'Recorded attendance session #' . $newSessionId . ' for ' . $sessionDate . ' (total: ' . $totalCount . ')',
        $userId
    );

    $_SESSION['flash_msg']  = 'Attendance recorded successfully (total: ' . number_format($totalCount) . ').';
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . Site::url('attendance'));
    exit();
}

// -----------------------------------------------------------------------------
// ✏️ Update session
// -----------------------------------------------------------------------------
if ($action === 'update') {
    $sessionID = (int) ($_POST['sessionID'] ?? 0);
    if ($sessionID <= 0) {
        $_SESSION['flash_msg']  = 'Invalid session ID.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('attendance'));
        exit();
    }

    $mysqli->begin_transaction();

    // 🔒 Two people editing one record: if the record changed after this page was
    //    drawn, the save is refused, never allowed to win silently. Compared under
    //    the session's row lock. A post carrying no version (an old page) is not
    //    checked: the forms always carry it.
    if (isset($_POST['loadedVersion']) === true && $_POST['loadedVersion'] !== '') {
        $nowVersion = AttendanceClasses::versionOf($mysqli, $siteId, $sessionID, true);
        if ($nowVersion === null || hash_equals($nowVersion, (string) $_POST['loadedVersion']) === false) {
            $mysqli->rollback();
            $refuse($staleWords, '', 'warning', true);
        }
    }

    // 📋 Update session record
    $stmt = $mysqli->prepare(
        'UPDATE tblAttendanceSessions SET '
        . 'serviceTypeID = ?, eventID = ?, sessionDate = ?, sessionTime = ?, notes = ?, updatedByID = ? '
        . 'WHERE sessionID = ? AND isDeleted = 0 AND siteID = ?'
    );
    if ($stmt === false) {
        $mysqli->rollback();
        $_SESSION['flash_msg']  = t('error.db_update_session');
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('attendance'));
        exit();
    }

    $stmt->bind_param('iisssiii', $serviceTypeID, $eventID, $sessionDate, $sessionTime, $notes, $userId, $sessionID, $siteId);
    $stmt->execute();
    $stmt->close();

    // 🗑️ Delete old count rows and re-insert
    $stmtDel = $mysqli->prepare('DELETE FROM tblAttendanceCounts WHERE sessionID = ?');
    if ($stmtDel !== false) {
        $stmtDel->bind_param('i', $sessionID);
        $stmtDel->execute();
        $stmtDel->close();
    }

    // 🔢 Insert new count rows
    $stmtCount = $mysqli->prepare(
        'INSERT INTO tblAttendanceCounts (sessionID, groupLabel, headcount, sortOrder, classTypeID, who) VALUES (?, ?, ?, ?, ?, ?)'
    );
    if ($stmtCount !== false) {
        foreach ($validGroups as $g) {
            $stmtCount->bind_param('isiiis', $sessionID, $g['label'], $g['count'], $g['sort'], $g['class'], $g['who']);
            $stmtCount->execute();
        }
        $stmtCount->close();
    }

    $mysqli->commit();

    $totalCount = array_sum(array_column($validGroups, 'count'));
    Logger::activity(
        'AttendanceUpdated',
        'Updated attendance session #' . $sessionID . ' for ' . $sessionDate . ' (total: ' . $totalCount . ')',
        $userId
    );

    $_SESSION['flash_msg']  = 'Attendance updated successfully (total: ' . number_format($totalCount) . ').';
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . Site::url('attendance'));
    exit();
}

// 🚫 Unknown action
$_SESSION['flash_msg']  = 'Unknown action.';
$_SESSION['flash_type'] = 'warning';
header('Location: ' . Site::url('attendance/record'));
exit();
