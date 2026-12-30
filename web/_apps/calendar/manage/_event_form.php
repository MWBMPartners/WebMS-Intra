<?php
// Path: public_html/calendar/manage/_event_form.php
/**
 * -----------------------------------------------------------------------------
 * Event Form Partial (Create/Edit) 📝
 * -----------------------------------------------------------------------------
 * Shared form fields for creating and editing events. Included by both the
 * create and edit sections of manage/index.php. Expects $editEvent to be
 * set (or null for create mode), and $categories, $eventTypes, $seriesList,
 * $defaultVenueId, $venueOptions, $venueRoomOptions.
 *
 * 🏛️ Venue Bookings (#429, #436) Surface A: when $venueOptions is non-empty
 * (manage/index.php's guarded venues integration), renders a persistent
 * "External Venue" + "Room" picker + a hidden alert div wired to a
 * debounced fetch against /api/venues/check. #436 flipped this from a
 * transient advisory-only helper into a PERSISTED link — save.php now
 * writes the posted venueID/roomID into tblEvents.venueID/roomID
 * (site+venue scoped, silently NULL on anything invalid) — while still
 * warning an admin, before they save, whether the picked venue/room is
 * actually booked/confirmed/closed/unavailable for the chosen date/time.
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

use Portal\Core\I18n;
use Portal\Core\Router;
use Portal\Core\Site;

// 📌 Extract values for pre-population (edit mode)
// For a new event, $draftEvent is what was typed last time, when the handler
// refused it (manage/index.php), so nothing has to be typed twice.
$ev = $editEvent ?? ($draftEvent ?? []);
$isEdit = $editEvent !== null;

// 🏛️ Venue Bookings (#429, #436) — set by manage/index.php's guarded block;
// defensive fallback keeps this partial safe if ever included elsewhere.
$venueOptions     = $venueOptions     ?? [];
$venueRoomOptions = $venueRoomOptions ?? [];
$defaultVenueId   = $defaultVenueId   ?? 0;
$hasVenueCheck    = count($venueOptions) > 0;

// 🏛️ #436 — the persisted link beats the site default when editing an
// event that already has one; option value 0 = "— Not applicable —" ⇒ NULL.
$selectedVenueId = (isset($ev['venueID']) === true && (int) $ev['venueID'] > 0)
    ? (int) $ev['venueID']
    : $defaultVenueId;
$selectedRoomId  = (int) ($ev['roomID'] ?? 0);

// 🕰️ A stored start or end, as the date-and-time box wants it
//    ("2026-03-29T01:30"). The stored text is a reading of the EVENT's clock,
//    so it is only re-shaped, never read as a moment. It used to go through
//    `new DateTime()`, which reads it on PHP's clock (the organisation's):
//    a time that clock skips on the night it goes forward came back an hour
//    later, and pressing Save then stored the wrong hour (#604).
$clockForBox = static fn (string $stored): string => substr(str_replace(' ', 'T', $stored), 0, 16);
?>

<div class="row g-3">
    <!-- 📝 Basic Info -->
    <div class="col-12">
        <h6 class="text-muted text-uppercase"><i class="fa-solid fa-circle-info me-1"></i> Basic Information</h6>
        <hr class="mt-0">
    </div>

    <div class="col-12 col-md-8">
        <label class="form-label">Event Name <span class="text-danger">*</span></label>
        <input type="text" class="form-control" name="eventName" required
               value="<?php echo htmlspecialchars($ev['eventName'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
    </div>

    <div class="col-12 col-md-4">
        <label class="form-label">Status</label>
        <select name="status" class="form-select">
            <option value="draft" <?php echo ($ev['status'] ?? 'draft') === 'draft' ? 'selected' : ''; ?>>Draft</option>
            <option value="published" <?php echo ($ev['status'] ?? '') === 'published' ? 'selected' : ''; ?>>Published</option>
            <option value="cancelled" <?php echo ($ev['status'] ?? '') === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
            <option value="postponed" <?php echo ($ev['status'] ?? '') === 'postponed' ? 'selected' : ''; ?>>Postponed</option>
        </select>
        <?php
        // 🚦 #965, D-169: a suggestion still waiting to be approved stays a
        //    draft until it is approved, and the handler refuses anything
        //    else (`EventSuggestions::whyStatusRefused()`). Said here BEFORE
        //    the Save, so nobody finds out only by being refused. The control
        //    is not disabled: a disabled control is not submitted (#667).
        if ((string) ($ev['submissionStatus'] ?? '') === 'pending'): ?>
            <div class="form-text">This is a suggestion still waiting to be approved. It stays a draft until it is
                approved on <a href="<?php echo htmlspecialchars(Site::url('admin/calendar/moderation'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Calendar, Moderation</a>,
                which also tells the person who suggested it.</div>
            <?php $earlierStatuses = \Portal\Core\EventSuggestions::earlierStatuses($ev); ?>
            <?php if ($earlierStatuses !== []): ?>
                <?php // ⚠️ D-197, D-198 (#1081): the moderation page's warning, worded for a page with no box and no Approve. ?>
                <div class="alert alert-warning small py-2 mt-2 mb-0" data-cancelled-earlier="<?php echo (int) ($ev['eventID'] ?? 0); ?>"><?php echo htmlspecialchars(\Portal\Core\EventSuggestions::earlierStatusEditFormWarning($earlierStatuses), ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php
    // ✍️ WHY IT IS CANCELLED OR POSTPONED (#998). Members read this under the
    //    "This event has been cancelled / postponed" banner on the event's own
    //    page. Until #998 nothing could set it. The rule — kept only while the
    //    status is Cancelled or Postponed, emptied otherwise, at most
    //    `EventCancelReason::MAX_LENGTH` characters — lives in
    //    `Portal\Core\EventCancelReason`; this box only collects the words.
    //    It is always drawn, and portal-actions.js hides it while the status is
    //    anything else (`data-portal-show-when`). It is still sent while
    //    hidden, and with scripts off it is simply shown. `maxlength` is a courtesy to
    //    whoever types; the handler refuses a longer one with the reason.
    ?>
    <div class="col-12" data-portal-show-when="status=cancelled,postponed">
        <label class="form-label" for="eventCancelReason">Reason for cancelling or postponing</label>
        <textarea class="form-control" id="eventCancelReason" name="cancelReason" rows="2"
                  maxlength="<?php echo (int) \Portal\Core\EventCancelReason::MAX_LENGTH; ?>"
                  aria-describedby="eventCancelReasonHelp"><?php echo htmlspecialchars((string) ($ev['cancelReason'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
        <div id="eventCancelReasonHelp" class="form-text">
            Optional. Shown to members on the event's page when the status is Cancelled or Postponed. It is removed when the status is anything else.
        </div>
    </div>

    <div class="col-12">
        <label class="form-label">Description</label>
        <textarea class="form-control" name="description" rows="4"><?php echo htmlspecialchars($ev['description'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
    </div>

    <!-- 📅 Date & Time -->
    <div class="col-12 mt-4">
        <h6 class="text-muted text-uppercase"><i class="fa-regular fa-clock me-1"></i> Date & Time</h6>
        <hr class="mt-0">
    </div>

    <div class="col-12 col-md-4">
        <label class="form-label">Start Date/Time <span class="text-danger">*</span></label>
        <input type="datetime-local" class="form-control" name="startDateTime" required
               value="<?php echo htmlspecialchars(isset($ev['startDateTime']) === true ? $clockForBox((string) $ev['startDateTime']) : '', ENT_QUOTES, 'UTF-8'); ?>">
    </div>

    <div class="col-12 col-md-4">
        <label class="form-label">End Date/Time</label>
        <input type="datetime-local" class="form-control" name="endDateTime"
               value="<?php echo htmlspecialchars(isset($ev['endDateTime']) === true && $ev['endDateTime'] !== null ? $clockForBox((string) $ev['endDateTime']) : '', ENT_QUOTES, 'UTF-8'); ?>">
    </div>

    <?php
    // 🕰️ The zone the two times above are a clock reading in (#604). A list
    //    of real zone names, where there used to be a free-text box that
    //    stored whatever was typed. A new event starts on the organisation's
    //    own zone (it used to start on "Europe/London", typed in here). An
    //    existing event shows the zone it has: one that is not on the list
    //    but that PHP can still open is offered "as saved", so opening and
    //    saving the form changes nothing; one PHP cannot open at all leaves
    //    the box on "Choose…", and the save handler refuses until one is
    //    chosen.
    $zoneStored = $isEdit === true ? (string) ($ev['timezone'] ?? '') : Site::timezone();
    $zoneOnList = Site::isZoneName($zoneStored);
    $zoneKept   = $zoneOnList === false && Site::phpCanOpenZone($zoneStored) === true;
    $zoneFieldId = 'eventTimezone-' . ($isEdit === true ? 'edit' : 'new');
    ?>
    <div class="col-12 col-md-2">
        <label class="form-label" for="<?php echo $zoneFieldId; ?>">Time zone</label>
        <select class="form-select" name="timezone" id="<?php echo $zoneFieldId; ?>" required>
            <?php if ($zoneOnList === false && $zoneKept === false): ?>
                <option value="" selected>Choose a time zone…</option>
            <?php endif; ?>
            <?php if ($zoneKept === true): ?>
                <option value="<?php echo htmlspecialchars($zoneStored, ENT_QUOTES, 'UTF-8'); ?>" selected><?php echo htmlspecialchars($zoneStored, ENT_QUOTES, 'UTF-8'); ?> (as saved)</option>
            <?php endif; ?>
            <?php foreach (Site::zoneNames() as $zoneName): ?>
                <option value="<?php echo htmlspecialchars($zoneName, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $zoneName === $zoneStored ? ' selected' : ''; ?>><?php echo htmlspecialchars($zoneName, ENT_QUOTES, 'UTF-8'); ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($isEdit === true && $zoneOnList === false && $zoneKept === false): ?>
            <div class="form-text text-danger">This event was saved with "<?php echo htmlspecialchars($zoneStored, ENT_QUOTES, 'UTF-8'); ?>", which is not a time zone name the portal knows. Choose the right one.</div>
        <?php endif; ?>
    </div>

    <div class="col-12 col-md-2 d-flex align-items-end">
        <div class="form-check">
            <input class="form-check-input" type="checkbox" name="isAllDay" value="1" id="isAllDay-<?php echo $isEdit ? 'edit' : 'new'; ?>"
                   <?php echo (isset($ev['isAllDay']) === true && ($ev['isAllDay'] === '1' || (int) $ev['isAllDay'] === 1)) ? 'checked' : ''; ?>>
            <label class="form-check-label" for="isAllDay-<?php echo $isEdit ? 'edit' : 'new'; ?>">All Day</label>
        </div>
    </div>
    <script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
    (function () {
        // "All Day" turns the two date-and-time boxes into date boxes. On
        // sending they become whole readings again (00:00 and 23:59), which
        // is what the save handler reads. With scripts off nothing changes.
        var box = document.getElementById(<?php echo json_encode('isAllDay-' . ($isEdit ? 'edit' : 'new')); ?>);
        var form = box !== null ? box.closest('form') : null;
        if (form === null) { return; }
        var start = form.querySelector('[name="startDateTime"]');
        var end = form.querySelector('[name="endDateTime"]');
        var fields = [[start, 'T00:00'], [end, 'T23:59']];
        var kept = {};
        function show() {
            fields.forEach(function (pair) {
                var el = pair[0], value = el.value;
                if (box.checked && el.type === 'datetime-local') {
                    kept[el.name] = value;
                    el.type = 'date';
                    el.value = value.slice(0, 10);
                } else if (!box.checked && el.type === 'date') {
                    var before = kept[el.name] || '';
                    el.type = 'datetime-local';
                    el.value = value === '' ? '' : (before.slice(0, 10) === value ? before : value + pair[1]);
                }
            });
        }
        box.addEventListener('change', show);
        form.addEventListener('submit', function () {
            fields.forEach(function (pair) {
                var el = pair[0], value = el.value, before = kept[el.name] || '';
                if (el.type === 'date') {
                    el.type = 'datetime-local';
                    el.value = value === '' ? '' : (before.slice(0, 10) === value ? before : value + pair[1]);
                }
            });
        });
        show();
    })();
    </script>

    <!-- 📂 Classification -->
    <div class="col-12 mt-4">
        <h6 class="text-muted text-uppercase"><i class="fa-solid fa-tags me-1"></i> Classification</h6>
        <hr class="mt-0">
    </div>

    <div class="col-12 col-md-4">
        <label class="form-label">Category</label>
        <select name="categoryID" class="form-select">
            <option value="">— None —</option>
            <?php foreach ($categories as $cat): ?>
                <option value="<?php echo (int) $cat['categoryID']; ?>"
                    <?php echo ((int) ($ev['categoryID'] ?? 0) === (int) $cat['categoryID']) ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($cat['categoryName'], ENT_QUOTES, 'UTF-8'); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="col-12 col-md-4">
        <label class="form-label">Type</label>
        <select name="typeID" class="form-select">
            <option value="">— None —</option>
            <?php foreach ($eventTypes as $et): ?>
                <option value="<?php echo (int) $et['typeID']; ?>"
                    <?php echo ((int) ($ev['typeID'] ?? 0) === (int) $et['typeID']) ? 'selected' : ''; ?>>
                    <?php echo ($et['parentID'] !== null ? '  ↳ ' : '') . htmlspecialchars($et['typeName'], ENT_QUOTES, 'UTF-8'); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="col-12 col-md-4">
        <label class="form-label">Series</label>
        <select name="seriesID" class="form-select">
            <option value="">— Standalone —</option>
            <?php foreach ($seriesList as $s): ?>
                <option value="<?php echo (int) $s['seriesID']; ?>"
                    <?php echo ((int) ($ev['seriesID'] ?? 0) === (int) $s['seriesID']) ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($s['seriesName'], ENT_QUOTES, 'UTF-8'); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <?php if ($isEdit === false): ?>
    <?php
    // 🔁 Repeating events (#569). The portal could not make one at all before:
    //    there was no control here, and nothing ever wrote tblRecurrenceRules,
    //    so every weekly service had to be typed in one date at a time.
    //
    //    CREATION ONLY, on purpose. Each occurrence becomes an ordinary event
    //    row, so moving or cancelling ONE of them already works through the
    //    normal edit and delete — INSIDE THE PORTAL. For somebody who
    //    SUBSCRIBES to the calendar it does not yet (#670): the feed sends the
    //    series as one repeating pattern, with no EXDATE and no per-occurrence
    //    override. What stops that being actively wrong is the guard in
    //    `calendar/export.php`, which refuses to publish a pattern whose series
    //    no longer matches it and lists every date on its own instead. Say that
    //    qualifier wherever this feature is described.
    //
    //    Changing the PATTERN of a series that already exists — shifting every
    //    future date, or extending the run — means adding and removing rows in
    //    bulk and is its own piece of work (#669); it is not offered here
    //    rather than half-offered.
    //
    //    The boxes that only apply to some choices carry
    //    `data-portal-show-when`, read by portal-actions.js (a script FILE, so
    //    the nonce rule of #625 does not bite). With scripts off every box is
    //    shown, each saying which frequency it applies to. Either way all of
    //    them are sent, and the save handler ignores the ones that do not apply.
    $weekdayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    // 🧢 The two ceilings in force HERE. They are settings, not constants
    //    (`calendar.repeat.maxOccurrences` and `calendar.repeat.maxYears`, set
    //    at /admin/settings/repeats), so the numbers this form prints have to
    //    be read rather than typed — otherwise the page would promise a limit
    //    the save handler does not apply, which is the sort of untrue wording
    //    this project treats as a real fault.
    //
    //    `limitsFrom()` is the ONE place these are read, and the save handler
    //    calls it too, so the form and the handler cannot disagree.
    //
    //    BOTH LAYERS are passed, because the installation's limit CAPS an
    //    organisation's rather than being overridden by it: an organisation
    //    may hold itself to fewer dates, never more. `$SETTINGS` is the merged
    //    answer; `$SETTINGS_INSTALLATION` holds the installation-wide rows
    //    alone and is kept beside it by the settings loader for exactly this.
    //
    //    `layerOrNull()` rather than `layer()`: null means "no separate layer
    //    known", which falls back to reading one layer, whereas an empty array
    //    would mean "the installation allows the built-in defaults" and would
    //    silently shrink a series on an installation that had raised its
    //    limit. That matters only in the minutes after an upgrade, when files
    //    reach a shared host one at a time.
    //
    //    It is read from the CLASS, not from a global: a page inherits only
    //    $mysqli and $SETTINGS (.claude/rules/app-pages.md), and a third
    //    global read as an empty array here is what let an organisation's
    //    500-date series past an installation limit of 6.
    $repeatLimits = \Portal\Core\EventRecurrence::limitsFrom(
        $SETTINGS ?? [],
        \Portal\Core\InstallationSettings::layerOrNull()
    );
    ?>
    <div class="col-12 mt-4">
        <h6 class="text-muted text-uppercase"><i class="fa-solid fa-repeat me-1"></i> Repeats</h6>
        <hr class="mt-0">
        <p class="text-body-secondary small">
            Leave this as &ldquo;Does not repeat&rdquo; for a one-off event. Otherwise the
            first date is the one above, and the rest are worked out from it &mdash; each
            becomes its own event, so you can change or cancel a single date afterwards.
            Dates are made for up to <?php echo (int) $repeatLimits['years']; ?>
            <?php echo $repeatLimits['years'] === 1 ? 'year' : 'years'; ?> or
            <?php echo (int) $repeatLimits['occurrences']; ?> dates,
            whichever comes first; you will be told if that cut the series short.
        </p>
    </div>

    <div class="col-12 col-md-4">
        <label class="form-label" for="repeatFrequency">How often</label>
        <select name="repeatFrequency" id="repeatFrequency" class="form-select">
            <option value="">Does not repeat</option>
            <option value="weekly">Every week</option>
            <option value="fortnightly">Every two weeks</option>
            <option value="monthly">Every month</option>
            <option value="quarterly">Every three months</option>
            <option value="yearly">Every year</option>
        </select>
    </div>

    <div class="col-12 col-md-4" data-portal-show-when="repeatFrequency=weekly,fortnightly,monthly,quarterly,yearly">
        <label class="form-label" for="repeatCount">Stop after this many dates</label>
        <input type="number" class="form-control" name="repeatCount" id="repeatCount" min="1"
               max="<?php echo (int) $repeatLimits['occurrences']; ?>" placeholder="e.g. 12">
        <div class="form-text">Leave empty to use the date below instead.</div>
    </div>

    <div class="col-12 col-md-4" data-portal-show-when="repeatFrequency=weekly,fortnightly,monthly,quarterly,yearly">
        <label class="form-label" for="repeatUntil">Or stop after this date</label>
        <input type="date" class="form-control" name="repeatUntil" id="repeatUntil">
        <div class="form-text">Leave both empty and dates are made up to the limits above.</div>
    </div>

    <div class="col-12" data-portal-show-when="repeatFrequency=weekly,fortnightly,monthly,quarterly,yearly">
        <label class="form-label">Which days &mdash; for every week or every two weeks</label>
        <div class="d-flex flex-wrap gap-3">
            <?php foreach ($weekdayNames as $dayNumber => $dayName): ?>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="repeatDays[]"
                           value="<?php echo (int) $dayNumber; ?>"
                           id="repeatDay-<?php echo (int) $dayNumber; ?>">
                    <label class="form-check-label" for="repeatDay-<?php echo (int) $dayNumber; ?>">
                        <?php echo htmlspecialchars($dayName, ENT_QUOTES, 'UTF-8'); ?>
                    </label>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="form-text">Tick none and it repeats on the same day of the week as the first date.</div>
    </div>

    <div class="col-12 col-md-6" data-portal-show-when="repeatFrequency=monthly,quarterly,yearly">
        <label class="form-label" for="repeatMonthlyMode">Which day of the month &mdash; for every month, three months or year</label>
        <select name="repeatMonthlyMode" id="repeatMonthlyMode" class="form-select">
            <option value="day">The same date each time (the 15th, say)</option>
            <option value="weekday">The same weekday each time (the second Tuesday, say)</option>
        </select>
        <div class="form-text">
            A month without that date is skipped rather than moved: &ldquo;the 31st&rdquo;
            makes no date in February.
        </div>
    </div>

    <div class="col-12 col-md-6" data-portal-show-when="repeatFrequency=monthly,quarterly,yearly; repeatMonthlyMode=weekday">
        <label class="form-label" for="repeatWeekOfMonth">Which one, if you chose the same weekday</label>
        <select name="repeatWeekOfMonth" id="repeatWeekOfMonth" class="form-select">
            <option value="1">The first</option>
            <option value="2">The second</option>
            <option value="3">The third</option>
            <option value="4">The fourth</option>
            <option value="5">The fifth (only in months that have one)</option>
            <option value="-1">The last</option>
        </select>
        <div class="form-text">The weekday itself is the one ticked above, or the first date's.</div>
    </div>
    <?php endif; ?>

    <!-- 📍 Location -->
    <div class="col-12 mt-4">
        <h6 class="text-muted text-uppercase"><i class="fa-solid fa-location-dot me-1"></i> Location</h6>
        <hr class="mt-0">
    </div>

    <div class="col-12 col-md-6">
        <label class="form-label" for="locationName-<?php echo $isEdit ? 'edit' : 'new'; ?>">Venue Name</label>
        <?php // 🏛️ Suggestions from the venues this organisation already holds (nothing leaves the
              //    portal: the list is already on this page for the venue picker below). A native
              //    list, so it works with the keyboard and screen readers with no script at all. ?>
        <input type="text" class="form-control" name="locationName" id="locationName-<?php echo $isEdit ? 'edit' : 'new'; ?>"
               autocomplete="off"<?php echo $hasVenueCheck === true ? ' list="venueNameList-' . ($isEdit ? 'edit' : 'new') . '"' : ''; ?>
               value="<?php echo htmlspecialchars($ev['locationName'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
        <?php if ($hasVenueCheck === true): ?>
        <datalist id="venueNameList-<?php echo $isEdit ? 'edit' : 'new'; ?>">
            <?php foreach ($venueOptions as $v): ?>
                <option value="<?php echo htmlspecialchars((string) $v['venueName'], ENT_QUOTES, 'UTF-8'); ?>"></option>
            <?php endforeach; ?>
        </datalist>
        <div class="form-text">Start typing to see venues already on the list. Choosing one fills in its address and picks it in the venue list below.</div>
        <?php if (\Portal\Core\Venues::canManage() === true): ?>
        <div class="form-check mt-1">
            <input class="form-check-input" type="checkbox" name="rememberVenue" value="1" id="rememberVenue-<?php echo $isEdit ? 'edit' : 'new'; ?>">
            <label class="form-check-label small" for="rememberVenue-<?php echo $isEdit ? 'edit' : 'new'; ?>">
                If this place is not on the venue list, add it (only when the address below is marked as a public place)
            </label>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="col-12 col-md-6">
        <label class="form-label">Web URL</label>
        <input type="url" class="form-control" name="locationWebURL"
               value="<?php echo htmlspecialchars($ev['locationWebURL'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
    </div>

    <div class="col-12 col-md-6">
        <label class="form-label">Address</label>
        <textarea class="form-control" name="locationAddress" rows="2"><?php echo htmlspecialchars($ev['locationAddress'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
        <?php // 🏠 #1037, D-183, #1088: an event's address can be somebody's home (a meeting in a
              //    member's house) or a public place, so the person says which. The answer is now
              //    STORED on the event (`locationNotAHome`): it decides how the remembered map
              //    answer for the address is kept AND whether the event page may show a map from
              //    OpenStreetMap (only for a public place). A new event, or one with nothing
              //    stored, starts at "home" — the safe direction. ?>
        <?php $evNotAHome = (int) ($ev['locationNotAHome'] ?? 0) === 1; ?>
        <div class="mt-1 small" role="radiogroup" aria-label="What kind of address this is">
            <div class="form-check form-check-inline">
                <input class="form-check-input" type="radio" name="locationAddressKind" id="locationAddressKindHome" value="home"<?php echo $evNotAHome === true ? '' : ' checked'; ?>>
                <label class="form-check-label" for="locationAddressKindHome">This is someone's home</label>
            </div>
            <div class="form-check form-check-inline">
                <input class="form-check-input" type="radio" name="locationAddressKind" id="locationAddressKindPublic" value="public"<?php echo $evNotAHome === true ? ' checked' : ''; ?>>
                <label class="form-check-label" for="locationAddressKindPublic">This is a public place</label>
            </div>
            <div class="form-text">Choosing "a public place" lets anybody who opens the event see a map of it, and puts its exact map position into calendar files and search-engine data. Do not choose it for somebody's home: that would show their home on a map. If you change the address, map position or what3words, this goes back to "someone's home": choose again.</div>
        </div>
        <?php // 🏠 #1113: the choice above is about THE PLACE it was made for. When the
              //    address, position or what3words is changed, it goes back to "home",
              //    so a new home is never published by a radio button nobody touched.
              //    Printed once, and listens on the document, because this form is
              //    drawn twice on the page. Values set by the "look up" button are
              //    worked out FROM the address and fire no event, so they do not
              //    reset it; the venue fills below say so themselves. ?>
        <script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
        (function () {
            if (window.portalPlaceKindBound === true) { return; }
            window.portalPlaceKindBound = true;
            var fields = ['locationAddress', 'locationGeoLat', 'locationGeoLng', 'locationW3W'];
            document.addEventListener('input', function (e) {
                if (fields.indexOf(e.target.name) === -1 || !e.target.form) { return; }
                var home = e.target.form.querySelector('input[name="locationAddressKind"][value="home"]');
                if (home !== null) { home.checked = true; }
            });
        })();
        </script>
    </div>

    <div class="col-12 col-md-3">
        <label class="form-label">Phone</label>
        <input type="tel" class="form-control" name="locationPhone"
               value="<?php echo htmlspecialchars($ev['locationPhone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
    </div>

    <div class="col-12 col-md-3">
        <label class="form-label">Email</label>
        <input type="email" class="form-control" name="locationEmail"
               value="<?php echo htmlspecialchars($ev['locationEmail'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
    </div>

    <?php
    require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-input.php';
    portal_location_input([
        'values' => [
            'lat' => $ev['locationGeoLat'] ?? '',
            'lng' => $ev['locationGeoLng'] ?? '',
            'w3w' => $ev['locationW3W'] ?? '',
        ],
        'names' => ['lat' => 'locationGeoLat', 'lng' => 'locationGeoLng', 'w3w' => 'locationW3W'],
        'showAddress'         => false,
        'lookup'              => true,
        'lookupAddressField'  => 'locationAddress',
        'w3wSuggest'          => true,
        // 🏠 D-183: the button sends what the radio pair above says.
        'addressKind'                 => 'home',
        'addressKindPublicWhenTicked' => 'locationAddressKind',
    ]);
    // 📍 The script behind the look-up button and the what3words suggestions (it
    //    was loaded by nothing on this page, so the button did nothing). Prints once.
    require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-lookup-assets.php';
    portal_location_lookup_assets(\Portal\Core\App::cspNonce());
    ?>

    <!-- 🏢 Organisation -->
    <div class="col-12 mt-4">
        <h6 class="text-muted text-uppercase"><i class="fa-solid fa-building me-1"></i> Organisation</h6>
        <hr class="mt-0">
    </div>

    <div class="col-12 col-md-6">
        <label class="form-label">Host Organisation</label>
        <input type="text" class="form-control" name="hostOrgName"
               value="<?php echo htmlspecialchars($ev['hostOrgName'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
    </div>

    <div class="col-12 col-md-6">
        <label class="form-label">Partner Organisations (comma-separated)</label>
        <?php
        $partnersStr = '';
        if (isset($ev['partnerOrgs']) === true && $ev['partnerOrgs'] !== null) {
            $partnerArr = json_decode($ev['partnerOrgs'], true);
            if (is_array($partnerArr) === true) {
                $partnersStr = implode(', ', $partnerArr);
            }
        }
        ?>
        <input type="text" class="form-control" name="partnerOrgs"
               value="<?php echo htmlspecialchars($partnersStr, ENT_QUOTES, 'UTF-8'); ?>">
    </div>

    <!-- 🖼️ Images -->
    <div class="col-12 mt-4">
        <h6 class="text-muted text-uppercase"><i class="fa-solid fa-image me-1"></i> Images</h6>
        <hr class="mt-0">
    </div>

    <div class="col-12 col-md-4">
        <label class="form-label">Hero Image</label>
        <input type="file" class="form-control" name="heroImage" accept="image/*">
        <?php if (isset($ev['heroImage']) === true && $ev['heroImage'] !== null && $ev['heroImage'] !== ''): ?>
            <small class="text-muted">Current: <?php echo htmlspecialchars($ev['heroImage'], ENT_QUOTES, 'UTF-8'); ?></small>
        <?php endif; ?>
    </div>

    <div class="col-12 col-md-4">
        <label class="form-label">Poster Image</label>
        <input type="file" class="form-control" name="posterImage" accept="image/*,.pdf">
        <?php if (isset($ev['posterImage']) === true && $ev['posterImage'] !== null && $ev['posterImage'] !== ''): ?>
            <small class="text-muted">Current: <?php echo htmlspecialchars($ev['posterImage'], ENT_QUOTES, 'UTF-8'); ?></small>
        <?php endif; ?>
    </div>

    <div class="col-12 col-md-4">
        <label class="form-label">Profile Image</label>
        <input type="file" class="form-control" name="profileImage" accept="image/*">
        <?php if (isset($ev['profileImage']) === true && $ev['profileImage'] !== null && $ev['profileImage'] !== ''): ?>
            <small class="text-muted">Current: <?php echo htmlspecialchars($ev['profileImage'], ENT_QUOTES, 'UTF-8'); ?></small>
        <?php endif; ?>
    </div>

    <!-- 📝 Registration -->
    <?php
    // The sign-up form for the event (/calendar/event/register). There was no
    // way to switch it on from any page. The hidden `registrationFields`
    // marker tells the handler these boxes were drawn (#677): a post without
    // it leaves the three stored values alone. Both times are readings on the
    // event's own clock, re-shaped for the box and never read as moments.
    $regSuffix = $isEdit ? 'edit' : 'new';
    $regBox = static fn (string $key): string => isset($ev[$key]) === true && is_string($ev[$key]) === true
        ? $clockForBox($ev[$key])
        : '';
    ?>
    <div class="col-12 mt-4">
        <h6 class="text-muted text-uppercase"><i class="fa-solid fa-user-plus me-1"></i> Registration</h6>
        <hr class="mt-0">
        <input type="hidden" name="registrationFields" value="1">
        <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="registrationEnabled" value="1" id="registrationEnabled-<?php echo $regSuffix; ?>"
                   <?php echo (int) ($ev['registrationEnabled'] ?? 0) === 1 ? 'checked' : ''; ?>>
            <label class="form-check-label" for="registrationEnabled-<?php echo $regSuffix; ?>">People can register for this event</label>
        </div>
        <div class="row g-2">
            <div class="col-12 col-md-4">
                <label class="form-label small" for="registrationOpensAt-<?php echo $regSuffix; ?>">Registration opens (optional)</label>
                <input type="datetime-local" class="form-control" name="registrationOpensAt" id="registrationOpensAt-<?php echo $regSuffix; ?>"
                       value="<?php echo htmlspecialchars($regBox('registrationOpensAt'), ENT_QUOTES, 'UTF-8'); ?>">
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label small" for="registrationClosesAt-<?php echo $regSuffix; ?>">Registration closes (optional)</label>
                <input type="datetime-local" class="form-control" name="registrationClosesAt" id="registrationClosesAt-<?php echo $regSuffix; ?>"
                       value="<?php echo htmlspecialchars($regBox('registrationClosesAt'), ENT_QUOTES, 'UTF-8'); ?>">
            </div>
        </div>
        <p class="small text-secondary mt-2 mb-0">
            The registration form asks for personal details, including date of birth and medical notes. For a public
            event anybody can fill it in; otherwise only people who can see the event. Times are in the event's time
            zone.<?php if ($isEdit === false): ?> If the event repeats, this applies to the first date only.<?php endif; ?>
        </p>
    </div>

    <!-- 📊 Visibility -->
    <div class="col-12 mt-4">
        <h6 class="text-muted text-uppercase"><i class="fa-solid fa-eye me-1"></i> Visibility</h6>
        <hr class="mt-0">
    </div>

    <div class="col-12">
        <div class="form-check form-check-inline">
            <?php
            // 👁️ D-079 (the owner, 7 November 2026): a NEW event starts members-only, so the box
            //    is ticked only when the event's own value is 1. It used to be ticked whenever the
            //    value was MISSING, which is exactly the new-event form ($ev is empty there; an edit
            //    is drawn from the stored row, where the value is always present).
            ?>
            <input class="form-check-input" type="checkbox" name="isPublic" value="1" id="isPublic-<?php echo $isEdit ? 'edit' : 'new'; ?>"
                   <?php echo (isset($ev['isPublic']) === true && ((string) $ev['isPublic'] === '1')) ? 'checked' : ''; ?>>
            <label class="form-check-label" for="isPublic-<?php echo $isEdit ? 'edit' : 'new'; ?>">Public (visible on calendar)</label>
        </div>
        <div class="form-check form-check-inline">
            <input class="form-check-input" type="checkbox" name="isFeatured" value="1" id="isFeatured-<?php echo $isEdit ? 'edit' : 'new'; ?>"
                   <?php echo (isset($ev['isFeatured']) === true && ($ev['isFeatured'] === '1' || (int) $ev['isFeatured'] === 1)) ? 'checked' : ''; ?>>
            <label class="form-check-label" for="isFeatured-<?php echo $isEdit ? 'edit' : 'new'; ?>">Featured</label>
        </div>
    </div>

    <?php
    // 🌐 THE PUBLIC WEBSITE (#493 package P1; D-057, D-077, D-078). Separate
    //    from "Public (visible on calendar)" above, on purpose: that box is
    //    about the portal's own calendar; this one is about the organisation's
    //    public website (the public door its own website reads from, the sitemap and the search-engine markup on the event's page), which
    //    anybody on the internet can read. An event needs BOTH to get there.
    //
    //    WHO MAY CHANGE IT is `PublicWebsite::mayPublish()` — the ONE answer,
    //    asked again by the handler, so this page never draws a control the
    //    handler would refuse. Somebody who may not is shown the state as
    //    WORDS and given no control at all, so their ordinary Save sends none
    //    of these fields and the handler leaves them exactly as they are
    //    (#677: ask whether a field ARRIVED).
    //
    //    WHY NO `disabled` CONTROL: a disabled control is not submitted, and an
    //    unticked box is not submitted either, so the handler could not tell
    //    "left alone" from "switched off". The hidden `websiteFields` marker
    //    beside the real controls is what tells it the box was on the page.
    //    For the same reason the switch is NOT greyed out for a members-only
    //    event: the sentence under it says it will not show, instead.
    $websiteIdSuffix = $isEdit ? 'edit' : 'new';
    $websiteMay      = \Portal\Core\PublicWebsite::mayPublish($mysqli, (int) ($_SESSION['user_id'] ?? 0), Site::id());
    $websiteOn       = (int) ($ev['showOnWebsite'] ?? 0) === 1;
    $websiteFrom     = substr((string) ($ev['websiteFrom'] ?? ''), 0, 10);
    $websiteUntil    = substr((string) ($ev['websiteUntil'] ?? ''), 0, 10);
    ?>
    <div class="col-12 mt-2">
        <div class="border rounded p-3">
            <p class="fw-semibold mb-2"><i class="fa-solid fa-globe me-1"></i> The organisation's public website</p>
            <?php if ($websiteMay === true): ?>
                <input type="hidden" name="websiteFields" value="1">
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" name="showOnWebsite" value="1" id="showOnWebsite-<?php echo $websiteIdSuffix; ?>"
                           aria-describedby="showOnWebsite-help-<?php echo $websiteIdSuffix; ?>"<?php echo $websiteOn === true ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="showOnWebsite-<?php echo $websiteIdSuffix; ?>">Show on the public website</label>
                </div>
                <div class="row g-2">
                    <div class="col-12 col-sm-6">
                        <label class="form-label small" for="websiteFrom-<?php echo $websiteIdSuffix; ?>">From (optional)</label>
                        <input type="date" class="form-control" name="websiteFrom" id="websiteFrom-<?php echo $websiteIdSuffix; ?>"
                               value="<?php echo htmlspecialchars($websiteFrom, ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label small" for="websiteUntil-<?php echo $websiteIdSuffix; ?>">Until (optional)</label>
                        <input type="date" class="form-control" name="websiteUntil" id="websiteUntil-<?php echo $websiteIdSuffix; ?>"
                               value="<?php echo htmlspecialchars($websiteUntil, ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>
                <?php
                // 🌐 #493 P1, round 3 of the check: this used to open "Nothing goes on
                //    the public website until this is ticked" — untrue on the one screen
                //    where the decision is made, because an own event's page followed the
                //    "Public" box ALONE. So it names what the switch governs, exactly as
                //    api-spec.json's `showOnWebsite` does. D-089 (#850) added the
                //    search-engine markup on the event's page to that list; the page
                //    itself still follows "Public". #493's public door joined this
                //    list in package P4b, here, in help/calendar.php and in
                //    api-spec.json's showOnWebsite — change all three together.
                ?>
                <p class="small text-secondary mt-2 mb-0" id="showOnWebsite-help-<?php echo $websiteIdSuffix; ?>">
                    This decides whether the event goes on the organisation's public website: the public door its own
                    website reads events from (once switched on, on Admin, Public website), the sitemap, and what the event's page tells search engines. Nothing goes there until this is ticked, and it shows there only while it is
                    ticked, the event is also marked "Public" above, and today is between the two dates (both days
                    included; an empty date means no limit). The dates follow this organisation's calendar. Taking it
                    off can take up to an hour to reach every copy, and a copy somebody has already taken cannot be
                    pulled back. The portal's own pages (the event's page, the calendar a signed-out visitor sees and
                    the calendar feed people subscribe to) follow the "Public" box above, not this one.
                </p>
                <?php
                // 🔁 #847, D-159 (the owner, 12 November 2026): a repeating
                //    series keeps ONE fixed website window — the two dates
                //    typed here are copied onto every date the repeat makes
                //    (save.php's create INSERT lists the three columns, and the
                //    repeat copies take that row's columns). D-159 keeps that
                //    for the first install and asks that the form SAY so;
                //    storing the window relative to each date is #1016.
                //    Shown on the NEW-event form only, because a series is made
                //    only there: editing one date later changes that date alone.
                //
                //    WHAT THE WINDOW REALLY DOES, and the second sentence must
                //    say it (round 1 of #847's check): it is judged against
                //    TODAY, not against each date's own day
                //    (`EventVisibility::where()` in "website" mode: "today is
                //    inside the dates"), and the public door lists every date
                //    still to come with no look-ahead limit. So while today is
                //    inside the window EVERY date still to come is listed, the
                //    ones after the Until date included, and once the Until date
                //    has passed NONE is — a later date comes off the website
                //    before its day. A first version said such a window "keeps
                //    that date off the website", which is untrue for every day
                //    the window is open. The bracket (round 2 of the check) is
                //    there because "every date" over-claimed: the door lists
                //    only `published` rows with both boxes ticked, and it gives
                //    a website a limited number at a time. ROUND 3: the bracket
                //    named one default (20), which is the two raw feeds' only:
                //    the framed page (`PublicDoor::PAGE_DEFAULT_LIMIT`) and the
                //    pasted script (`public-door.js`) show 10 unless told more.
                //    So it names only the ceiling, read from
                //    `PublicDoor::MAX_LIMIT` (never typed here), and says the
                //    default is lower; section W drives every default.
                //    The words AND that behaviour are pinned by section W of
                //    tools/series-suggestion-host-selftest.php.
                if ($isEdit === false): ?>
                    <p class="small text-secondary mt-2 mb-0" id="websiteSeries-help-<?php echo $websiteIdSuffix; ?>">
                        If this event repeats (see Repeats above), the same From and Until dates apply to every date in
                        the series: they are not worked out again for each date. While today is between the two dates,
                        every date of the series still to come is on the website, including those after the Until date;
                        once the Until date has passed, none of them is, so a later date comes off the website before its
                        day. (A date you later make a draft, cancel or untick on its own is not shown, and a website is
                        given at most <?php echo (int) \Portal\Core\PublicDoor::MAX_LIMIT; ?> dates at a time, and fewer
                        unless it asks for more.) Leave both empty for no date limit, or edit a single date afterwards to
                        give it dates of its own.
                    </p>
                <?php endif; ?>
            <?php else: ?>
                <p class="mb-1"><?php
                    // The SWITCH's state, said as the switch: "Shown on the public website"
                    // was untrue whenever the dates or the "Public" box kept it off (#493
                    // P1, round 3). The dates follow in brackets.
                    echo $websiteOn === true ? 'Ticked to show on the public website' : 'Not ticked to show on the public website'; ?><?php
                    if ($websiteFrom !== '' || $websiteUntil !== '') {
                        echo htmlspecialchars(' (from ' . ($websiteFrom !== '' ? $websiteFrom : 'any day') . ' until '
                            . ($websiteUntil !== '' ? $websiteUntil : 'any day') . ')', ENT_QUOTES, 'UTF-8');
                    }
                ?>.</p>
                <p class="small text-secondary mb-0">Only an administrator of this organisation, or somebody given
                    "Choose what appears on the public website" on the Roles page, can change this. Saving this form leaves it as it is.</p>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($hasVenueCheck === true): ?>
    <!-- 🏛️ Venue Bookings (#429, #436) Surface A — venue/room picker +
         "is it booked?" advisory check. #436: venueID/roomID are now
         PERSISTED (save.php writes them, site+venue scoped, silently NULL
         on anything invalid) — they also still drive the client-side fetch
         below and Surface B's post-save flash check. -->
    <div class="col-12 mt-4">
        <h6 class="text-muted text-uppercase"><i class="fa-solid fa-building-columns me-1"></i>
            <?php echo htmlspecialchars(I18n::t('venues.check.heading'), ENT_QUOTES, 'UTF-8'); ?>
        </h6>
        <hr class="mt-0">
    </div>

    <div class="col-12 col-md-6">
        <label class="form-label" for="venueCheckSelect-<?php echo $isEdit ? 'edit' : 'new'; ?>">
            <?php echo htmlspecialchars(I18n::t('venues.check.select_label'), ENT_QUOTES, 'UTF-8'); ?>
        </label>
        <select class="form-select" name="venueID" id="venueCheckSelect-<?php echo $isEdit ? 'edit' : 'new'; ?>">
            <option value="0"><?php echo htmlspecialchars(I18n::t('venues.check.select_placeholder'), ENT_QUOTES, 'UTF-8'); ?></option>
            <?php foreach ($venueOptions as $v): ?>
                <option value="<?php echo (int) $v['venueID']; ?>"
                    data-venue-name="<?php echo htmlspecialchars((string) $v['venueName'], ENT_QUOTES, 'UTF-8'); ?>"
                    data-venue-address="<?php echo htmlspecialchars(implode("\n", array_filter(array_map(
                        static fn (string $part): string => trim((string) ($v[$part] ?? '')),
                        ['addressLine1', 'addressLine2', 'city', 'postcode']
                    ), static fn (string $part): bool => $part !== '')), ENT_QUOTES, 'UTF-8'); ?>"
                    <?php echo ($selectedVenueId === (int) $v['venueID']) ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars((string) $v['venueName'], ENT_QUOTES, 'UTF-8'); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <div class="form-text"><?php echo htmlspecialchars(I18n::t('venues.check.help_text'), ENT_QUOTES, 'UTF-8'); ?></div>
    </div>

    <?php
        // 🚪 #436 — room options for the INITIALLY selected venue only;
        // JS repopulates roomsByVenue[...] client-side on venue change.
        // Disabled (never hidden — Open Question 6) when the chosen venue
        // has no rooms: stable layout, roomID NULL = whole venue (mirrors
        // tblVenueBookings.roomID's own semantics).
        $initialRooms = $venueRoomOptions[$selectedVenueId] ?? [];
    ?>
    <div class="col-12 col-md-6">
        <label class="form-label" for="venueRoomSelect-<?php echo $isEdit ? 'edit' : 'new'; ?>">
            <?php echo htmlspecialchars(I18n::t('venues.check.room_label'), ENT_QUOTES, 'UTF-8'); ?>
        </label>
        <select class="form-select" name="roomID" id="venueRoomSelect-<?php echo $isEdit ? 'edit' : 'new'; ?>"
            <?php echo (count($initialRooms) === 0) ? 'disabled' : ''; ?>>
            <option value="0"><?php echo htmlspecialchars(I18n::t('venues.check.room_placeholder'), ENT_QUOTES, 'UTF-8'); ?></option>
            <?php foreach ($initialRooms as $r): ?>
                <option value="<?php echo (int) $r['roomID']; ?>"
                    <?php echo ($selectedRoomId === (int) $r['roomID']) ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars((string) $r['roomName'], ENT_QUOTES, 'UTF-8'); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <div class="form-text"><?php echo htmlspecialchars(I18n::t('venues.check.room_help'), ENT_QUOTES, 'UTF-8'); ?></div>
    </div>

    <div class="col-12">
        <div id="venueCheckAlert-<?php echo $isEdit ? 'edit' : 'new'; ?>" class="alert d-none mb-0 w-100" role="status" aria-live="polite"></div>
    </div>

    <script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
    (function () {
        // 🏛️ Choosing a known venue name from the suggestions picks that venue in the list below
        //    and fills the address box when it is EMPTY (never over what somebody typed). The
        //    venue list's own change handling (rooms, the "is it booked?" check) then runs as if
        //    the person had picked it there. A name that matches nothing changes nothing.
        var suffix = <?php echo json_encode($isEdit ? 'edit' : 'new'); ?>;
        var nameBox = document.getElementById('locationName-' + suffix);
        var picker = document.getElementById('venueCheckSelect-' + suffix);
        if (nameBox === null || picker === null) { return; }
        var form = nameBox.closest('form');
        nameBox.addEventListener('change', function () {
            var typed = nameBox.value.trim().toLowerCase();
            if (typed === '') { return; }
            for (var i = 0; i < picker.options.length; i++) {
                var option = picker.options[i];
                var known = (option.getAttribute('data-venue-name') || '').trim().toLowerCase();
                if (known === '' || known !== typed) { continue; }
                picker.value = option.value;
                picker.dispatchEvent(new Event('change', { bubbles: true }));
                var address = form !== null ? form.querySelector('[name="locationAddress"]') : null;
                if (address !== null && address.value.trim() === '') {
                    address.value = option.getAttribute('data-venue-address') || '';
                    address.dispatchEvent(new Event('input', { bubbles: true }));
                }
                return;
            }
        });
    })();
    </script>

    <script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
    (function () {
        // 🏛️ Venue Bookings (#429, #436) Surface A — venue→room cascade +
        // debounced "is it booked?" check. Silent no-op on ANY failure
        // (network error, app disabled, aborted request) — this is a
        // pre-save advisory, it must never block or interfere with the
        // form itself (venueID/roomID persistence happens server-side in
        // save.php, independent of whether this check ever runs).
        var idSuffix   = <?php echo json_encode($isEdit ? 'edit' : 'new'); ?>;
        var select     = document.getElementById('venueCheckSelect-' + idSuffix);
        var roomSelect = document.getElementById('venueRoomSelect-' + idSuffix);
        var alertBox   = document.getElementById('venueCheckAlert-' + idSuffix);
        if (select === null || alertBox === null) { return; }

        var form = select.closest('form');
        if (form === null) { return; }

        var startInput = form.querySelector('[name="startDateTime"]');
        var endInput   = form.querySelector('[name="endDateTime"]');
        var tzInput    = form.querySelector('[name="timezone"]');

        // 🚪 #436 — venueID => [{roomID, roomName}, …] active-room map,
        // used to rebuild the room <select> client-side on venue change.
        // JSON_HEX_TAG belt-and-braces even though this sits inside a
        // <script> block and roomName already goes through
        // htmlspecialchars() server-side wherever it's rendered as HTML.
        var roomsByVenue = <?php echo json_encode($venueRoomOptions, JSON_HEX_TAG); ?>;
        var roomPlaceholder = <?php echo json_encode(I18n::t('venues.check.room_placeholder')); ?>;

        var debounceTimer   = null;
        var currentController = null;

        function hideAlert() {
            alertBox.classList.add('d-none');
            alertBox.classList.remove('alert-danger', 'alert-warning', 'alert-success');
            alertBox.textContent = '';
        }

        // 🚪 #436 — rebuild the room <select> for the given venue. Uses
        // createElement/textContent only (never innerHTML) since
        // roomName is user-authored. preselectRoomId lets the initial
        // page-load call restore the edit-mode selection; subsequent
        // (user-driven) venue changes always reset to "whole venue".
        function rebuildRoomOptions(venueId, preselectRoomId) {
            if (roomSelect === null) { return; }
            while (roomSelect.firstChild) {
                roomSelect.removeChild(roomSelect.firstChild);
            }
            var placeholderOpt = document.createElement('option');
            placeholderOpt.value = '0';
            placeholderOpt.textContent = roomPlaceholder;
            roomSelect.appendChild(placeholderOpt);

            var rooms = roomsByVenue[String(venueId)] || [];
            for (var i = 0; i < rooms.length; i++) {
                var opt = document.createElement('option');
                opt.value = String(rooms[i].roomID);
                opt.textContent = rooms[i].roomName;
                if (preselectRoomId > 0 && rooms[i].roomID === preselectRoomId) {
                    opt.selected = true;
                }
                roomSelect.appendChild(opt);
            }
            roomSelect.disabled = rooms.length === 0;
        }

        function runCheck() {
            var venueId  = parseInt(select.value, 10) || 0;
            var roomId   = (roomSelect !== null) ? (parseInt(roomSelect.value, 10) || 0) : 0;
            var startVal = startInput !== null ? startInput.value : '';
            if (venueId <= 0 || startVal === '') {
                hideAlert();
                return;
            }

            // 🐛 #436 fix — check.php reads start/end/tz (its documented
            // contract); this JS previously sent startDateTime/endDateTime/
            // timezone, so `start` always arrived empty, every check 400'd,
            // and the .catch() below silently hid the alert. Every live
            // check was dead until this fix.
            var params = new URLSearchParams();
            params.set('venueID', String(venueId));
            if (roomId > 0) {
                params.set('roomID', String(roomId));
            }
            params.set('start', startVal);
            if (endInput !== null && endInput.value !== '') {
                params.set('end', endInput.value);
            }
            if (tzInput !== null && tzInput.value !== '') {
                params.set('tz', tzInput.value);
            }

            if (currentController !== null && typeof currentController.abort === 'function') {
                currentController.abort();
            }
            currentController = (typeof AbortController !== 'undefined') ? new AbortController() : null;

            fetch('<?php echo Router::urlForScript('api/venues/check'); ?>?' + params.toString(), {
                method: 'GET',
                credentials: 'same-origin',
                signal: currentController !== null ? currentController.signal : undefined
            }).then(function (resp) {
                if (resp.ok === false) {
                    throw new Error('venue check failed');
                }
                return resp.json();
            }).then(function (data) {
                var message = (data && typeof data.message === 'string') ? data.message : '';
                if (message === '') {
                    hideAlert();
                    return;
                }
                var severity = (data && typeof data.severity === 'string') ? data.severity : 'warning';
                var cssClass = 'alert-warning';
                if (severity === 'success') { cssClass = 'alert-success'; }
                else if (severity === 'danger') { cssClass = 'alert-danger'; }

                alertBox.classList.remove('d-none', 'alert-danger', 'alert-warning', 'alert-success');
                alertBox.classList.add(cssClass);
                // 🛡️ Assigned via the safe DOM text property only, never the
                // unsafe HTML-parsing one — defence in depth even though the
                // message is server-built.
                alertBox.textContent = message;
            }).catch(function () {
                hideAlert();
            });
        }

        function scheduleCheck() {
            if (debounceTimer !== null) {
                window.clearTimeout(debounceTimer);
            }
            debounceTimer = window.setTimeout(runCheck, 500);
        }

        select.addEventListener('change', function () {
            // 🚪 #436 — a user-driven venue change always resets the room
            // to "whole venue" (a room from the PREVIOUS venue would be
            // meaningless against the new one).
            rebuildRoomOptions(parseInt(select.value, 10) || 0, 0);
            // Choosing a venue fills in the place, but only into boxes that
            // are empty: nothing somebody typed is replaced.
            var chosen = select.options[select.selectedIndex];
            var nameBox = form.querySelector('[name="locationName"]');
            var addressBox = form.querySelector('[name="locationAddress"]');
            if (chosen !== undefined && chosen.dataset.venueName) {
                if (nameBox !== null && nameBox.value.trim() === '') { nameBox.value = chosen.dataset.venueName; }
                if (addressBox !== null && addressBox.value.trim() === '') {
                    addressBox.value = chosen.dataset.venueAddress || '';
                    addressBox.dispatchEvent(new Event('input', { bubbles: true }));
                }
            }
            scheduleCheck();
        });
        if (roomSelect  !== null) { roomSelect.addEventListener('change', scheduleCheck); }
        if (startInput  !== null) { startInput.addEventListener('change', scheduleCheck); }
        if (endInput    !== null) { endInput.addEventListener('change', scheduleCheck); }
        if (tzInput     !== null) { tzInput.addEventListener('change', scheduleCheck); }
    })();
    </script>
    <?php endif; ?>
</div>
