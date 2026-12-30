<?php
// Path: public_html/calendar/event.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — Single Event Detail Page 📅
 * -----------------------------------------------------------------------------
 * Displays full details for a single event, including description, location,
 * people, links, materials, and series info. Accessed via /calendar/event?slug=X
 *
 * Assigned assets (#409) — Asset Tracker items assigned to this event via
 * AssetRegister::listAssetsForEvent(). Gated on Auth::check() (unlike the
 * Documents/Materials sections above it) — this reveals what equipment
 * will be on-site and when, which a public/anonymous visitor should never
 * see. The Unassign button posts to _apps/assets/event-assign.php, which
 * re-derives its own admin/asset_manager/isResponsibleFor() gate
 * independently server-side.
 *
 * Draft events (#503) — a draft is shown only to people who can manage events
 * (App::isAdmin(), the calendar/manage/ check), with a "Draft - not visible to
 * the public" notice. Everybody else gets the same "not available" page as an
 * address that matches no event. See the visibility rule after the event is
 * loaded.
 *
 * Who may see an event at all, and in how much detail (#514 part P2) — decided
 * by the one shared rule, Portal\Core\EventVisibility, inside the lookup
 * itself: a public event for anybody, a members-only event for an active member
 * of THAT event's own organisation (or its administrator), and an event copied
 * in from an outside calendar by its own level. When the viewer may see only
 * "title, date and time" of an imported event, its description, location,
 * image, people, links, materials, documents, assets, search-engine markup and
 * answer counts are all left out (see "canSeeFull" below).
 *
 * @package   Portal\Calendar
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.4.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/409
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AssetRegister;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\NoticeboardEvents;
use Portal\Core\EventVisibility;
use Portal\Core\OutsideServices;
use Portal\Core\PublicWebsite;
use Portal\Core\Router;
use Portal\Core\Site;

require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-display.php';
require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-map-assets.php';

// 🛡️ Ensure session for nav state
Auth::ensureSession();

// 🔍 Get event by slug
$slug = trim($_GET['slug'] ?? '');
if ($slug === '') {
    Router::renderError(404);
    return;
}

// 🌐 Multi-site scope
$siteId = Site::id();

// 🛡️ #532 (20 September 2026, Q3 folded in — see the settled plan). The
//    account question is asked BEFORE the lookup, not after it, and every
//    request asks it equally, whatever it turns out to find — the same
//    discipline calendar/rsvp.php's own comment already applies, because
//    App::isAdmin()'s FIRST call is what actually runs the account query.
//    Asking only sometimes would make the two paths cost different amounts
//    of database work, which is itself a timing signal. (#514 part P2
//    removed the second question, "is anybody signed in", which only the
//    old sign-in test below read; the viewer's number and today's date are
//    read here instead, and cost no database work.)
$canManage = App::isAdmin();
$viewerId  = EventVisibility::sessionViewerId();
$today     = date('Y-m-d');

// 📋 Fetch event
//
// 👁️ #514 part P2: the shared visibility rule is part of THIS lookup, so an
//    event this viewer may not see comes back from the database exactly as
//    an event that does not exist — no row — and costs the same statement.
//    The rule's fragment is appended LAST, after the page's own literal
//    conditions (which tools/audit-checks/check_sql_columns.py can read; it
//    cannot read inside a fragment built in a variable, so the fragment's own
//    column names are checked by tools/event-visibility-selftest.php).
//    Binding is by position: the canSeeFull column's values come first (the
//    SELECT list is before the WHERE), then the slug and organisation, then
//    the fragment's values.
//
//    `importedFrom` is the outside calendar's name, shown only when the
//    viewer may see full details (it is cleared below otherwise; the #514
//    plan, section 1.4: a limited event says "Imported event" instead). The
//    join is on the calendar number AND the organisation, so another
//    organisation's calendar can never lend this page its name.
//
// 🔒 #968 — THE COLUMNS ARE NAMED, NOT `e.*`. This is a public page: a
//    signed-out visitor reaches it for any public event. With `e.*` the whole
//    row came into memory here, including `submitterName` and
//    `submitterEmail` — the name and e-mail address of a member of the public
//    who suggested the event (#963, D-134), which only the moderation page may
//    show — and the moderation note and the "who did what" account numbers.
//    Nothing on this page printed them, but one careless `$event['…']` added
//    later would have, and a column added to tblEvents later would have
//    arrived here unasked. Now a column reaches this page only when somebody
//    names it below.
//
//    The list must be the event columns this page reads: every
//    `$event['…']` in this file. Nothing else is handed the whole row except
//    EventVisibility::redact(), which only empties columns that are present
//    and adds `detailsLimited`. `externalFeedID` and `externalUidHash` are
//    read only to decide whether the "Manage who sees this" link is drawn and
//    are never printed.
//
//    THE FIRST VERSION OF THIS LIST LEFT OUT `locationW3W`, and nothing
//    warned: the page reads it with `?? ''` and `?? null`, so every event
//    with a what3words address lost its link, and an event whose only
//    location was a what3words address lost its whole "Where" card. It was
//    missed because the reads were collected with a pattern of letters only,
//    and `W3W` holds a digit. Two checks in
//    tools/event-suggester-privacy-selftest.php now stand guard:
//      - Section R is the main guard. It fills EVERY column of tblEvents (the
//        column list read from the database as it runs), renders this page
//        for nine events and four viewers, and compares it with `e.*` put
//        back: a column read but not listed shows up there whatever spelling
//        reaches it, PROVIDED one of those events holds a value that makes the
//        read reach the page. A show-or-hide test on a value no event holds
//        (an enum value or flag none of them carries) is not seen (#981). Its
//        plants take every listed column off in turn and require R to see each.
//      - Section C is a cheap tripwire: PHP's own tokeniser collects every
//        `$event['…']` and requires this list and those reads to match both
//        ways, and trips on the spellings it knows for reaching the row
//        without naming it. It cannot know every spelling; R does not need to.
//    `isPublic` and `seriesSlug` were in `e.*`'s day but are read by nothing
//    here (an `isPublic` test was removed by D-089), so they are not selected.
//
//    ⚠️ ADDING SOMETHING TO THIS PAGE THAT SHOWS ANOTHER EVENT COLUMN? Add the
//       column to the list in the statement below, or `$event['…']` reads
//       nothing (PHP gives a warning and null, and the page quietly shows a
//       blank). Both sections of the test go red until you do.
//
// 🧩 The canSeeFull expression goes in through sprintf()'s `%s`, not by
//    joining it in with `.`: tools/audit-checks/check_sql_columns.py does
//    not recognise a statement at all when PHP code sits between SELECT
//    and FROM, which would hide this whole statement — the page's own
//    column names included — from it (measured while building #514 part
//    P2). The text sprintf() puts in is SQL built by EventVisibility
//    itself, never anything a visitor sent; every value is still bound.
$visibility = EventVisibility::where('e', EventVisibility::MODE_SESSION, $viewerId, $today);
$fullDetail = EventVisibility::fullDetailSelect('e', EventVisibility::MODE_SESSION, $viewerId, $today, 'canSeeFull');
$event = null;
$stmt = $mysqli->prepare(sprintf(
    'SELECT `e`.`eventID`, `e`.`siteID`, `e`.`eventName`, `e`.`eventSlug`, `e`.`description`, '
    . '`e`.`startDateTime`, `e`.`endDateTime`, `e`.`timezone`, `e`.`isAllDay`, '
    . '`e`.`locationName`, `e`.`locationAddress`, `e`.`locationWebURL`, `e`.`locationPhone`, '
    . '`e`.`locationGeoLat`, `e`.`locationGeoLng`, `e`.`locationNotAHome`, `e`.`locationW3W`, `e`.`hostOrgName`, `e`.`partnerOrgs`, `e`.`heroImage`, '
    . '`e`.`status`, `e`.`isFeatured`, `e`.`capacity`, `e`.`cancelReason`, `e`.`statusChangedAt`, '
    . '`e`.`externalFeedID`, `e`.`externalUidHash`, '
    . '`c`.`categoryName`, `t`.`typeName`, `s`.`seriesName`, `ef`.`name` AS `importedFrom`, %s '
    . 'FROM `tblEvents` `e` '
    . 'LEFT JOIN `tblEventCategories` `c` ON `c`.`categoryID` = `e`.`categoryID` '
    . 'LEFT JOIN `tblEventTypes` `t` ON `t`.`typeID` = `e`.`typeID` '
    . 'LEFT JOIN `tblEventSeries` `s` ON `s`.`seriesID` = `e`.`seriesID` '
    . 'LEFT JOIN `tblExternalFeeds` `ef` ON `ef`.`feedID` = `e`.`externalFeedID` AND `ef`.`siteID` = `e`.`siteID` '
    . 'WHERE `e`.`eventSlug` = ? AND `e`.`isDeleted` = 0 AND `e`.`siteID` = ?',
    $fullDetail['sql']
) . $visibility['sql'] . ' LIMIT 1');
if ($stmt !== false) {
    $stmt->bind_param(
        $fullDetail['types'] . 'si' . $visibility['types'],
        ...array_merge($fullDetail['params'], [$slug, $siteId], $visibility['params'])
    );
    $stmt->execute();
    $event = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

// 🛡️ Who may see this event (#503, folded together with #532's fix on
//    20 September 2026 — read this whole comment before touching either
//    decision below, they are now ONE decision, not three).
//
// WHAT #503 ALREADY FIXED (kept below, unchanged in effect)
// A DRAFT is shown only to people who can manage events — App::isAdmin(),
// exactly the check every page under calendar/manage/ makes. Everybody
// else asking for a draft, or for an address that matches no event at
// all, must see EXACTLY the same thing: saying "you may not see this"
// would confirm the event exists, and slugs are made from event names, so
// they are easy to guess.
//
// WHAT #532 FOUND STILL WRONG, ON THIS SAME PAGE
// A signed-out visitor asking for a REAL internal (non-public) event used
// to be sent to sign in (302), while a signed-out visitor asking for a
// MADE-UP slug was told "not found" (404) by the `if ($event === null)`
// check that used to sit right after the lookup, before this comment's
// rule even ran. That difference is exactly the same leak #532 fixed on
// the registration pages and the number-keyed download
// (calendar/export.php): a stranger could not open an internal event this
// way, but could still learn it exists, on a PUBLIC, search-indexed page.
//
// THE FIX: one combined visibility test, `$visible`, covering "does an
// event even exist here" and "is its status one the public may see (or
// can this viewer manage events)" together.
//
// WHY ONE PAGE, NOT A SIGN-IN REDIRECT — CHANGED AGAIN, 20 September 2026.
// Between #532 and then, a refused event sent a signed-out visitor to sign
// in (302) and a missing one answered 404 — closing the "does this exist"
// leak, but at the cost of asking somebody who followed a DEAD link (an old
// shared link, a search result, a bookmark for an event since deleted) to
// sign in for something that no longer exists at all. The owner chose a
// third answer: ONE page for both cases (`Router::renderEventUnavailable()`),
// which says the event is not available, offers a sign-in link for anybody
// who does have an account, and answers 404 underneath so a search engine
// drops a dead address instead of a portal treating it as a live sign-in
// gate.
//
// WHO MAY SEE THE EVENT AT ALL — #514 part P2 (21 September 2026). Until
// then this page decided it here, in PHP: an event not marked public was
// refused to a signed-out visitor, and shown to ANY signed-in account — a
// member of a different organisation included (#534 items 1 and 2). That
// test is gone. The shared rule (EventVisibility::where(), in the lookup
// above) now decides, inside the database: a public event for anybody; a
// members-only event for an active member of the event's own organisation,
// or its administrator; an imported event by its own level. A refused event
// therefore comes back as no row, exactly like a missing one, so the only
// thing left to decide here is the draft rule below. The two cases still
// cost the same database work — `$canManage` is read at the top of this
// file, before the lookup, on every request — and produce the same page.
//
// ⚠️ This protects THIS page only. calendar/export.php, the registration
//    pages and the check-in pages apply the rule to their own single-event
//    addresses; other pages that show an event make their own checks.
$publicEventStatuses = ['published', 'cancelled', 'postponed'];
// $isVisibleStatus is kept as ITS OWN variable, separate from the combined
// $visible test below, because two places further down this file
// (the JSON-LD search-engine markup and the "Draft - not visible to the
// public" notice) need to know the status test ALONE, without the
// can-manage escape hatch folded in — an event manager reaching this page
// for a draft must still see the draft notice and must still be held back
// from the search-engine markup, even though $visible is true for them.
$isVisibleStatus = $event !== null
    && in_array((string) ($event['status'] ?? ''), $publicEventStatuses, true) === true;
$visible = $event !== null && ($isVisibleStatus === true || $canManage === true);

// One decision, one page. The rule in the lookup has already decided who may
// see the event, so a refusal here is only ever "no row" or "a draft this
// viewer cannot manage" (#514 part P2 removed the sign-in test that used to
// sit beside this).
$refused = $visible === false;
if ($refused === true) {
    Router::renderEventUnavailable();
    return;
}

// 👁️ #514 part P2 — how much of the event this viewer may see. canSeeFull is
//    1 for the portal's own events (always) and for an imported event whose
//    full details the viewer may see; 0 means "title, date and time only"
//    (the #514 plan, section 1.4). It comes back from the database as the
//    number 1 or 0, never true/false. redact() empties the description,
//    location, images, host and partner names, external link and venue in
//    one place; the related queries further down are skipped as well,
//    because redact() only knows the event row's own columns.
$canSeeFull = (int) $event['canSeeFull'] === 1;
$isImported = $event['externalFeedID'] !== null;

// 🎌 A public holiday copied in from an official list (D-288) takes no answers at all:
//    nobody RSVPs to Christmas Day. Asked only of an imported event, and AFTER the
//    visibility rule above has let the viewer see it. `HolidayEventFacts` answers null
//    (not a holiday) until the holidays upgrade has run, so this page is unchanged then.
$holiday = $isImported === true
    ? \Portal\Core\HolidayEventFacts::forEvent($mysqli, (int) $event['eventID'], (int) $event['siteID'])
    : null;

// 🔧 #514 part P8 (chunk P8-3): a "Manage who sees this" link for an
//    administrator OF THE EVENT'S OWN organisation — asked with
//    `EventVisibility::isAdminOfSite()`, never `App::isAdmin()` (`$canManage`
//    above), which also says yes to the old portal-wide flag and says nothing
//    about which organisation. Worked out only HERE, after the page has
//    decided the event may be shown at all, so a refused event and a missing
//    one still cost exactly the same database work (the #503 rule), and only
//    for an imported event, with somebody signed in. An imported row with no
//    identity (left by the old importer, challenge M3) cannot have a choice
//    yet, so it gets no link — the choice page would answer "not found".
//    Read before redact(), which empties details but must not decide this.
$canManageImport = false;
if ($isImported === true && $event['externalUidHash'] !== null && $viewerId > 0) {
    $canManageImport = EventVisibility::isAdminOfSite($mysqli, $viewerId, (int) $event['siteID']);
}
$event      = EventVisibility::redact($event, $canSeeFull);
if ($canSeeFull === false) {
    // The outside calendar's name is itself a detail (section 1.4).
    $event['importedFrom'] = null;
}

// 🗺️ #456 Chunk A — page-scoped CSP widening for OSM tiles, ONLY when the
// event has coordinates (conditional, #386 precedent). Must be set BEFORE
// header.php is required below.
// 🏠 #1088 (D-120, D-128, D-183): the map is OpenStreetMap's, so showing it sends the
//    place's area to an outside company for every viewer. An event names no host, so
//    it is drawn ONLY for a place whoever set the event marked "not anybody's home",
//    and only when the viewer's maps are allowed: `OutsideServices` decides, and the
//    page names no tile host. The widening below happens only on a yes.
$showPlaceMap = $event['locationGeoLat'] !== null && $event['locationGeoLng'] !== null
    && OutsideServices::allowsEventPlaceMap((int) ($event['locationNotAHome'] ?? 0) === 1);
if ($showPlaceMap === true) {
    $cspImgExtra = OutsideServices::mapTileSource();
}

// 🔗 Links to other portal pages go through Site::url() (#503 round 2)
//
// A portal can tell its organisations (sites) apart by the start of the
// address ("path mode"): /cambridge/calendar/event is Cambridge's event page.
// A link that leaves that part out, such as /calendar/event, is read as the
// FIRST organisation's page. Event slugs are only unique within one
// organisation, so such a link can open a different organisation's event
// with the same slug, or "not found". Site::url() adds the organisation's
// part in path mode and returns the plain address in every other mode, so
// nothing changes for a portal that does not use path mode.
//
// What was wrong before: every portal link on this page was written as a
// bare address, including the address given to search engines.
//
// Deliberately NOT given the prefix: /assets/uploads/... (hero image and
// materials). The portal has no page at those addresses; they can only work
// as real files in the web root, and a real file's address has no
// organisation part. (Seen while checking this, not fixed here: uploads are
// saved to _uploads/calendar, OUTSIDE the web root, and nothing in this
// repository serves /assets/uploads, so these links depend on something set
// up on the server by hand. The prefix would not change that.)
// ⚠️ This covers the links THIS page writes. The shared header and footer,
//    and the pages these links lead to (for example where calendar/rsvp
//    sends you back afterwards), build their own addresses.
$pageTitle   = $event['eventName'];
$pageSection = 'calendar';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Calendar' => Site::url('calendar'), $event['eventName'] => ''];

// 📋 Fetch event people
//
// 👁️ #514 part P2: for an event this viewer may see only as "title, date and
//    time", NONE of the related material is fetched — people, links,
//    materials, documents and assigned assets below all stay empty lists
//    (the #514 plan, section 1.4). They are simply not queried, rather than
//    fetched and hidden, so nothing about them can reach the page.
$people = [];
$stmt = $canSeeFull === true ? $mysqli->prepare(
    'SELECT ep.*, u.fullName FROM tblEventPeople ep '
    . 'LEFT JOIN tblUsers u ON u.userID = ep.userID '
    . 'WHERE ep.eventID = ? ORDER BY ep.sortOrder, ep.role'
) : false;
if ($stmt !== false) {
    $stmt->bind_param('i', $event['eventID']);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($r = $result->fetch_assoc()) {
        $people[] = $r;
    }
    $stmt->close();
}

// 📋 Fetch event links
$links = [];
$stmt = $canSeeFull === true ? $mysqli->prepare('SELECT * FROM tblEventLinks WHERE eventID = ? ORDER BY sortOrder') : false;
if ($stmt !== false) {
    $stmt->bind_param('i', $event['eventID']);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($r = $result->fetch_assoc()) {
        $links[] = $r;
    }
    $stmt->close();
}

// 📋 Fetch event materials
$materials = [];
$stmt = $canSeeFull === true ? $mysqli->prepare('SELECT * FROM tblEventMaterials WHERE eventID = ? ORDER BY sortOrder') : false;
if ($stmt !== false) {
    $stmt->bind_param('i', $event['eventID']);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($r = $result->fetch_assoc()) {
        $materials[] = $r;
    }
    $stmt->close();
}

// 📚 Fetch event-scoped documents from the document library (#351).
//     Distinct from tblEventMaterials (the simple per-event attachment
//     table above) — these are tblDocuments rows whose eventID has been
//     set to this event. Honours isPublished + isDeleted gates so drafts
//     never leak to the public event page.
$eventDocs = [];
$stmt = $canSeeFull === true ? $mysqli->prepare(
    'SELECT d.documentID, d.title, d.description, d.fileName, d.fileSize, d.mimeType, '
    . '       d.downloadCount, d.createdAt, c.categoryName '
    . 'FROM tblDocuments d '
    . 'LEFT JOIN tblDocCategories c ON c.categoryID = d.categoryID '
    . 'WHERE d.eventID = ? AND d.siteID = ? AND d.isPublished = 1 AND d.isDeleted = 0 '
    . 'ORDER BY c.sortOrder, d.title ASC'
) : false;
if ($stmt !== false) {
    $stmt->bind_param('ii', $event['eventID'], $siteId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($r = $result->fetch_assoc()) {
        $eventDocs[] = $r;
    }
    $stmt->close();
}

// 📦 Assigned assets (#409) — physical/digital assets assigned to this
// event via AssetRegister::listAssetsForEvent() (Asset Tracker, #393).
// Gated on Auth::check() — UNLIKE the Documents/Materials sections above,
// this reveals WHAT EQUIPMENT will be on-site and WHEN, which is not safe
// to expose to an anonymous public visitor on a public event page (see
// this file's own render gate further down). Always queried when logged
// in, regardless of whether the Asset Tracker app itself is enabled —
// mirrors this file's existing Documents/Materials sections, which don't
// gate on their own app's enabled flag either; an uninstalled/empty Asset
// Tracker simply yields zero rows either way.
$assignedAssets = [];
if (Auth::check() === true && $canSeeFull === true) {
    $assignedAssets = AssetRegister::listAssetsForEvent((int) $event['eventID'], $siteId);
}
// 🛡️ Unassign-button gate — deliberately the general manager gate (not a
// per-asset isResponsibleFor() check, which would mean an extra query per
// row on a page that's mostly about the EVENT, not the assets) — hiding
// the button for a merely-responsible-but-non-manager viewer here is a UI
// conservatism only; event-assign.php still independently re-derives and
// re-checks the WIDER gate itself (an administrator, "Manage the asset
// register" — #727 — or isResponsibleFor()). This button and that handler
// ask the SAME capability on purpose: a button drawn for people the
// handler refuses, or withheld from people it admits, is #675's fault.
$canManageAssets = App::isAdmin() === true || App::can(Capabilities::ASSETS_MANAGE) === true;

// 📋 Fetch event themes
$themes = [];
$stmt = $mysqli->prepare(
    'SELECT th.themeName, th.color FROM tblEventThemeMap tm '
    . 'JOIN tblEventThemes th ON th.themeID = tm.themeID AND th.siteID = ? '
    . 'WHERE tm.eventID = ?'
);
if ($stmt !== false) {
    $stmt->bind_param('ii', $siteId, $event['eventID']);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($r = $result->fetch_assoc()) {
        $themes[] = $r;
    }
    $stmt->close();
}

// 🎥 Online meetings (Zoom #274, Microsoft Teams). The join link is shown to a
//    signed-in viewer who may see the event's full details; the add and remove
//    buttons only to the people the two create/remove handlers accept (an
//    administrator, or a coordinator of this event), and never on an imported
//    event, which is read-only. Each provider's button appears only while that
//    app is switched on. A failed read (a table not there yet because the
//    upgrade has not been run) shows no meeting rather than breaking the page.
$meetingSettings  = App::settings();
$zoomOn           = (string) ($meetingSettings['zoom']['enabled'] ?? '0') === '1';
$teamsOn          = (string) ($meetingSettings['teams']['enabled'] ?? '0') === '1';
$zoomMeeting      = null;
$teamsMeeting     = null;
$canManageMeeting = Auth::check() === true && $isImported === false
    && (App::isAdmin() === true || Auth::isCoordinatorOf((int) $event['eventID']) === true);
if (Auth::check() === true && $canSeeFull === true) {
    foreach (['zoom' => 'SELECT `joinUrl` FROM `tblZoomMeeting` WHERE `eventID` = ? AND `siteID` = ? LIMIT 1',
              'teams' => 'SELECT `joinUrl` FROM `tblTeamsMeeting` WHERE `eventID` = ? AND `siteID` = ? LIMIT 1'] as $provider => $sql) {
        try {
            $mStmt = $mysqli->prepare($sql);
            if ($mStmt !== false) {
                $mEventId = (int) $event['eventID'];
                $mStmt->bind_param('ii', $mEventId, $siteId);
                $mStmt->execute();
                $found = $mStmt->get_result()->fetch_assoc();
                $mStmt->close();
                if ($provider === 'zoom') {
                    $zoomMeeting = $found;
                } else {
                    $teamsMeeting = $found;
                }
            }
        } catch (\mysqli_sql_exception $e) {
            // Leave it null: no meeting is shown.
        }
    }
}
$showMeetingCard = ($zoomMeeting !== null || $teamsMeeting !== null)
    || ($canManageMeeting === true && ($zoomOn === true || $teamsOn === true));

// 🕰️ #777 part two. These are readings on the EVENT's own clock, used below
//    only to print the date and the time. `new DateTime()` read them on PHP's
//    default zone, so on the morning the clocks go forward a start inside the
//    missing hour was printed an hour late. `wallClockReading()` gives an
//    object that cannot move; it must never be compared with a real "now".

// 📋 Fetch RSVP data (logged-in users only)
$userRsvp   = null;
$rsvpCounts = ['going' => 0, 'maybe' => 0, 'not_going' => 0];
$rsvpEnabled = ($event['status'] !== 'cancelled') && $holiday === null; // a holiday takes no answers (D-288)

if (Auth::check() === true) {
    // 🔍 Current user's RSVP — asked even at "title, date and time only":
    //    a signed-in viewer can still give, see and change their OWN answer
    //    (the #514 plan, owner answer 8).
    $rStmt = $mysqli->prepare(
        'SELECT response FROM tblEventRSVPs WHERE eventID = ? AND userID = ? LIMIT 1'
    );
    if ($rStmt !== false) {
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $rStmt->bind_param('ii', $event['eventID'], $userId);
        $rStmt->execute();
        $rRow = $rStmt->get_result()->fetch_assoc();
        if ($rRow !== null) {
            $userRsvp = $rRow['response'];
        }
        $rStmt->close();
    }

    // 📊 RSVP counts by response type — NOT asked at "title, date and time
    //    only" (#514 part P2; owner answer 8 of 17 September 2026). The
    //    Going / Maybe / Not going counts describe the organisation's
    //    members, not the event's title, date or time, so a viewer limited
    //    to those never sees them; the counts stay at 0 and are not printed
    //    (see the RSVP card below).
    $cStmt = $canSeeFull === true ? $mysqli->prepare(
        'SELECT response, COUNT(*) AS cnt FROM tblEventRSVPs WHERE eventID = ? GROUP BY response'
    ) : false;
    if ($cStmt !== false) {
        $cStmt->bind_param('i', $event['eventID']);
        $cStmt->execute();
        $cResult = $cStmt->get_result();
        while ($cRow = $cResult->fetch_assoc()) {
            if (isset($rsvpCounts[$cRow['response']]) === true) {
                $rsvpCounts[$cRow['response']] = (int) $cRow['cnt'];
            }
        }
        $cStmt->close();
    }
}

// ⏱️ Is it over? Asked on the EVENT's own clock, as text (#777). An event
//    that is over takes no new answers; calendar/rsvp refuses them too.
$eventIsOver = \Portal\Core\Events::isOver(
    (string) $event['startDateTime'],
    $event['endDateTime'] !== null ? (string) $event['endDateTime'] : null,
    (int) $event['isAllDay'] === 1,
    (string) $event['timezone']
);

// 📝 Is the registration form open? Asked only of a viewer with full details,
//    and only after the visibility rule (EventVisibility::where() above) has
//    found the event. The form asks all of this again itself.
$registrationOpen = false;
if ($canSeeFull === true && $holiday === null && $event['status'] === 'published' && $eventIsOver === false) {
    $regStmt = $mysqli->prepare(
        'SELECT `registrationEnabled`, `registrationOpensAt`, `registrationClosesAt` FROM `tblEvents` '
        . 'WHERE `eventID` = ? AND `siteID` = ? AND `isDeleted` = 0 LIMIT 1' // EventVisibility:: ran above
    );
    if ($regStmt !== false) {
        $regStmt->bind_param('ii', $event['eventID'], $siteId);
        $regStmt->execute();
        $regRow = $regStmt->get_result()->fetch_assoc();
        $regStmt->close();
        $regNow = \Portal\Core\I18n::wallClockNow(Site::zoneFor((string) $event['timezone']));
        $registrationOpen = $regRow !== null
            && (int) $regRow['registrationEnabled'] === 1
            && ($regRow['registrationOpensAt'] === null || (string) $regRow['registrationOpensAt'] <= $regNow)
            && ($regRow['registrationClosesAt'] === null || (string) $regRow['registrationClosesAt'] >= $regNow);
    }
}

// 👥 Who answered, by name: administrators only. Members see the counts.
//    Never for a cancelled event: nobody is going to it. The names are not
//    even read, rather than relying only on the RSVP card further down being
//    left out for a cancelled event.
$rsvpNames = ['going' => [], 'maybe' => [], 'not_going' => []];
if ($canSeeFull === true && $rsvpEnabled === true && App::isAdmin() === true) {
    $nameStmt = $mysqli->prepare(
        'SELECT r.`response`, r.`status`, r.`guestCount`, u.`fullName` FROM `tblEventRSVPs` r '
        . 'JOIN `tblUsers` u ON u.`userID` = r.`userID` '
        . 'WHERE r.`eventID` = ? AND r.`siteID` = ? ORDER BY u.`fullName`'
    );
    if ($nameStmt !== false) {
        $nameStmt->bind_param('ii', $event['eventID'], $siteId);
        $nameStmt->execute();
        $nameRes = $nameStmt->get_result();
        while ($nRow = $nameRes->fetch_assoc()) {
            if (isset($rsvpNames[$nRow['response']]) === true) {
                $line = (string) $nRow['fullName'];
                if ((int) $nRow['guestCount'] > 0) {
                    $line .= ' (+' . (int) $nRow['guestCount'] . ')';
                }
                if ((string) $nRow['status'] === 'waitlist') {
                    $line .= ' (waiting list)';
                }
                $rsvpNames[$nRow['response']][] = $line;
            }
        }
        $nameStmt->close();
    }
}

// 💬 What the RSVP handler (and others that come back here) had to say. It
//    used to be left in the session and shown on whichever page came next.
$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'info');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

if ($flashMsg !== '') {
    echo '<div class="alert alert-' . htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8') . '" role="status" data-event-flash>'
        . htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8') . '</div>';
}

// 🌐 Schema.org JSON-LD Event markup (#328) — SEO + rich-snippet eligibility.
//     Conditional on the event being ON THE PUBLIC WEBSITE (D-089, below) and
//     on its status, so nothing unpublished, draft or unticked reaches a search
//     index.
//     ⚠️ WHAT THIS CANNOT DO: it only holds back the search-engine markup.
//     It does not hide the page. Hiding a draft page is the job of the
//     visibility rule near the top (#503), which uses the same three statuses
//     ($isVisibleStatus). The status test is still needed here: somebody who
//     can manage events does reach this point for a draft, and the markup must
//     never describe a draft to a search engine.
//     (Until #503 this comment recorded that a public draft was shown in full
//     to anybody with its address. That is no longer true.)
// 🔢 The isPublic test used to be `($event['isPublic'] ?? '0') === '1'`. The event
//    is read through a prepared statement, which hands this flag back as the whole
//    number 1, never the text '1', so the markup was never output for any event.
//    It then accepted exactly 1 or '1' (a cast would also accept true, '01' and
//    1.5). Since D-089 there is no PHP test of isPublic here at all: the website
//    rule below reads it in SQL, with the website box and dates.
//
// 👁️ #514 part P2 — events copied in from an outside calendar. Their
//    `isPublic` column says nothing about who may see them (their level is
//    `importLevel`), so it is not read for them. Instead the markup goes out
//    only when the viewer may see full details AND the event is ticked for
//    the organisation's public website (`importWebsite`, the "also show on
//    our public website" box of owner decision D4). At "title, date and
//    time only" there is never any markup: a search engine must not be
//    handed a description, a location or an image the page itself leaves
//    out. A search engine visits signed out, so it only ever reaches this
//    page at all for an event the rule shows to everybody.
// 🌐 #493 P1 (round 2): AND ONLY WHERE THAT WEBSITE "YES" COUNTS under the
//    rule the organisation is held to for copied-in events (D-080, D-081).
//    Under "one tick per event" a yes that came from the calendar's own box
//    or a rule's box counts for nothing — this asked `importWebsite` alone,
//    so the calendar's box still sent the event's markup to search engines
//    while four sentences elsewhere said that box "does nothing". It then
//    asked `EventVisibility::copiedTickCounts()`; since D-089 the website rule
//    below builds that same test, from the same constant, inside its SQL.
// 🌐 D-089 (the owner, 8 November 2026; #850): the search-engine markup goes
//    out only for an event that is ON THE PUBLIC WEBSITE — and that is asked of
//    `EventVisibility::where()` in "website" mode, the ONE rule the public door
//    and the sitemap use, for this one event. So an own event needs "Public",
//    the "Show on the public website" tick and today inside its website dates
//    (D-057, D-078); a copied-in event needs what the organisation's copied-in
//    rule lets through (D-080, D-081). Until D-089 an own event's markup
//    followed "Public" alone. The page itself is untouched: anyone who may
//    open it still can. A copied-in event also still needs full detail for
//    the person viewing ($canSeeFull), because the markup carries the
//    description and place; a search engine views signed out, so for it that
//    is the signed-out answer. (redact() near the top has already emptied
//    those columns for anybody without full detail — this is a second guard.)
$websiteToday = date('Y-m-d'); // the organisation's calendar: start-up sets PHP's zone to it (the sitemap relies on the same)
$websiteRule = EventVisibility::where('e', EventVisibility::MODE_WEBSITE, 0, $websiteToday, PublicWebsite::copiedRuleFor($mysqli, $siteId));
$onWebsite   = $mysqli->prepare('SELECT 1 FROM tblEvents e WHERE e.eventID = ?' . $websiteRule['sql'] . ' LIMIT 1');
$onWebsiteId = (int) $event['eventID'];
$onWebsite->bind_param('i' . $websiteRule['types'], $onWebsiteId, ...$websiteRule['params']);
$onWebsite->execute();
$jsonLdAllowed = $onWebsite->get_result()->fetch_row() !== null && ($isImported === false || $canSeeFull === true);
$onWebsite->close();
if ($jsonLdAllowed === true && $isVisibleStatus === true):
    $eventStatusSchema = [
        'published' => 'https://schema.org/EventScheduled',
        'cancelled' => 'https://schema.org/EventCancelled',
        'postponed' => 'https://schema.org/EventPostponed',
    ];
    // The event's own zone (tblEvents.timezone). No zone is typed in here as a
    // stand-in (#604): text PHP cannot open gives no start below, as before.
    $tz = (string) ($event['timezone'] ?? '');
    try {
        $dtStart = new \DateTimeImmutable((string) $event['startDateTime'], new \DateTimeZone($tz));
        $dtEnd   = !empty($event['endDateTime']) ? new \DateTimeImmutable((string) $event['endDateTime'], new \DateTimeZone($tz)) : null;
    } catch (\Exception $e) { $dtStart = null; $dtEnd = null; }

    // 🔗 The address search engines are told this event lives at. It uses
    //    Site::url() so a path-mode organisation's markup names its OWN page
    //    (/cambridge/calendar/event?slug=...). It used to be a bare
    //    '/calendar/event', which pointed search engines at the first
    //    organisation's event with the same slug, or at "not found".
    //    The hero image address below is a file, so it has no organisation part.
    $eventUrl = (isset($_SERVER['HTTPS']) === true && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://')
              . (string) ($_SERVER['HTTP_HOST'] ?? '') . Site::url('calendar/event') . '?slug='
              . rawurlencode((string) $event['eventSlug']);
    $heroAbsUrl = !empty($event['heroImage'])
        ? (isset($_SERVER['HTTPS']) === true && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://')
          . (string) ($_SERVER['HTTP_HOST'] ?? '') . '/assets/uploads/calendar/' . (string) $event['heroImage']
        : null;

    $jsonLd = [
        '@context'      => 'https://schema.org',
        '@type'         => 'Event',
        'name'          => (string) $event['eventName'],
        'description'   => (string) ($event['description'] ?? ''),
        'eventStatus'   => $eventStatusSchema[$event['status']] ?? 'https://schema.org/EventScheduled',
        'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
        'organizer'     => [ '@type' => 'Organization', 'name' => Site::productName() ],
        'url'           => $eventUrl,
    ];
    if ($dtStart instanceof \DateTimeImmutable) {
        $jsonLd['startDate'] = $dtStart->format('c');
    }
    if ($dtEnd instanceof \DateTimeImmutable) {
        $jsonLd['endDate'] = $dtEnd->format('c');
    }
    if (!empty($event['locationName']) || !empty($event['locationAddress'])) {
        $jsonLd['location'] = [
            '@type' => 'Place',
            'name'    => (string) ($event['locationName']    ?? ''),
            'address' => (string) ($event['locationAddress'] ?? ''),
        ];
        // 📍 #456 Chunk A — geo sub-object when coordinates are present.
        // 🏠 #1113, D-306: and only when whoever set the place marked it "not
        //    anybody's home". A search engine keeps what it reads, and an exact
        //    pin finds a person's front door; an unmarked place may be a home.
        //    The written address above is not affected. This asks the mark
        //    alone, not the maps settings: those decide whether OUR page loads
        //    a map from an outside company, which is a different question.
        if ($event['locationGeoLat'] !== null && $event['locationGeoLng'] !== null
            && (int) ($event['locationNotAHome'] ?? 0) === 1
        ) {
            $jsonLd['location']['geo'] = [
                '@type'     => 'GeoCoordinates',
                'latitude'  => (float) $event['locationGeoLat'],
                'longitude' => (float) $event['locationGeoLng'],
            ];
        }
    }
    if ($heroAbsUrl !== null) {
        $jsonLd['image'] = [$heroAbsUrl];
    }
    // 🛡️ The JSON_HEX_* flags are what stop an event's own text breaking out
    //    of this <script> tag. A browser ends a script element at the first
    //    "</script>" it sees, whatever the JSON around it says. Event name,
    //    description, location, timezone and hero image are stored exactly as
    //    an admin or an API key typed them, and this page is open to visitors
    //    who are not signed in. JSON_UNESCAPED_SLASHES on its own (the
    //    original flags) printed "</script><img onerror=...>" byte for byte.
    //    With JSON_HEX_TAG, < and > come out as \u003C and \u003E (the JSON
    //    escape for those two characters), so the text can never contain a
    //    closing script tag. JSON_HEX_AMP, JSON_HEX_APOS and JSON_HEX_QUOT
    //    do the same for & ' and " (\u0026, \u0027 and \u0022). A reader
    //    of the JSON gets the original characters back. The result is still
    //    valid JSON that search engines read normally. This only protects
    //    THIS block: every other place on the page must keep using
    //    htmlspecialchars().
    //    This mattered from the moment the isPublic test above was fixed,
    //    because until then this block never ran.
    echo "\n<script type=\"application/ld+json\">"
        . json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . "</script>\n";
endif;
?>

<!-- 📅 Event Detail -->
<article class="mb-5">

    <?php
    // 📝 Draft notice (#503). The visibility rule near the top sends everybody
    //    who cannot manage events away with "not found" for a draft, so only an
    //    event manager ever sees this. It is there so they do not mistake what
    //    they are looking at for something the congregation can already read.
    ?>
    <?php if ($isVisibleStatus === false): ?>
        <div class="alert alert-info mb-4" role="status">
            <h2 class="h5 mb-1"><i class="fa-solid fa-eye-slash me-2"></i>Draft - not visible to the public</h2>
            <p class="mb-0 small">Only people who can manage events can open this page. Everybody else is told the event does not exist until it is published.</p>
            <?php
            // 📣 The Publish button (#1238). Read only here, for a draft that an
            //    event manager is looking at, so the two columns it needs are not
            //    added to the public lookup above (#968). A waiting suggestion is
            //    published by approving it and a date in a series from the series'
            //    bulk-edit page; calendar/manage/save asks its own rules again.
            $publishRow = null;
            if ($canManage === true && $isImported === false && (string) $event['status'] === 'draft') {
                $publishStmt = $mysqli->prepare(
                    'SELECT `seriesID`, `submissionStatus` FROM `tblEvents` '
                    . 'WHERE `eventID` = ? AND `siteID` = ? AND `isDeleted` = 0 AND `externalFeedID` IS NULL LIMIT 1' // EventVisibility:: ran above
                );
                if ($publishStmt !== false) {
                    $publishEventId = (int) $event['eventID'];
                    $publishStmt->bind_param('ii', $publishEventId, $siteId);
                    $publishStmt->execute();
                    $publishRow = $publishStmt->get_result()->fetch_assoc();
                    $publishStmt->close();
                }
            }
            ?>
            <?php if ($publishRow !== null && $publishRow['submissionStatus'] !== 'pending'): ?>
                <div class="mt-2">
                    <?php if ($publishRow['seriesID'] !== null): ?>
                        <a class="btn btn-success" data-event-publish
                           href="<?php echo htmlspecialchars(Site::url('calendar/manage/series-edit') . '?seriesID=' . (int) $publishRow['seriesID'], ENT_QUOTES, 'UTF-8'); ?>">
                            <i class="fa-solid fa-bullhorn me-1" aria-hidden="true"></i>Publish the dates
                        </a>
                    <?php else: ?>
                        <form method="post" action="<?php echo htmlspecialchars(Site::url('calendar/manage/save'), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="publish">
                            <input type="hidden" name="back" value="event">
                            <input type="hidden" name="eventID" value="<?php echo (int) $event['eventID']; ?>">
                            <button type="submit" class="btn btn-success" data-event-publish>
                                <i class="fa-solid fa-bullhorn me-1" aria-hidden="true"></i>Publish
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php
    // 🚫 Cancellation / postponement broadcast banner (#337). The reason is
    //    shown whenever it is a non-empty string (#998): `empty()` was used
    //    here and treats the text "0" as empty, so a reason of "0" was hidden.
    ?>
    <?php if ($event['status'] === 'cancelled'): ?>
        <div class="alert alert-danger mb-4">
            <h2 class="h5"><i class="fa-solid fa-ban me-2"></i>This event has been cancelled</h2>
            <?php if ((string) ($event['cancelReason'] ?? '') !== ''): ?>
                <p class="mb-1"><?php echo nl2br(htmlspecialchars((string) $event['cancelReason'], ENT_QUOTES, 'UTF-8')); ?></p>
            <?php endif; ?>
            <?php if (!empty($event['statusChangedAt'])): ?>
                <p class="small text-muted mb-0">Updated <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $event['statusChangedAt'], 'j M Y, H:i'), ENT_QUOTES, 'UTF-8'); ?>.</p>
            <?php endif; ?>
        </div>
    <?php elseif ($event['status'] === 'postponed'): ?>
        <div class="alert alert-warning mb-4">
            <h2 class="h5"><i class="fa-solid fa-pause me-2"></i>This event has been postponed</h2>
            <?php if ((string) ($event['cancelReason'] ?? '') !== ''): ?>
                <p class="mb-1"><?php echo nl2br(htmlspecialchars((string) $event['cancelReason'], ENT_QUOTES, 'UTF-8')); ?></p>
            <?php endif; ?>
            <?php if (!empty($event['statusChangedAt'])): ?>
                <p class="small text-muted mb-0">Updated <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $event['statusChangedAt'], 'j M Y, H:i'), ENT_QUOTES, 'UTF-8'); ?>. Check back for the new date.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- 🖼️ Hero image -->
    <?php if ($event['heroImage'] !== null && $event['heroImage'] !== ''): ?>
        <div class="mb-4">
            <img src="/assets/uploads/calendar/<?php echo htmlspecialchars($event['heroImage'], ENT_QUOTES, 'UTF-8'); ?>"
                 alt="<?php echo htmlspecialchars($event['eventName'], ENT_QUOTES, 'UTF-8'); ?>"
                 class="img-fluid rounded w-100" style="max-height:400px;object-fit:cover;">
        </div>
    <?php endif; ?>

    <!-- 📝 Header -->
    <div class="d-flex justify-content-between align-items-start mb-3">
        <div>
            <h1 class="mb-2"><?php echo htmlspecialchars($event['eventName'], ENT_QUOTES, 'UTF-8'); ?></h1>
            <!-- 🏷️ Badges -->
            <div class="d-flex flex-wrap gap-1 mb-2">
                <?php if ($event['status'] === 'cancelled'): ?>
                    <span class="badge bg-danger">Cancelled</span>
                <?php elseif ($event['status'] === 'postponed'): ?>
                    <span class="badge bg-warning text-dark">Postponed</span>
                <?php endif; ?>
                <?php
                // 🔢 Was `$event['isFeatured'] === '1'`, always false because the
                //    prepared statement returns the number 1, not the text '1', so
                //    the Featured badge never showed. Accepts exactly 1 or '1'.
                if ($event['isFeatured'] === 1 || $event['isFeatured'] === '1'): ?>
                    <span class="badge bg-warning text-dark"><i class="fa-solid fa-star me-1"></i>Featured</span>
                <?php endif; ?>
                <?php if ($event['categoryName'] !== null): ?>
                    <span class="badge bg-primary"><?php echo htmlspecialchars($event['categoryName'], ENT_QUOTES, 'UTF-8'); ?></span>
                <?php endif; ?>
                <?php
                // 📥 #514 part P2 — an event copied in from an outside calendar
                //    says so. With full details it names the calendar
                //    ("Imported from <name>"); at "title, date and time only"
                //    the name is itself a hidden detail, so it says only
                //    "Imported event" (the #514 plan, section 1.4).
                if ($isImported === true): ?>
                    <span class="badge bg-light text-dark border"><i class="fa-solid fa-file-import me-1"></i><?php
                        echo $event['importedFrom'] !== null && (string) $event['importedFrom'] !== ''
                            ? 'Imported from ' . htmlspecialchars((string) $event['importedFrom'], ENT_QUOTES, 'UTF-8')
                            : 'Imported event';
                    ?></span>
                <?php endif; ?>
                <?php if ($holiday !== null): ?>
                    <span class="badge bg-info text-dark"<?php echo $holiday['source'] === 'liturgical' ? ' data-liturgical-day' : ' data-public-holiday'; ?>><i class="fa-solid fa-calendar-day me-1" aria-hidden="true"></i><?php echo htmlspecialchars($holiday['badge'], ENT_QUOTES, 'UTF-8'); ?></span>
                <?php endif; ?>
                <?php if ($event['typeName'] !== null): ?>
                    <span class="badge bg-secondary"><?php echo htmlspecialchars($event['typeName'], ENT_QUOTES, 'UTF-8'); ?></span>
                <?php endif; ?>
                <?php foreach ($themes as $theme): ?>
                    <span class="badge" style="background-color:<?php echo htmlspecialchars($theme['color'] ?? '#6c757d', ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars($theme['themeName'], ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                <?php endforeach; ?>
            </div>
            <?php // 🔧 #514 part P8 (chunk P8-3): the link sits here, under the
                  //    badges, and NOT among the buttons on the right. That
                  //    row of buttons never wraps, so one more button there
                  //    pushed the page another 80 pixels past a phone's
                  //    screen (measured in Edge at 390 pixels wide). The row
                  //    already reaches past a phone's edge without it — that
                  //    is this page's own layout, not part 8's, and is left
                  //    alone here. ?>
            <?php if ($canManageImport === true): ?>
                <p class="small mb-2">
                    <a href="<?php echo htmlspecialchars(Site::url('admin/calendar/feeds/choice') . '?event=' . (int) $event['eventID'] . '&scope=date', ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-eye me-1" aria-hidden="true"></i>Manage who sees this
                    </a>
                </p>
            <?php endif; ?>
        </div>
        <div class="d-flex gap-2">
            <?php if (Auth::check() === true && Auth::isEventTeamMember((int) $event['eventID']) === true): ?>
                <a href="<?php echo htmlspecialchars(Site::url('calendar/event/hub'), ENT_QUOTES, 'UTF-8'); ?>?eventID=<?php echo (int) $event['eventID']; ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="fa-solid fa-people-roof me-1"></i>Team Hub
                </a>
            <?php endif; ?>
            <?php
            // 📅 #1257 PE: "Send to noticeboard" for somebody who may change the event (every rule starts there) and who
            //    has at least one board the organisation's rule lets them use. Never on an imported event.
            if ($viewerId > 0 && $isImported === false && NoticeboardEvents::mayEditEvent($mysqli, $viewerId, (int) $event['siteID'], (int) $event['eventID']) === true
                && NoticeboardEvents::boardsToChooseFrom($mysqli, $viewerId, (int) $event['siteID'], NoticeboardEvents::readEvent($mysqli, (int) $event['siteID'], (int) $event['eventID']) ?? []) !== []): ?>
                <a href="<?php echo htmlspecialchars(Site::url('noticeboard/send-event'), ENT_QUOTES, 'UTF-8'); ?>?event=<?php echo (int) $event['eventID']; ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="fa-solid fa-thumbtack me-1"></i>Send to noticeboard
                </a>
            <?php endif; ?>
            <?php if (App::isAdmin() === true): ?>
                <a href="<?php echo htmlspecialchars(Site::url('calendar/manage'), ENT_QUOTES, 'UTF-8'); ?>?edit=<?php echo (int) $event['eventID']; ?>" class="btn btn-outline-primary btn-sm">
                    <i class="fa-solid fa-pen me-1"></i>Edit
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php
    // 📱 The order here is the order on a phone: when it is, then "are you
    //    going?", then everything else (#1238). On a wide screen the first and
    //    last blocks float right and the description floats left, which puts
    //    both back in one sidebar without printing anything twice.
    ?>
    <div class="row g-4 d-lg-block clearfix">
        <!-- 📌 Sidebar, top: when, and the RSVP -->
        <div class="col-12 col-lg-4 float-lg-end" data-event-when-rsvp>
            <!-- 📅 Date & Time card -->
            <div class="card mb-4">
                <div class="card-header"><h5 class="mb-0"><i class="fa-regular fa-clock me-2"></i>When</h5></div>
                <div class="card-body">
                    <?php
                    // 🗓️ One sentence for the whole span, last day included.
                    //    This printed the first date and two times, so a
                    //    weekend away read "Friday, 18:00 - 15:00".
                    //    eventSpanWords() builds no moment (#777).
                    ?>
                    <p class="mb-1" data-event-when>
                        <i class="fa-regular fa-calendar me-1 text-primary"></i>
                        <strong><?php echo htmlspecialchars(\Portal\Core\I18n::eventSpanWords((string) $event['startDateTime'], $event['endDateTime'] !== null ? (string) $event['endDateTime'] : null, (int) $event['isAllDay'] === 1), ENT_QUOTES, 'UTF-8'); ?></strong>
                    </p>
                    <p class="mb-0 small text-muted">
                        Timezone: <?php echo htmlspecialchars($event['timezone'], ENT_QUOTES, 'UTF-8'); ?>
                    </p>
                    <?php if ($registrationOpen === true): ?>
                        <a href="<?php echo htmlspecialchars(Site::url('calendar/event/register') . '?slug=' . urlencode($slug), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-primary mt-2" data-event-register>
                            <i class="fa-solid fa-user-plus me-1"></i> Register
                        </a>
                    <?php endif; ?>
                    <!-- 📅 Add to calendar link -->
                    <a href="<?php echo htmlspecialchars(Site::url('calendar/export'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $event['eventID']; ?>" class="btn btn-sm btn-outline-primary mt-2">
                        <i class="fa-solid fa-calendar-plus me-1"></i> Add to Calendar
                    </a>
                </div>
            </div>

            <!-- 🎥 Online meeting (Zoom / Microsoft Teams) -->
            <?php if ($showMeetingCard === true): ?>
                <div class="card mb-4" data-event-online-meeting>
                    <div class="card-header"><h5 class="mb-0"><i class="fa-solid fa-video me-2"></i>Online meeting</h5></div>
                    <div class="card-body">
                        <?php foreach ([
                            ['zoom', 'Zoom', 'fa-solid fa-video', $zoomOn, $zoomMeeting, 'calendar/zoom-create', 'calendar/zoom-remove'],
                            ['teams', 'Microsoft Teams', 'fa-brands fa-microsoft', $teamsOn, $teamsMeeting, 'calendar/teams-create', 'calendar/teams-remove'],
                        ] as [$mKey, $mName, $mIcon, $mOn, $mRow, $mCreate, $mRemove]): ?>
                            <?php if ($mRow !== null && (string) ($mRow['joinUrl'] ?? '') !== ''): ?>
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                    <a href="<?php echo htmlspecialchars((string) $mRow['joinUrl'], ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-primary" target="_blank" rel="noopener noreferrer">
                                        <i class="<?php echo htmlspecialchars($mIcon, ENT_QUOTES, 'UTF-8'); ?> me-1"></i>Join on <?php echo htmlspecialchars($mName, ENT_QUOTES, 'UTF-8'); ?>
                                    </a>
                                    <?php if ($canManageMeeting === true): ?>
                                        <form method="post" action="<?php echo htmlspecialchars(Site::url($mRemove), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="eventID" value="<?php echo (int) $event['eventID']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" data-confirm="Remove the <?php echo htmlspecialchars($mName, ENT_QUOTES, 'UTF-8'); ?> meeting from this event?">Remove</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php elseif ($canManageMeeting === true && $mOn === true): ?>
                                <form method="post" action="<?php echo htmlspecialchars(Site::url($mCreate), ENT_QUOTES, 'UTF-8'); ?>" class="mb-2">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="eventID" value="<?php echo (int) $event['eventID']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-primary">
                                        <i class="<?php echo htmlspecialchars($mIcon, ENT_QUOTES, 'UTF-8'); ?> me-1"></i>Add a <?php echo htmlspecialchars($mName, ENT_QUOTES, 'UTF-8'); ?> meeting
                                    </button>
                                </form>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php if ($canManageMeeting === true && $teamsOn === true && $teamsMeeting === null): ?>
                            <p class="small text-muted mb-0">A Teams meeting is created in your own Microsoft account. Connect it once on
                                <a href="<?php echo htmlspecialchars(Site::url('account/integrations/teams'), ENT_QUOTES, 'UTF-8'); ?>">My Account, Microsoft Teams</a>.</p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($holiday !== null): ?>
                <!-- 🎌 Public holiday: no answer box, and where the date came from (D-288) -->
                <p class="small text-muted mb-4" data-holiday-note>
                    <?php echo htmlspecialchars($holiday['noAnswers'], ENT_QUOTES, 'UTF-8'); ?>
                    <?php if ($canSeeFull === true): ?>
                        <?php echo htmlspecialchars($holiday['words'], ENT_QUOTES, 'UTF-8'); ?>
                        Source: <?php echo htmlspecialchars($holiday['sourceName'], ENT_QUOTES, 'UTF-8'); ?>.
                    <?php endif; ?>
                </p>
            <?php endif; ?>

            <!-- 🎟️ RSVP -->
            <?php if (Auth::check() === true && $rsvpEnabled === true): ?>
                <div class="card mb-4">
                    <div class="card-header"><h5 class="mb-0"><i class="fa-solid fa-user-check me-2"></i>RSVP</h5></div>
                    <div class="card-body">
                        <?php
                        $totalGoing = $rsvpCounts['going'] + $rsvpCounts['maybe'];
                        $capacity   = $event['capacity'] !== null ? (int) $event['capacity'] : null;
                        $atCapacity = ($capacity !== null && $rsvpCounts['going'] >= $capacity);
                        ?>
                        <?php
                        // 👁️ #514 part P2 — at "title, date and time only" the
                        //    counts and the capacity line are not printed (owner
                        //    answer 8); the viewer's own answer and the buttons
                        //    below stay.
                        if ($canSeeFull === true): ?>
                        <!-- 📊 Counts -->
                        <div class="d-flex gap-3 mb-3 text-center">
                            <div>
                                <div class="fw-bold text-success"><?php echo $rsvpCounts['going']; ?></div>
                                <small class="text-muted">Going</small>
                            </div>
                            <div>
                                <div class="fw-bold text-warning"><?php echo $rsvpCounts['maybe']; ?></div>
                                <small class="text-muted">Maybe</small>
                            </div>
                            <div>
                                <div class="fw-bold text-secondary"><?php echo $rsvpCounts['not_going']; ?></div>
                                <small class="text-muted">Can't go</small>
                            </div>
                        </div>

                        <?php if ($capacity !== null): ?>
                            <p class="small text-muted mb-3">
                                <i class="fa-solid fa-users me-1"></i>Capacity: <?php echo $rsvpCounts['going']; ?>/<?php echo $capacity; ?>
                                <?php if ($atCapacity === true && $userRsvp !== 'going'): ?>
                                    <span class="badge bg-danger ms-1">Full</span>
                                <?php endif; ?>
                            </p>
                        <?php endif; ?>
                        <?php endif; // canSeeFull: counts and capacity ?>

                        <!-- 🎯 Current status -->
                        <?php if ($userRsvp !== null): ?>
                            <?php
                            $statusLabels = ['going' => 'Going', 'maybe' => 'Maybe', 'not_going' => "Can't go"];
                            $statusColors = ['going' => 'success', 'maybe' => 'warning', 'not_going' => 'secondary'];
                            ?>
                            <p class="mb-3">
                                Your RSVP: <span class="badge bg-<?php echo $statusColors[$userRsvp] ?? 'secondary'; ?>">
                                    <?php echo htmlspecialchars($statusLabels[$userRsvp] ?? $userRsvp, ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                            </p>
                        <?php endif; ?>

                        <?php if (array_filter($rsvpNames) !== []): ?>
                            <details class="small mb-3" data-rsvp-names>
                                <summary>Who has answered (only administrators see this)</summary>
                                <?php foreach (['going' => 'Going', 'maybe' => 'Maybe', 'not_going' => "Can't go"] as $nameKey => $nameLabel): ?>
                                    <?php if ($rsvpNames[$nameKey] !== []): ?>
                                        <p class="mb-1 mt-2"><strong><?php echo $nameLabel; ?>:</strong>
                                            <?php echo htmlspecialchars(implode(', ', $rsvpNames[$nameKey]), ENT_QUOTES, 'UTF-8'); ?></p>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </details>
                        <?php endif; ?>

                        <?php if ($eventIsOver === true): ?>
                            <p class="small text-muted mb-0" data-rsvp-over>This event is over, so it is not taking answers.</p>
                        <?php else: ?>
                        <?php
                        // 🔘 All three answers, always, full width (#1238). The one
                        //    already given is shown pressed and is NOT a submit
                        //    button, so tapping it again posts nothing.
                        $answerButtons = [
                            'going'     => ['Going', 'fa-check', 'success'],
                            'maybe'     => ['Maybe', 'fa-question', 'warning'],
                            'not_going' => ["Can't go", 'fa-xmark', 'secondary'],
                        ];
                        ?>
                        <form method="post" action="<?php echo htmlspecialchars(Site::url('calendar/rsvp'), ENT_QUOTES, 'UTF-8'); ?>" class="d-grid gap-2" data-rsvp-form>
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="eventID" value="<?php echo (int) $event['eventID']; ?>">
                            <input type="hidden" name="slug" value="<?php echo htmlspecialchars($slug, ENT_QUOTES, 'UTF-8'); ?>">

                            <?php foreach ($answerButtons as $answer => [$answerLabel, $answerIcon, $answerColour]): ?>
                                <?php $isMine = $userRsvp === $answer; ?>
                                <button <?php echo $isMine === true ? 'type="button"' : 'type="submit" name="response" value="' . $answer . '"'; ?>
                                        class="btn <?php echo $isMine === true ? 'btn-' . $answerColour . ' active' : 'btn-outline-' . $answerColour; ?>"
                                        aria-pressed="<?php echo $isMine === true ? 'true' : 'false'; ?>"
                                        <?php echo ($answer === 'going' && $atCapacity === true && $isMine === false) ? 'disabled title="Event is at full capacity"' : ''; ?>>
                                    <i class="fa-solid <?php echo $answerIcon; ?> me-1" aria-hidden="true"></i><?php echo htmlspecialchars($answerLabel, ENT_QUOTES, 'UTF-8'); ?>
                                </button>
                            <?php endforeach; ?>

                            <?php if ($userRsvp !== null): ?>
                                <button type="submit" name="response" value="cancel" class="btn btn-link link-secondary">
                                    Clear my answer
                                </button>
                            <?php endif; ?>
                        </form>
                        <?php endif; // over ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- 📋 Main content -->
        <div class="col-12 col-lg-8 float-lg-start">
            <!-- 📝 Description -->
            <?php if ($event['description'] !== null && $event['description'] !== ''): ?>
                <div class="mb-4">
                    <p><?php echo nl2br(htmlspecialchars($event['description'], ENT_QUOTES, 'UTF-8')); ?></p>
                </div>
            <?php elseif ($holiday !== null): ?>
                <?php
                // 📜 A public holiday's description carries the data licence's
                //    credit; say it here only when there is no description to
                //    show (a title-only view, or one not yet re-checked).
                $holidayCredit = \Portal\Core\HolidaySources::creditFor((string) $holiday['source']);
                echo \Portal\Core\HolidayEventFacts::creditHtml($holidayCredit === null ? [] : [$holidayCredit]);
                ?>
            <?php endif; ?>

            <!-- 👤 People -->
            <?php if (count($people) > 0): ?>
                <div class="card mb-4">
                    <div class="card-header"><h5 class="mb-0"><i class="fa-solid fa-users me-2"></i>People</h5></div>
                    <div class="card-body">
                        <div class="portal-data-list">
                            <?php foreach ($people as $person): ?>
                                <div class="portal-data-row">
                                    <div class="portal-data-cell col-12 col-md-6" data-label="Name">
                                        <strong>
                                            <?php echo htmlspecialchars(
                                                $person['fullName'] ?? $person['externalName'] ?? 'Unknown',
                                                ENT_QUOTES, 'UTF-8'
                                            ); ?>
                                        </strong>
                                        <?php
                                        // 🔢 Was `$person['isPrimary'] === '1'`, always false because
                                        //    the prepared statement returns the number 1, not the text
                                        //    '1', so the Primary marker never showed. Accepts exactly
                                        //    1 or '1'.
                                        if ($person['isPrimary'] === 1 || $person['isPrimary'] === '1'): ?>
                                            <span class="badge bg-warning text-dark ms-1">Primary</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="portal-data-cell col-12 col-md-6 text-md-end" data-label="Role">
                                        <span class="badge bg-secondary"><?php echo htmlspecialchars(ucfirst($person['role']), ENT_QUOTES, 'UTF-8'); ?></span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 📎 Materials -->
            <?php if (count($materials) > 0): ?>
                <div class="card mb-4">
                    <div class="card-header"><h5 class="mb-0"><i class="fa-solid fa-file-arrow-down me-2"></i>Materials</h5></div>
                    <div class="card-body">
                        <?php foreach ($materials as $mat): ?>
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <i class="fa-solid fa-file text-muted"></i>
                                <a href="/assets/uploads/calendar/materials/<?php echo htmlspecialchars($mat['filePath'], ENT_QUOTES, 'UTF-8'); ?>"
                                   target="_blank" class="text-decoration-none">
                                    <?php echo htmlspecialchars($mat['fileName'], ENT_QUOTES, 'UTF-8'); ?>
                                </a>
                                <?php if ($mat['fileSize'] !== null): ?>
                                    <small class="text-muted">(<?php echo round((int) $mat['fileSize'] / 1024); ?> KB)</small>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 📚 Documents (per-event library link, #351) -->
            <?php if (count($eventDocs) > 0): ?>
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="mb-0"><i class="fa-solid fa-folder-open me-2"></i>Documents</h5>
                        <a href="<?php echo htmlspecialchars(Site::url('documents'), ENT_QUOTES, 'UTF-8'); ?>?event=<?php echo (int) $event['eventID']; ?>" class="small text-decoration-none">View in library &rarr;</a>
                    </div>
                    <div class="card-body">
                        <?php foreach ($eventDocs as $doc): ?>
                            <div class="d-flex align-items-start gap-2 mb-3">
                                <i class="fa-solid fa-file-lines text-primary mt-1"></i>
                                <div class="flex-grow-1">
                                    <a href="<?php echo htmlspecialchars(Site::url('documents/download'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $doc['documentID']; ?>"
                                       class="text-decoration-none fw-semibold">
                                        <?php echo htmlspecialchars((string) $doc['title'], ENT_QUOTES, 'UTF-8'); ?>
                                    </a>
                                    <?php if (!empty($doc['categoryName'])): ?>
                                        <span class="badge bg-light text-dark border ms-1"><?php echo htmlspecialchars((string) $doc['categoryName'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($doc['description'])): ?>
                                        <div class="small text-muted mt-1"><?php echo htmlspecialchars(mb_substr((string) $doc['description'], 0, 200), ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php endif; ?>
                                    <div class="small text-muted">
                                        <?php if ($doc['fileSize'] !== null && (int) $doc['fileSize'] > 0): ?>
                                            <i class="fa-solid fa-database me-1"></i><?php echo round((int) $doc['fileSize'] / 1024); ?> KB
                                            &middot;
                                        <?php endif; ?>
                                        <i class="fa-solid fa-download me-1"></i><?php echo (int) $doc['downloadCount']; ?> downloads
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 📦 Assigned assets (#409) — gated on Auth::check() above;
                 see that comment for why this section (unlike Documents/
                 Materials) is never shown to an anonymous public visitor. -->
            <?php if (Auth::check() === true && count($assignedAssets) > 0): ?>
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="mb-0"><i class="fa-solid fa-box me-2"></i>Assigned assets</h5>
                        <a href="<?php echo htmlspecialchars(Site::url('assets'), ENT_QUOTES, 'UTF-8'); ?>?eventID=<?php echo (int) $event['eventID']; ?>" class="small text-decoration-none">Assign an asset &rarr;</a>
                    </div>
                    <div class="card-body">
                        <div class="portal-data-list">
                            <?php foreach ($assignedAssets as $aa): ?>
                                <div class="portal-data-row align-items-center">
                                    <div class="portal-data-cell col-12 col-md-6" data-label="Asset">
                                        <a href="<?php echo htmlspecialchars(Site::url('assets/item'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $aa['assetID']; ?>" class="text-decoration-none">
                                            <?php echo htmlspecialchars((string) $aa['assetName'], ENT_QUOTES, 'UTF-8'); ?>
                                        </a>
                                        <?php if (!empty($aa['assetTagCode'])): ?>
                                            <br><small class="text-muted"><?php echo htmlspecialchars((string) $aa['assetTagCode'], ENT_QUOTES, 'UTF-8'); ?></small>
                                        <?php endif; ?>
                                    </div>
                                    <div class="portal-data-cell col-12 col-md-4 small text-muted" data-label="Status">
                                        <?php echo htmlspecialchars(ucwords(str_replace('-', ' ', (string) $aa['assetStatus'])), ENT_QUOTES, 'UTF-8'); ?>
                                    </div>
                                    <?php if ($canManageAssets === true): ?>
                                        <div class="portal-data-cell col-12 col-md-2 text-md-end" data-label="">
                                            <form method="post" action="<?php echo htmlspecialchars(Site::url('assets/event-assign'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline"
                                                  data-confirm="Remove this asset's assignment to this event?" data-confirm-destructive="true">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="unassign">
                                                <input type="hidden" name="assetID" value="<?php echo (int) $aa['assetID']; ?>">
                                                <input type="hidden" name="assignmentID" value="<?php echo (int) $aa['assignmentID']; ?>">
                                                <?php
                                                // 🔙 Where event-assign sends the browser back to. Built with
                                                //    Site::url() like every other link on this page.
                                                //    ⚠️ In path mode this does NOT yet bring you back here:
                                                //    assets/event-assign.php only accepts a return address that
                                                //    starts with /assets or /calendar, so it refuses
                                                //    /cambridge/calendar/... and sends you to its default,
                                                //    /assets/item?id=N, which then says "not found". That check
                                                //    needs to accept the organisation's part; it is in that
                                                //    file, not here. Tested on 14 September 2026.
                                                //    Rejected: leaving this address bare. That also went wrong
                                                //    in path mode, and quietly: it showed the FIRST
                                                //    organisation's event with the same slug. A "not found" is
                                                //    at least noticed. In every other mode the value is the
                                                //    same /calendar/event?slug=... as before.
                                                ?>
                                                <input type="hidden" name="returnTo" value="<?php echo htmlspecialchars(Site::url('calendar/event'), ENT_QUOTES, 'UTF-8'); ?>?slug=<?php echo htmlspecialchars((string) $event['eventSlug'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Unassign">
                                                    <i class="fa-solid fa-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- 📌 Sidebar, the rest -->
        <div class="col-12 col-lg-4 float-lg-end">
            <!-- 📍 Location card -->
            <?php
            // 🏠 D-308: the exact pin (map links and the what3words square, about
            //    3 metres) of a place NOT marked public goes to signed-in people
            //    only. A visitor, and so a search engine, gets the written
            //    address and nothing exact.
            $showExactPin = (int) ($event['locationNotAHome'] ?? 0) === 1 || Auth::check() === true;
            $hasLocationInfo = ($event['locationName'] ?? '') !== ''
                || ($event['locationAddress'] ?? '') !== ''
                || ($showExactPin === true && ($event['locationGeoLat'] !== null && $event['locationGeoLng'] !== null))
                || ($showExactPin === true && ($event['locationW3W'] ?? '') !== '');
            ?>
            <?php if ($hasLocationInfo === true): ?>
                <div class="card mb-4">
                    <div class="card-header"><h5 class="mb-0"><i class="fa-solid fa-location-dot me-2"></i>Where</h5></div>
                    <div class="card-body">
                        <?php if ($event['locationName'] !== null && $event['locationName'] !== ''): ?>
                            <p class="mb-1"><strong><?php echo htmlspecialchars($event['locationName'], ENT_QUOTES, 'UTF-8'); ?></strong></p>
                        <?php endif; ?>
                        <?php if ($showExactPin === false): ?>
                            <?php // The partial prints the address once, with "Get directions" worked from the written words.
                            portal_location_display(['address' => $event['locationAddress']]); ?>
                        <?php elseif ($event['locationAddress'] !== null && $event['locationAddress'] !== ''): ?>
                            <p class="mb-1 small"><?php echo nl2br(htmlspecialchars($event['locationAddress'], ENT_QUOTES, 'UTF-8')); ?></p>
                        <?php endif; ?>
                        <?php if ($event['locationWebURL'] !== null && $event['locationWebURL'] !== ''): ?>
                            <p class="mb-1 small">
                                <i class="fa-solid fa-globe me-1"></i>
                                <a href="<?php echo htmlspecialchars($event['locationWebURL'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener">Website</a>
                            </p>
                        <?php endif; ?>
                        <?php if ($event['locationPhone'] !== null && $event['locationPhone'] !== ''): ?>
                            <p class="mb-1 small">
                                <i class="fa-solid fa-phone me-1"></i>
                                <?php echo htmlspecialchars($event['locationPhone'], ENT_QUOTES, 'UTF-8'); ?>
                            </p>
                        <?php endif; ?>
                        <?php if ($showExactPin === true) {
                            portal_location_display([
                                'lat'     => $event['locationGeoLat'] !== null ? (float) $event['locationGeoLat'] : null,
                                'lng'     => $event['locationGeoLng'] !== null ? (float) $event['locationGeoLng'] : null,
                                'w3w'     => $event['locationW3W'] ?? null,
                                'showMap' => $showPlaceMap,
                                'mapId'   => 'eventMap',
                            ]);
                        } ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 🏢 Organisation -->
            <?php if ($event['hostOrgName'] !== null && $event['hostOrgName'] !== ''): ?>
                <div class="card mb-4">
                    <div class="card-header"><h5 class="mb-0"><i class="fa-solid fa-building me-2"></i>Hosted By</h5></div>
                    <div class="card-body">
                        <p class="mb-0"><strong><?php echo htmlspecialchars($event['hostOrgName'], ENT_QUOTES, 'UTF-8'); ?></strong></p>
                        <?php
                        $partners = json_decode($event['partnerOrgs'] ?? '[]', true);
                        if (is_array($partners) === true && count($partners) > 0):
                        ?>
                            <p class="mt-2 mb-0 small text-muted">Partners:
                                <?php echo htmlspecialchars(implode(', ', $partners), ENT_QUOTES, 'UTF-8'); ?>
                            </p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 🔗 Links -->
            <?php if (count($links) > 0): ?>
                <div class="card mb-4">
                    <div class="card-header"><h5 class="mb-0"><i class="fa-solid fa-link me-2"></i>Links</h5></div>
                    <div class="list-group list-group-flush">
                        <?php foreach ($links as $link): ?>
                            <a href="<?php echo htmlspecialchars($link['linkURL'], ENT_QUOTES, 'UTF-8'); ?>"
                               class="list-group-item list-group-item-action" target="_blank" rel="noopener">
                                <i class="fa-solid fa-arrow-up-right-from-square me-1 text-muted"></i>
                                <?php echo htmlspecialchars($link['linkLabel'] ?? $link['linkURL'], ENT_QUOTES, 'UTF-8'); ?>
                                <span class="badge bg-light text-dark float-end"><?php echo htmlspecialchars($link['linkType'], ENT_QUOTES, 'UTF-8'); ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- 🔄 Series info -->
            <?php if ($event['seriesName'] !== null): ?>
                <div class="card mb-4">
                    <div class="card-header"><h5 class="mb-0"><i class="fa-solid fa-layer-group me-2"></i>Series</h5></div>
                    <div class="card-body">
                        <p class="mb-0">Part of: <strong><?php echo htmlspecialchars($event['seriesName'], ENT_QUOTES, 'UTF-8'); ?></strong></p>
                    </div>
                </div>
            <?php endif; ?>

        </div>
    </div>
</article>

<?php
portal_location_map_assets(App::cspNonce());

// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
