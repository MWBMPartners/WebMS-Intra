<?php
// Path: _apps/attendance/api/update.php
/**
 * -----------------------------------------------------------------------------
 * Attendance API — Update Session 📋
 * -----------------------------------------------------------------------------
 * Dual-mode (bearer API key OR admin session) endpoint that patches an
 * existing attendance session. Only fields present in the body are touched.
 * When `counts` is present, ALL existing headcount rows for the session are
 * replaced (delete + re-insert) inside the same transaction.
 *
 *   PUT/PATCH /api/v1/attendance/{id}
 *   (or POST /api/attendance/update?id=N — legacy alias, {"sessionID": N} in body)
 *
 * Updatable fields: sessionDate, sessionTime, serviceTypeID, eventID, notes, counts.
 *
 * @package   Portal\API\Attendance
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/323
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\ApiAuth;
use Portal\Core\ApiResponse;
use Portal\Core\App;
use Portal\Core\AttendanceClasses;
use Portal\Core\AttendanceRules;
use Portal\Core\Logger;
use Portal\Core\Site;

ApiAuth::requireMethod('POST');
$body = ApiAuth::requireWrite('attendance:write', sessionNeedsAdmin: true);

$sessionId = (int) ($_GET['id'] ?? $body['sessionID'] ?? 0);
if ($sessionId <= 0) {
    ApiResponse::error('sessionID is required', 400);
}

$db     = App::db();
$siteId = Site::id();

// 🔍 Fetch the existing (non-deleted) row for this site — 404 otherwise
$fetch = $db->prepare(
    'SELECT sessionID, siteID, serviceTypeID, eventID, sessionDate, sessionTime, notes, isDeleted '
    . 'FROM tblAttendanceSessions WHERE sessionID = ? AND siteID = ? AND isDeleted = 0 LIMIT 1'
);
if ($fetch === false) {
    Logger::errorPlatform('MySQL', 'Error', 'API_ATT_UPDATE_FETCH_PREP', $db->error, '');
    ApiResponse::error('Database error', 500);
}
$fetch->bind_param('ii', $sessionId, $siteId);
$fetch->execute();
$old = $fetch->get_result()->fetch_assoc();
$fetch->close();
if ($old === null) {
    ApiResponse::error('Attendance session not found', 404);
}

// -----------------------------------------------------------------------------
// 🛠️ Validate + collect provided scalar fields
// -----------------------------------------------------------------------------
$new = $old;
$set    = [];
$types  = '';
$params = [];

if (array_key_exists('serviceTypeID', $body) === true) {
    $serviceTypeId = (int) $body['serviceTypeID'];
    $check = $db->prepare(
        'SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE serviceTypeID = ? AND siteID = ? LIMIT 1'
    );
    if ($check === false) {
        ApiResponse::error('Database error', 500);
    }
    $check->bind_param('ii', $serviceTypeId, $siteId);
    $check->execute();
    $exists = $check->get_result()->fetch_assoc() !== null;
    $check->close();
    if ($exists === false) {
        ApiResponse::error('serviceTypeID does not exist for this site', 400);
    }
    $set[]    = 'serviceTypeID = ?';
    $types   .= 'i';
    $params[] = $serviceTypeId;
    $new['serviceTypeID'] = $serviceTypeId;
}

if (array_key_exists('eventID', $body) === true) {
    $eventId = ($body['eventID'] === null || $body['eventID'] === '') ? null : (int) $body['eventID'];
    if ($eventId !== null) {
        // Imported events are read-only (#514 D5); this makes an imported event exactly as "not found" as a missing one.
        $evCheck = $db->prepare(
            'SELECT eventID FROM tblEvents WHERE eventID = ? AND siteID = ? AND isDeleted = 0 AND externalFeedID IS NULL LIMIT 1'
        );
        if ($evCheck === false) {
            ApiResponse::error('Database error', 500);
        }
        $evCheck->bind_param('ii', $eventId, $siteId);
        $evCheck->execute();
        $evExists = $evCheck->get_result()->fetch_assoc() !== null;
        $evCheck->close();
        if ($evExists === false) {
            ApiResponse::error('eventID does not exist for this site', 400);
        }
    }
    $set[]    = 'eventID = ?';
    $types   .= 'i';
    $params[] = $eventId;
    $new['eventID'] = $eventId;
}

if (array_key_exists('sessionDate', $body) === true) {
    $sessionDateRaw = trim((string) $body['sessionDate']);
    $sessionDateObj = \DateTimeImmutable::createFromFormat('Y-m-d', $sessionDateRaw);
    if ($sessionDateObj === false || $sessionDateObj->format('Y-m-d') !== $sessionDateRaw) {
        ApiResponse::error('sessionDate must be a valid Y-m-d date', 400);
    }
    $set[]    = 'sessionDate = ?';
    $types   .= 's';
    $params[] = $sessionDateObj->format('Y-m-d');
    $new['sessionDate'] = $sessionDateObj->format('Y-m-d');
}

if (array_key_exists('sessionTime', $body) === true) {
    $sessionTime = null;
    if ($body['sessionTime'] !== null && trim((string) $body['sessionTime']) !== '') {
        $timeRaw = trim((string) $body['sessionTime']);
        // 🕐 VALIDATED AS TEXT — see `create.php` for the measurement. This
        //    used `createFromFormat('H:i', $timeRaw)` with no date and no
        //    zone, which means "today, in whatever zone this server uses", and
        //    on the morning the clocks go forward PHP moves a reading in the
        //    hour that does not exist — so the comparison with what was posted
        //    failed and every session time from 01:00 to 01:59 was refused as
        //    invalid, for one morning a year (#777).
        if (preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', $timeRaw) !== 1) {
            ApiResponse::error('sessionTime must be a valid H:i time', 400);
        }
        $sessionTime = $timeRaw . ':00';
    }
    $set[]    = 'sessionTime = ?';
    $types   .= 's';
    $params[] = $sessionTime;
    $new['sessionTime'] = $sessionTime;
}

if (array_key_exists('notes', $body) === true) {
    $notes = $body['notes'] === null ? null : trim((string) $body['notes']);
    if ($notes === '') {
        $notes = null;
    }
    $set[]    = 'notes = ?';
    $types   .= 's';
    $params[] = $notes;
    $new['notes'] = $notes;
}

// 📝 A type such as "Other" must say what it was in `notes`. Checked only when the
//    request changes the type or the notes, so an older "Other" session with empty
//    notes can still have its counts or date corrected without being forced.
if (array_key_exists('serviceTypeID', $body) === true || array_key_exists('notes', $body) === true) {
    if (AttendanceRules::typeIdNeedsNote($db, (int) $new['serviceTypeID'], $siteId) === true
        && AttendanceRules::noteIsMissing($new['notes'] !== null ? (string) $new['notes'] : null) === true) {
        ApiResponse::error(AttendanceRules::NOTE_REQUIRED_MESSAGE, 422);
    }
}

// 📊 Optional replace-all counts payload
$hasCounts = array_key_exists('counts', $body) === true && is_array($body['counts']) === true;
$counts    = [];
if ($hasCounts === true) {
    foreach ($body['counts'] as $idx => $countRow) {
        if (is_array($countRow) === false) {
            ApiResponse::error('Each counts entry must be an object', 400);
        }
        // 🏫 A line may name a class (`classTypeID`) and/or a kind of person (`who`),
        //    D-295. Such a line needs no `groupLabel`: the portal writes the words
        //    itself, so every reader and export shows the same. Whether the class is
        //    allowed is judged below by AttendanceClasses::resolveLines().
        $isClassLine = (isset($countRow['classTypeID']) === true && $countRow['classTypeID'] !== null && $countRow['classTypeID'] !== '')
            || (isset($countRow['who']) === true && $countRow['who'] !== null && $countRow['who'] !== '');
        $groupLabel = is_string($countRow['groupLabel'] ?? '') === true ? trim((string) ($countRow['groupLabel'] ?? '')) : '';
        if ($isClassLine === false && ($groupLabel === '' || mb_strlen($groupLabel) > 100)) {
            ApiResponse::error('counts[' . $idx . '].groupLabel is required and must be ≤100 characters', 400);
        }
        $headcount = (int) ($countRow['headcount'] ?? -1);
        if ($headcount < 0) {
            ApiResponse::error('counts[' . $idx . '].headcount must be an integer ≥ 0', 400);
        }
        $sortOrder = isset($countRow['sortOrder']) === true ? (int) $countRow['sortOrder'] : (int) $idx;
        $counts[] = [
            'groupLabel'  => $groupLabel,
            'headcount'   => $headcount,
            'sortOrder'   => $sortOrder,
            'classTypeID' => $countRow['classTypeID'] ?? null,
            'who'         => $countRow['who'] ?? null,
        ];
    }
}

// 🏫 Classes and "who" (D-295), judged exactly as the record form does.
//    An edit deletes and writes again every line, so the lines the record holds
//    now are read FIRST: the ones the request names keep their words, and an
//    older client that sends only plain lines cannot wipe the classes by
//    accident (409 unless it says `replaceClassLines: true`).
$existingLines = AttendanceClasses::existingLines($db, $siteId, $sessionId);
if ($existingLines === null) {
    ApiResponse::error('Attendance session not found', 404);
}
if (array_key_exists('serviceTypeID', $body) === true && $hasCounts === false) {
    $whyType = AttendanceClasses::whyTypeChangeRefused($db, $siteId, (int) $new['serviceTypeID'], $existingLines);
    if ($whyType !== null) {
        ApiResponse::error($whyType, 409);
    }
}
if ($hasCounts === true) {
    $resolved = AttendanceClasses::resolveLines($db, $siteId, (int) $new['serviceTypeID'], $counts, $existingLines);
    if ($resolved['ok'] === false) {
        ApiResponse::error(implode(' ', $resolved['errors']), 422);
    }
    $namesClass = false;
    foreach ($resolved['rows'] as $row) {
        if ($row['classTypeID'] !== null || $row['who'] !== null) {
            $namesClass = true;
        }
    }
    if (count($existingLines['lines']) > 0 && $namesClass === false && ($body['replaceClassLines'] ?? false) !== true) {
        ApiResponse::error(
            'This session holds counts for classes, and the counts you sent name none, so saving them would remove every class count. '
            . 'Send the classes again (classTypeID and who on each line), or send "replaceClassLines": true to replace them on purpose.',
            409
        );
    }
    $counts = $resolved['rows'];
}

if (count($set) === 0 && $hasCounts === false) {
    ApiResponse::error('No updatable fields in request body', 400);
}

$actorId = ApiAuth::actorUserId();

// -----------------------------------------------------------------------------
// 💾 Transaction: scalar update + optional counts replace-all
// -----------------------------------------------------------------------------
App::beginTransaction();
try {
    // 🔒 The session's row lock, taken for every update (a counts-only one too), so
    //    two writers of one session wait for each other, exactly as the record page's
    //    save does, and the later one writes on top of the earlier one's finished work.
    $lockStmt = $db->prepare('SELECT sessionID FROM tblAttendanceSessions WHERE sessionID = ? AND siteID = ? AND isDeleted = 0 FOR UPDATE');
    if ($lockStmt === false) {
        throw new \RuntimeException('Could not lock the session.');
    }
    $lockStmt->bind_param('ii', $sessionId, $siteId);
    $lockStmt->execute();
    $lockedRow = $lockStmt->get_result()->fetch_assoc();
    $lockStmt->close();
    // 🔒 A session deleted between the first read and this lock is NOT written to:
    //    the lock finds no row, and that is a 404, exactly as if it had never been there.
    if ($lockedRow === null) {
        throw new \DomainException('Attendance session not found', 404);
    }
    // 🔒 What the request was judged against (the record's lines) was read before the
    //    lock; read it again now it is held, and refuse if it moved, rather than write
    //    a replacement built on lines somebody else has just changed.
    $linesNow = AttendanceClasses::existingLines($db, $siteId, $sessionId);
    if ($linesNow === null) {
        throw new \DomainException('Attendance session not found', 404);
    }
    if (json_encode($linesNow) !== json_encode($existingLines)) {
        throw new \DomainException('This session was changed by somebody else while your request was being checked. Nothing was saved; please read it again and resend.', 409);
    }

    if (count($set) > 0) {
        $set[]    = 'updatedByID = ?';
        $types   .= 'i';
        $params[] = $actorId;

        $sql = 'UPDATE tblAttendanceSessions SET ' . implode(', ', $set)
             . ' WHERE sessionID = ? AND siteID = ?';
        $types   .= 'ii';
        $params[] = $sessionId;
        $params[] = $siteId;

        $stmt = $db->prepare($sql);
        if ($stmt === false) {
            throw new \RuntimeException('Failed to prepare session update: ' . $db->error);
        }
        $stmt->bind_param($types, ...$params);
        if ($stmt->execute() === false) {
            throw new \RuntimeException('Failed to update session: ' . $stmt->error);
        }
        $stmt->close();
    }

    if ($hasCounts === true) {
        $delStmt = $db->prepare('DELETE FROM tblAttendanceCounts WHERE sessionID = ?');
        if ($delStmt === false) {
            throw new \RuntimeException('Failed to prepare count delete: ' . $db->error);
        }
        $delStmt->bind_param('i', $sessionId);
        if ($delStmt->execute() === false) {
            throw new \RuntimeException('Failed to clear existing counts: ' . $delStmt->error);
        }
        $delStmt->close();

        if (count($counts) > 0) {
            $countStmt = $db->prepare(
                'INSERT INTO tblAttendanceCounts (sessionID, groupLabel, headcount, sortOrder, classTypeID, who) '
                . 'VALUES (?, ?, ?, ?, ?, ?)'
            );
            if ($countStmt === false) {
                throw new \RuntimeException('Failed to prepare count insert: ' . $db->error);
            }
            foreach ($counts as $c) {
                $countStmt->bind_param(
                    'isiiis',
                    $sessionId, $c['groupLabel'], $c['headcount'], $c['sortOrder'], $c['classTypeID'], $c['who']
                );
                if ($countStmt->execute() === false) {
                    throw new \RuntimeException('Failed to insert count row: ' . $countStmt->error);
                }
            }
            $countStmt->close();
        }
        $new['countsCount'] = count($counts);
    }

    App::commit();
} catch (\DomainException $ex) {
    App::rollback();
    ApiResponse::error($ex->getMessage(), $ex->getCode());
} catch (\Throwable $ex) {
    App::rollback();
    Logger::errorPlatform('MySQL', 'Error', 'API_ATT_UPDATE_FAIL', $ex->getMessage(), '');
    ApiResponse::error('Database error', 500);
}

Logger::audit('tblAttendanceSessions', $sessionId, 'update', $old, $new);
Logger::activity('ApiAttendanceUpdate', 'API: updated attendance session #' . $sessionId);

ApiResponse::success(['sessionID' => $sessionId], 200);
