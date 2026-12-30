<?php
// Path: _apps/calendar/export.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — iCal Export 📤
 * -----------------------------------------------------------------------------
 * Generates .ics (iCalendar) file for a single event, a whole series, or all
 * upcoming public events. Supports:
 *   - Single event: /calendar/export?id=123
 *   - All upcoming: /calendar/export?all=1
 *   - Series:       /calendar/export?series=5
 *
 * #338 residual (Bundle 3) — this endpoint used to hand-build "floating
 * time" iCal (no TZID/VTIMEZONE) and expand recurring series into one
 * VEVENT per generated tblEvents row. It now goes through the shared
 * Portal\Core\Ical builder (same one feed.php / account-feed.php already
 * use — see #271), which:
 *   - emits DTSTART/DTEND with TZID + a VTIMEZONE block instead of a bare
 *     "Z" (UTC) floating timestamp, and
 *   - collapses a recurring series into ONE VEVENT + RRULE (mapped from
 *     tblRecurrenceRules) instead of N separate VEVENTs, when a resolvable
 *     recurrence rule exists for that series.
 * Series with no tblRecurrenceRules row (the common case today — nothing
 * in the app currently writes to that table) or a 'custom' frequency (which
 * has no clean RRULE mapping) fall back to the previous per-row VEVENT
 * behaviour automatically. A single `id=` export is never collapsed to an
 * RRULE even if that event belongs to a recurring series — the caller asked
 * for one occurrence, not a subscription to the whole series.
 *
 * #503 — a single `id=` download follows the event page's own draft rule: a
 * draft only for people who can manage events (anybody else gets the same
 * "not available" page as a missing event).
 *
 * #544 — the `series=` download stopped handing a signed-out visitor the
 * internal events of a series (an interim test, 21 September 2026).
 *
 * #514 part P2 — all three downloads now use the one shared visibility rule,
 * Portal\Core\EventVisibility, inside their queries: a public event for
 * anybody, a members-only event for an active member of THAT event's own
 * organisation (or its administrator), an event copied in from an outside
 * calendar by its own level. This replaced the separate sign-in tests (and
 * #544's interim test), which let ANY signed-in account download another
 * organisation's internal events (#534 items 1 and 2). An event the viewer may
 * see only as "title, date and time" goes into the file with no description,
 * location, web link, map position or last-changed time.
 *
 * #1113, D-306 — the exact map position (the GEO line) goes into a file only
 * for an event whose place is marked "not anybody's home"
 * (`tblEvents.locationNotAHome`). A calendar program keeps what it downloads,
 * and an unmarked place may be somebody's front door. The written address is
 * included as before.
 *
 * @see       https://datatracker.ietf.org/doc/html/rfc5545
 * @package   Portal\Calendar
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.4.1
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/338
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\EventRecurrence;
use Portal\Core\Events;
use Portal\Core\EventVisibility;
use Portal\Core\Ical;
use Portal\Core\PortalAddress;
use Portal\Core\Router;
use Portal\Core\Site;

// 🔌 Database handle — App::db(), not a bare $mysqli global. This controller
//    is require()'d from inside Router::dispatch()'s method body, and PHP
//    variable scope for require/include follows the ENCLOSING FUNCTION's
//    local scope, not the caller's — a bare $mysqli reference here would be
//    undefined (dispatch()'s own local variable is named $db, and nothing
//    in the call chain declares `global $mysqli;`). App::db() is scope-safe
//    from anywhere. See _core/App.php and _core/Router.php::dispatch().
$db = App::db();

// 🔍 Determine what to export (selection logic unchanged from the
//     hand-built version — only the VEVENT construction below changed).
$eventId   = (int) ($_GET['id'] ?? 0);
$seriesId  = (int) ($_GET['series'] ?? 0);
$exportAll = ($_GET['all'] ?? '') === '1';

// 🌐 Multi-site scope
$siteId = Site::id();

// 🛡️ Asked BEFORE the lookup, and on every request, whatever it turns out
//    to find — the same discipline calendar/event.php already follows.
//    What was wrong before: App::isAdmin() below only ran for a row that
//    turned out to be a draft, so a signed-in visitor asking for a draft
//    number cost one more database query than one asking for a missing
//    number — a small but real timing difference between "exists but
//    refused" and "does not exist" (#503/#532 discipline applied here too).
//    Only the single-event draft rule reads it.
//
//    (#514 part P2 removed the second question read here, "is anybody
//    signed in": the shared visibility rule in each query now decides who
//    may see what, so nothing reads it any more. The viewer's number and
//    today's date are read instead; they cost no database work.)
$canManage = App::isAdmin();
$viewerId  = EventVisibility::sessionViewerId();
$today     = date('Y-m-d');

// 👁️ Which visibility rule THIS request is answering under. Each branch
//    below sets it beside its own query, and `$seriesRunForViewer()` reuses it
//    so a series' whole run is read under exactly the rule that selected the
//    rows being sent. Defaults to the narrowest of the three.
$exportMode   = EventVisibility::MODE_ANONYMOUS;
$exportViewer = 0;

$events = [];

if ($eventId > 0) {
    // 📅 Single event
    //
    // 👁️ #514 part P2: the shared rule (session mode) is part of the lookup,
    //    appended after the page's own literal conditions, so an event this
    //    viewer may not see comes back as no row — exactly like a missing one,
    //    for the same one statement. canSeeFull is selected beside the row;
    //    its values are bound first (the SELECT list comes before the WHERE).
    //
    //    Why sprintf() with `%s` for the canSeeFull expression, and not plain
    //    joining: tools/audit-checks/check_sql_columns.py does not recognise
    //    a statement at all when PHP code sits between SELECT and FROM, so
    //    joining the expression in with `.` hid this whole statement — the
    //    page's own column names included — from it (measured on 21 September
    //    2026 while building #514 part P2: this file went from 5 statements
    //    it could read to 1). Written as one literal with `%s`, the statement
    //    is read and its own columns are checked again. The text put in by
    //    sprintf() is SQL built by EventVisibility itself, never anything a
    //    visitor sent; every value is still bound.
    //
    // 🔒 #968 — ALL THREE LOOKUPS IN THIS FILE NAME THEIR COLUMNS instead of
    //    `e.*`. This is a public download (the whole-calendar subscription is
    //    fetched by calendar apps with nobody signed in), and `e.*` brought
    //    the whole row into memory, including the name and e-mail address of
    //    a member of the public who suggested the event (#963, D-134) and the
    //    moderation note. Nothing wrote them into the file, but nothing but
    //    habit stopped a later change doing so. The list is exactly what the
    //    entry builder at the foot of this file reads from a row — the
    //    columns `Ical::emit()` is given (SUMMARY, DESCRIPTION, LOCATION,
    //    GEO (and `locationNotAHome`, which decides whether there is one), STATUS, the dates, zone and all-day shape, UID, URL,
    //    LAST-MODIFIED) plus `seriesID`, which decides whether a series is
    //    collapsed — and it is the same in all three statements. In
    //    tools/event-suggester-privacy-selftest.php, section R is the main
    //    guard: it fills every column of tblEvents, downloads all three kinds
    //    of file with these lists and with `e.*` put back, and requires them
    //    identical, and its plants take each listed column off in turn. It
    //    sees a missing column only when one of its events holds a value that
    //    makes the read reach the file (#981).
    //    Section C is a cheap tripwire on the source (PHP's tokeniser: every
    //    `$row[…]`, `$r[…]`, `$ev[…]`, `$events[0][…]` read must be listed,
    //    every listed column read, the three lists the same). The event page's
    //    first list was one column short (`locationW3W`), which is why both
    //    exist.
    //    ⚠️ Adding a field to the file? Add its column to all three lists;
    //       both sections go red until you do.
    $visibility = EventVisibility::where('e', EventVisibility::MODE_SESSION, $viewerId, $today);
    $fullDetail = EventVisibility::fullDetailSelect('e', EventVisibility::MODE_SESSION, $viewerId, $today, 'canSeeFull');
    $row  = null;
    $stmt = $db->prepare(sprintf(
        'SELECT `e`.`eventID`, `e`.`seriesID`, `e`.`eventName`, `e`.`eventSlug`, `e`.`description`, '
        . '`e`.`startDateTime`, `e`.`endDateTime`, `e`.`timezone`, `e`.`isAllDay`, `e`.`locationName`, '
        . '`e`.`locationAddress`, `e`.`locationGeoLat`, `e`.`locationGeoLng`, `e`.`locationNotAHome`, `e`.`status`, `e`.`updatedAt`, %s '
        . 'FROM `tblEvents` `e` WHERE `e`.`eventID` = ? AND `e`.`isDeleted` = 0 AND `e`.`siteID` = ?',
        $fullDetail['sql']
    ) . $visibility['sql'] . ' LIMIT 1');
    if ($stmt !== false) {
        $stmt->bind_param(
            $fullDetail['types'] . 'ii' . $visibility['types'],
            ...array_merge($fullDetail['params'], [$eventId, $siteId], $visibility['params'])
        );
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }

    // 🛡️ Who may download ONE event (#503). The same rule as the event's own
    //    page (calendar/event.php), whose "Add to Calendar" button links here.
    //
    //    What was wrong before: this lookup had no condition on status or on
    //    isPublic and asked nobody to sign in. Anybody could download any
    //    draft or internal event, with its description and location, by trying
    //    id=1, id=2 and so on. Event numbers count upward, so that needs no
    //    guessing at all.
    //
    //    1. A draft goes only to people who can manage events: App::isAdmin(),
    //       exactly the check every page under calendar/manage/ makes. For
    //       anybody else the row is dropped, so the request falls through to
    //       the same "not available" page as a number that matches no event,
    //       and the answer does not reveal that the draft exists.
    //    2. Who may see the event at all is decided by the shared rule inside
    //       the lookup above (#514 part P2). Until then this was "an event not
    //       marked public needs sign-in", which let ANY signed-in account —
    //       a member of another organisation included — download it (#534).
    //
    //    The series and "all upcoming" downloads below already leave drafts out
    //    with their own status test, so they are not changed here.
    if ($row !== null
        && in_array((string) ($row['status'] ?? ''), ['published', 'cancelled', 'postponed'], true) === false
        && $canManage === false
    ) {
        $row = null;
    }

    // 🛡️ ONE page for a refused download and a missing one — the owner's
    //    answer of 20 September 2026, matching calendar/event.php:
    //    Router::renderEventUnavailable(), a 404 with a sign-in link for a
    //    signed-out visitor, never a sign-in redirect (a DEAD link must not
    //    ask anybody to sign in for something that no longer exists). An
    //    event the rule refuses, a draft this visitor cannot manage and a
    //    number that matches nothing all reach this line with $row null.
    //    (#514 part P2 removed the sign-in test that used to sit here; the
    //    rule in the lookup above has already decided.)
    if ($row === null) {
        Router::renderEventUnavailable();
        return;
    }

    $events[] = $row;
} elseif ($seriesId > 0) {
    // 🔄 All events in a series — with the ONE shared visibility rule
    //    (#514 part P2) applied to every row, inside the query.
    //
    //    What was wrong before #544 (21 September 2026): this lookup asked
    //    only for published rows of this organisation. It never asked whether
    //    an event was public, or who was asking. The address needs no sign-in
    //    (its route is seeded with isProtected = 0, so that a public series
    //    can be downloaded and subscribed to), so anybody could download every
    //    published event of an INTERNAL series, descriptions and locations
    //    included, by trying series=1, series=2 and so on.
    //
    //    #544 was the INTERIM fix: two whole statements, chosen by "is anybody
    //    signed in", the signed-out one adding `isPublic = 1`. It deliberately
    //    did not ask whether a signed-in visitor belonged to the event's own
    //    organisation, so any signed-in account still got any organisation's
    //    internal series (#534).
    //
    //    NOW (#514 part P2): ONE statement for everybody, with
    //    EventVisibility::where() in session mode appended after the page's
    //    own conditions. A signed-out visitor (viewer 0) still gets only the
    //    series' public events — exactly what #544 gave — and a signed-in
    //    visitor gets its members-only events only as an active member of the
    //    event's own organisation, or its administrator. Imported events follow
    //    their own level. A series with some events a visitor may see and some
    //    they may not gives them only the first kind.
    //
    //    The test is part of the SQL rather than applied to the fetched rows,
    //    so an internal series and a series number that matches nothing cost
    //    the database the same work — one statement, the same text whoever
    //    asks — and return the same nothing (#503): no refused row leaves the
    //    database.
    //
    //    ⚠️ Keep the page's own conditions whole, literal and FIRST, with the
    //    fragment added after them. tools/audit-checks/check_sql_columns.py
    //    checks the column names a WHERE clause tests only in literal SQL
    //    text, and stops reading at the first quoted value ('published' here);
    //    a piece added in a variable is invisible to it (proved on 21 September
    //    2026: a misspelt column in such a piece passed). The fragment's own
    //    column names are checked instead by tools/event-visibility-selftest.php,
    //    which prepares every mode against the real tables.
    //
    //    Drafts stay out for EVERYBODY, including people who can manage
    //    events, through the unchanged status test, so $canManage plays no
    //    part here; it matters only to the single-event download's draft rule.
    //    That is today's behaviour, kept on purpose.
    [$exportMode, $exportViewer] = [EventVisibility::MODE_SESSION, $viewerId];
    $visibility = EventVisibility::where('e', EventVisibility::MODE_SESSION, $viewerId, $today);
    $fullDetail = EventVisibility::fullDetailSelect('e', EventVisibility::MODE_SESSION, $viewerId, $today, 'canSeeFull');
    //    (The canSeeFull expression goes in through sprintf()'s `%s` for the
    //    same reason as in the single-event branch above.)
    $stmt = $db->prepare(sprintf(
        'SELECT `e`.`eventID`, `e`.`seriesID`, `e`.`eventName`, `e`.`eventSlug`, `e`.`description`, '
        . '`e`.`startDateTime`, `e`.`endDateTime`, `e`.`timezone`, `e`.`isAllDay`, `e`.`locationName`, '
        . '`e`.`locationAddress`, `e`.`locationGeoLat`, `e`.`locationGeoLng`, `e`.`locationNotAHome`, `e`.`status`, `e`.`updatedAt`, %s '
        . 'FROM `tblEvents` `e` WHERE `e`.`seriesID` = ? AND `e`.`isDeleted` = 0 AND `e`.`siteID` = ? AND `e`.`status` = \'published\'',
        $fullDetail['sql']
    ) . $visibility['sql'] . ' ORDER BY e.startDateTime');
    if ($stmt !== false) {
        $stmt->bind_param(
            $fullDetail['types'] . 'ii' . $visibility['types'],
            ...array_merge($fullDetail['params'], [$seriesId, $siteId], $visibility['params'])
        );
        $stmt->execute();
        $result = $stmt->get_result();
        while ($r = $result->fetch_assoc()) {
            $events[] = $r;
        }
        $stmt->close();
    }

    // 🛡️ ONE answer for "nothing here for you" — Router::renderEventUnavailable(),
    //    the page the single-event branch already uses (#532, #544). A series
    //    number that matches nothing, another organisation's series, a series
    //    with no events, a series with only drafts, and an internal series
    //    asked for by a signed-out visitor all reach this line the same way:
    //    one query, no rows (#514 part P2: and so does an internal series
    //    asked for by a signed-in member of ANOTHER organisation). The page is
    //    a 404 underneath, with a sign-in link for a visitor who is not signed
    //    in.
    //
    //    What was wrong before: an empty result fell through to the generic
    //    "page not found" page at the end of the selection below. That was not
    //    itself a leak (the rows above were), but once a signed-out visitor is
    //    refused an internal series, the refusal MUST look exactly like a
    //    missing series, and this page is the one answer the owner chose for
    //    that on 20 September 2026.
    if (count($events) === 0) {
        Router::renderEventUnavailable();
        return;
    }
} elseif ($exportAll === true) {
    // 📅 All upcoming events the whole world may see
    //
    // 👁️ #514 part P2: the literal `isPublic = 1` became the shared rule in
    //    "anonymous" mode (viewer 0, administrator branches off), whoever is
    //    asking. This download is a public subscription address that calendar
    //    apps fetch without signing in, so it must never depend on a session:
    //    the portal's own events only when marked public, and an imported event
    //    only at its public level. The fragment goes after the literal
    //    conditions (see the series branch above for why), and the canSeeFull
    //    expression through sprintf()'s `%s` (see the single-event branch).
    //
    // ONE exception, asked for by name: `?all=1&mine=1` from a signed-in
    // person is "download the events I can see", from the calendar's own
    // Subscribe menu, and uses the session rule. Without `mine=1` the answer
    // stays the same for everybody, so the public address cannot start
    // carrying members-only events because of who happened to open it.
    $exportMine = ($_GET['mine'] ?? '') === '1' && $viewerId > 0;
    [$exportMode, $exportViewer] = $exportMine === true
        ? [EventVisibility::MODE_SESSION, $viewerId]
        : [EventVisibility::MODE_ANONYMOUS, 0];
    if ($exportMine === true) {
        header('Cache-Control: private, no-store');
    }
    $visibility = EventVisibility::where('e', $exportMode, $exportViewer, $today);
    $fullDetail = EventVisibility::fullDetailSelect('e', $exportMode, $exportViewer, $today, 'canSeeFull');
    // 🕰️ "Upcoming" on EACH EVENT'S OWN CLOCK (#804). This was
    //    `e.startDateTime >= NOW()`, the DATABASE SERVER's clock in its own
    //    session zone, so a subscriber's calendar app lost an event hours
    //    before it began, or kept one hours after, whenever the organisation
    //    (or the event) was in a different zone from the database host.
    //    Events::nowOnItsOwnClock() is exact row by row inside SQL, so the
    //    200-event `LIMIT` is filled from the right rows; the loose bound is
    //    only for the `startDateTime` index.
    $nowOnClock = Events::nowOnItsOwnClock($db, 'e', $siteId);
    // ⏱️ WHICH 200 (#811): the soonest 200 by their REAL moment, through
    //    `Events::soonestByRealStart()` — `ORDER BY startDateTime LIMIT 200`
    //    compared readings from different clocks, so on a full calendar an
    //    event on a clock ahead of the others could be cut off although it
    //    comes sooner. The statement itself is unchanged apart from the
    //    optional upper bound and limit that helper asks for.
    // The rule from EventVisibility::where() above (anonymous mode) is
    // appended to this statement as `$visibility['sql']`.
    $readUpcoming = static function (?string $upTo, ?int $max) use ($db, $siteId, $fullDetail, $nowOnClock, $visibility): array {
        $stmt = $db->prepare(sprintf(
            'SELECT `e`.`eventID`, `e`.`seriesID`, `e`.`eventName`, `e`.`eventSlug`, `e`.`description`, '
            . '`e`.`startDateTime`, `e`.`endDateTime`, `e`.`timezone`, `e`.`isAllDay`, `e`.`locationName`, '
            . '`e`.`locationAddress`, `e`.`locationGeoLat`, `e`.`locationGeoLng`, `e`.`locationNotAHome`, `e`.`status`, `e`.`updatedAt`, %s '
            . 'FROM `tblEvents` `e` WHERE `e`.`isDeleted` = 0 AND `e`.`startDateTime` >= ? AND `e`.`startDateTime` >= %s AND `e`.`siteID` = ? AND `e`.`status` = \'published\'',
            $fullDetail['sql'],
            $nowOnClock['sql']
        ) . ($upTo === null ? '' : ' AND `e`.`startDateTime` <= CAST(? AS DATETIME)')
          . $visibility['sql'] . ' ORDER BY e.startDateTime, e.eventID' . ($max === null ? '' : ' LIMIT ?'));
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param(
            $fullDetail['types'] . 's' . $nowOnClock['types'] . 'i' . ($upTo === null ? '' : 's') . $visibility['types'] . ($max === null ? '' : 'i'),
            ...array_merge($fullDetail['params'], [Events::looseUtcBound('-1 day')], $nowOnClock['params'], [$siteId],
                $upTo === null ? [] : [$upTo], $visibility['params'], $max === null ? [] : [$max])
        );
        $stmt->execute();
        $got = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $got;
    };
    foreach (Events::soonestByRealStart($db, $siteId, 200, $readUpcoming) as $r) {
        $events[] = $r;
    }
}

// 📭 Only the "all upcoming" download and a request that names nothing
//    (no id=, series= or all=1) can reach this line with nothing to send;
//    the single-event and series branches above answer their own
//    "not available" page. Nothing about a visitor's rights is decided
//    here, so the plain "page not found" answer is kept for these two.
if (count($events) === 0) {
    Router::renderError(404);
    return;
}

// 📤 Calendar name / filename basis (unchanged from the hand-built version)
$siteName = App::settings('site.name') ?? 'Portal';

// 🔗 Each event in the download links back to its page. The address is
//    Portal\Core\PortalAddress's (#500): the installation's own setting, or
//    the request's address until one is set, and no link at all when there
//    is neither (Ical::emit() skips an empty address). This page used to
//    build "https://" plus whatever host name the request claimed.

$calName = $siteName . ' Calendar';
if ($eventId > 0) {
    $calName = $events[0]['eventName'];
}

// 🔁 #338 residual — map a tblRecurrenceRules row to an RFC 5545 RRULE
//     value. Returns null when the pattern can't be cleanly expressed
//     (currently only frequency='custom'), so the caller falls back to
//     per-occurrence VEVENTs for that series exactly as before.
$buildRrule = function (array $rule, bool $allDay): ?string {
    static $dayCodes = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'];

    // RFC 5545 §3.3.10 has no native "fortnightly"/"quarterly" FREQ value —
    // both fold into the nearest native frequency with a baked-in multiplier.
    $freqMap = [
        'weekly'      => 'WEEKLY',
        'fortnightly' => 'WEEKLY',
        'monthly'     => 'MONTHLY',
        'quarterly'   => 'MONTHLY',
        'yearly'      => 'YEARLY',
    ];
    $frequency = (string) ($rule['frequency'] ?? '');
    if (isset($freqMap[$frequency]) === false) {
        // 'custom' (or anything unrecognised) — no generic mapping.
        return null;
    }

    $parts = ['FREQ=' . $freqMap[$frequency]];

    // ⏱️ INTERVAL — fortnightly/quarterly bake their own multiplier on top
    //     of whatever intervalVal the row carries (e.g. "every 2 fortnights"
    //     is intervalVal=2 on a 'fortnightly' row → INTERVAL=4).
    $interval = max(1, (int) ($rule['intervalVal'] ?? 1));
    if ($frequency === 'fortnightly') {
        $interval *= 2;
    } elseif ($frequency === 'quarterly') {
        $interval *= 3;
    }
    if ($interval > 1) {
        $parts[] = 'INTERVAL=' . $interval;

        // 📆 WKST — WHICH DAY THE WEEK STARTS ON, and it is not a nicety.
        //
        //    RFC 5545 §3.3.10 says WKST defaults to MO, and WKST only matters
        //    for a WEEKLY rule whose INTERVAL is greater than 1 — it decides
        //    where one "every other week" block ends and the next begins.
        //
        //    `Portal\Core\EventRecurrence` counts those weeks from SUNDAY (its
        //    own day numbering is 0 = Sunday, and `weeklyStarts()` walks from
        //    the Sunday that begins the first occurrence's week). So without
        //    this the feed described a different fortnight from the one the
        //    portal actually created.
        //
        //    Measured by the independent check of #569: "Sunday and Wednesday,
        //    every fortnight" from Sunday 2028-11-05 put 11-05, 11-08, 11-19,
        //    11-22, 12-03, 12-06 in the diary, while the same RRULE without
        //    WKST expands to 11-05, 11-15, 11-19, 11-29, 12-03, 12-13 — three
        //    of the six dates wrong in every subscriber's calendar. An ordinary
        //    church pattern, not a corner case.
        //
        //    Declaring WKST=SU is the smaller and more honest of the two fixes:
        //    it reports what the portal really did, rather than changing which
        //    dates a fortnightly series produces. It is emitted only where it
        //    can matter, so no other series' output changes.
        //    TESTED AGAINST THE MAPPED FREQUENCY, not `$frequency`: at this
        //    point `$frequency` is still the portal's own word, so a
        //    'fortnightly' row would have been missed — and fortnightly is
        //    precisely the case WKST exists for here.
        if ($freqMap[$frequency] === 'WEEKLY') {
            $parts[] = 'WKST=SU';
        }
    }

    // 📅 BYDAY — CSV of 0=Sun..6=Sat from tblRecurrenceRules.dayOfWeek,
    //     optionally with an ordinal prefix (weekOfMonth) for "nth weekday
    //     of the month" monthly/quarterly/yearly patterns (e.g. "-1SU" =
    //     last Sunday, "2MO" = second Monday). weekOfMonth is meaningless
    //     for weekly/fortnightly, so no prefix is applied there.
    $dayOfWeekCsv = trim((string) ($rule['dayOfWeek'] ?? ''));
    $weekOfMonth  = $rule['weekOfMonth'] ?? null;
    $ordinalFreqs = ['monthly', 'quarterly', 'yearly'];
    if ($dayOfWeekCsv !== '') {
        $byDay = [];
        foreach (explode(',', $dayOfWeekCsv) as $d) {
            $d = trim($d);
            if ($d === '') {
                continue;
            }
            $idx = (int) $d;
            if ($idx < 0 || $idx > 6) {
                continue;
            }
            $prefix = '';
            if (in_array($frequency, $ordinalFreqs, true) === true && $weekOfMonth !== null) {
                $prefix = (string) (int) $weekOfMonth;
            }
            $byDay[] = $prefix . $dayCodes[$idx];
        }
        if (count($byDay) > 0) {
            $parts[] = 'BYDAY=' . implode(',', $byDay);
        }
    } elseif (in_array($frequency, $ordinalFreqs, true) === true && $rule['dayOfMonth'] !== null) {
        // 📆 No weekday pattern — fixed day-of-month (e.g. "the 15th").
        $parts[] = 'BYMONTHDAY=' . (int) $rule['dayOfMonth'];
    }

    // 🗓️ BYMONTH — yearly patterns pin a calendar month.
    if ($frequency === 'yearly' && $rule['monthOfYear'] !== null) {
        $parts[] = 'BYMONTH=' . (int) $rule['monthOfYear'];
    }

    // 🛑 UNTIL / COUNT are mutually exclusive per RFC 5545 §3.3.10; prefer
    //     the explicit end date when both are present. UNTIL's value type
    //     MUST match DTSTART's: a plain DATE for all-day series, or a UTC
    //     ("Z") date-time when DTSTART carries a TZID (never the event's
    //     own local TZID — RFC 5545 is explicit that UNTIL is always UTC
    //     for date-time recurrences).
    $endDate = $rule['endDate'] ?? null;
    if ($endDate !== null && $endDate !== '') {
        if ($allDay === true) {
            // 🛡️ Anchor explicitly to UTC rather than relying on PHP's
            //     ambient default timezone (bootstrap.php switches it to
            //     the site's configured zone). Without this, parsing a
            //     bare date during BST (UTC+1) would resolve local midnight
            //     to 23:00 UTC the PREVIOUS day, shifting UNTIL back a day.
            $ts = strtotime((string) $endDate . ' UTC');
            if ($ts !== false) {
                $parts[] = 'UNTIL=' . gmdate('Ymd', $ts);
            }
        } else {
            $ts = strtotime((string) $endDate . ' 23:59:59 UTC');
            if ($ts !== false) {
                $parts[] = 'UNTIL=' . gmdate('Ymd\THis\Z', $ts);
            }
        }
    } elseif (isset($rule['maxOccurrences']) === true && $rule['maxOccurrences'] !== null) {
        $count = (int) $rule['maxOccurrences'];
        if ($count > 0) {
            $parts[] = 'COUNT=' . $count;
        }
    }

    return implode(';', $parts);
};

// 🔎 Lazily load (and cache) the recurrence rule for a series. Returns null
//     if the series has no `tblRecurrenceRules` row — the common case today.
$loadRecurrenceRule = function (int $seriesId) use ($db): ?array {
    $stmt = $db->prepare(
        'SELECT frequency, intervalVal, dayOfWeek, dayOfMonth, weekOfMonth, monthOfYear, endDate, maxOccurrences '
        . 'FROM tblRecurrenceRules WHERE seriesID = ? ORDER BY ruleID LIMIT 1'
    );
    if ($stmt === false) {
        return null;
    }
    $stmt->bind_param('i', $seriesId);
    $stmt->execute();
    $rule = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $rule; // null when no rule row exists for this series
};

// 🛡️ A PATTERN IS ONLY PUBLISHED WHILE IT IS STILL TRUE (#569, #670)
// -----------------------------------------------------------------------------
// Collapsing a series into one VEVENT publishes a PATTERN and then skips every
// other row of that series. So the pattern had better be true, and it is only
// true if nothing has happened to the series since it was made. Two ordinary
// actions broke it, both measured by an independent check:
//
//   • Attaching an ordinary one-off event to a series that has a rule — the
//     Series drop-down on the event form offers every series the organisation
//     has, ruled ones included. The series then held five rows against a rule
//     saying four, and the added event was published NOWHERE, because the
//     collapse skipped it. A public event invisible in every subscriber's
//     calendar.
//   • Moving ONE occurrence, which is how a coordinator moves a single date.
//     The feed went on publishing the original pattern — including a date the
//     diary had never held — and left the moved one out.
//
// The save handler does remove a rule when it knows it has stopped being true,
// but it cannot know about every later edit, delete or re-attachment. Asking
// here, at the one place a rule is USED, makes the guarantee hold BY
// CONSTRUCTION rather than resting on every writer remembering.
//
// WHAT IT COMPARES, exactly, because an earlier version of this note claimed
// more than the code did and that is the fault this project treats most
// seriously:
//
//   • the START reading of every row, against the pattern expanded from row 0;
//   • the END reading of every row, likewise;
//   • and every field the published entry RENDERS — the summary, description,
//     location, status, time zone and all-day flag — which must be identical
//     across the rows, because the collapsed entry carries row 0's copy of each
//     and speaks for the whole run.
//
// Comparing the COUNT alone was the first attempt and is not enough — measured:
// moving one occurrence leaves the count untouched, so a counts-only guard
// published a pattern containing a date that had never existed.
//
// Comparing starts alone was the second, and is also not enough — measured:
// renaming the third occurrence of a public series and extending it by two
// hours left the start alone, so the series still collapsed, the renamed event
// appeared in NO subscriber's calendar, and the feed advertised the old
// finishing time for a date that had changed. Same outcome as the fault round 3
// found, reached through a different column.
//
// WHAT IS STILL NOT COMPARED, said plainly: a column the entry does not render
// — the hero image, and `locationWebURL` — may differ across the rows without
// stopping the collapse. None of that reaches the calendar file. The list has to
// be kept honest if the renderer ever starts carrying more, and it has already
// been wrong once: it named the MAP POSITION as an example, which the file does
// render as a GEO line, so a moved pin on one occurrence was published for every
// date. Measured, not reasoned. `locationGeoLat`/`locationGeoLng` are compared
// now. So is `locationNotAHome` (#1113): it decides whether the position is in
// the entry at all, so one date marked "not anybody's home" must not put the
// pin of an unmarked date (possibly a home) into the one entry that speaks for
// both.
//
// Four more rendered things are deliberately NOT compared, because they CANNOT
// match across a run and are handled instead by taking them from the same row as
// the dates: the identifier, the link, and the last-changed time. See the
// substitution where the master entry is built.
//
// IT COMPARES AGAINST THE SERIES' WHOLE RUN AS THIS VIEWER MAY SEE IT, which
// `$seriesRunForViewer()` reads. The long note there explains why the time
// filter and the visibility filter had to be separated: the first version
// compared against the rows already in hand, which was safe but meant an
// ongoing series could never match its own pattern.
//
// The PRIVACY half of that still holds and is the reason the run is read under
// the request's own visibility rule rather than counted outright: a series may
// hold an event this viewer may not see, and a bare count would find the
// pattern "true", collapse it, and publish a COUNT covering a date they were
// never allowed to know about.
//
// `Portal\Core\EventRecurrence` is the same class that CREATED these dates, so
// this is not a second implementation to keep in step — it is the one
// implementation asked the same question twice. It opens no connection.
//
// When the answer is no, the series is simply not collapsed and every event
// goes out on its own exactly as before rules existed: less tidy, always true.
//
// @param array<string,mixed>            $rule The row from tblRecurrenceRules.
// @param list<array<string,mixed>>      $rows That series' rows, as fetched for
//                                             this viewer, oldest first.
$patternStillTrue = static function (array $rule, array $rows): bool {
    if ($rows === []) {
        return false;
    }

    $first = $rows[0];

    // 🏷️ Every field the collapsed entry renders must be the same on every
    //    row, because that entry carries row 0's copy and speaks for them all.
    //    Named explicitly rather than "everything except the dates": a list
    //    somebody has to extend on purpose is safer than one that silently
    //    grows. These are the columns `Ical::emit()` turns into SUMMARY,
    //    DESCRIPTION, LOCATION, STATUS, the TZID and the all-day shape.
    //    `locationGeoLat`/`locationGeoLng` are in this list because the entry
    //    can render them, as a GEO line, and `locationNotAHome` because it
    //    decides whether it does (#1113, D-306). A comment here used to name
    //    the map position as an example of something that "does not reach the
    //    file" — measurably false, and false in the direction of claiming more
    //    safety than existed: moving one occurrence's pin left the series
    //    collapsed and published that one pin for every date.
    foreach ([
        'eventName', 'description', 'locationName', 'locationAddress',
        'status', 'timezone', 'isAllDay', 'locationGeoLat', 'locationGeoLng',
        'locationNotAHome',
    ] as $rendered) {
        foreach ($rows as $row) {
            if ((string) ($row[$rendered] ?? '') !== (string) ($first[$rendered] ?? '')) {
                return false;
            }
        }
    }
    $worked = EventRecurrence::datesFor(
        $rule,
        (string) $first['startDateTime'],
        $first['endDateTime'] === null ? null : (string) $first['endDateTime'],
        (string) $first['timezone'],
        [
            // The rule's own count is the ceiling where it has one, so none of
            // the installation's limits can cut the expansion short here and
            // make a true pattern look false.
            //
            // A rule with NO count falls back to the HARD maximum, not to 1.
            // `max(1, (int) $rule['maxOccurrences'])` was here and is wrong for
            // exactly that case: `(int) null` is 0, so the ceiling became 1,
            // the expansion produced one date, and every multi-row series
            // failed the comparison. Not reachable from today's save handler,
            // which always writes a count — but defensive code that is wrong in
            // the defensive case, beside a comment claiming it was right, is
            // the shape this project keeps finding.
            'occurrences' => ((int) ($rule['maxOccurrences'] ?? 0)) > 0
                ? (int) $rule['maxOccurrences']
                : EventRecurrence::HARD_MAX_OCCURRENCES,
            'years'       => EventRecurrence::HARD_MAX_YEARS,
        ]
    );

    // 📅 Starts AND ends. `$worked['dates']` already carries both; the first
    //    version threw the ends away, which is how an occurrence lengthened
    //    from 11:00 to 13:00 went on being published as 11:00.
    $pattern = array_map(
        static fn (array $d): string => (string) $d['start'] . '/' . (string) ($d['end'] ?? ''),
        $worked['dates']
    );
    $actual = array_map(
        static fn (array $r): string => (string) $r['startDateTime'] . '/' . (string) ($r['endDateTime'] ?? ''),
        $rows
    );

    return $pattern === $actual;
};

// 🔁 A SERIES' WHOLE RUN, as this viewer may see it (#569, owner's decision
//     of 29 October 2026).
// -----------------------------------------------------------------------------
// The guard below compares the stored pattern against the series' rows. WHICH
// rows is the whole question, and the first version got it wrong in a way that
// was safe but not useful: it compared against the rows already in hand, and
// the whole-calendar download selects only events from NOW ON. So a series that
// had already begun could never match its own pattern, and every ongoing weekly
// service went out one entry per date — exactly the series a subscriber most
// wants as one tidy entry.
//
// Two filters were being conflated, and they are not the same kind of thing:
//
//   • the TIME filter ("from now on") is about what this download carries. It
//     must NOT stop a series being described as a pattern: the pattern covers
//     past dates too, and a subscribed calendar showing them is ordinary.
//   • the VISIBILITY filter is about what this viewer may know. It MUST stop
//     it: a series holding an event this viewer may not see would otherwise be
//     published as a count covering a date they were never meant to know
//     about.
//
// So this reads the series' whole run under the request's own visibility rule
// and status filter, with no time filter.
//
// THE STATUS FILTER IS BELT-AND-BRACES, and saying so is more useful than
// claiming it carries the guarantee. A drafted, cancelled or postponed
// occurrence is already caught by the comparison below, because `status` is one
// of the columns required to be identical across the run. Removing EITHER on its
// own changes nothing observable — measured, by planting the removal of this
// filter and finding all 126 checks still green. It is kept because it makes
// this query mean one clear thing, "the run as the feed could carry it", rather
// than leaving the reader to work out that another comparison happens to cover
// it. Do not take the green run as licence to drop it without also checking what
// `status` does in that list.
$seriesRunForViewer = function (int $seriesId) use ($db, $siteId, $today, &$exportMode, &$exportViewer): array {
    $visibility = EventVisibility::where('e', $exportMode, $exportViewer, $today);
    $stmt       = $db->prepare(
        'SELECT e.startDateTime, e.endDateTime, e.timezone, e.isAllDay, e.eventName, '
        . 'e.description, e.locationName, e.locationAddress, e.status, '
        . 'e.locationGeoLat, e.locationGeoLng, e.locationNotAHome, e.eventID, e.eventSlug, e.updatedAt '
        . 'FROM tblEvents e WHERE e.seriesID = ? AND e.isDeleted = 0 AND e.siteID = ? '
        . 'AND e.status = \'published\''
        . $visibility['sql']
        . ' ORDER BY e.startDateTime, e.eventID'
    );
    if ($stmt === false) {
        return [];
    }
    $stmt->bind_param(
        'ii' . $visibility['types'],
        ...array_merge([$seriesId, $siteId], $visibility['params'])
    );
    $stmt->execute();
    $result = $stmt->get_result();
    $run    = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $run;
};

// 🧩 Build the Ical::emit() event list. A series whose recurrence rule
//     resolves to an RRULE collapses to a single master VEVENT (RFC 5545
//     §3.8.5.3); everything else — standalone events, and series we can't
//     cleanly map to an RRULE — keeps one VEVENT per row, same as before.
//     Recurrence collapsing never applies to a single `id=` export: the
//     caller asked for one occurrence, not the whole series.
$ruleCache        = [];
$patternCache     = [];
$runCache         = [];
$seenSeriesIds    = [];
$icalEvents       = [];

foreach ($events as $ev) {
    // 👁️ #514 part P2 — "title, date and time only" (canSeeFull 0, which the
    //    number 1 or 0 from the database says). redact() empties the
    //    description, location, address, map position, web link and images, so
    //    the entry below carries none of them; the web link back to the event's
    //    page and the last-changed time are left out further down as well (the
    //    #514 plan, section 1.4).
    $canSeeFull = (int) $ev['canSeeFull'] === 1;
    $ev         = EventVisibility::redact($ev, $canSeeFull);

    $sid      = (int) ($ev['seriesID'] ?? 0);
    $isAllDay = ((int) $ev['isAllDay']) === 1;

    $rrule = null;
    if ($eventId <= 0 && $sid > 0) {
        if (isset($seenSeriesIds[$sid]) === true) {
            // Already emitted this series' master VEVENT from its earliest
            // row (rows come soonest first: by their real moment for the "all upcoming" download since #811, by reading otherwise) — the rest of
            // this series' rows fold into that VEVENT's RRULE.
            continue;
        }
        if (array_key_exists($sid, $ruleCache) === false) {
            $ruleCache[$sid] = $loadRecurrenceRule($sid);
        }
        $rule = $ruleCache[$sid];

        // 🛡️ The pattern is used only while it still describes this series'
        //    WHOLE run as this viewer may see it — see the notes on
        //    `$seriesRunForViewer` and `$patternStillTrue`.
        //
        //    Both the run and the ANSWER are cached, not only the rule row. A
        //    series that does NOT collapse never sets `$seenSeriesIds`, so
        //    without this the query and the expansion ran again for every one
        //    of its rows.
        if (array_key_exists($sid, $runCache) === false) {
            $runCache[$sid] = $rule === null ? [] : $seriesRunForViewer($sid);
        }
        if (array_key_exists($sid, $patternCache) === false) {
            $patternCache[$sid] = $rule !== null
                && $patternStillTrue($rule, $runCache[$sid]) === true;
        }
        if ($rule !== null && $patternCache[$sid] === true) {
            $rrule = $buildRrule($rule, $isAllDay);
        }
        if ($rrule !== null) {
            $seenSeriesIds[$sid] = true;

            // 📅 THE MASTER ENTRY IS THE SERIES' FIRST OCCURRENCE, not whichever
            //    row this download happened to reach first.
            //
            //    For a series that started weeks ago, `$ev` is its first FUTURE
            //    row. Publishing the pattern from there while counting the whole
            //    run would advertise dates past the real end of it — hence the
            //    dates below. A subscriber therefore sees the series' past dates
            //    as well, which is ordinary for a subscribed calendar and is the
            //    owner's decision of 29 October 2026, taken so an ongoing weekly
            //    service is one tidy entry rather than one entry per week.
            //
            //    THE IDENTIFIER, THE LINK AND THE LAST-CHANGED TIME COME FROM THE
            //    SAME ROW, and that is not tidiness. An earlier version took only
            //    the dates here and justified leaving the rest to `$ev` by saying
            //    `$patternStillTrue()` had "required every rendered field to be
            //    identical across the run". That was untrue on EVERY collapse, not
            //    in some edge case: `uid` comes from `eventID`, `url` from
            //    `eventSlug` and `lastModified` from `updatedAt`, and those three
            //    can never match across a run. The measured consequence on the
            //    whole-calendar download was that the entry was identified by one
            //    occurrence and dated at another, the UID CHANGED EVERY TIME A DATE
            //    PASSED, and the same series went out under two different UIDs
            //    depending on which address was asked. A subscribing client saw a
            //    delete-and-re-add each week.
            //
            //    Taking all five from the run's first row makes the entry coherent:
            //    it IS the first occurrence, with a repeat rule attached. The UID is
            //    then stable for the life of the series and the same from every
            //    address.
            $runFirst = $runCache[$sid][0] ?? null;
            if ($runFirst !== null) {
                $ev['startDateTime'] = (string) $runFirst['startDateTime'];
                $ev['endDateTime']   = $runFirst['endDateTime'];
                $ev['eventID']       = $runFirst['eventID'];
                $ev['eventSlug']     = $runFirst['eventSlug'];
                $ev['updatedAt']     = $runFirst['updatedAt'];
            }
        }
    }

    // 📍 Location — combine name + address exactly as the hand-built
    //     version did (address newlines flattened to comma-separated).
    $location = trim((string) ($ev['locationName'] ?? ''));
    $address  = (string) ($ev['locationAddress'] ?? '');
    if ($address !== '') {
        $address  = str_replace("\n", ', ', $address);
        $location = $location !== '' ? $location . ', ' . $address : $address;
    }

    // 🚦 STATUS mapping — identical to the hand-built version.
    $status = match ((string) $ev['status']) {
        'cancelled' => 'CANCELLED',
        'postponed' => 'TENTATIVE',
        default     => 'CONFIRMED',
    };

    /** @var array{
     *   uid:string, summary:string, description:string, location:?string,
     *   startsAt:string, endsAt:string, allDay:bool, timezone:string,
     *   url:string, status:string, lastModified?:string, rrule?:string,
     *   geo?:array{lat:mixed,lng:mixed}
     * } $entry
     */
    $entry = [
        'uid'         => 'event-' . $ev['eventID'] . '@' . ($_SERVER['HTTP_HOST'] ?? 'portal'),
        'summary'     => (string) $ev['eventName'],
        'description' => (string) ($ev['description'] ?? ''),
        'location'    => $location !== '' ? $location : null,
        'startsAt'    => (string) $ev['startDateTime'],
        'endsAt'      => (string) ($ev['endDateTime'] ?? ''),
        'allDay'      => $isAllDay,
        // The event's own zone; the organisation's as the stand-in (#604). The
        // stand-in used to be "Europe/London", typed in here.
        'timezone'    => (string) ($ev['timezone'] ?? Site::timezone()),
        // 🔗 Link back to the event's own page. Site::url() adds the
        //    organisation's part of the address when the portal tells
        //    organisations apart by address ("path mode", for example
        //    /cambridge/calendar/event); otherwise it gives /calendar/event,
        //    exactly as before. What was wrong before: a bare
        //    '/calendar/event' in path mode opened the FIRST organisation's
        //    event with the same slug (slugs are only unique within one
        //    organisation), or "not found". PortalAddress gives '' when the
        //    portal knows no address, which leaves the link out of the file.
        //    #514 part P2: no link at "title, date and time only" (an empty
        //    value leaves URL out of the file).
        'url'         => $canSeeFull === true
            ? PortalAddress::absolute('calendar/event?slug=' . urlencode((string) $ev['eventSlug']))
            : '',
        'status'      => $status,
    ];

    // 📜 Title and date only drops the description, which is where a holiday
    //    source's licence credit lives. The credit goes in its place.
    if ($canSeeFull === false) {
        $entry['description'] = implode(' ', \Portal\Core\HolidayEventFacts::creditsForEvent($db, (int) $ev['eventID'], $siteId));
    }

    // #514 part P2: no LAST-MODIFIED at "title, date and time only" — when an
    // event last changed can itself tell somebody that its hidden details did.
    if ($ev['updatedAt'] !== null && $canSeeFull === true) {
        $entry['lastModified'] = (string) $ev['updatedAt'];
    }

    // 🏠 #1113, D-306: the exact pin only for a place marked "not anybody's
    //    home"; a home, or a place nobody has said anything about, gets none.
    if ($ev['locationGeoLat'] !== null && $ev['locationGeoLng'] !== null
        && (int) ($ev['locationNotAHome'] ?? 0) === 1
    ) {
        $entry['geo'] = ['lat' => $ev['locationGeoLat'], 'lng' => $ev['locationGeoLng']];
    }

    if ($rrule !== null) {
        $entry['rrule'] = $rrule;
    }

    $icalEvents[] = $entry;
}

// 📤 Set headers (unchanged from the hand-built version)
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $calName) . '.ics"');

// 📝 Build iCal content via the shared builder (adds VTIMEZONE + TZID
//     automatically — see _core/Ical.php).
echo Ical::emit($calName, $icalEvents);
exit();
