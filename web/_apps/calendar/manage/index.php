<?php
// Path: public_html/calendar/manage/index.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — Event Management 📅
 * -----------------------------------------------------------------------------
 * Admin page for listing, creating, and editing events. Shows all events
 * including drafts and deleted (with filter). Uses modals or inline forms
 * for create/edit operations.
 *
 * @package   Portal\Calendar
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.4.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/436
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AppRegistry;
use Portal\Core\Auth;
use Portal\Core\Events;
use Portal\Core\HiddenSeriesDates;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\Venues;

// 📌 Page metadata
$pageTitle   = 'Manage Events';
$pageSection = 'calendar';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Calendar' => Site::url('calendar'), 'Manage' => ''];

// 🛡️ Admin access check
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// 🌐 Multi-site scope
$siteId = Site::id();

// -----------------------------------------------------------------------------
// 🔍 Check if we're editing a specific event
// -----------------------------------------------------------------------------
$editId     = (int) ($_GET['edit'] ?? 0);
$editEvent  = null;
// Set below when the date asked for is one of this organisation's HIDDEN dates (#1000).
$hiddenEdit = null;
$editPeople = [];

if ($editId > 0) {
    // Imported events are read-only (#514 D5); this makes an imported event exactly as "not found" as a missing one,
    // so the manage form can never be opened to edit one.
    $stmt = $mysqli->prepare('SELECT * FROM tblEvents WHERE eventID = ? AND siteID = ? AND externalFeedID IS NULL LIMIT 1');
    if ($stmt !== false) {
        $stmt->bind_param('ii', $editId, $siteId);
        $stmt->execute();
        $editEvent = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }

    // 🚫 A HIDDEN DATE IS NOT OPENED FOR EDITING (#1000).
    //    This load has no `isDeleted` test on purpose — it is what lets the
    //    page say WHY instead of a bare "not found" — so the test is here. A
    //    hidden date's status decides what it comes back as (D-145 to D-147),
    //    and the series bulk update and the events API already refuse to
    //    change one; this form, and `save.php` behind it, used not to.
    //
    //    The words are truthful rather than "not found" because the row is
    //    THIS organisation's (the load is scoped to `siteID`), and a hidden date
    //    of an administrator's own organisation is no secret from them — its
    //    series' bulk-edit page lists it. Another organisation's number never
    //    gets this far: the load above finds nothing, exactly as before.
    if ($editEvent !== null && (int) ($editEvent['isDeleted'] ?? 0) === 1) {
        $hiddenSeries = $editEvent['seriesID'] === null ? null : (int) $editEvent['seriesID'];
        $hiddenEdit   = [
            'words'    => HiddenSeriesDates::editRefusalWords($hiddenSeries, false),
            'seriesID' => $hiddenSeries,
        ];
        $editEvent = null;
    }

    if ($editEvent !== null) {
        // 📋 Fetch event people for edit form
        $stmt = $mysqli->prepare(
            'SELECT ep.*, u.fullName FROM tblEventPeople ep '
            . 'LEFT JOIN tblUsers u ON u.userID = ep.userID '
            . 'WHERE ep.eventID = ? ORDER BY ep.sortOrder'
        );
        if ($stmt !== false) {
            $stmt->bind_param('i', $editId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($r = $result->fetch_assoc()) {
                $editPeople[] = $r;
            }
            $stmt->close();
        }

        $pageTitle = 'Edit: ' . $editEvent['eventName'];
        $breadcrumbs = ['Dashboard' => Site::url(''), 'Calendar' => Site::url('calendar'), 'Manage' => Site::url('calendar/manage'), 'Edit' => ''];
    }
}

// -----------------------------------------------------------------------------
// 📋 Fetch reference data for forms
// -----------------------------------------------------------------------------
$categories = [];
$stmtCat = $mysqli->prepare('SELECT categoryID, categoryName FROM tblEventCategories WHERE isActive = 1 AND siteID = ? ORDER BY sortOrder');
if ($stmtCat !== false) {
    $stmtCat->bind_param('i', $siteId);
    $stmtCat->execute();
    $resultCat = $stmtCat->get_result();
    while ($r = $resultCat->fetch_assoc()) {
        $categories[] = $r;
    }
    $stmtCat->close();
}

$eventTypes = [];
$stmtType = $mysqli->prepare('SELECT typeID, parentID, typeName FROM tblEventTypes WHERE isActive = 1 AND siteID = ? ORDER BY sortOrder');
if ($stmtType !== false) {
    $stmtType->bind_param('i', $siteId);
    $stmtType->execute();
    $resultType = $stmtType->get_result();
    while ($r = $resultType->fetch_assoc()) {
        $eventTypes[] = $r;
    }
    $stmtType->close();
}

// 👁️ EventVisibility (#514 D5, fix round 1: checker finding 6 — a plan gap, not a slip in the
// original build). Imported events are read-only, and so is any series that holds one
// (calendar/manage/series.php enforces this on the series page itself) — but before this fix, this
// drop-down still OFFERED an imported series to whoever is creating or editing an own event, and
// manage/save.php below stored whatever seriesID was posted with no check at all. So an
// administrator could put one of their own events inside a series the importer manages, silently
// mixing the two. The same NOT EXISTS test the series page's own list uses is repeated here.
$seriesList = [];
$stmtSeries = $mysqli->prepare(
    'SELECT s.seriesID, s.seriesName FROM tblEventSeries s '
    . 'WHERE s.isActive = 1 AND s.siteID = ? '
    . '  AND NOT EXISTS (SELECT 1 FROM tblEvents xi WHERE xi.seriesID = s.seriesID AND xi.externalFeedID IS NOT NULL) '
    . 'ORDER BY s.seriesName'
);
if ($stmtSeries !== false) {
    $stmtSeries->bind_param('i', $siteId);
    $stmtSeries->execute();
    $resultSeries = $stmtSeries->get_result();
    while ($r = $resultSeries->fetch_assoc()) {
        $seriesList[] = $r;
    }
    $stmtSeries->close();
}

// -----------------------------------------------------------------------------
// 🏛️ Venue Bookings integration (#429, #436) — Surface A support + the
// persistent venue/room picker. Guarded behind AppRegistry::isEnabled
// ('venues') + try/catch so a disabled app, a missing _core/apps/venues.php
// registry entry, OR any Venues:: exception leaves the event form
// byte-identical to pre-#429 output (security item 14): no venue field is
// rendered when $venueOptions stays empty.
// -----------------------------------------------------------------------------
$defaultVenueId   = 0;
$venueOptions     = [];
$venueRoomOptions = [];   // #436: venueID => [{roomID, roomName}, …], active rooms only
if (AppRegistry::isEnabled('venues') === true) {
    try {
        $defaultVenueId = (int) (App::settings('venues.calendar_default_venue') ?? 0);
        $venueOptions   = Venues::listVenues($siteId, true);
        // 🚪 #436 — one small listRooms() query per venue. Venue counts are
        // tiny (external hired buildings — typically 1-3 per site), so N
        // small queries beat standing up a new API endpoint (which would
        // need its own api.venues.rooms.enabled flag — see the ApiRouter
        // routing trap).
        foreach ($venueOptions as $vOpt) {
            $rooms = Venues::listRooms((int) $vOpt['venueID'], $siteId, true);
            foreach ($rooms as $r) {
                $venueRoomOptions[(int) $vOpt['venueID']][] = [
                    'roomID'   => (int) $r['roomID'],
                    'roomName' => (string) $r['roomName'],
                ];
            }
        }
    } catch (\Throwable $e) {
        error_log('Calendar manage: venue integration failed: ' . $e->getMessage());
        $defaultVenueId   = 0;
        $venueOptions     = [];
        $venueRoomOptions = [];
    }
}

// What was typed into "Create New Event" when the handler last refused it.
// Shown once, and only to the organisation it was typed for.
$draftEvent = null;
if ($editEvent === null && is_array($_SESSION['event_form_draft'] ?? null) === true) {
    if ((int) ($_SESSION['event_form_draft']['siteId'] ?? 0) === $siteId) {
        $draftEvent = (array) ($_SESSION['event_form_draft']['fields'] ?? []);
    }
    unset($_SESSION['event_form_draft']);
}

// 📣 The Publish button for a draft that was just saved (#1238). save.php left
//    only the event's number; whether a button is offered is decided on the row
//    as it is now. A date in a series gets a link to the series' bulk-edit page
//    instead, which publishes every date in one step. The handler asks all of
//    its own rules again, so this only decides what is drawn.
$publishOffer = null;
$offered      = $_SESSION['event_publish_offer'] ?? null;
unset($_SESSION['event_publish_offer']);
if (is_array($offered) === true && (int) ($offered['siteId'] ?? 0) === $siteId) {
    $offerId   = (int) ($offered['eventID'] ?? 0);
    $offerStmt = $mysqli->prepare(
        'SELECT `eventID`, `seriesID` FROM `tblEvents` WHERE `eventID` = ? AND `siteID` = ? '
        . "AND `status` = 'draft' AND `isDeleted` = 0 AND `externalFeedID` IS NULL "
        . "AND (`submissionStatus` IS NULL OR `submissionStatus` <> 'pending') LIMIT 1"
    );
    if ($offerStmt !== false) {
        $offerStmt->bind_param('ii', $offerId, $siteId);
        $offerStmt->execute();
        $publishOffer = $offerStmt->get_result()->fetch_assoc();
        $offerStmt->close();
    }
}

// 📋 Flash message
$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? 'info';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

// -----------------------------------------------------------------------------
// 📋 Fetch event list (if not editing)
// -----------------------------------------------------------------------------
$events = [];
if ($editEvent === null) {
    $filterStatus = trim($_GET['status'] ?? '');
    // Coming events first, soonest at the top: this Sunday used to be pages
    // away, behind everything already booked for next year. Events that are
    // over are behind the "Past events" switch.
    $showPast   = ($_GET['past'] ?? '') === '1';
    $filterName = mb_substr(trim(is_string($_GET['q'] ?? '') === true ? (string) ($_GET['q'] ?? '') : ''), 0, 80);
    $page    = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = 25;
    $offset  = ($page - 1) * $perPage;

    // Imported events are read-only (#514 D5) and are managed at /admin/calendar/feeds instead;
    // this keeps them off the manage list entirely, and off its count, so nobody can open a form
    // that has nowhere to save.
    $conditions = ['e.isDeleted = 0', 'e.siteID = ?', 'e.externalFeedID IS NULL'];
    $params = [$siteId];
    $types  = 'i';

    if ($filterStatus !== '') {
        $conditions[] = 'e.status = ?';
        $params[]     = $filterStatus;
        $types       .= 's';
    }

    if ($filterName !== '') {
        $conditions[] = 'e.eventName LIKE ?';
        $params[]     = '%' . addcslashes($filterName, '%_\\') . '%';
        $types       .= 's';
    }
    // "Over" is asked on each event's own clock (#804), and by the same rule
    // as the event's own page (Events::isOver()): a timed event by its end, so
    // a service under way is still in the coming list; an all-day event, or
    // one with no end, only once its last day has passed.
    $nowOnClock   = Events::nowOnItsOwnClock($mysqli, 'e', $siteId);
    $conditions[] = Events::lastReadingNotOverSql('e') . ' ' . ($showPast === true ? '<' : '>=') . ' ' . $nowOnClock['sql'];
    $params       = array_merge($params, $nowOnClock['params']);
    $types       .= $nowOnClock['types'];

    $where = 'WHERE ' . implode(' AND ', $conditions);

    $countSql  = 'SELECT COUNT(*) AS cnt FROM tblEvents e ' . $where;
    $totalRows = 0;
    if (count($params) > 0) {
        $stmt = $mysqli->prepare($countSql);
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $totalRows = (int) ($row['cnt'] ?? 0);
            $stmt->close();
        }
    } else {
        $result = $mysqli->query($countSql);
        if ($result !== false) {
            $row = $result->fetch_assoc();
            $totalRows = (int) ($row['cnt'] ?? 0);
        }
    }
    $totalPages = max(1, (int) ceil($totalRows / $perPage));

    // Imported events are read-only (#514 D5); $where already carries "e.externalFeedID IS NULL"
    // from $conditions above, so this list never offers one to edit or delete.
    $orderDir  = $showPast === true ? 'DESC' : 'ASC';
    $realStart = Events::startAsUtcMoment($mysqli, 'e', $siteId);
    $sql = 'SELECT e.eventID, e.eventName, e.eventSlug, e.startDateTime, e.status, e.seriesID, '
         . 'e.isPublic, e.isFeatured, c.categoryName, t.typeName, s.seriesName '
         . 'FROM tblEvents e '
         . 'LEFT JOIN tblEventCategories c ON c.categoryID = e.categoryID '
         . 'LEFT JOIN tblEventTypes t ON t.typeID = e.typeID '
         . 'LEFT JOIN tblEventSeries s ON s.seriesID = e.seriesID '
         . $where . ' ORDER BY ' . $realStart['sql'] . ' ' . $orderDir . ', e.startDateTime ' . $orderDir . ', e.eventID ' . $orderDir . ' LIMIT ? OFFSET ?';

    $fetchTypes  = $types . $realStart['types'] . 'ii';
    $fetchParams = array_merge($params, $realStart['params'], [$perPage, $offset]);

    $stmt = $mysqli->prepare($sql);
    if ($stmt !== false) {
        $stmt->bind_param($fetchTypes, ...$fetchParams);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($r = $result->fetch_assoc()) {
            $events[] = $r;
        }
        $stmt->close();
    }
}

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?> alert-dismissible fade show">
        <?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?>
        <?php if ($publishOffer !== null): ?>
            <div class="mt-2">
                <?php if ($publishOffer['seriesID'] !== null): ?>
                    <a class="btn btn-success" data-event-publish
                       href="<?php echo htmlspecialchars(Site::url('calendar/manage/series-edit') . '?seriesID=' . (int) $publishOffer['seriesID'], ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-bullhorn me-1" aria-hidden="true"></i>Publish the dates
                    </a>
                <?php else: ?>
                    <form method="post" action="<?php echo htmlspecialchars(Site::url('calendar/manage/save'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="publish">
                        <input type="hidden" name="eventID" value="<?php echo (int) $publishOffer['eventID']; ?>">
                        <button type="submit" class="btn btn-success" data-event-publish>
                            <i class="fa-solid fa-bullhorn me-1" aria-hidden="true"></i>Publish
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<?php if ($editId > 0 && $editEvent === null && $hiddenEdit === null): ?>
    <?php // One answer for a number nobody has, another organisation's and an imported event. ?>
    <div class="alert alert-warning" role="status" data-event-not-found>That event was not found.</div>
<?php endif; ?>

<?php if ($hiddenEdit !== null): ?>
    <?php
    // 🚫 #1000: the edit address of a hidden date. Not dismissible and not the
    //    flash box, so it can never be mistaken for the result of a save; the
    //    list of live events is drawn below it as usual.
    ?>
    <div class="alert alert-warning" role="status" data-hidden-date-refusal>
        <i class="fa-solid fa-eye-slash me-1"></i>
        <?php echo htmlspecialchars($hiddenEdit['words'], ENT_QUOTES, 'UTF-8'); ?>
        <?php if ($hiddenEdit['seriesID'] !== null): ?>
            <a class="alert-link" href="<?php echo htmlspecialchars(Site::url('calendar/manage/series-edit') . '?seriesID=' . (int) $hiddenEdit['seriesID'], ENT_QUOTES, 'UTF-8'); ?>">Open its series' bulk-edit page</a>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php
// 🕰️ Events saved with a time zone the portal cannot use (#604): found,
//    counted and listed here for an administrator, and never changed for
//    them. See Events::withUnknownZone() for why there can be any. A failure
//    to look must not stop this page, so it is caught and logged.
$unknownZoneEvents = ['count' => 0, 'events' => []];
try {
    $unknownZoneEvents = Events::withUnknownZone($mysqli, $siteId);
} catch (\Throwable $e) {
    error_log('Manage Events could not look for events with an unknown time zone: ' . $e->getMessage());
}
?>
<?php if ($unknownZoneEvents['count'] > 0): ?>
    <div class="alert alert-warning" role="alert" id="events-unknown-zone" data-count="<?php echo (int) $unknownZoneEvents['count']; ?>">
        <p class="mb-2">
            <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
            <strong><?php echo (int) $unknownZoneEvents['count']; ?> <?php echo $unknownZoneEvents['count'] === 1 ? 'event is' : 'events are'; ?> saved with a time zone the portal does not know.</strong>
            Until the right one is chosen, <?php echo $unknownZoneEvents['count'] === 1 ? 'its times are' : 'their times are'; ?> read on this organisation's own clock (<?php echo htmlspecialchars(Site::timezone(), ENT_QUOTES, 'UTF-8'); ?>), which may not be what was meant. Nothing has been changed for you: open each one, choose its time zone and save.
        </p>
        <ul class="mb-0">
            <?php foreach ($unknownZoneEvents['events'] as $zoneEvent): ?>
                <li>
                    <a class="alert-link" href="<?php echo htmlspecialchars(Site::url('calendar/manage'), ENT_QUOTES, 'UTF-8'); ?>?edit=<?php echo (int) $zoneEvent['eventID']; ?>"><?php echo htmlspecialchars($zoneEvent['eventName'], ENT_QUOTES, 'UTF-8'); ?></a>
                    · <?php echo htmlspecialchars(substr($zoneEvent['startDateTime'], 0, 16), ENT_QUOTES, 'UTF-8'); ?>
                    · saved as "<?php echo htmlspecialchars($zoneEvent['timezone'], ENT_QUOTES, 'UTF-8'); ?>"
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($unknownZoneEvents['count'] > count($unknownZoneEvents['events'])): ?>
            <p class="mb-0 mt-2 small">The newest <?php echo count($unknownZoneEvents['events']); ?> are listed. The rest appear here as these are put right.</p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php
// 🕰️ Events made before the time-zone upgrade and still marked
//    "Europe/London", in an organisation whose clock differs (#604): see
//    Events::markedLondonBeforeUpgrade(). Found and listed, with one button
//    to put them all on the organisation's zone. Never changed without it.
$londonMarked = ['count' => 0, 'coming' => 0, 'zone' => '', 'ids' => [], 'events' => []];
try {
    $londonMarked = Events::markedLondonBeforeUpgrade($mysqli, $siteId);
} catch (\Throwable $e) {
    error_log('Manage Events could not look for events marked Europe/London before the upgrade: ' . $e->getMessage());
}
?>
<?php if ($londonMarked['count'] > 0): ?>
    <div class="alert alert-warning" role="alert" id="events-marked-london" data-count="<?php echo (int) $londonMarked['count']; ?>" data-coming="<?php echo (int) $londonMarked['coming']; ?>">
        <p class="mb-2">
            <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
            <strong><?php echo (int) $londonMarked['count']; ?> <?php echo $londonMarked['count'] === 1 ? 'event' : 'events'; ?> made before this version <?php echo $londonMarked['count'] === 1 ? 'is' : 'are'; ?> marked "Europe/London", and this organisation's time zone is <?php echo htmlspecialchars($londonMarked['zone'], ENT_QUOTES, 'UTF-8'); ?>.</strong>
            <?php echo (int) $londonMarked['coming']; ?> of them <?php echo $londonMarked['coming'] === 1 ? 'is' : 'are'; ?> still to come.
        </p>
        <p class="mb-2">Why: before this version the event form filled its time zone box with Europe/London for every organisation, and the file import, the events API and members' suggestions stored it whatever the organisation. Reminders, the calendar feed and the calendar download go by the event's own time zone, so for these events they follow London's clock, not yours.</p>
        <?php if (count($londonMarked['events']) > 0): ?>
            <ul class="mb-2">
                <?php foreach ($londonMarked['events'] as $londonEvent): ?>
                    <li>
                        <a class="alert-link" href="<?php echo htmlspecialchars(Site::url('calendar/manage'), ENT_QUOTES, 'UTF-8'); ?>?edit=<?php echo (int) $londonEvent['eventID']; ?>"><?php echo htmlspecialchars($londonEvent['eventName'], ENT_QUOTES, 'UTF-8'); ?></a>
                        · <?php echo htmlspecialchars(substr($londonEvent['startDateTime'], 0, 16), ENT_QUOTES, 'UTF-8'); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($londonMarked['coming'] > count($londonMarked['events'])): ?>
                <p class="mb-2 small">The next <?php echo count($londonMarked['events']); ?> of the <?php echo (int) $londonMarked['coming']; ?> still to come are listed.</p>
            <?php endif; ?>
        <?php endif; ?>
        <form method="post" action="<?php echo htmlspecialchars(Site::url('calendar/manage/save'), ENT_QUOTES, 'UTF-8'); ?>" class="mb-2">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="zones-to-organisation">
            <button type="submit" class="btn btn-sm btn-warning" data-confirm="Set the time zone of all <?php echo (int) $londonMarked['count']; ?> of these events to <?php echo htmlspecialchars($londonMarked['zone'], ENT_QUOTES, 'UTF-8'); ?>? Their times are not changed.">
                <i class="fa-solid fa-clock me-1" aria-hidden="true"></i>Set all <?php echo (int) $londonMarked['count']; ?> to <?php echo htmlspecialchars($londonMarked['zone'], ENT_QUOTES, 'UTF-8'); ?>
            </button>
        </form>
        <p class="mb-0 small">The button changes each event's time zone only, past events and coming ones, never the time stored for it: 19:00 stays 19:00, on your clock. If one of these events really is in London, do not press it: leave that event as it is, and open the others one by one to choose their time zone.</p>
    </div>
<?php endif; ?>

<?php if ($editEvent !== null): ?>
<!-- ✏️ Edit Event Form -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-pen me-2"></i>Edit Event</h1>
    <a href="<?php echo htmlspecialchars(Site::url('calendar/manage'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary"><i class="fa-solid fa-arrow-left me-1"></i>Back to List</a>
</div>

<form method="post" action="<?php echo htmlspecialchars(Site::url('calendar/manage/save'), ENT_QUOTES, 'UTF-8'); ?>" enctype="multipart/form-data"
      data-portal-draft="event-<?php echo (int) $siteId; ?>-<?php echo (int) $editEvent['eventID']; ?>" data-portal-warn-unsaved>
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <input type="hidden" name="action" value="update">
    <input type="hidden" name="eventID" value="<?php echo (int) $editEvent['eventID']; ?>">

    <?php require __DIR__ . DIRECTORY_SEPARATOR . '_event_form.php'; ?>

    <div class="mt-4 d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save Changes</button>
        <a href="<?php echo htmlspecialchars(Site::url('calendar/manage'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-secondary">Cancel</a>
    </div>
</form>

<?php else: ?>
<!-- 📋 Event List + Create -->
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <h1 class="mb-0"><i class="fa-solid fa-list-check me-2"></i>Manage Events</h1>
    <div class="d-flex gap-2 flex-wrap">
        <?php $suggestionsWaiting = \Portal\Core\EventSuggestions::waitingCount($mysqli, $siteId); ?>
        <a href="<?php echo htmlspecialchars(Site::url('admin/calendar/moderation'), ENT_QUOTES, 'UTF-8'); ?>" class="btn <?php echo $suggestionsWaiting > 0 ? 'btn-warning' : 'btn-outline-secondary'; ?>">
            <i class="fa-solid fa-inbox me-1"></i> <?php if ($suggestionsWaiting > 0): ?><span data-suggestions-waiting>Suggestions waiting (<?php echo $suggestionsWaiting; ?>)</span><?php else: ?>Suggestions<?php endif; ?>
        </a>
        <?php // The less-used management pages sit behind one menu (#1238). ?>
        <div class="dropdown" data-manage-more>
            <button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="fa-solid fa-ellipsis me-1" aria-hidden="true"></i> More
            </button>
            <ul class="dropdown-menu">
                <li><a class="dropdown-item py-2" href="<?php echo htmlspecialchars(Site::url('calendar/manage/series'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-layer-group fa-fw me-2" aria-hidden="true"></i>Series</a></li>
                <li><a class="dropdown-item py-2" href="<?php echo htmlspecialchars(Site::url('calendar/manage/types'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-tags fa-fw me-2" aria-hidden="true"></i>Categories &amp; Types</a></li>
                <li><a class="dropdown-item py-2" href="<?php echo htmlspecialchars(Site::url('calendar/manage/month-themes'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-quote-left fa-fw me-2" aria-hidden="true"></i>Month Themes</a></li>
                <li><a class="dropdown-item py-2" href="<?php echo htmlspecialchars(Site::url('calendar/manage/import'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-file-csv fa-fw me-2" aria-hidden="true"></i>Bulk Import (CSV)</a></li>
                <li><a class="dropdown-item py-2" href="<?php echo htmlspecialchars(Site::url('admin/settings/repeats'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-repeat fa-fw me-2" aria-hidden="true"></i>Repeat Limits</a></li>
            </ul>
        </div>
        <button class="btn btn-success" data-bs-toggle="collapse" data-bs-target="#createEventForm">
            <i class="fa-solid fa-plus me-1"></i> Create Event
        </button>
    </div>
</div>

<!-- 📅 #514 D5 pointer: this list only ever holds the organisation's own events (see the
     externalFeedID IS NULL condition above) — an imported event is managed on its own
     calendar's page instead, because nothing here can edit or delete one. -->
<p class="text-body-secondary small mb-4">
    Events imported from outside calendars are managed under
    <a href="<?php echo htmlspecialchars(Site::url('admin/calendar/feeds'), ENT_QUOTES, 'UTF-8'); ?>">Outside calendars</a>.
    <?php
    // 🔗 Two pages that worked and nothing linked to (#569): the reminder
    //    settings for events, and a coordinator's list of their own events.
    //    Both had addresses, so the only way to reach either was to type it.
    ?>
    Reminders sent before an event are set under
    <a href="<?php echo htmlspecialchars(Site::url('admin/calendar/reminders'), ENT_QUOTES, 'UTF-8'); ?>">Event reminders</a>,
    and the events you personally coordinate are listed under
    <a href="<?php echo htmlspecialchars(Site::url('calendar/my-events'), ENT_QUOTES, 'UTF-8'); ?>">My events</a>.
</p>

<!-- ➕ Create event form (collapsible) -->
<?php // Open when a refused form is coming back, or when "Add event" on the calendar was pressed (?new=1). ?>
<?php // The create form opens by itself when a draft is being kept or the address asks for it ("?new=1"). Only a fixed word is printed.
$createFormOpen = $draftEvent !== null || ($_GET['new'] ?? null) === '1'; ?>
<div class="collapse<?php echo $createFormOpen === true ? ' show' : ''; ?> mb-4" id="createEventForm">
    <div class="card">
        <div class="card-header"><h5 class="mb-0">Create New Event</h5></div>
        <div class="card-body">
            <form method="post" action="<?php echo htmlspecialchars(Site::url('calendar/manage/save'), ENT_QUOTES, 'UTF-8'); ?>" enctype="multipart/form-data"
                  data-portal-draft="event-<?php echo (int) $siteId; ?>-new" data-portal-warn-unsaved>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="create">

                <?php $editEvent = null; require __DIR__ . DIRECTORY_SEPARATOR . '_event_form.php'; ?>

                <div class="mt-3">
                    <button type="submit" class="btn btn-success"><i class="fa-solid fa-plus me-1"></i>Create Event</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- 🔍 Filters -->
<form method="get" action="<?php echo htmlspecialchars(Site::url('calendar/manage'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 mb-4">
    <div class="col-12 col-md-4">
        <input type="search" name="q" class="form-control form-control-sm" maxlength="80"
               placeholder="Search by name" aria-label="Search events by name"
               value="<?php echo htmlspecialchars($filterName ?? '', ENT_QUOTES, 'UTF-8'); ?>">
    </div>
    <div class="col-12 col-md-3">
        <select name="status" class="form-select form-select-sm" aria-label="Status">
            <option value="">All Statuses</option>
            <option value="draft" <?php echo ($filterStatus ?? '') === 'draft' ? 'selected' : ''; ?>>Draft</option>
            <option value="published" <?php echo ($filterStatus ?? '') === 'published' ? 'selected' : ''; ?>>Published</option>
            <option value="cancelled" <?php echo ($filterStatus ?? '') === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
            <option value="postponed" <?php echo ($filterStatus ?? '') === 'postponed' ? 'selected' : ''; ?>>Postponed</option>
        </select>
    </div>
    <div class="col-12 col-md-3 d-flex align-items-center">
        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" name="past" value="1" id="managePast" <?php echo ($showPast ?? false) === true ? 'checked' : ''; ?>>
            <label class="form-check-label small" for="managePast">Past events</label>
        </div>
    </div>
    <div class="col-12 col-md-2">
        <button type="submit" class="btn btn-sm btn-outline-primary w-100">
            <i class="fa-solid fa-filter me-1"></i> Filter
        </button>
    </div>
</form>

<!-- 📋 Event list -->
<div class="portal-data-list">
    <div class="portal-data-row portal-data-header d-none d-md-flex">
        <div class="col-md-4">Event</div>
        <div class="col-md-2">Date</div>
        <div class="col-md-2">Status</div>
        <div class="col-md-2">Category</div>
        <div class="col-md-2 text-end">Actions</div>
    </div>

    <?php if (count($events) === 0): ?>
        <div class="portal-data-row">
            <div class="col-12 text-center text-muted py-3"><?php echo ($showPast ?? false) === true ? 'No past events found.' : 'No coming events found. Switch on "Past events" to see events that are over.'; ?></div>
        </div>
    <?php endif; ?>

    <?php foreach ($events as $ev): ?>
        <?php
        $statusClass = match ($ev['status']) {
            'published' => 'success',
            'draft'     => 'secondary',
            'cancelled' => 'danger',
            'postponed' => 'warning',
            default     => 'secondary',
        };
        ?>
        <div class="portal-data-row">
            <div class="col-12 col-md-4">
                <span class="d-md-none fw-semibold">Event: </span>
                <strong><?php echo htmlspecialchars($ev['eventName'], ENT_QUOTES, 'UTF-8'); ?></strong>
                <?php
                // 🔢 Was `$ev['isFeatured'] === '1'`, always false because the list is
                //    read through a prepared statement, which returns the number 1, not
                //    the text '1', so the Featured star never showed. Accepts exactly
                //    1 or '1' (a cast would also accept true, '01' and 1.5).
                if ($ev['isFeatured'] === 1 || $ev['isFeatured'] === '1'): ?>
                    <i class="fa-solid fa-star text-warning ms-1" title="Featured"></i>
                <?php endif; ?>
                <?php if ($ev['isPublic'] === '0' || (int) $ev['isPublic'] === 0): ?>
                    <i class="fa-solid fa-lock text-muted ms-1" title="Private"></i>
                <?php endif; ?>
            </div>
            <div class="col-12 col-md-2">
                <span class="d-md-none fw-semibold">Date: </span>
                <small><?php echo htmlspecialchars(\Portal\Core\I18n::formatDateTime($ev['startDateTime']), ENT_QUOTES, 'UTF-8'); ?></small>
            </div>
            <div class="col-12 col-md-2">
                <span class="d-md-none fw-semibold">Status: </span>
                <span class="badge bg-<?php echo $statusClass; ?>"><?php echo htmlspecialchars(ucfirst($ev['status']), ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <div class="col-12 col-md-2">
                <span class="d-md-none fw-semibold">Category: </span>
                <small><?php echo htmlspecialchars($ev['categoryName'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></small>
            </div>
            <div class="col-12 col-md-2 text-md-end mt-2 mt-md-0">
                <a href="<?php echo htmlspecialchars(Site::url('calendar/event'), ENT_QUOTES, 'UTF-8'); ?>?slug=<?php echo htmlspecialchars($ev['eventSlug'], ENT_QUOTES, 'UTF-8'); ?>"
                   class="btn btn-sm btn-outline-secondary me-1" title="View">
                    <i class="fa-solid fa-eye"></i>
                </a>
                <a href="<?php echo htmlspecialchars(Site::url('calendar/manage'), ENT_QUOTES, 'UTF-8'); ?>?edit=<?php echo (int) $ev['eventID']; ?>"
                   class="btn btn-sm btn-outline-primary me-1" title="Edit">
                    <i class="fa-solid fa-pen"></i>
                </a>
                <a href="<?php echo htmlspecialchars(Site::url('noticeboard/send-event') . '?event=' . (int) $ev['eventID'], ENT_QUOTES, 'UTF-8'); ?>"
                   class="btn btn-sm btn-outline-secondary me-1" title="Send to noticeboard" aria-label="Send to noticeboard">
                    <i class="fa-solid fa-thumbtack"></i>
                </a>
                <a href="<?php echo htmlspecialchars(Site::url('admin/calendar/coordinators') . '?eventID=' . (int) $ev['eventID'], ENT_QUOTES, 'UTF-8'); ?>"
                   class="btn btn-sm btn-outline-secondary me-1" title="Coordinators" aria-label="Coordinators">
                    <i class="fa-solid fa-user-group"></i>
                </a>
                <?php if ($ev['seriesID'] !== null): ?>
                    <a href="<?php echo htmlspecialchars(Site::url('calendar/manage/series-edit') . '?seriesID=' . (int) $ev['seriesID'], ENT_QUOTES, 'UTF-8'); ?>"
                       class="btn btn-sm btn-outline-secondary me-1" title="All dates in this series" aria-label="All dates in this series">
                        <i class="fa-solid fa-layer-group"></i>
                    </a>
                <?php endif; ?>
                <form method="post" action="<?php echo htmlspecialchars(Site::url('calendar/manage/delete'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="eventID" value="<?php echo (int) $ev['eventID']; ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete"
                            data-confirm="Delete this event?" data-confirm-destructive="true">
                        <i class="fa-solid fa-trash"></i>
                    </button>
                </form>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- 📖 Pagination -->
<?php if (isset($totalPages) === true && $totalPages > 1): ?>
    <nav aria-label="Event list pagination" class="mt-4">
        <ul class="pagination justify-content-center">
            <?php
            $baseUrl = Site::url('calendar/manage') . '?' . http_build_query(array_filter(['status' => $filterStatus ?? '', 'q' => $filterName ?? '', 'past' => ($showPast ?? false) === true ? '1' : '']));
            $sep = '&';
            ?>
            <li class="page-item <?php echo ($page <= 1) ? 'disabled' : ''; ?>">
                <a class="page-link" href="<?php echo htmlspecialchars($baseUrl . $sep . 'page=' . ($page - 1), ENT_QUOTES, 'UTF-8'); ?>">&laquo;</a>
            </li>
            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                <li class="page-item <?php echo ($i === $page) ? 'active' : ''; ?>">
                    <a class="page-link" href="<?php echo htmlspecialchars($baseUrl . $sep . 'page=' . $i, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $i; ?></a>
                </li>
            <?php endfor; ?>
            <li class="page-item <?php echo ($page >= $totalPages) ? 'disabled' : ''; ?>">
                <a class="page-link" href="<?php echo htmlspecialchars($baseUrl . $sep . 'page=' . ($page + 1), ENT_QUOTES, 'UTF-8'); ?>">&raquo;</a>
            </li>
        </ul>
    </nav>
<?php endif; ?>

<?php endif; ?>

<?php
// 📍 #456 Chunk A — the "Look up coordinates" button + W3W autosuggest
// wiring in the event form above needs the shared init script (no map div
// is shown on this page, but the same partial carries both bindings).
require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-map-assets.php';
portal_location_map_assets(App::cspNonce());

// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
