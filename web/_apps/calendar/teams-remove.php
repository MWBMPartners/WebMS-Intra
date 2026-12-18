<?php
// Path: _apps/calendar/teams-remove.php
/**
 * Remove the Microsoft Teams meeting from a calendar event.
 *
 * The link is always removed from the portal. The MEETING can only be
 * deleted from Teams by the account it was made in, so the portal asks
 * Microsoft to delete it only when the person pressing the button IS that
 * account's owner — and then says what Microsoft answered. Anybody else is
 * told plainly that the meeting is still in its creator's Teams calendar.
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

$meeting = null;
$stmt = $mysqli->prepare(
    'SELECT `m`.`meetingID`, `m`.`teamsMeetingId`, `a`.`userID` AS `ownerID` FROM `tblTeamsMeeting` `m` '
    . 'INNER JOIN `tblTeamsAccount` `a` ON `a`.`accountID` = `m`.`accountID` '
    . 'WHERE `m`.`eventID` = ? AND `m`.`siteID` = ? LIMIT 1'
);
if ($stmt !== false) {
    $stmt->bind_param('ii', $eventId, $siteId);
    $stmt->execute();
    $meeting = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

if ($meeting === null) {
    $_SESSION['flash_msg']  = 'No Teams meeting is linked to this event.';
    $_SESSION['flash_type'] = 'info';
} else {
    $deletedInTeams = null; // null = not ours to delete; true/false = Microsoft's answer
    if ((int) $meeting['ownerID'] === $userId) {
        $account = Teams::loadValidAccount($mysqli, $siteId, $userId);
        $deletedInTeams = $account !== null && Teams::deleteMeeting($account['accessToken'], (string) $meeting['teamsMeetingId']);
    }
    $d = $mysqli->prepare('DELETE FROM `tblTeamsMeeting` WHERE `meetingID` = ? AND `siteID` = ?');
    if ($d !== false) {
        $mid = (int) $meeting['meetingID'];
        $d->bind_param('ii', $mid, $siteId);
        $d->execute();
        $d->close();
    }
    Logger::activity('TeamsMeetingRemoved', 'Removed the Teams meeting from event ' . $eventId, $userId);
    $_SESSION['flash_type'] = 'success';
    if ($deletedInTeams === true) {
        $_SESSION['flash_msg'] = 'The Teams meeting was removed from this event and deleted from Microsoft Teams.';
    } elseif ($deletedInTeams === false) {
        $_SESSION['flash_msg']  = 'The Teams link was removed from this event, but Microsoft did not confirm the meeting was deleted. It may still be in your Teams calendar; delete it there if you no longer need it.';
        $_SESSION['flash_type'] = 'warning';
    } else {
        $_SESSION['flash_msg'] = 'The Teams link was removed from this event. The meeting itself was made in somebody else\'s Microsoft account and is still in their Teams calendar; only they can delete it there.';
    }
}

header('Location: ' . Site::url('calendar/event') . '?id=' . $eventId);
exit();
