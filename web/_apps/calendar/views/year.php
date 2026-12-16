<?php
// Path: public_html/calendar/views/year.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — Year Planner View Partial (Wall-Planner Layout) 🗓️
 * -----------------------------------------------------------------------------
 * Wall-planner style year overview modelled on traditional printed planners.
 *
 * Layout:
 *   • 12 month columns across the top, each split into TWO sub-columns:
 *       – Day number + day-of-week initial
 *       – Event content (bulleted list of all events on that day)
 *   • 31 day rows top-to-bottom. Days that don't exist for a given month
 *     (e.g. Feb 30/31) render as blank cells so the grid stays aligned.
 *   • Weekend cells get a tinted background (Sat = cream, Sun = peach).
 *   • Multi-day events show on every day they cover — same background
 *     colour, producing a continuous "band" effect down the column.
 *   • Category colours drive cell backgrounds via --ev-color, sourced from
 *     tblEventCategories.color (regex-validated, falls back to primary).
 *   • Legend at the top lists every active category with its swatch.
 *
 * Receives from the router:
 *   $events, $cursor, $rangeStart, $rangeEnd, $categories
 *
 * @package   Portal\Calendar
 * @license   All Rights Reserved
 * @version   0.11.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/136
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$esc  = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$year = (int) $cursor->format('Y');

/**
 * Whitelist a hex colour for inline-CSS injection. Returns the cleaned
 * value or null if the input is not a safe hex token.
 */
$cleanHex = static function (?string $c): ?string {
    if ($c === null || $c === '') {
        return null;
    }
    return preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) === 1 ? $c : null;
};

// 🗓️ Per-month strap-lines from tblCalendarMonthThemes
$monthThemes = [];   // map: monthNum => themeText
$stmtMt = $mysqli->prepare(
    'SELECT month, themeText FROM tblCalendarMonthThemes '
    . 'WHERE siteID = ? AND year = ?'
);
if ($stmtMt !== false) {
    $stmtMt->bind_param('ii', $siteId, $year);
    $stmtMt->execute();
    $r = $stmtMt->get_result();
    while ($row = $r->fetch_assoc()) {
        $monthThemes[(int) $row['month']] = (string) $row['themeText'];
    }
    $stmtMt->close();
}

// 🗂️ Bucket events by Y-m-d, repeating multi-day events on each day they span.
$byDate = [];
// 🕰️ #777 part two: readings on the event's own clock, made objects that
//    cannot move -- see the same step in views/month.php for why.
//
// #806: this walked from the start READING while still `<=` the end READING,
// so an event ending earlier in the day than it started (06-01 10:00 to 06-03
// 09:00) lost its LAST DAY -- see views/month.php. I18n::wallClockDays()
// compares dates, and the year's own bounds are its window, so an event that
// runs for years (an import may end as late as 9999-12-31) costs at most one
// step per day of THIS year rather than one per day of its whole length.
foreach ($events as $ev) {
    $evDays = \Portal\Core\I18n::wallClockDays(
        (string) $ev['startDateTime'],
        $ev['endDateTime'] !== null ? (string) $ev['endDateTime'] : null,
        sprintf('%04d-01-01', $year),
        sprintf('%04d-12-31', $year)
    );
    foreach ($evDays as $k) {
        if (isset($byDate[$k]) === false) {
            $byDate[$k] = [];
        }
        $byDate[$k][] = $ev;
    }
}

// 🏛️ Venue Bookings (#429) — $venueOverlay is set by the router ([] when
// the app is disabled/absent/throwing). Only require the day-colour
// helper when there is actually something to show, so a disabled/empty
// overlay never emits so much as the scoped CSS (byte-identical output).
$hasVenueOverlay = count($venueOverlay ?? []) > 0;
if ($hasVenueOverlay === true) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . '_venue_strip.php';
}

$today  = (new DateTimeImmutable('today'))->format('Y-m-d');
$months = [
    1  => 'January',  2  => 'February', 3  => 'March',    4  => 'April',
    5  => 'May',      6  => 'June',     7  => 'July',     8  => 'August',
    9  => 'September',10 => 'October',  11 => 'November', 12 => 'December',
];

/**
 * Decide the cell appearance for a day.
 *
 * Walks the day's events in order and picks the first one whose category has
 * `displayStyle = 'background'` to drive a tinted cell bg. Categories with
 * `displayStyle = 'text'` (e.g. Bank Holidays, Notable Days) never tint the
 * background — they only colour the event text inside the cell.
 *
 * If no event triggers a bg tint, weekend cells get Sat/Sun tint.
 *
 * @return array{bg:?string,isWeekend:bool}
 */
$cellBg = static function (array $dayEvents, DateTimeImmutable $dt) use ($cleanHex): array {
    foreach ($dayEvents as $ev) {
        // A cancelled event is not happening, so it must not colour its day.
        if ((string) ($ev['status'] ?? '') === 'cancelled') {
            continue;
        }
        $style = (string) ($ev['categoryDisplayStyle'] ?? 'background');
        if ($style !== 'background') {
            continue;   // text-style events don't tint the cell
        }
        $c = $cleanHex($ev['categoryColor'] ?? null);
        if ($c !== null) {
            return ['bg' => $c, 'isWeekend' => false];
        }
    }
    $dow = (int) $dt->format('N');
    if ($dow >= 6) {
        return ['bg' => null, 'isWeekend' => true];
    }
    return ['bg' => null, 'isWeekend' => false];
};
?>

<div class="portal-cal-yearplan">

    <!-- 🎨 Legend — colour key for the categories in use on this site -->
    <?php
    $legendCats = array_filter($categories, static function ($c) use ($cleanHex) {
        return $cleanHex($c['color'] ?? null) !== null;
    });
    ?>
    <?php if (count($legendCats) > 0): ?>
        <div class="portal-cal-yearplan-legend mb-2">
            <strong class="small text-muted me-2">Key:</strong>
            <?php foreach ($legendCats as $cat): ?>
                <?php
                $catColor = (string) $cleanHex($cat['color']);
                $catStyle = (string) ($cat['displayStyle'] ?? 'background');
                ?>
                <span class="portal-cal-yearplan-legend-item">
                    <?php if ($catStyle === 'text'): ?>
                        <span class="portal-cal-yearplan-legend-text"
                              style="color: <?php echo $esc($catColor); ?>; font-weight: 600;">
                            <?php echo $esc((string) $cat['categoryName']); ?>
                        </span>
                    <?php else: ?>
                        <span class="portal-cal-yearplan-legend-swatch"
                              style="background: <?php echo $esc($catColor); ?>;"></span>
                        <?php echo $esc((string) $cat['categoryName']); ?>
                    <?php endif; ?>
                </span>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php
    // 📱 Under 576px the wall planner is a month-by-month list. An event over
    //    several days is one line per month, with its first and last day in
    //    that month, rather than one line per day.
    $byMonth = [];
    foreach ($events as $ev) {
        $evDays = \Portal\Core\I18n::wallClockDays(
            (string) $ev['startDateTime'],
            $ev['endDateTime'] !== null ? (string) $ev['endDateTime'] : null,
            sprintf('%04d-01-01', $year),
            sprintf('%04d-12-31', $year)
        );
        foreach ($evDays as $k) {
            $m  = (int) substr($k, 5, 2);
            $id = (int) $ev['eventID'];
            if (isset($byMonth[$m][$id]) === false) {
                $byMonth[$m][$id] = ['event' => $ev, 'first' => (int) substr($k, 8, 2), 'last' => (int) substr($k, 8, 2)];
            }
            $byMonth[$m][$id]['last'] = (int) substr($k, 8, 2);
        }
    }
    ?>
    <div class="portal-cal-yearplan-phone d-sm-none" data-layout-phone="show">
        <?php foreach ($months as $monthNum => $monthName): ?>
            <?php
            $monthItems = array_values($byMonth[$monthNum] ?? []);
            usort($monthItems, static fn (array $a, array $b): int
                => [$a['first'], (string) $a['event']['startDateTime']] <=> [$b['first'], (string) $b['event']['startDateTime']]);
            ?>
            <h3 class="h6 mt-3 mb-2">
                <a href="<?php echo $esc($urlFor(['view' => 'month', 'date' => sprintf('%04d-%02d-01', $year, $monthNum)])); ?>"><?php echo $esc($monthName); ?></a>
                <?php if (($monthThemes[$monthNum] ?? '') !== ''): ?>
                    <span class="fw-normal fst-italic text-muted small"><?php echo $esc($monthThemes[$monthNum]); ?></span>
                <?php endif; ?>
            </h3>
            <?php if ($monthItems === []): ?>
                <p class="text-muted small mb-0">Nothing this month.</p>
            <?php else: ?>
                <div class="list-group portal-cal-phone-list">
                    <?php foreach ($monthItems as $item): ?>
                        <?php $statusWord = $eventStatusWord($item['event']); ?>
                        <a class="list-group-item list-group-item-action d-flex gap-3 align-items-baseline"
                           href="<?php echo $esc(\Portal\Core\Site::url('calendar/event') . '?slug=' . rawurlencode((string) $item['event']['eventSlug'])); ?>">
                            <span class="portal-cal-phone-when small text-muted"><?php echo $item['first'] === $item['last'] ? (int) $item['first'] : $item['first'] . '&ndash;' . $item['last']; ?></span>
                            <span class="portal-cal-phone-name"><?php if ($statusWord !== ''): ?><s><?php echo $esc((string) $item['event']['eventName']); ?></s> (<?php echo $esc($statusWord); ?>)<?php else: ?><?php echo $esc((string) $item['event']['eventName']); ?><?php endif; ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>

    <!-- 🖼️ Wall-planner grid: scrollable horizontally on narrow viewports -->
    <div class="portal-cal-yearplan-scroll d-none d-sm-block" data-layout-phone="hide">
        <div class="portal-cal-yearplan-grid">

            <!-- Header row: month names (each spans 2 sub-columns) -->
            <?php foreach ($months as $monthNum => $monthName): ?>
                <?php $strap = $monthThemes[$monthNum] ?? ''; ?>
                <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('calendar'), ENT_QUOTES, 'UTF-8'); ?>?view=month&amp;date=<?php echo $year; ?>-<?php echo sprintf('%02d', $monthNum); ?>-01"
                   class="portal-cal-yearplan-monthhead"
                   style="grid-column: span 2;">
                    <span class="portal-cal-yearplan-monthhead-name"><?php echo $esc($monthName); ?></span>
                    <?php if ($strap !== ''): ?>
                        <span class="portal-cal-yearplan-monthhead-strap">
                            <?php echo $esc($strap); ?>
                        </span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>

            <!-- 31 day rows × (12 months × 2 sub-columns) = 31 × 24 cells -->
            <?php for ($day = 1; $day <= 31; $day++): ?>
                <?php for ($month = 1; $month <= 12; $month++): ?>
                    <?php
                    $daysInMonth = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
                    if ($day > $daysInMonth) {
                        // Blank pair of cells so the grid stays aligned
                        echo '<div class="portal-cal-yearplan-num is-blank" aria-hidden="true"></div>';
                        echo '<div class="portal-cal-yearplan-content is-blank" aria-hidden="true"></div>';
                        continue;
                    }
                    $cellDate = sprintf('%04d-%02d-%02d', $year, $month, $day);
                    $dt       = new DateTimeImmutable($cellDate);
                    $isToday  = $cellDate === $today;
                    $dow      = (int) $dt->format('N');   // 1..7 Mon..Sun
                    $dowInit  = substr($dt->format('D'), 0, 2);  // "Mo", "Tu", "We", "Th", "Fr", "Sa", "Su"
                    $dayEv    = $byDate[$cellDate] ?? [];

                    $info       = $cellBg($dayEv, $dt);
                    $bgHex      = $info['bg'];
                    $isWeekend  = $info['isWeekend'];

                    // Style attrs
                    $cellStyle = '';
                    if ($bgHex !== null) {
                        // Use a lightened tint of the category colour so the day
                        // text stays readable. The category swatch + a left-border
                        // accent at full saturation make the band still obvious.
                        $cellStyle = 'style="background: color-mix(in srgb, '
                                   . $esc($bgHex) . ' 28%, var(--portal-surface));'
                                   . ' --ev-color: ' . $esc($bgHex) . ';"';
                    }

                    $contentClasses = ['portal-cal-yearplan-content'];
                    if ($isToday === true)  { $contentClasses[] = 'is-today'; }
                    if ($isWeekend === true) {
                        $contentClasses[] = $dow === 6 ? 'is-saturday' : 'is-sunday';
                    }
                    if ($bgHex !== null) { $contentClasses[] = 'has-event'; }

                    $numClasses = ['portal-cal-yearplan-num'];
                    if ($isToday === true)  { $numClasses[] = 'is-today'; }
                    if ($isWeekend === true) {
                        $numClasses[] = $dow === 6 ? 'is-saturday' : 'is-sunday';
                    }

                    // 🏛️ Venue Bookings (#429) — worst-first accent colour for
                    // this day, rendered as a left-edge bar so the tiny
                    // year-planner cell stays legible. null = nothing to show.
                    $venueAccent = $hasVenueOverlay === true
                        ? venue_strip_day_color($venueOverlay[$cellDate] ?? [])
                        : null;
                    $numVenueStyle = $venueAccent !== null
                        ? ' style="box-shadow: inset 3px 0 0 ' . $esc($venueAccent) . ';"'
                        : '';
                    ?>

                    <!-- Day number + day-of-week initial -->
                    <a class="<?php echo implode(' ', $numClasses); ?>"
                       href="<?php echo htmlspecialchars(\Portal\Core\Site::url('calendar'), ENT_QUOTES, 'UTF-8'); ?>?view=day&amp;date=<?php echo $esc($cellDate); ?>"
                       title="<?php echo $esc($dt->format('l, j F Y')); ?>"<?php echo $numVenueStyle; ?>>
                        <span class="portal-cal-yearplan-num-day"><?php echo sprintf('%02d', $day); ?></span>
                        <span class="portal-cal-yearplan-num-dow"><?php echo $esc($dowInit); ?></span>
                    </a>

                    <!-- Event content cell -->
                    <div class="<?php echo implode(' ', $contentClasses); ?>" <?php echo $cellStyle; ?>>
                        <?php if (count($dayEv) > 0): ?>
                            <ul class="portal-cal-yearplan-events">
                                <?php foreach ($dayEv as $ev): ?>
                                    <?php
                                    $evColor = $cleanHex($ev['categoryColor'] ?? null);
                                    $evStyle = (string) ($ev['categoryDisplayStyle'] ?? 'background');
                                    $textColored = ($evStyle === 'text' && $evColor !== null);
                                    $statusWord  = $eventStatusWord($ev);
                                    ?>
                                    <li class="<?php echo $textColored === true ? 'is-text-style' : ''; ?>">
                                        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('calendar/event'), ENT_QUOTES, 'UTF-8'); ?>?slug=<?php echo $esc((string) $ev['eventSlug']); ?>"
                                           <?php if ($evColor !== null): ?>style="--ev-color: <?php echo $esc($evColor); ?>;<?php echo $textColored === true ? ' color: ' . $esc($evColor) . '; font-weight: 600;' : ''; ?>"<?php endif; ?>
                                           title="<?php echo $esc((string) $ev['eventName']); ?>">
                                            <?php if ($statusWord !== ''): ?><s><?php echo $esc((string) $ev['eventName']); ?></s> (<?php echo $esc($statusWord); ?>)<?php else: ?><?php echo $esc((string) $ev['eventName']); ?><?php endif; ?>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                <?php endfor; ?>
            <?php endfor; ?>
        </div>
    </div>

    <p class="text-muted small mt-3 mb-0 d-none d-sm-block">
        Click a month name to jump to the month view; click a day number to jump to that day.
        Multi-day events repeat on every day they cover and share their category colour, producing a continuous band.
    </p>
</div>
