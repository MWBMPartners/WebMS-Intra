<?php
// Path: public_html/calendar/views/_day_columns.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — Hour-timeline grid renderer 🕒
 * -----------------------------------------------------------------------------
 * Shared by day / week / weekdays / weekend views. Renders a vertical hour
 * timeline (00:00 → 24:00) with one column per day; events are positioned
 * absolutely inside their column at the correct hour and span their duration.
 *
 * All-day events render in a separate strip above the timeline so they don't
 * fight for space with timed events.
 *
 * Usage:
 *   require __DIR__ . '/_day_columns.php';
 *   echo render_day_columns($days, $events, $venueOverlay);
 *
 * where:
 *   $days         list<DateTimeImmutable>  — midnights of the days to render
 *   $events       list<array>              — already-fetched event rows
 *   $venueOverlay array<string,array>      — Venues::availabilityForRange()'s
 *                 per-date bucket (#429), or [] when the Venue Bookings app
 *                 is disabled/absent/throwing — see calendar/index.php §5.0.
 *                 Only ever non-empty when the caller already applied that
 *                 guard, so this file itself never touches Venues:: or
 *                 AppRegistry — see views/_venue_strip.php's own header.
 *
 * @package   Portal\Calendar
 * @license   All Rights Reserved
 * @version   0.11.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

if (function_exists('render_day_columns') === false) {

    /**
     * Render the hour-timeline grid.
     *
     * @param list<DateTimeImmutable> $days
     * @param list<array<string,mixed>> $events
     * @param array<string,array<int,array<string,mixed>>> $venueOverlay
     *
     * @return string HTML
     */
    function render_day_columns(array $days, array $events, array $venueOverlay = []): string
    {
        // 🏷️ The same words calendar/index.php gives the month and list views.
        //    Kept here too because this is a function and cannot see that
        //    page's variables.
        $statusWordFor = static fn (array $ev): string
            => ['cancelled' => 'Cancelled', 'postponed' => 'Postponed'][(string) ($ev['status'] ?? '')] ?? '';
        if (count($days) === 0) {
            return '<div class="alert alert-info">No days to display.</div>';
        }

        // 🏛️ Venue Bookings (#429) — only require the strip renderer when
        // there is actually something to show, so a disabled/empty overlay
        // never emits so much as the scoped CSS (byte-identical output).
        $hasVenueOverlay = count($venueOverlay) > 0;
        if ($hasVenueOverlay === true) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . '_venue_strip.php';
        }

        // 🕔 Hour range. Show full 24 hours for completeness; CSS makes
        // the grid scrollable so the user can focus on working hours.
        $startHour = 0;
        $endHour   = 24;
        $hourSlots = $endHour - $startHour;
        $pxPerHour = 48;  // matches the CSS .portal-cal-hour height

        // 🗂️ Bucket events by which day-column they belong to.
        // For multi-day events we split them across columns and clip
        // the time range to each column's [00:00, 24:00] window.
        $byDay = [];           // map: YYYY-MM-DD => list<eventRow>
        $allDayByDay = [];     // map: YYYY-MM-DD => list<eventRow>
        $dayKeys = [];
        foreach ($days as $d) {
            $k = $d->format('Y-m-d');
            $byDay[$k] = [];
            $allDayByDay[$k] = [];
            $dayKeys[] = $k;
        }

        // 🕰️ #777 part two. `startDateTime`/`endDateTime` are readings on the
        //    EVENT's own clock. `new DateTimeImmutable()` of them used PHP's
        //    default zone, so on the morning the clocks go forward a reading
        //    inside the missing hour was drawn an hour low in the column (and
        //    in a zone that skips 23:00, in the NEXT day's column).
        //    `wallClockReading()` gives objects that cannot move -- and the
        //    day columns they are compared with must be readings TOO: `$days`
        //    arrive from the router in PHP's default zone, and comparing a
        //    reading with one of those would compare across two clocks. So
        //    each column's bounds are rebuilt from its date as readings.
        foreach ($events as $ev) {
            $start = \Portal\Core\I18n::wallClockReading((string) $ev['startDateTime']);
            if ($start === null) {
                continue;
            }
            $end   = isset($ev['endDateTime']) === true && $ev['endDateTime'] !== null
                ? (\Portal\Core\I18n::wallClockReading((string) $ev['endDateTime']) ?? $start->modify('+1 hour'))
                : $start->modify('+1 hour');
            $isAllDay = (int) ($ev['isAllDay'] ?? 0) === 1;

            // 📆 WHICH DAYS IT IS ON: `I18n::wallClockDaySpan()`, the ONE place a
            //    page asks it (#806, #811). This was an overlap test of the
            //    event against each column's 00:00:00-23:59:59, and an END OF
            //    EXACTLY 00:00:00 touches the next column's first second — so an
            //    evening event ending at midnight was ALSO drawn in the next
            //    day's column, as a 15-minute sliver at the top (the drawing
            //    never shows less than 15 minutes), while the month grid and
            //    the attendance register, which ask the span, left that day
            //    out. Same rule everywhere now: an end at 00:00:00 does not
            //    occupy its own day. The end passed is the one this grid draws
            //    (the stored end, or an hour after the start when there is
            //    none), so an event with no end that runs past midnight on the
            //    grid still shows its part of the next day, as before.
            $span = \Portal\Core\I18n::wallClockDaySpan($start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'));
            if ($span === null) {
                continue;
            }

            foreach ($days as $d) {
                $k = $d->format('Y-m-d');
                if (strcmp($k, $span['first']) >= 0 && strcmp($k, $span['last']) <= 0) {
                    // The MIDDLE days of a timed event over several days are
                    // whole days, so they go in the all-day strip instead of a
                    // block 24 hours tall down the column. Its first day runs
                    // from its start to midnight and its last from midnight
                    // to its end.
                    $isMiddleDay = strcmp($k, $span['first']) > 0 && strcmp($k, $span['last']) < 0;
                    if ($isAllDay === true || $isMiddleDay === true) {
                        $allDayByDay[$k][] = $ev;
                    } else {
                        $byDay[$k][] = $ev;
                    }
                }
            }
        }

        // 🧱 Events at the same time share the column's width instead of being
        //    drawn on top of each other. Within a run of events that touch,
        //    each takes the first lane that is free when it starts, and every
        //    event in the run is as wide as one lane.
        $laneOf = [];   // day => [index in $byDay[day] => [lane, lanes]]
        foreach ($byDay as $k => $list) {
            $spans = [];
            foreach ($list as $i => $one) {
                $from  = (string) $one['startDateTime'];
                $upTo  = $one['endDateTime'] !== null ? (string) $one['endDateTime'] : '';
                $first = substr($from, 0, 10) < $k ? 0 : (int) substr($from, 11, 2) * 60 + (int) substr($from, 14, 2);
                $last  = $upTo === '' ? $first + 60 : (substr($upTo, 0, 10) > $k ? 1440 : (int) substr($upTo, 11, 2) * 60 + (int) substr($upTo, 14, 2));
                $spans[] = [$first, max($first + 15, $last), $i];
            }
            sort($spans);
            $run = [];
            $laneEnds = [];
            $runEnd = -1;
            foreach ($spans as [$first, $last, $i]) {
                if ($first >= $runEnd) {
                    foreach ($run as $j => $lane) {
                        $laneOf[$k][$j] = [$lane, count($laneEnds)];
                    }
                    $run = [];
                    $laneEnds = [];
                }
                $lane = count($laneEnds);
                foreach ($laneEnds as $n => $freeAt) {
                    if ($freeAt <= $first) {
                        $lane = $n;
                        break;
                    }
                }
                $laneEnds[$lane] = $last;
                $run[$i] = $lane;
                $runEnd  = max($runEnd, $last);
            }
            foreach ($run as $j => $lane) {
                $laneOf[$k][$j] = [$lane, count($laneEnds)];
            }
        }

        // 🕖 Where the grid opens: 07:00, or the first event where that is
        //    earlier. It used to open at midnight, seven empty hours up.
        $openAtMins = 7 * 60;
        foreach ($byDay as $list) {
            foreach ($list as $one) {
                $from = (string) $one['startDateTime'];
                if (in_array(substr($from, 0, 10), $dayKeys, true) === true) {
                    $openAtMins = min($openAtMins, (int) substr($from, 11, 2) * 60 + (int) substr($from, 14, 2));
                }
            }
        }
        $openAtPx = (int) floor($openAtMins / 60 * $pxPerHour);

        // 🎨 Helpers
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        $eventColor = static function (array $ev): string {
            $c = (string) ($ev['categoryColor'] ?? '');
            // 🛡️ Only allow safe hex / rgb tokens through to inline CSS.
            if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) === 1) {
                return $c;
            }
            return 'var(--portal-primary)';
        };

        // 📱 More than one column does not fit a phone: under 576px the same
        //    days are a list, one day after another. A single day keeps the
        //    timeline, which fits.
        $asListOnPhone = count($days) > 1;

        ob_start();
        ?>
        <?php if ($asListOnPhone === true): require_once __DIR__ . DIRECTORY_SEPARATOR . '_phone_list.php'; ?>
            <div class="portal-cal-phone-days d-sm-none" data-layout-phone="show">
                <?php foreach ($days as $d): $k = $d->format('Y-m-d'); ?>
                    <h3 class="h6 mt-3 mb-2"><?php echo $esc($d->format('l j F')); ?><?php if ($k === date('Y-m-d')): ?> <span class="badge bg-primary">Today</span><?php endif; ?></h3>
                    <?php echo render_phone_day_list(array_merge($allDayByDay[$k], $byDay[$k]), $k); ?>
                    <?php if ($hasVenueOverlay === true): ?>
                        <?php echo render_venue_strip($venueOverlay[$k] ?? []); ?>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <div class="portal-cal-grid<?php echo $asListOnPhone === true ? ' d-none d-sm-block' : ''; ?>"<?php echo $asListOnPhone === true ? ' data-layout-phone="hide"' : ''; ?>>

            <!-- 📌 Header row: weekday + date per column -->
            <div class="portal-cal-headrow" style="--cal-cols: <?php echo count($days); ?>;">
                <div class="portal-cal-gutter" aria-hidden="true"></div>
                <?php foreach ($days as $d): ?>
                    <?php $isToday = $d->format('Y-m-d') === date('Y-m-d'); ?>
                    <div class="portal-cal-dayhead <?php echo $isToday === true ? 'is-today' : ''; ?>">
                        <div class="small text-muted text-uppercase"><?php echo $esc($d->format('D')); ?></div>
                        <div class="h6 mb-0"><?php echo $esc($d->format('j M')); ?></div>
                        <?php if ($hasVenueOverlay === true): ?>
                            <?php echo render_venue_strip($venueOverlay[$d->format('Y-m-d')] ?? []); ?>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- 🌅 All-day events strip -->
            <?php
            $hasAllDay = false;
            foreach ($allDayByDay as $list) {
                if (count($list) > 0) {
                    $hasAllDay = true;
                    break;
                }
            }
            ?>
            <?php if ($hasAllDay === true): ?>
                <div class="portal-cal-allday" style="--cal-cols: <?php echo count($days); ?>;">
                    <div class="portal-cal-gutter small text-muted">all-day</div>
                    <?php foreach ($dayKeys as $k): ?>
                        <div class="portal-cal-allday-cell">
                            <?php foreach ($allDayByDay[$k] as $ev): ?>
                                <a class="portal-cal-event portal-cal-event-allday"
                                   href="<?php echo htmlspecialchars(\Portal\Core\Site::url('calendar/event'), ENT_QUOTES, 'UTF-8'); ?>?slug=<?php echo $esc((string) $ev['eventSlug']); ?>"
                                   style="--ev-color: <?php echo $esc($eventColor($ev)); ?>;"
                                   title="<?php echo $esc((string) $ev['eventName']); ?>">
                                    <?php $statusWord = $statusWordFor($ev); ?>
                                    <?php if ($statusWord !== ''): ?><s><?php echo $esc((string) $ev['eventName']); ?></s> (<?php echo $esc($statusWord); ?>)<?php else: ?><?php echo $esc((string) $ev['eventName']); ?><?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- 🕐 Hour timeline -->
            <div class="portal-cal-timeline" data-cal-open-at="<?php echo $openAtPx; ?>" style="--cal-cols: <?php echo count($days); ?>; --cal-hours: <?php echo $hourSlots; ?>; --cal-px-per-hour: <?php echo $pxPerHour; ?>px;">

                <!-- Hour gutter -->
                <div class="portal-cal-gutter portal-cal-hours">
                    <?php for ($h = $startHour; $h < $endHour; $h++): ?>
                        <div class="portal-cal-hour">
                            <span class="small text-muted"><?php echo sprintf('%02d:00', $h); ?></span>
                        </div>
                    <?php endfor; ?>
                </div>

                <!-- Day columns -->
                <?php foreach ($dayKeys as $k): ?>
                    <div class="portal-cal-col" data-date="<?php echo $esc($k); ?>">
                        <!-- Hour grid lines -->
                        <?php for ($h = $startHour; $h < $endHour; $h++): ?>
                            <div class="portal-cal-hourline"></div>
                        <?php endfor; ?>

                        <!-- Events absolutely positioned -->
                        <?php foreach ($byDay[$k] as $evIndex => $ev): ?>
                            <?php
                            [$lane, $lanes] = $laneOf[$k][$evIndex] ?? [0, 1];
                            $across = $lanes > 1
                                ? sprintf(' left: calc(%.3F%% + 2px); right: auto; width: calc(%.3F%% - 4px);', $lane * 100 / $lanes, 100 / $lanes)
                                : '';
                            // #777: readings on both sides -- see the bucketing above.
                            // (Bucketing skipped any row whose start is not a reading,
                            // so `$evStart` is never null here.)
                            $colStart = \Portal\Core\I18n::wallClockReading($k . ' 00:00:00');
                            $colEnd   = \Portal\Core\I18n::wallClockReading($k . ' 23:59:59');
                            $evStart  = \Portal\Core\I18n::wallClockReading((string) $ev['startDateTime']);
                            $evEnd    = $ev['endDateTime'] !== null
                                ? (\Portal\Core\I18n::wallClockReading((string) $ev['endDateTime']) ?? $evStart->modify('+1 hour'))
                                : $evStart->modify('+1 hour');

                            // Clip to the visible column window
                            $visStart = $evStart < $colStart ? $colStart : $evStart;
                            $visEnd   = $evEnd   > $colEnd   ? $colEnd   : $evEnd;

                            $startMins = ((int) $visStart->format('H')) * 60 + (int) $visStart->format('i');
                            $endMins   = ((int) $visEnd->format('H'))   * 60 + (int) $visEnd->format('i');
                            $duration  = max(15, $endMins - $startMins);  // never less than 15min visible

                            // Convert to pixel offsets via the per-hour height
                            $top    = ($startMins / 60) * $pxPerHour;
                            $height = ($duration  / 60) * $pxPerHour;
                            ?>
                            <a class="portal-cal-event portal-cal-event-timed <?php echo (int) ($ev['isFeatured'] ?? 0) === 1 ? 'is-featured' : ''; ?>"
                               href="<?php echo htmlspecialchars(\Portal\Core\Site::url('calendar/event'), ENT_QUOTES, 'UTF-8'); ?>?slug=<?php echo $esc((string) $ev['eventSlug']); ?>"
                               style="top: <?php echo (int) round($top); ?>px; height: <?php echo (int) round($height); ?>px;<?php echo $across; ?> --ev-color: <?php echo $esc($eventColor($ev)); ?>;"
                               title="<?php echo $esc($evStart->format('H:i') . ' – ' . $evEnd->format('H:i') . ' · ' . (string) $ev['eventName']); ?>">
                                <div class="portal-cal-event-time small">
                                    <?php echo $esc($evStart < $colStart ? 'until ' . $evEnd->format('H:i') : $evStart->format('H:i')); ?>
                                </div>
                                <div class="portal-cal-event-title">
                                    <?php $statusWord = $statusWordFor($ev); ?>
                                    <?php if ($statusWord !== ''): ?><s><?php echo $esc((string) $ev['eventName']); ?></s> (<?php echo $esc($statusWord); ?>)<?php else: ?><?php echo $esc((string) $ev['eventName']); ?><?php endif; ?>
                                </div>
                                <?php if ($ev['locationName'] !== null && $ev['locationName'] !== ''): ?>
                                    <div class="portal-cal-event-loc small">
                                        <i class="fa-solid fa-location-dot me-1"></i>
                                        <?php echo $esc((string) $ev['locationName']); ?>
                                    </div>
                                <?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <script nonce="<?php echo $esc(\Portal\Core\App::cspNonce()); ?>">
            document.querySelectorAll('[data-cal-open-at]').forEach(function (grid) {
                grid.scrollTop = parseInt(grid.getAttribute('data-cal-open-at'), 10) || 0;
            });
        </script>
        <?php
        return (string) ob_get_clean();
    }
}
