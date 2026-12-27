<?php
// Path: _core/YearPlanner.php
/**
 * -----------------------------------------------------------------------------
 * Year planner: the printed and PDF wall planner 🗓️
 * -----------------------------------------------------------------------------
 * Twelve months of the calendar on paper, months across and days down, on one
 * sheet or spread over several. `_apps/calendar/year-planner.php` is the only
 * page that uses it, and it is for signed-in members of the organisation only
 * (owner, 16 December 2026); this class does not decide that, the page does.
 *
 * Four steps, each a method:
 *   options()  reads the choices and refuses anything not on the fixed lists
 *   sheets()   says which months go on which sheet
 *   events()   asks the database, by the calendar's own visibility rule
 *   html()     builds the markup that BOTH dompdf and a browser draw
 *
 * WHY ONE MARKUP FOR BOTH: the print page is also the fallback when dompdf is
 * not installed, and two layouts would drift apart.
 *
 * WHY EVERY LINE IS CUT TO LENGTH IN PHP. A day cell that grows pushes the
 * rows below it down, and the 31st of the month falls off the bottom of the
 * sheet onto a page of its own. So a cell holds a worked-out number of lines
 * (layout()), each line is shortened to what fits the column, and whatever is
 * left over becomes "+2 more". The planner never promises to show every word;
 * it promises that every day of every month is on the sheet.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class YearPlanner
{
    /** Paper sizes offered, in millimetres, short side first. */
    public const PAPERS = [
        'A4' => [210, 297],
        'A3' => [297, 420],
        'A2' => [420, 594],
        'A1' => [594, 841],
    ];

    /** How many sheets the year may be spread over => months on each sheet. */
    public const SHEETS = [1 => 12, 2 => 6, 3 => 4, 4 => 3, 6 => 2];

    /** The ways round a sheet may be. */
    public const ORIENTATIONS = ['auto', 'landscape', 'portrait'];

    /** Blank border round each sheet, in millimetres. */
    public const MARGIN_MM = 8;

    /**
     * The largest type, in points, a day's line is set in on each paper. A
     * bigger sheet is read from further away.
     */
    public const MAX_FONT_PT = ['A4' => 7.0, 'A3' => 8.5, 'A2' => 10.0, 'A1' => 12.0];

    /**
     * Read the choices from a query string.
     *
     * Every choice is checked against a fixed list. A value that is not on its
     * list is REFUSED with a sentence, never quietly swapped for another: a
     * planner that silently came out on A4 after A1 was asked for costs
     * somebody a print run.
     *
     * The three "show" boxes that are on by default are tick-boxes, and a
     * browser sends nothing for an unticked box, so they are only read as off
     * when the form itself was submitted (`sent=1`).
     *
     * @param array<string, mixed> $get         The query string.
     * @param int                  $defaultYear The year when none is asked for.
     *
     * @return array{options: array<string, mixed>, problems: list<string>}
     */
    public static function options(array $get, int $defaultYear): array
    {
        $problems = [];
        $text = static function (string $key, string $default) use ($get): string {
            if (array_key_exists($key, $get) === false) {
                return $default;
            }

            return is_string($get[$key]) === true ? $get[$key] : "\0";
        };

        $month = $text('month', '1');
        if (preg_match('/^(?:[1-9]|1[0-2])$/', $month) !== 1) {
            $problems[] = 'Please choose a month to start from.';
            $month = '1';
        }
        $year = $text('year', (string) $defaultYear);
        if (preg_match('/^\d{4}$/', $year) !== 1 || (int) $year < 1900 || (int) $year > 2200) {
            $problems[] = 'Please give a year between 1900 and 2200.';
            $year = (string) $defaultYear;
        }
        $sheets = $text('sheets', '2');
        if (preg_match('/^[12346]$/', $sheets) !== 1) {
            $problems[] = 'The year can be spread over 1, 2, 3, 4 or 6 sheets.';
            $sheets = '2';
        }
        $paper = $text('paper', 'A4');
        if (array_key_exists($paper, self::PAPERS) === false) {
            $problems[] = 'The paper can be A4, A3, A2 or A1.';
            $paper = 'A4';
        }
        $orientation = $text('way', 'auto');
        if (in_array($orientation, self::ORIENTATIONS, true) === false) {
            $problems[] = 'The sheet can be automatic, landscape or portrait.';
            $orientation = 'auto';
        }
        if ($orientation === 'auto') {
            $resolved = (int) $sheets <= 2 ? 'landscape' : 'portrait';
        } else {
            $resolved = $orientation;
        }

        // Category ticks. None ticked means every category, which is also what
        // the form starts as.
        $categories = [];
        $posted     = $get['cat'] ?? [];
        if (is_array($posted) === false) {
            $problems[] = 'Please choose the categories from the list.';
            $posted     = [];
        }
        foreach ($posted as $one) {
            if (is_string($one) === false || preg_match('/^[1-9]\d{0,9}$/', $one) !== 1) {
                $problems[] = 'Please choose the categories from the list.';
                continue;
            }
            $categories[] = (int) $one;
        }

        $sent = $text('sent', '') === '1';
        $on   = static fn (string $key, bool $default): bool
            => $sent === true ? $text($key, '') === '1' : $default;

        return [
            'options' => [
                'month'       => (int) $month,
                'year'        => (int) $year,
                'sheets'      => (int) $sheets,
                'paper'       => $paper,
                'way'         => $orientation,
                'orientation' => $resolved,
                'categories'  => array_values(array_unique($categories)),
                'publicOnly'  => $text('public', '') === '1',
                'times'       => $on('times', true),
                'key'         => $on('key', true),
                'themes'      => $on('themes', true),
                'cancelled'   => $on('cancelled', false),
            ],
            'problems' => array_values(array_unique($problems)),
        ];
    }

    /**
     * Which months go on which sheet: a list of sheets, each a list of
     * [year, month] pairs. Twelve months in all, from the starting month, so
     * a planner from September runs into the next year.
     *
     * @param array<string, mixed> $options From options().
     *
     * @return list<list<array{0: int, 1: int}>>
     */
    public static function sheets(array $options): array
    {
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $n        = (int) $options['month'] - 1 + $i;
            $months[] = [(int) $options['year'] + intdiv($n, 12), $n % 12 + 1];
        }

        return array_chunk($months, self::SHEETS[(int) $options['sheets']]);
    }

    /**
     * The measurements of one sheet: its size, the height of a day's row, the
     * type size, how many lines fit a day and how many characters fit a line.
     *
     * Worked out from the paper rather than kept as a table of forty cases
     * (four papers, two ways round, five spreads). The one rule: everything
     * that is not a day row has a fixed height, and the 31 rows share what is
     * left, so the sheet cannot overflow whatever is on the calendar.
     *
     * @return array{widthMm: int, heightMm: int, rowMm: float, fontPt: float, lines: int, chars: int, numMm: float, textMm: float, headMm: float, tightLines: int, tightFontPt: float, tightLinePt: float, tightChars: int}
     */
    public static function layout(string $paper, string $orientation, int $monthsPerSheet, float $extraFootMm = 0.0): array
    {
        [$short, $long] = self::PAPERS[$paper];
        $width  = $orientation === 'landscape' ? $long : $short;
        $height = $orientation === 'landscape' ? $short : $long;

        $innerW = $width - 2 * self::MARGIN_MM;
        $innerH = $height - 2 * self::MARGIN_MM;

        $maxFont = self::MAX_FONT_PT[$paper];
        $scale   = $maxFont / 7.0;
        // Header, key and footer, then the row of month names. The slack
        // absorbs borders and the rounding both renderers do.
        $furnitureMm = 26.0 * $scale;
        $headMm      = 9.0 * $scale;
        // Each row's asked-for height is its CONTENT height: dompdf adds the
        // 0.2mm border and a little more on top, and 31 of those are what
        // pushed the 30th and 31st off a short landscape sheet. So each row
        // gives that back.
        // $extraFootMm: room for a longer footer (a data licence's credit), taken
        // from the rows so the sheet still cannot overflow.
        $rowMm       = ($innerH - $furnitureMm - $headMm - $extraFootMm) / 31.0 - 0.45;
        $rowPt       = $rowMm * 72 / 25.4;

        // As many lines as fit at a readable size; on a short row, one line in
        // whatever size fits it.
        // 1.45 rather than the 1.25 line height below: dompdf draws DejaVu
        // Sans in a box about 1.28 times the type size, and a row filled
        // exactly grows by that difference on every one of its 31 rows.
        $font  = min($maxFont, ($rowPt - 1.5) / 1.45);
        $lines = max(1, (int) floor(($rowPt - 1.5) / ($font * 1.45) + 0.001));
        if ($lines === 1 && $rowPt >= 2 * 1.45 * 5.0 + 1.5) {
            $lines = 2;
            $font  = ($rowPt - 1.5) / 2.9;
        }

        $monthMm = $innerW / $monthsPerSheet;
        $numMm   = min(9.0 * $scale, $monthMm * 0.26);
        if ($lines === 1) {
            // On one line the cell must hold "30 We" without wrapping.
            $numMm = max($numMm, 5.2 * $font * 0.6 * 25.4 / 72 + 0.8);
        }
        $textMm  = $monthMm - $numMm;
        if ($monthsPerSheet === 12) {
            $font = min($font, $maxFont - 1.5);
        }
        // 0.62 of the type size per character is on the wide side for DejaVu
        // Sans, the face dompdf sets this in, on purpose: a line that comes
        // out wider than its column widens the column, and twelve of those
        // push December off the sheet.
        $chars = max(4, (int) floor((($textMm - 2.3) * 72 / 25.4) / ($font * 0.62)));

        // A short row holds one line at full size, which on A4 printed a busy
        // Sunday as "Morning Worsh... +1". Where two smaller lines still fit
        // the same row, a day that needs them (a second event, or a name too
        // long for one line) is set on two lines instead. Below 4.4pt it is
        // not readable on paper, so such a row keeps its one line.
        $tightFont  = min($font, ($rowPt - 1.3) / 2.62);
        $tightLines = $lines === 1 && $tightFont >= 4.4 ? 2 : 1;
        $tightChars = max(4, (int) floor((($textMm - 2.3) * 72 / 25.4) / ($tightFont * 0.58)));

        return [
            'widthMm'  => $width,
            'heightMm' => $height,
            'rowMm'    => round($rowMm, 2),
            'fontPt'   => round($font, 1),
            'lines'    => $lines,
            'chars'    => $chars,
            'numMm'    => round($numMm, 2),
            'textMm'   => round($textMm, 2),
            'headMm'   => round($headMm, 2),
            'tightLines'  => $tightLines,
            'tightFontPt' => round($tightFont, 2),
            'tightLinePt' => round($tightFont * 1.29, 2),
            'tightChars'  => $tightChars,
        ];
    }

    /**
     * The events for the planner's twelve months, for this viewer.
     *
     * Exactly the calendar's rule: `EventVisibility::where()` decides which
     * rows, `fullDetailSelect()` and `redact()` how much of each, and hidden
     * imported events are left out as `/calendar` leaves them out. "Only events
     * everyone can see" asks as a signed-out visitor, whoever is asking.
     *
     * @param array<string, mixed> $options From options().
     *
     * @return list<array<string, mixed>>
     */
    public static function events(\mysqli $db, int $siteId, int $viewerId, string $today, array $options): array
    {
        $mode   = $options['publicOnly'] === true ? EventVisibility::MODE_ANONYMOUS : EventVisibility::MODE_SESSION;
        $viewer = $options['publicOnly'] === true ? 0 : $viewerId;

        $visibility = EventVisibility::where('e', $mode, $viewer, $today);
        $fullDetail = EventVisibility::fullDetailSelect('e', $mode, $viewer, $today, 'canSeeFull');
        $isPublic   = EventVisibility::isPublicSelect('e', $mode, 'isPublicRow');

        $sheets = self::sheets($options);
        $first  = $sheets[0][0];
        $lastSheet = $sheets[count($sheets) - 1];
        $last   = $lastSheet[count($lastSheet) - 1];
        $from   = sprintf('%04d-%02d-01 00:00:00', $first[0], $first[1]);
        $nextN  = $last[1];
        $until  = sprintf('%04d-%02d-01 00:00:00', $last[0] + intdiv($nextN, 12), $nextN % 12 + 1);

        $statuses = $options['cancelled'] === true
            ? "'published', 'cancelled', 'postponed'"
            : "'published'";

        $types  = $fullDetail['types'] . $isPublic['types'] . 'i' . $visibility['types'] . 'sss';
        $params = array_merge($fullDetail['params'], $isPublic['params'], [$siteId], $visibility['params'], [$until, $from, $from]);
        $categoryWhere = '';
        if ($options['categories'] !== []) {
            $categoryWhere = ' AND `e`.`categoryID` IN (' . implode(', ', array_fill(0, count($options['categories']), '?')) . ')';
            $types  .= str_repeat('i', count($options['categories']));
            $params  = array_merge($params, $options['categories']);
        }

        $sql = sprintf(
            'SELECT `e`.`eventID`, `e`.`eventName`, `e`.`startDateTime`, `e`.`endDateTime`, `e`.`isAllDay`, '
            . '`e`.`status`, `e`.`externalFeedID`, `e`.`categoryID`, '
            . '`c`.`color` AS `categoryColor`, `c`.`displayStyle` AS `categoryDisplayStyle`, %s, %s '
            . 'FROM `tblEvents` `e` '
            . 'LEFT JOIN `tblEventCategories` `c` ON `c`.`categoryID` = `e`.`categoryID` ',
            $fullDetail['sql'],
            $isPublic['sql']
        )
            . "WHERE `e`.`isDeleted` = 0 AND `e`.`status` IN ({$statuses}) AND `e`.`siteID` = ?"
            . $visibility['sql']
            . " AND (`e`.`externalFeedID` IS NULL OR `e`.`importLevel` <> 'hidden')"
            // An event with no end is on its start day only, so it must start
            // in the planner's months. Without that, last decade's events
            // were fetched too, and one members-only event among them put
            // "Includes members-only events" on a copy that shows none.
            . ' AND `e`.`startDateTime` < ? AND ((`e`.`endDateTime` IS NULL AND `e`.`startDateTime` >= ?) OR `e`.`endDateTime` >= ?)'
            . $categoryWhere
            . ' ORDER BY `e`.`startDateTime` ASC, `e`.`eventID` ASC';

        $stmt = $db->prepare($sql);
        if ($stmt === false) {
            throw new \RuntimeException('The year planner could not read the calendar.');
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $events = [];
        while ($row = $result->fetch_assoc()) {
            $events[] = EventVisibility::redact($row, (int) $row['canSeeFull'] === 1);
        }
        $stmt->close();

        return $events;
    }

    /**
     * The planner as markup, ready for dompdf or a browser.
     *
     * @param array<string, mixed>                         $options    From options().
     * @param list<array<string, mixed>>                   $events     From events().
     * @param list<array<string, mixed>>                   $categories The organisation's categories, for the key.
     * @param array<string, string>                        $themes     'Y-n' => the month's theme.
     * @param array{organisation: string, printed: string, timeFormat: string, credit?: string} $words
     *
     * @return string The `<style>` block and the sheets. No `<html>` or `<head>`.
     */
    public static function html(array $options, array $events, array $categories, array $themes, array $words): string
    {
        $esc    = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $sheets = self::sheets($options);
        $months = self::SHEETS[(int) $options['sheets']];
        // 📜 A credit line under the footer is given its own height.
        $credit = (string) ($words['credit'] ?? '');
        $extra  = 0.0;
        if ($credit !== '') {
            [$short, $long] = self::PAPERS[(string) $options['paper']];
            $innerMm = ((string) $options['orientation'] === 'landscape' ? $long : $short) - 2 * self::MARGIN_MM;
            $notePt  = 7.5 * self::MAX_FONT_PT[(string) $options['paper']] / 7.0;
            $perLine = max(20, (int) floor(($innerMm * 72 / 25.4) / ($notePt * 0.62)));
            $extra   = ceil(mb_strlen($credit) / $perLine) * $notePt * 1.3 * 25.4 / 72 + 0.5;
        }
        $l      = self::layout((string) $options['paper'], (string) $options['orientation'], $months, $extra);

        $first = $sheets[0][0];
        $lastSheet = $sheets[count($sheets) - 1];
        $last  = $lastSheet[count($lastSheet) - 1];
        $from  = sprintf('%04d-%02d-01', $first[0], $first[1]);
        $to    = self::monthStart($last[0], $last[1])->modify('last day of this month')->format('Y-m-d');

        // Events by day. A timed event over several days gives its time on the
        // first day and says "(continues)" on the others.
        $byDay       = [];
        $membersOnly = false;
        foreach ($events as $event) {
            if ((int) ($event['isPublicRow'] ?? 0) !== 1) {
                $membersOnly = true;
            }
            $start    = (string) $event['startDateTime'];
            $startDay = substr($start, 0, 10);
            $allDay   = (int) ($event['isAllDay'] ?? 0) === 1;
            $days     = I18n::wallClockDays($start, $event['endDateTime'] !== null ? (string) $event['endDateTime'] : null, $from, $to);
            foreach ($days as $day) {
                $label = (string) $event['eventName'];
                if ($day !== $startDay) {
                    $label .= ' (continues)';
                } elseif ($allDay === false && $options['times'] === true) {
                    $label = I18n::formatClockDateTime($start, $words['timeFormat']) . ' ' . $label;
                }
                $byDay[$day][] = [
                    'text'   => $label,
                    'off'    => (string) $event['status'] !== 'published',
                    'colour' => self::colour($event['categoryColor'] ?? null),
                    'style'  => (string) ($event['categoryDisplayStyle'] ?? 'background'),
                ];
            }
        }

        $font  = $l['fontPt'];
        $small = round($font * 0.92, 1);
        $line  = round($font * 1.25, 2);
        $scale = self::MAX_FONT_PT[(string) $options['paper']] / 7.0;
        $title = round(12 * $scale, 1);
        $note  = round(7.5 * $scale, 1);
        $css = '<style>'
            // In millimetres, not by name: A2 and A1 are not paper names CSS
            // knows, and a browser given one prints on A4 without saying so.
            . '@page { size: ' . $l['widthMm'] . 'mm ' . $l['heightMm'] . 'mm; margin: ' . self::MARGIN_MM . 'mm; }'
            . 'body { margin: 0; font-family: "DejaVu Sans", Arial, sans-serif; color: #111; }'
            . '.yp-sheet { page-break-after: always; break-after: page; }'
            . '.yp-sheet-last { page-break-after: auto; break-after: auto; }'
            . '.yp-head { font-size: ' . $title . 'pt; font-weight: bold; line-height: 1.2; margin: 0 0 1mm 0; }'
            . '.yp-key, .yp-foot { font-size: ' . $note . 'pt; line-height: 1.25; margin: 1mm 0 0 0; }'
            . '.yp-key { margin: 0 0 1.5mm 0; }'
            . '.yp-swatch { display: inline-block; width: 2.5mm; height: 2.5mm; border: 0.2mm solid #555; }'
            // The size and line height are set on the TABLE as well as on its
            // cells: otherwise every line box keeps the page's 12pt strut, rows
            // come out taller than asked and the 30th and 31st fall off.
            . '.yp-grid { border-collapse: collapse; font-size: ' . $font . 'pt; line-height: ' . $line . 'pt; }'
            . '.yp-grid th, .yp-grid td { border: 0.2mm solid #999; padding: 0 0.4mm; vertical-align: top; }'
            . '.yp-grid th { height: ' . $l['headMm'] . 'mm; background: #e9ecef; text-align: center; font-size: ' . round($font + 1.5 * $scale, 1) . 'pt; line-height: 1.1; vertical-align: middle; }'
            . '.yp-year { display: block; font-weight: normal; font-size: ' . $small . 'pt; }'
            . '.yp-theme { display: block; font-weight: normal; font-style: italic; font-size: ' . $small . 'pt; }'
            . '.yp-grid td { height: ' . $l['rowMm'] . 'mm; }'
            . '.yp-num { white-space: nowrap; width: ' . round($l['numMm'] - 1.05, 2) . 'mm; font-size: ' . $font . 'pt; line-height: ' . $line . 'pt; }'
            // Where days may use two small lines, the cell's own line box must
            // be the small one, or each small line keeps the full-size height
            // and the row grows.
            . '.yp-day { width: ' . round($l['textMm'] - 1.05, 2) . 'mm; font-size: ' . ($l['tightLines'] === 2 ? $l['tightFontPt'] : $font) . 'pt; line-height: ' . ($l['tightLines'] === 2 ? $l['tightLinePt'] : $line) . 'pt; }'
            . '.yp-line { font-size: ' . $font . 'pt; line-height: ' . $line . 'pt; }'
            . '.yp-line { white-space: nowrap; overflow: hidden; height: ' . $line . 'pt; }'
            . '.yp-off { text-decoration: line-through; }'
            . '.yp-more { font-style: italic; }'
            . '.yp-sat { background: #f7f1df; }'
            . '.yp-sun { background: #f6e3d6; }'
            . '.yp-none { background: #f4f4f4; }'
            . '</style>';

        $out   = $css;
        $total = count($sheets);
        foreach ($sheets as $index => $sheet) {
            $a = self::monthStart($sheet[0][0], $sheet[0][1]);
            $b = self::monthStart($sheet[count($sheet) - 1][0], $sheet[count($sheet) - 1][1]);
            $range = $a->format('Y') === $b->format('Y')
                ? $a->format('F') . " \u{2013} " . $b->format('F Y')
                : $a->format('F Y') . " \u{2013} " . $b->format('F Y');

            $out .= '<div class="yp-sheet' . ($index === $total - 1 ? ' yp-sheet-last' : '') . '">';
            $out .= '<div class="yp-head">' . $esc($words['organisation'] . ': Year planner, ' . $range) . '</div>';
            if ($options['key'] === true) {
                $out .= '<div class="yp-key">' . self::keyHtml($categories, $options, $esc) . '</div>';
            }
            // The column widths are the .yp-num and .yp-day ones above. dompdf
            // adds each cell's padding and border (about 1mm) on top of them,
            // which is why both are 1mm short of their share, and it will not
            // make a column narrower than the longest unbroken line in it,
            // which is why layout() is careful about characters per line.
            // Either mistake pushes the last month off the sheet; the extent
            // check in tools/year-planner-selftest.php measures both.
            $out .= '<table class="yp-grid"><thead><tr>';
            foreach ($sheet as [$y, $m]) {
                $name  = self::monthStart($y, $m)->format($months > 6 ? 'M' : 'F Y');
                $yearLine = $months > 6 ? '<span class="yp-year">' . $y . '</span>' : '';
                $theme = $options['themes'] === true ? trim((string) ($themes[$y . '-' . $m] ?? '')) : '';
                $out  .= '<th colspan="2">' . $esc($name) . $yearLine
                    . ($theme !== '' ? '<span class="yp-theme">' . $esc(self::cut($theme, $l['chars'] + 6)) . '</span>' : '')
                    . '</th>';
            }
            $out .= '</tr></thead><tbody>';
            for ($d = 1; $d <= 31; $d++) {
                $out .= '<tr>';
                foreach ($sheet as [$y, $m]) {
                    if (checkdate($m, $d, $y) === false) {
                        $out .= '<td class="yp-num yp-none"></td><td class="yp-day yp-none"></td>';
                        continue;
                    }
                    $day     = sprintf('%04d-%02d-%02d', $y, $m, $d);
                    $weekday = (int) self::monthStart($y, $m)->modify('+' . ($d - 1) . ' days')->format('N');
                    $shade   = $weekday === 6 ? ' yp-sat' : ($weekday === 7 ? ' yp-sun' : '');
                    $initial = ['', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'][$weekday];

                    $lines = $byDay[$day] ?? [];
                    $tint  = '';
                    foreach ($lines as $one) {
                        if ($one['style'] === 'background' && $one['colour'] !== null && $one['off'] === false) {
                            $tint = ' style="background-color: ' . self::tint($one['colour']) . ';"';
                            break;
                        }
                    }
                    $cell = '';
                    foreach (self::cellLines($lines, $l) as $one) {
                        $classes = 'yp-line' . ($one['off'] === true ? ' yp-off' : '') . ($one['more'] === true ? ' yp-more' : '');
                        $style   = $one['style'] === 'text' && $one['colour'] !== null ? 'color: ' . $one['colour'] . ';' : '';
                        if ($one['tight'] === true) {
                            $style .= 'font-size: ' . $l['tightFontPt'] . 'pt; line-height: ' . $l['tightLinePt'] . 'pt; height: ' . $l['tightLinePt'] . 'pt; overflow: visible;';
                        }
                        $cell .= '<div class="' . $classes . '"' . ($style !== '' ? ' style="' . $style . '"' : '') . '>' . $esc($one['text']) . '</div>';
                    }
                    $numText = $l['lines'] > 1 ? $d . '<br>' . $initial : $d . ' ' . $initial;
                    $out .= '<td class="yp-num' . $shade . '">' . $numText . '</td>'
                        . '<td class="yp-day' . ($tint === '' ? $shade : '') . '"' . $tint . '>' . $cell . '</td>';
                }
                $out .= '</tr>';
            }
            $out .= '</tbody></table>';
            $foot = 'Printed ' . $words['printed'] . '. Page ' . ($index + 1) . ' of ' . $total . '.';
            if ($membersOnly === true) {
                $foot .= ' Includes members-only events. Please do not put this copy on a public noticeboard.';
            }
            $out .= '<div class="yp-foot">' . $esc($foot) . '</div>'
                . ($credit === '' ? '' : '<div class="yp-foot yp-credit">' . $esc($credit) . '</div>')
                . '</div>';
        }

        return $out;
    }

    /**
     * The lines a day's cell shows: all of them where they fit, otherwise as
     * many as fit with the last replaced by "+N more". Each is cut to the
     * width of the column.
     *
     * @param list<array{text: string, off: bool, colour: ?string, style: string}> $lines
     *
     * @return list<array{text: string, off: bool, colour: ?string, style: string, more: bool}>
     */
    public static function fit(array $lines, int $room, int $chars): array
    {
        $count = count($lines);
        $keep  = $count <= $room ? $count : $room - 1;
        if ($count > $room && $room === 1) {
            // One line only: show the first event and how many more there are.
            $suffix = ' +' . ($count - 1);

            return [array_merge($lines[0], [
                'text' => self::cut($lines[0]['text'], max(3, $chars - mb_strlen($suffix))) . $suffix,
                'more' => false,
            ])];
        }

        $out = [];
        for ($i = 0; $i < $keep; $i++) {
            $out[] = array_merge($lines[$i], [
                'text' => self::cut($lines[$i]['text'], $chars),
                'more' => false,
            ]);
        }
        if ($count > $room) {
            $out[] = ['text' => '+' . ($count - $keep) . ' more', 'off' => false, 'colour' => null, 'style' => 'background', 'more' => true];
        }

        return $out;
    }

    /**
     * The lines of one day's cell, on the layout given: as fit() gives them
     * at full size, or two smaller lines where the day needs them and the row
     * has room (see layout()). A single long name takes both lines.
     *
     * @param list<array{text: string, off: bool, colour: ?string, style: string}> $lines
     * @param array<string, mixed>                                                 $l     From layout().
     *
     * @return list<array{text: string, off: bool, colour: ?string, style: string, more: bool, tight: bool}>
     */
    public static function cellLines(array $lines, array $l): array
    {
        $needsMore = count($lines) > 1
            || (count($lines) === 1 && self::width($lines[0]['text']) > (float) $l['chars']);
        if ((int) $l['tightLines'] < 2 || $needsMore === false) {
            return array_map(
                static fn (array $one): array => $one + ['tight' => false],
                self::fit($lines, (int) $l['lines'], (int) $l['chars'])
            );
        }

        $chars = (int) $l['tightChars'];
        if (count($lines) === 1) {
            $text  = $lines[0]['text'];
            $first = self::prefix($text, (float) $chars);
            $space = $first !== $text ? mb_strrpos($first, ' ') : false;
            if ($space !== false && $space >= mb_strlen($first) / 2) {
                $first = mb_substr($text, 0, $space);
            }
            $rest = trim(mb_substr($text, mb_strlen($first)));
            $out  = [array_merge($lines[0], ['text' => $first, 'more' => false, 'tight' => true])];
            if ($rest !== '') {
                $out[] = array_merge($lines[0], ['text' => self::cut($rest, $chars), 'more' => false, 'tight' => true]);
            }

            return $out;
        }

        $shown = array_slice($lines, 0, 2);
        $left  = count($lines) - 2;
        $out   = [];
        foreach ($shown as $index => $one) {
            $suffix = $index === 1 && $left > 0 ? ' +' . $left : '';
            $out[]  = array_merge($one, [
                'text'  => self::cut($one['text'], max(3, $chars - mb_strlen($suffix))) . $suffix,
                'more'  => false,
                'tight' => true,
            ]);
        }

        return $out;
    }

    /**
     * How much of a line a piece of text takes, counted in ordinary letters.
     *
     * Counting characters alone was not enough (#1219): "WOMEN'S MINISTRY" or a
     * name full of Ms is far wider than the same number of small letters, and a
     * line wider than its column widens the column, which pushed December off
     * the sheet. So capitals count for more and the widest letters for more
     * again. Nothing counts for less than one, so ordinary names are cut
     * exactly where they always were.
     */
    private static function width(string $text): float
    {
        $width = 0.0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $width += self::charWidth($char);
        }

        return $width;
    }

    private static function charWidth(string $char): float
    {
        if (preg_match('/[MWmw@%\x{2014}\x{2026}]/u', $char) === 1) {
            return 1.65;
        }
        if (preg_match('/\p{Lu}/u', $char) === 1) {
            return 1.25;
        }

        return mb_strwidth($char, 'UTF-8') > 1 ? 2.0 : 1.0;
    }

    /** The longest start of the text that fits in $room ordinary letters. */
    private static function prefix(string $text, float $room): string
    {
        $out  = '';
        $used = 0.0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $used += self::charWidth($char);
            if ($used > $room) {
                break;
            }
            $out .= $char;
        }

        return $out;
    }

    /** The text as it is where it fits, otherwise cut short with an ellipsis. */
    private static function cut(string $text, int $chars): string
    {
        if (self::width($text) <= (float) $chars) {
            return $text;
        }

        return rtrim(self::prefix($text, (float) $chars - 1.0)) . "\u{2026}";
    }

    /**
     * @param list<array<string, mixed>> $categories
     * @param array<string, mixed>       $options
     */
    private static function keyHtml(array $categories, array $options, callable $esc): string
    {
        $items = [];
        foreach ($categories as $category) {
            if ($options['categories'] !== [] && in_array((int) $category['categoryID'], $options['categories'], true) === false) {
                continue;
            }
            $colour = self::colour($category['color'] ?? null);
            if ($colour === null) {
                continue;
            }
            $name = $esc((string) $category['categoryName']);
            $items[] = (string) ($category['displayStyle'] ?? 'background') === 'text'
                ? '<span style="color: ' . $colour . ';">' . $name . '</span>'
                : '<span class="yp-swatch" style="background-color: ' . self::tint($colour) . ';"></span> ' . $name;
        }

        return $items === [] ? '&nbsp;' : 'Key: ' . implode(' &nbsp; ', $items);
    }

    /** A category colour that is safe to put into a style, or null. */
    private static function colour(mixed $value): ?string
    {
        return is_string($value) === true && preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value) === 1 ? $value : null;
    }

    /**
     * A pale version of a colour for a cell's background, worked out here
     * because dompdf does not know the CSS `color-mix()` the screen uses.
     */
    private static function tint(string $colour): string
    {
        $hex = substr($colour, 1);
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $out = '#';
        foreach (str_split($hex, 2) as $part) {
            $out .= sprintf('%02x', (int) round(hexdec($part) * 0.3 + 255 * 0.7));
        }

        return $out;
    }

    /**
     * The first day of a month as an object to take words from. Built in UTC,
     * which has no clock changes: it is a date on a calendar, not a moment.
     */
    private static function monthStart(int $year, int $month): \DateTimeImmutable
    {
        return new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new \DateTimeZone('UTC'));
    }
}
