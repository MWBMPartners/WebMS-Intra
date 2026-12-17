<?php
// Path: _apps/calendar/teams-create.php
/**
 * Add a Microsoft Teams meeting to a calendar event, in the Microsoft account
 * of the person pressing the button (the owner's choice).
 *
 * Who may: an administrator, or a coordinator of the event — the same gate as
 * every other write handler under calendar/, and as zoom-create.php.
 *
 * The event's start and end are readings on the event's own clock; Teams'
 * meetingPayload() turns them into moments on that clock (#777). Nothing here
 * builds a moment from a stored reading with strtotime().
 *
 * @package   Portal\Calendar
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Site;
use Portal\Core\Teams;

Auth::ensureSession();
Auth::requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$siteId  = Site::id();
$userId  = (int) ($_SESSION['user_id'] ?? 0);
$eventId = (int) ($_POST['eventID'] ?? 0);

if ($eventId <= 0 || (App::isAdmin() === false && Auth::isCoordinatorOf($eventId) === false)) {
    http_response_code(403);
    exit('Forbidden');
}

$flash = static function (string $msg, string $type) use ($eventId): void {
    $_SESSION['flash_msg']  = $msg;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . Site::url('calendar/event') . '?id=' . $eventId);
    exit();
};

if ((string) (App::settings()['teams']['enabled'] ?? '0') !== '1') {
    $flash('Microsoft Teams meetings are switched off for this organisation.', 'danger');
}

// Imported events are read-only (#514 D5): exactly as "not found" as a missing one.
$event = null;
$stmt = $mysqli->prepare(
    'SELECT `eventID`, `eventName`, `startDateTime`, `endDateTime`, `timezone` FROM `tblEvents` '
    . 'WHERE `eventID` = ? AND `siteID` = ? AND `externalFeedID` IS NULL LIMIT 1'
);
if ($stmt !== false) {
    $stmt->bind_param('ii', $eventId, $siteId);
    $stmt->execute();
    $event = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
if ($event === null) {
    $flash('Event not found.', 'danger');
}

$existing = null;
$stmt = $mysqli->prepare('SELECT `meetingID` FROM `tblTeamsMeeting` WHERE `eventID` = ? LIMIT 1');
if ($stmt !== false) {
    $stmt->bind_param('i', $eventId);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
if ($existing !== null) {
    $flash('This event already has a Teams meeting.', 'info');
}

$account = Teams::loadValidAccount($mysqli, $siteId, $userId);
if ($account === null) {
    $flash('Connect your Microsoft account first (My Account, Microsoft Teams), then press the button again. If you have connected before, Microsoft may have ended the connection; connecting again fixes it.', 'warning');
}

$payload = Teams::meetingPayload(
    (string) $event['eventName'],
    (string) $event['startDateTime'],
    $event['endDateTime'] !== null ? (string) $event['endDateTime'] : null,
    Site::zoneFor((string) ($event['timezone'] ?? ''))
);
if ($payload === null) {
    $flash('This event has no start time Teams can be given.', 'danger');
}

$meeting = Teams::createMeeting($account['accessToken'], $payload);
$joinUrl = is_array($meeting) === true ? Teams::joinUrlFrom($meeting) : '';
$teamsId = is_array($meeting) === true ? trim((string) ($meeting['id'] ?? '')) : '';
if ($joinUrl === '' || $teamsId === '' || strlen($teamsId) > 255) {
    $flash('Microsoft did not create the meeting. Your organisation\'s Microsoft 365 may not let your account create Teams meetings this way; nothing was added to the event.', 'danger');
}

// The unique key on `eventID` is the backstop for two presses at once: the
// second insert is refused, and the meeting it made is deleted again so it is
// not left behind in Teams with nothing pointing at it.
$saved = false;
try {
    $ins = $mysqli->prepare(
        'INSERT INTO `tblTeamsMeeting` (`siteID`, `eventID`, `accountID`, `teamsMeetingId`, `joinUrl`, `subject`, `createdByID`) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    if ($ins !== false) {
        $accId   = (int) $account['accountID'];
        $subject = (string) $payload['subject'];
        $ins->bind_param('iiisssi', $siteId, $eventId, $accId, $teamsId, $joinUrl, $subject, $userId);
        $saved = $ins->execute();
        $ins->close();
    }
} catch (\mysqli_sql_exception $e) {
    $saved = false;
}
if ($saved === false) {
    $undone = Teams::deleteMeeting($account['accessToken'], $teamsId);
    $flash($undone === true
        ? 'The meeting could not be added to the event (perhaps somebody else added one at the same moment), so it was deleted from Teams again.'
        : 'The meeting could not be added to the event, and Microsoft did not confirm it was deleted again. It may still be in your Teams calendar; delete it there if you do not need it.', 'danger');
}

Logger::activity('TeamsMeetingCreated', 'Added a Teams meeting to event ' . $eventId, $userId);
$flash('Teams meeting added. It is in your Teams calendar, and members who can see this event see the join link.', 'success');
