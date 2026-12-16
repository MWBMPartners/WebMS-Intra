<?php
// Path: public_html/calendar/views/month.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — Month View Partial 📅
 * -----------------------------------------------------------------------------
 * Standard 7-column calendar grid for the cursor's month. Each cell shows
 * the date number, an optional "today" badge, and up to N event pills.
 * Days outside the active month are dimmed but still rendered so the grid
 * is always a clean 5 or 6 rows.
 *
 * Receives from the router:
 *   $events, $cursor, $rangeStart, $rangeEnd
 *
 * @package   Portal\Calendar
 * @license   All Rights Reserved
 * @version   0.11.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

// 🗂️ Index events by their start date so we can place them in cells
$byDate = [];
// 🕰️ #777 part two. `startDateTime`/`endDateTime` are readings on the EVENT's
//    own clock. `new DateTimeImmutable()` of them used PHP's default zone, and
//    on the morning the clocks go forward a reading inside the missing hour
//    was moved an hour on -- in a zone that skips 23:00 (America/Nuuk) onto
//    the NEXT DAY, so the event sat in the wrong cell. `wallClockReading()`
//    gives an object that cannot move, and `modify('+1 day')` on it is the
//    same clock time on the next calendar day. Only `format()` and comparisons
//    with OTHER readings are done with it below -- never a real "now".
//
// #806: the walk below USED to step from the start READING while it was
// still `<=` the end READING -- comparing a time of day as well as a date, so
// an event from 06-01 10:00 to 06-03 09:00 reached 06-03 10:00, which is after
// 09:00, and its LAST DAY was left out of the grid. I18n::wallClockDays()
// compares DATES, and is the one place the days an event covers are decided
// (the year view and the attendance register ask it too). The window keeps
// the walk to what the grid can show: up to six padding days fall either side
// of the month, so a week either side is enough, and an event that ends years
// away costs a handful of steps rather than one per day.
$monthWindowFrom = $cursor->modify('first day of this month')->modify('-7 days')->format('Y-m-d');
$monthWindowTo   = $cursor->modify('last day of this month')->modify('+7 days')->format('Y-m-d');
foreach ($events as $ev) {
    $evDays = \Portal\Core\I18n::wallClockDays(
        (string) $ev['startDateTime'],
        $ev['endDateTime'] !== null ? (string) $ev['endDateTime'] : null,
        $monthWindowFrom,
        $monthWindowTo
    );
    // Multi-day events appear on every day they overlap with the visible month
    foreach ($evDays as $k) {
        if (isset($byDate[$k]) === false) {
            $byDate[$k] = [];
        }
        $byDate[$k][] = $ev;
    }
}

// 🗓️ Compute grid bounds: pad to the previous Monday and the following Sunday
$firstOfMonth = $cursor->modify('first day of this month')->setTime(0, 0, 0);
$lastOfMonth  = $cursor->modify('last day of this month')->setTime(0, 0, 0);

$leadDays = ((int) $firstOfMonth->format('N')) - 1;   // Mon=0..Sun=6
$gridStart = $firstOfMonth->modify('-' . $leadDays . ' days');

$trailDays = 7 - ((int) $lastOfMonth->format('N'));
$gridEnd   = $lastOfMonth->modify('+' . $trailDays . ' days');

// 🚨 A DAY IS NOT ALWAYS 86,400 SECONDS, AND THIS DROPPED ONE FROM THE GRID.
//    Dividing the span by 86400 counts EXACT days; a calendar grid wants
//    CALENDAR days, and on the night the clocks go forward a day is 23 hours.
//    Measured: March 2026 rendered 41 cells where it needs 42, in Europe/London
//    and America/New_York alike — the last day of the grid simply was not
//    drawn. October was unaffected, because a 25-hour day rounds the other way
//    and the integer division swallows it.
//
//    `diff()->days` counts whole calendar days between two zone-aware moments,
//    which is the question actually being asked. This is #549's mistake 3:
//    "anything adding 86,400 seconds to get tomorrow, or dividing a span by
//    86,400 to count days, is wrong twice a year."
$totalCells = (int) $gridStart->diff($gridEnd)->days + 1;

$weekdayHeader = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

$eventColor = static function (array $ev): string {
    $c = (string) ($ev['categoryColor'] ?? '');
    if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) === 1) {
        return $c;
    }
    return 'var(--portal-primary)';
};

$today = (new DateTimeImmutable('today'))->format('Y-m-d');

// 📱 Under 576px the cells are too narrow for a name, so each shows dots and
//    is one link that selects the day; the selected day's events are listed
//    under the grid. No script: the selected day IS the page's `date`.
require_once __DIR__ . DIRECTORY_SEPARATOR . '_phone_list.php';
$selectedDay = $cursor->format('Y-m-d');

// 🏛️ Venue Bookings (#429) — $venueOverlay is set by the router ([] when
// the app is disabled/absent/throwing). Only require the strip renderer
// when there is actually something to show, so a disabled/empty overlay
// never emits so much as the scoped CSS (byte-identical output).
$hasVenueOverlay = count($venueOverlay ?? []) > 0;
if ($hasVenueOverlay === true) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . '_venue_strip.php';
}
?>

<div class="portal-cal-month">
    <div class="portal-cal-month-head">
        <?php foreach ($weekdayHeader as $w): ?>
            <div class="portal-cal-month-headcell"><?php echo $esc($w); ?></div>
        <?php endforeach; ?>
    </div>

    <div class="portal-cal-month-grid">
        <?php
        $d = $gridStart;
        for ($i = 0; $i < $totalCells; $i++) {
            $k = $d->format('Y-m-d');
            $inMonth   = $d->format('Y-m') === $cursor->format('Y-m');
            $isToday   = $k === $today;
            $dayEvents = $byDate[$k] ?? [];
            $classes   = ['portal-cal-month-cell'];
            if ($inMonth === false) { $classes[] = 'is-outside'; }
            if ($isToday === true)  { $classes[] = 'is-today'; }
            if ($k === $selectedDay) { $classes[] = 'is-selected'; }
            $dayCount = count($dayEvents);
            $tapWords = $d->format('l j F') . ': '
                . ($dayCount === 0 ? 'nothing on' : $dayCount . ($dayCount === 1 ? ' event' : ' events'));
        ?>
            <div class="<?php echo implode(' ', $classes); ?>">
                <a class="portal-cal-month-tap d-sm-none" data-layout-phone="show"
                   href="<?php echo $esc($urlFor(['date' => $k]) . '#cal-day-list'); ?>"
                   aria-label="<?php echo $esc($tapWords); ?>">
                    <span class="portal-cal-month-tap-day"><?php echo $esc($d->format('j')); ?></span>
                    <span class="portal-cal-month-dots" aria-hidden="true"><?php echo str_repeat('<i></i>', min(3, $dayCount)); ?></span>
                </a>
                <div class="portal-cal-month-cell-head">
                    <a class="portal-cal-month-cell-date"
                       href="<?php echo htmlspecialchars(\Portal\Core\Site::url('calendar'), ENT_QUOTES, 'UTF-8'); ?>?view=day&amp;date=<?php echo $esc($k); ?>"
                       title="View this day">
                        <?php echo $esc($d->format('j')); ?>
                    </a>
                    <?php if ($isToday === true): ?>
                        <span class="badge bg-primary ms-1">Today</span>
                    <?php endif; ?>
                    <?php if ($hasVenueOverlay === true): ?>
                        <?php echo render_venue_strip($venueOverlay[$k] ?? []); ?>
                    <?php endif; ?>
                </div>

                <?php
                // Show up to 3 events, then a "+ N more" link to the day view.
                $maxEvents = 3;
                $count = count($dayEvents);
                $shown = array_slice($dayEvents, 0, $maxEvents);
                foreach ($shown as $ev):
                    // #777: a reading, printed as it is -- see the bucketing above.
                    $evStart = \Portal\Core\I18n::wallClockReading((string) $ev['startDateTime']);
                    $isAllDay = (int) ($ev['isAllDay'] ?? 0) === 1;
                    // A timed event over several days shows its start time on
                    // its first day only; printing "19:00" on the third day of
                    // a weekend away said it began at 19:00 that day.
                    $continues  = $k !== substr((string) $ev['startDateTime'], 0, 10);
                    $statusWord = $eventStatusWord($ev);
                    ?>
                    <a class="portal-cal-month-pill"
                       href="<?php echo htmlspecialchars(\Portal\Core\Site::url('calendar/event'), ENT_QUOTES, 'UTF-8'); ?>?slug=<?php echo $esc((string) $ev['eventSlug']); ?>"
                       style="--ev-color: <?php echo $esc($eventColor($ev)); ?>;"
                       title="<?php echo $esc((string) $ev['eventName']); ?>">
                        <?php if ($isAllDay === false && $continues === false): ?>
                            <span class="portal-cal-month-pill-time"><?php echo $esc((string) $evStart?->format('H:i')); ?></span>
                        <?php endif; ?>
                        <span class="portal-cal-month-pill-name">
                            <?php if ($statusWord !== ''): ?>
                                <s><?php echo $esc((string) $ev['eventName']); ?></s>
                                <span class="badge <?php echo $statusWord === 'Cancelled' ? 'bg-danger' : 'bg-warning text-dark'; ?>"><?php echo $esc($statusWord); ?></span>
                            <?php else: ?>
                                <?php echo $esc((string) $ev['eventName']); ?>
                            <?php endif; ?>
                            <?php if ($isAllDay === false && $continues === true): ?>
                                <span class="text-muted">(continues)</span>
                            <?php endif; ?>
                        </span>
                    </a>
                <?php endforeach; ?>

                <?php if ($count > $maxEvents): ?>
                    <a class="portal-cal-month-more small"
                       href="<?php echo htmlspecialchars(\Portal\Core\Site::url('calendar'), ENT_QUOTES, 'UTF-8'); ?>?view=day&amp;date=<?php echo $esc($k); ?>">
                        + <?php echo (int) ($count - $maxEvents); ?> more
                    </a>
                <?php endif; ?>
            </div>
        <?php
            $d = $d->modify('+1 day');
        }
        ?>
    </div>
</div>

<section class="portal-cal-month-agenda d-sm-none mt-3" id="cal-day-list" data-layout-phone="show" aria-live="polite">
    <h3 class="h6 mb-2"><?php echo $esc($cursor->format('l j F')); ?></h3>
    <?php echo render_phone_day_list($byDate[$selectedDay] ?? [], $selectedDay); ?>
</section>
