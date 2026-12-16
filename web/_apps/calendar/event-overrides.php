<?php
// Path: _apps/calendar/event-overrides.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — "change just this date" signpost
 * -----------------------------------------------------------------------------
 * This address used to hold a form for overriding or cancelling one date of a
 * repeating series, saved into `tblEventOccurrenceOverrides`. NOTHING ever read
 * that table: the calendar, the feeds and the event's own page draw each date
 * from its own row in `tblEvents`. So an administrator could "cancel" a date
 * here, be shown a Cancelled badge, and the date stayed on everybody's
 * calendar. The form and its save handler were removed in December 2026
 * (migration 309). The table is kept, because an installation may hold rows.
 *
 * What is left says where the job is really done, for anybody who arrives by
 * an old link or a bookmark.
 *
 * @package   Portal\Calendar
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/333
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$eventId = (int) ($_GET['eventID'] ?? 0);
if ($eventId <= 0 || (App::isAdmin() === false && Auth::isCoordinatorOf($eventId) === false)) {
    http_response_code(403);
    exit('Forbidden');
}
$siteId = Site::id();

// Imported events are read-only (#514 D5); this makes an imported event exactly as "not found" as a missing one.
$stmt = $mysqli->prepare('SELECT `eventID`, `eventName` FROM `tblEvents` WHERE `eventID` = ? AND `siteID` = ? AND `isDeleted` = 0 AND `externalFeedID` IS NULL');
$stmt->bind_param('ii', $eventId, $siteId);
$stmt->execute();
$event = $stmt->get_result()->fetch_assoc() ?: null;
$stmt->close();
if ($event === null) {
    http_response_code(404);
    exit('Event not found');
}

$pageTitle   = 'Change one date';
$pageSection = 'calendar';
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width:760px;">
    <h1 class="h4 mb-2"><?php echo htmlspecialchars((string) $event['eventName'], ENT_QUOTES, 'UTF-8'); ?></h1>
    <p>Each date in a series is its own event. To change or cancel just this date, edit it.</p>
    <?php if (App::isAdmin() === true): ?>
        <a class="btn btn-primary" href="<?php echo htmlspecialchars(Site::url('calendar/manage'), ENT_QUOTES, 'UTF-8'); ?>?edit=<?php echo $eventId; ?>">Edit this date</a>
    <?php else: ?>
        <p>You coordinate this event. To change its details, ask an administrator.</p>
        <a class="btn btn-primary" href="<?php echo htmlspecialchars(Site::url('calendar/event/hub'), ENT_QUOTES, 'UTF-8'); ?>?eventID=<?php echo $eventId; ?>">Open event hub</a>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
