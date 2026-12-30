<?php
// Path: public_html/api/events/detail.php
/**
 * -----------------------------------------------------------------------------
 * Events API — Event Detail
 * -----------------------------------------------------------------------------
 * Returns full detail for a single event by ID or slug.
 *
 * @package   Portal\API
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.8.2
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/95
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\ApiAuth;
use Portal\Core\ApiKey;
use Portal\Core\ApiResponse;
use Portal\Core\App;
use Portal\Core\EventVisibility;
use Portal\Core\GeoLocation;
use Portal\Core\Site;

ApiAuth::requireRead('events:read');

$db     = App::db();
$siteId = Site::id();
$eventId = (int) ($_GET['id'] ?? 0);
$slug    = trim($_GET['slug'] ?? '');

if ($eventId <= 0 && $slug === '') {
    ApiResponse::error('Provide id or slug parameter', 400);
}

// 🛡️ Who may read this event (#503). The same rule as the event's own page
//    (calendar/event.php).
//
// 1. Only an event whose status is published, cancelled or postponed is shown
//    to people in general. Cancelled and postponed stay visible on purpose:
//    somebody who already knows about the event needs to learn it is off.
//
// 2. A DRAFT is shown only to somebody who can manage events. Everybody else
//    gets EXACTLY the same "Event not found" as an id or slug that matches no
//    event, so the reply does not reveal that the draft exists.
//
// "Can manage events" depends on how the request signed in, because this API
// has two ways in and each is checked differently:
//   - Signed in to the portal (a session): App::isAdmin(). That is exactly the
//     check every page under calendar/manage/ makes, and the same check this
//     API's own create, update and delete endpoints make for a session
//     (ApiAuth::requireWrite calls ApiResponse::requireAdmin).
//   - An API key: the key must hold the events:write scope. That scope already
//     lets a key create an event (a draft, unless it says otherwise), change
//     its status and delete it, so reading a draft gives it nothing new. A key
//     with only events:read is treated like a member who cannot manage events.
//     For a key request the session is deliberately ignored: otherwise a
//     browser signed in as an administrator could lend its rights to a
//     read-only key sent from that same browser.
//
// Deleted events are left out for everybody by the lookup below
// (isDeleted = 0).
//
// 3. WHO may read the event at all — #514 part P2 (21 September 2026). Until
//    then an event not marked public was open to ANY signed-in session (a
//    member of another organisation included) and to any key, because the only
//    test was ApiAuth::requireRead at the top. Now the one shared rule,
//    EventVisibility::where(), is part of the lookup below:
//      - a session sees what the calendar would show that person ("session"
//        mode): public events, members-only events of an organisation they are
//        an active member of (or administer), imported events by their own
//        level;
//      - a key ("key" mode) sees the organisation's OWN events exactly as
//        before (#127 and #511 track that separately), and an event imported
//        from an outside calendar exactly when a signed-out visitor could see
//        it, in the same detail — unless its calendar, or a choice or rule
//        covering it, is set "Don't show via API" (owner, 24 September 2026;
//        this replaced "public AND ticked for the website, full details only
//        on a Public calendar", owner answer 3 of 17 September).
//    A refused event comes back as no row — the same "Event not found" as a
//    missing one, for the same statements.
//
// 4. HOW MUCH of it (#514 part P2). canSeeFull (1 = full details, 0 = title,
//    date and time only) is selected beside the row; at 0 the detail columns
//    are emptied (EventVisibility::redact()) before the reply is built, and
//    the reply says so with `detailsLimited`. `imported` says whether the
//    event came from an outside calendar. No `external*` or `import*` column
//    is ever returned: `e.*` is replaced by an explicit list for exactly that
//    reason (a new #514 column would otherwise leak through `e.*` the moment
//    it was added).
//
// What was wrong before #503: there was no condition on status at all. Any
// signed-in member, or any key with events:read, could read a draft's full
// row, description included, by trying id=1, id=2 and so on. Event numbers
// count upward, so that needs no guessing.
//
// ⏱️ The same database work for every "not found" (Codex review, third round,
//    14 September 2026, brief-503b-r3.txt / codex-503b-r3.txt).
//    The caller's right to manage events is decided HERE, before the lookup,
//    for every request that gets this far, whatever the id or slug turns out
//    to be. The draft rule is then part of the lookup itself: the WHERE clause
//    keeps a draft only when the bound value $canManageFlag is 1. So a draft
//    this caller may not read comes back from the database as an empty result,
//    exactly like an id that matches nothing or a deleted event, and all of
//    them run the same PHP lines to the same 404.
//
//    What was wrong in the first fix: the rights were read AFTER the lookup,
//    and only when it had found an event. App::isAdmin() runs the account query
//    (App::user(), web/_core/App.php) the first time it is asked in a request,
//    and nothing earlier on this path asks. So for a signed-in member a draft
//    cost one more database round trip than a number that matched nothing —
//    measured (round 4, 16 September 2026): 14 logged database commands for a
//    missing number against 17 for a refused draft (now 17 for both). The
//    replies were identical, but the extra work took measurably longer, which
//    is enough for a patient person to find out which numbers are drafts.
//
//    ⚠️ What this CANNOT promise: the time is identical only as far as the
//       database connection and PHP are concerned. Inside MySQL, a number that
//       matches a draft row still costs reading that row before it is rejected,
//       which a number matching nothing does not. That is microseconds, well
//       below the noise of a web request, but it is not zero. Separately, a
//       signed-in session now always pays for the account query, even for a
//       number that matches nothing; that depends only on who is asking, which
//       the asker already knows. An API key's rights come from the key row that
//       ApiRouter has already read, so they cost no query at all.
//
//    Tried and rejected:
//      - Reading the rights up front but keeping the status test in PHP after
//        the lookup. The database work would match, but a refused draft would
//        still run PHP lines that a missing number skips. With the rule in the
//        query both are simply an empty result, the same approach as the
//        invitation page (calendar/rsvp-by-link.php).
//      - Copying rsvp-by-link's tblUsers/tblUserSites joins into this query.
//        Unnecessary here: this lookup is already limited to Site::id(), so
//        App::isAdmin() is exactly "can manage events in this organisation" —
//        no cross-organisation invitation case to account for.
//      - Two different statement texts depending on the caller (no status
//        clause at all for an administrator). Not a leak — the text depends on
//        the caller, not the event — but one text with a bound flag is simpler.
//      - Adding a fixed or random delay before "not found". It slows every
//        caller, and random noise can be averaged away with enough requests,
//        so it hides nothing reliably.
//      - Selecting the rights columns in the lookup and deciding in PHP
//        afterwards. Same objection as the first rejected option above.
//
// ⚠️ The same few lines are repeated in calendar/api/hub-resources.php and
//    hub-videos.php. If who may manage events ever changes, change all three.
$apiKeyRow       = ApiAuth::bearerKeyRow();
$canManageEvents = $apiKeyRow !== null
    ? ApiKey::hasScope($apiKeyRow, 'events:write')
    : App::isAdmin();
$canManageFlag   = $canManageEvents === true ? 1 : 0;

// 👁️ #514 part P2 — the rule's mode follows the same test as $canManageEvents
//    above: a request carrying a key is "key" mode, and its session (if any)
//    is ignored. Key mode binds no values in either fragment; the statement
//    below always binds the id or slug, so bind_param() is never empty.
$ruleMode   = $apiKeyRow !== null ? EventVisibility::MODE_KEY : EventVisibility::MODE_SESSION;
$viewerId   = $ruleMode === EventVisibility::MODE_SESSION ? EventVisibility::sessionViewerId() : 0;
$today      = date('Y-m-d');
$visibility = EventVisibility::where('e', $ruleMode, $viewerId, $today);
$fullDetail = EventVisibility::fullDetailSelect('e', $ruleMode, $viewerId, $today, 'canSeeFull');
// `isPublic` says what it MEANS (EventVisibility::isPublicSelect(), #514 part
// P7): for an imported event, 1 when a signed-out visitor could see it — so
// always 1 for a key — instead of the stored column, which the importer
// writes as 0 on every imported row. The organisation's own events pass
// through unchanged. It binds nothing, in the same place as the old column.
$isPublic   = EventVisibility::isPublicSelect('e', $ruleMode);

// 📋 ONE lookup for both ways in (id or slug). Until #514 part P2 there were
//    two statements, one per key, each selecting `e.*`.
//
//    The column list is every tblEvents column (web/_sql/full_schema.sql,
//    CREATE TABLE tblEvents) EXCEPT externalFeedID, externalUid and the #514
//    import*/external* columns, which must never leave the portal through this
//    API, and EXCEPT `submitterName` and `submitterEmail` (#963, below). It is
//    written out instead of `e.*` so that a column added to tblEvents later is
//    NOT returned until somebody decides it should be.
//
// 🔒 #963 — THE NAME AND ADDRESS OF A VISITOR WHO SUGGESTED THE EVENT ARE NOT
//    SENT, TO ANYBODY. `submitterName` and `submitterEmail` are filled in only
//    when somebody who is NOT signed in suggests an event on the public form
//    (calendar/submit-save.php). D-134 says that address is used for one
//    thing: telling them their suggestion was approved. This statement used
//    to select both for every caller allowed to see the event, so once a
//    suggestion was approved and published, any signed-in member and any key
//    holding only `events:read` could read a member of the public's name and
//    e-mail address (measured over HTTP with
//    tools/event-suggester-privacy-selftest.php against bd82ce1b).
//
//    Why not "only for an administrator": nothing that reads this endpoint
//    uses them. The moderation page (admin/calendar/moderation.php), which is
//    where an administrator needs them, reads the row itself; no page or
//    script under web/ calls this endpoint for them; and a key holding
//    `events:write` is a connected service, not a person moderating, so
//    giving it the address would be using it for something else, which D-134
//    rules out. `submissionStatus` stays for everybody. `submittedByID` (a
//    member's own account number, when a signed-in member suggested it) is
//    still selected, but since #968 it reaches only an administrator signed
//    in to the portal, never an API key (D-136) — see "#968" below the lookup.
//    `(e.externalFeedID IS NOT NULL) AS imported` gives the yes/no the reply
//    needs without selecting the calendar number itself.
//
//    The three `%s` marks are filled by sprintf(): the isPublic and
//    canSeeFull expressions (SQL built by EventVisibility itself) and the key
//    column, taken from the fixed pair below — never from anything the caller sent. Why sprintf()
//    and not joining with `.`: tools/audit-checks/check_sql_columns.py does
//    not recognise a statement at all when PHP code sits between SELECT and
//    FROM, so joining would hide this whole column list from it (measured
//    while building #514 part P2). Written as one literal, the list is
//    checked against the schema on every pull request.
//
//    The statement text depends only on whether an id or a slug was asked for
//    and on the caller's mode — never on the event — so a refused event and a
//    missing one still send the same statement. The rule's fragment goes
//    after the literal conditions (the draft rule included); isPublic's and
//    canSeeFull's values (isPublic's are always none) are bound first, in
//    that order, because the SELECT list comes before the WHERE.
[$keyColumn, $keyType, $keyValue] = $eventId > 0
    ? ['e.eventID', 'i', $eventId]
    : ['e.eventSlug', 's', $slug];
$event = null;
// 🕰️ `e.timezone` is the event's zone, and the only column it is kept in
//    (#604). This statement used to hand out a second one as well,
//    `eventTimezone`, which for every event made in the portal held
//    "Europe/London" whatever zone the event was in. Migration 217 removed
//    the column, so that field is gone from the answer; the API description
//    never listed it.
$stmt = $db->prepare(sprintf(
    'SELECT e.eventID, e.siteID, e.seriesID, e.categoryID, e.typeID, e.eventName, e.eventSlug, e.description, '
    . 'e.startDateTime, e.endDateTime, e.timezone, e.isAllDay, '
    . 'e.locationName, e.locationAddress, e.locationWebURL, e.locationGeoLat, e.locationGeoLng, e.locationW3W, e.locationNotAHome, '
    . 'e.locationPhone, e.locationEmail, e.hostOrgName, e.partnerOrgs, e.heroImage, e.posterImage, e.profileImage, '
    . 'e.status, %s, e.isFeatured, e.isDeleted, e.deletedAt, e.capacity, '
    . 'e.createdByID, e.updatedByID, e.createdAt, e.updatedAt, '
    . 'e.submissionStatus, e.submittedByID, e.submittedAt, '
    . 'e.moderatedByID, e.moderatedAt, e.moderationNote, e.cancelReason, e.statusChangedByID, e.statusChangedAt, '
    . 'e.capacityCount, e.registrationEnabled, e.registrationOpensAt, e.registrationClosesAt, '
    . 'e.registrationRetentionDays, e.venueID, e.roomID, '
    . '(e.externalFeedID IS NOT NULL) AS imported, %s, '
    . 'c.categoryName, t.typeName, s.seriesName '
    . 'FROM tblEvents e '
    . 'LEFT JOIN tblEventCategories c ON c.categoryID = e.categoryID '
    . 'LEFT JOIN tblEventTypes t ON t.typeID = e.typeID '
    . 'LEFT JOIN tblEventSeries s ON s.seriesID = e.seriesID '
    . 'WHERE %s = ? AND e.siteID = ? AND e.isDeleted = 0 '
    . "AND (e.status IN ('published', 'cancelled', 'postponed') OR ? = 1)",
    $isPublic['sql'],
    $fullDetail['sql'],
    $keyColumn
) . $visibility['sql'] . ' LIMIT 1');
if ($stmt !== false) {
    $stmt->bind_param(
        $isPublic['types'] . $fullDetail['types'] . $keyType . 'ii' . $visibility['types'],
        ...array_merge($isPublic['params'], $fullDetail['params'], [$keyValue, $siteId, $canManageFlag], $visibility['params'])
    );
    $stmt->execute();
    $event = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

if ($event === null) {
    ApiResponse::error('Event not found', 404);
}

// 👁️ #514 part P2: cut what this caller may not see BEFORE the location object
//    below is built from it. Both values come back as the number 1 or 0.
$event = EventVisibility::redact($event, (int) $event['canSeeFull'] === 1);
// 🏠 #1113: the mark says something about the place, so a caller sent no place
//    (details limited) is told 0.
$event['locationNotAHome'] = (int) $event['canSeeFull'] === 1 ? (int) $event['locationNotAHome'] : 0;
$event['imported'] = (int) $event['imported'] === 1;
unset($event['canSeeFull']);

// 🔒 #968 — THE ORGANISATION'S OWN WORKING NOTES ABOUT AN EVENT GO ONLY TO
//    AN ADMINISTRATOR SIGNED IN TO THE PORTAL (D-136), at both addresses
//    (`/api/events/detail` and `/api/v1/events/{id}` run this same file).
//    Until #968 every caller allowed to see the
//    event was sent all of these, so any signed-in member and any key holding
//    only `events:read` could read them (measured over HTTP with
//    tools/event-suggester-privacy-selftest.php, section M, against f9197eb9):
//
//      moderationNote     an administrator's free text about the event or
//                         the person who suggested it. Nothing under web/
//                         writes it today (`git grep -n moderationNote
//                         f9197eb9 -- web/_apps web/_core web/public_html`
//                         finds only this file and a "do not copy" list in
//                         calendar/manage/series-repattern.php), but a
//                         restored backup or a future moderation page can
//                         fill it, and it is exactly the kind of text that
//                         must never reach the people it may be about.
//      createdByID,       the account numbers of whoever made the event, last
//      updatedByID,       edited it, approved or rejected it, last changed
//      moderatedByID,     its status, and — for a suggestion a signed-in
//      statusChangedByID, member sent — who suggested it. They say which
//      submittedByID      member did what inside the organisation; a member
//                         reading the calendar, or a service holding only a
//                         read key, has no use for that.
//      deletedAt          always empty here, because the lookup above keeps
//                         `e.isDeleted = 0` for EVERY caller, a manager
//                         included — a deleted event is not returned at all.
//                         It is in this list only because it is part of the
//                         "how this record was handled" trail and tells a
//                         member nothing; a signed-in administrator still
//                         gets it, unchanged.
//
//    WHO gets them: a request with NO API key whose session passes
//    App::isAdmin() — the same check calendar/manage/ and the moderation page
//    (admin/calendar/moderation.php, moderate.php) make, so a global
//    administrator and an administrator of this organisation both count. That
//    is `$canManageEvents` for a session, decided at the top of this file.
//    NEVER an API key, whatever its scope (the owner, 11 November 2026 —
//    D-136: "people only"). A key holding `events:write` is still "may manage
//    events" for the DRAFT rule above (it can already create, edit and delete
//    events), and it was given these fields in #968's first version for that
//    reason; D-136 decided otherwise, because a key is a connected outside
//    system, not a person moderating, and a note written by a moderator may be
//    about the person who suggested the event. (The visitor's NAME and ADDRESS
//    are a different matter and go to nobody here at all — #963 above.)
//    The session is ignored whenever a key is sent, exactly as for the draft
//    rule, so a browser signed in as an administrator cannot lend a key these
//    fields by sending both.
//
//    Left for everybody, on purpose: the times (`createdAt`, `updatedAt`,
//    `submittedAt`, `moderatedAt`, `statusChangedAt`), `submissionStatus`,
//    `cancelReason` (shown to every viewer on the event's own page, which is
//    how a member learns why it is off) and `isDeleted` (always 0 here).
//
//    Removed AFTER the lookup rather than left out of the statement, so the
//    statement text still depends only on the caller's mode and on id-or-slug,
//    never on the event (the #503 rule at the top of this file). A field is
//    removed outright rather than set to null, so a member's answer does not
//    even say the field exists. A plain variable, not a `const`: a page file
//    is `require`d by the router, and a `const` declared in it would raise
//    "already defined" if the file were ever loaded twice in one request.
$forSignedInAdministratorsOnly = [
    'moderationNote',
    'createdByID',
    'updatedByID',
    'submittedByID',
    'moderatedByID',
    'statusChangedByID',
    'deletedAt',
];
$seesWorkingNotes = $apiKeyRow === null && $canManageEvents === true;
if ($seesWorkingNotes === false) {
    foreach ($forSignedInAdministratorsOnly as $workingNote) {
        unset($event[$workingNote]);
    }
}

// 📍 #456 Chunk A — canonical `location` object (cross-repo contract §2),
// additive alongside the existing legacy location* columns already
// present in $event (selected by name above since #514 part P2; they used to
// come through `e.*`) — backward-compatible, nothing removed.
$event['location'] = GeoLocation::toLocationObject(
    [
        'name' => $event['locationName'], 'addressLine1' => $event['locationAddress'],
        'latitude' => $event['locationGeoLat'], 'longitude' => $event['locationGeoLng'],
        'what3words' => $event['locationW3W'],
    ],
    ['line1' => 'addressLine1']
);

// 📜 A public holiday from a source whose licence asks for a credit (the same
//    `credits` key as the list). Left out otherwise.
$credits = \Portal\Core\HolidayEventFacts::creditsForEvent($db, (int) $event['eventID'], $siteId);

ApiResponse::success(($credits === [] ? [] : ['credits' => $credits]) + ['event' => $event]);
