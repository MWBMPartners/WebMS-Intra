<?php
// Path: _core/AttendanceReportPdf.php
/**
 * -----------------------------------------------------------------------------
 * Attendance report PDF: the HTML for a format, and the file made from it 📄
 * -----------------------------------------------------------------------------
 * Builds the document for ONE report format (`AttendanceReportFormats`) from the
 * figures `AttendanceReport` works out, and turns it into a PDF with dompdf
 * through `Pdf::renderBytes()` (D-297). Nothing is stored: the bytes go to the
 * caller, who streams them (`attendance/report/pdf`). Do NOT use `Pdf::create()`
 * here and do not add a folder to `Pdf::PART_FOLDERS`: there is no file for an
 * erasure, a backup or the part-file sweep to know about.
 *
 * WHAT A PDF HOLDS: the organisation's name, the title, the dates in full, the
 * moment it was made (on the organisation's own clock), page numbers, each chart
 * WITH ITS TABLE BENEATH (so the figures are in words as well as colour), and the
 * notes the page shows (a record kept both ways, a part month). The logo only
 * where it is a PNG or JPEG of ours that can be read from disk safely.
 *
 * WHAT IT NEVER HOLDS
 *   * NOTES. `AttendanceReport` never reads them, and the one query of its own
 *     here (the headcount list) does not name the column. A record of the type
 *     "Other" is listed as "Other", never as what its note says: this class
 *     NEVER calls `AttendanceRules::listingEvent()`, and no event name is read.
 *   * The anonymous check-ins' figures and the event name they carry: the
 *     ready-made formats have no such section.
 *
 * IF THE CHARTS CANNOT BE DRAWN (the server has no `xml` extension, which the
 * drawing needs, or dompdf throws on a picture): `makeBytes()` makes the PDF
 * again WITHOUT charts and says so in one sentence on the first page. Never a
 * half-made file.
 *
 * WHO MAY ASK: the page does (`AttendanceAccess::mayViewTotals()`); this class
 * checks nobody, and reads only the organisation number it is given.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class AttendanceReportPdf
{
    /** The most lines a headcount list may hold: 600 rows took 1 second and 60 MB, 1,500 took 5.4 seconds and 139 MB. */
    public const LIST_MAX = 600;

    /** Said on the first page when the report is made without its charts. */
    public const NO_CHARTS_SENTENCE = 'The charts could not be drawn on this server; the figures are complete.';

    /** The chart kinds the page may ask for in "As on screen". */
    public const SCREEN_CHARTS = AttendanceReportFormats::CHARTS;

    // ── 📅 dates ─────────────────────────────────────────────────────────────

    /**
     * The first and last day a format's "usual dates" mean today.
     *
     * @param array{from: string, to: string} $asked What the address asked for (used by `as-asked`).
     *
     * @return array{0: string, 1: string}
     */
    public static function datesFor(string $rule, array $asked, string $today): array
    {
        $y = (int) substr($today, 0, 4);
        $m = (int) substr($today, 5, 2);
        $first = static fn (int $year, int $month): string => sprintf('%04d-%02d-01', $year, $month);
        $last  = static function (int $year, int $month) use ($first): string {
            $next = (new \DateTimeImmutable($first($year, $month), new \DateTimeZone('UTC')))->modify('+1 month');

            return $next->modify('-1 day')->format('Y-m-d');
        };
        switch ($rule) {
            case 'this-month':
                return [$first($y, $m), $last($y, $m)];
            case 'last-month':
                $py = $m === 1 ? $y - 1 : $y;
                $pm = $m === 1 ? 12 : $m - 1;

                return [$first($py, $pm), $last($py, $pm)];
            case 'this-year':
                return [$first($y, 1), $y . '-12-31'];
            case 'last-year':
                return [$first($y - 1, 1), ($y - 1) . '-12-31'];
            case 'last-12-months':
                // Twelve calendar months ending with this one: Jan to Dec on a December day.
                $sy = $m === 12 ? $y : $y - 1;
                $sm = $m === 12 ? 1 : $m + 1;

                return [$first($sy, $sm), $today];
            default:
                return [$asked['from'], $asked['to']];
        }
    }

    /**
     * The checked choices for ONE section: the format's dates, the section's
     * own grouping, split and comparison, and the address's `who`. Where the
     * address asked for a comparison between two dates of its own, that stands
     * for any section that compares at all.
     *
     * @param array<string, string> $base The checked choices of the request (`AttendanceReport::choices()['choices']`).
     * @param array<string, mixed>  $format
     * @param array<string, mixed>  $section
     * @param bool                  $onScreen True for the "As on screen" format: its chart section then follows the
     *                                        page's own grouping, split and comparison, so the PDF matches the page.
     *
     * @return array{choices: array<string, string>, problems: list<string>, refused: bool}
     */
    public static function sectionChoices(array $base, array $format, array $section, string $today, bool $onScreen = false): array
    {
        [$from, $to] = self::datesFor((string) ($format['dates'] ?? 'as-asked'), ['from' => $base['from'], 'to' => $base['to']], $today);
        $type    = (string) ($section['type'] ?? '');
        $group   = (string) ($section['group'] ?? 'month');
        $split   = (string) ($section['split'] ?? 'none');
        $compare = (string) ($section['compare'] ?? 'none');
        if ($onScreen === true && $type === 'chart-time') {
            $group   = $base['group'];
            $split   = $base['split'];
            $compare = $base['compare'];
        }
        if ($type === 'chart-type' || $type === 'tree' || $type === 'headcount-groups') {
            $group = 'type';
        }
        if ($type === 'classes') {
            $split = 'class';
        } elseif ($type === 'age-groups') {
            $split = 'age';
        } elseif ($type === 'tree' || $type === 'chart-type' || $type === 'cards' || $type === 'headcount-groups') {
            $split = 'none';
        }
        if ($type === 'comparison' && $compare === 'none') {
            $compare = $base['compare'] !== 'none' ? $base['compare'] : 'none';
        }
        $get = ['from' => $from, 'to' => $to, 'group' => $group, 'split' => $split, 'who' => $base['who'], 'compare' => $compare];
        if ($compare !== 'none' && $base['compare'] === 'custom' && $base['compareFrom'] !== '' && $base['compareTo'] !== '') {
            $get['compare']     = 'custom';
            $get['compareFrom'] = $base['compareFrom'];
            $get['compareTo']   = $base['compareTo'];
        }

        return AttendanceReport::choices($get, $today);
    }

    // ── 🧩 the document ──────────────────────────────────────────────────────

    /**
     * The whole report as one HTML document for dompdf, or a refusal in words.
     * Reads the figures (and, for a headcount list, one query of its own) but
     * writes nothing.
     *
     * @param array<string, mixed> $format  A valid definition (`AttendanceReportFormats::find()['definition']`).
     * @param array<string, string> $base   The request's checked choices.
     * @param array{organisation: string, madeOn: string, today: string, logo?: string, charts?: bool, chart?: string, hide?: list<string>, onScreen?: bool} $context
     *
     * @return array{html: string, from: string, to: string, error: string}
     */
    public static function build(\mysqli $db, int $siteId, array $format, array $base, array $context): array
    {
        $today    = $context['today'];
        $charts   = ($context['charts'] ?? true) === true;
        $sections = is_array($format['sections'] ?? null) === true ? $format['sections'] : [];
        $paper    = (string) ($format['paper'] ?? 'A4') === 'Letter' ? 'Letter' : 'A4';
        $way      = (string) ($format['orientation'] ?? 'portrait') === 'landscape' ? 'landscape' : 'portrait';
        $mm       = $paper === 'Letter' ? ($way === 'landscape' ? 279.4 : 215.9) : ($way === 'landscape' ? 297.0 : 210.0);
        $chartW   = (int) max(320, min(900, floor(($mm - 30) / 25.4 * 96) - 6));

        // The dates the whole report is headed with: the first section's.
        [$from, $to] = self::datesFor((string) ($format['dates'] ?? 'as-asked'), ['from' => $base['from'], 'to' => $base['to']], $today);

        // 🚫 A headcount list over the ceiling is refused BEFORE anything is drawn.
        foreach ($sections as $sec) {
            if (($sec['type'] ?? '') === 'headcount-list') {
                $n = self::listCount($db, $siteId, $from, $to);
                if ($n > self::LIST_MAX) {
                    return ['html' => '', 'from' => $from, 'to' => $to, 'error' => 'The headcount list would have ' . I18n::formatNumber($n) . ' lines, and a PDF holds at most '
                        . I18n::formatNumber(self::LIST_MAX) . '. Choose fewer dates, or download the attendance spreadsheet instead.'];
                }
            }
        }

        $cache  = [];
        $notes  = [];
        $body   = '';
        $figFor = static function (array $sec) use ($db, $siteId, $base, $format, $today, $context, &$cache, &$notes): ?array {
            $sc = self::sectionChoices($base, $format, $sec, $today, ($context['onScreen'] ?? false) === true);
            if ($sc['refused'] === true || count($sc['problems']) > 0) {
                foreach ($sc['problems'] as $p) {
                    $notes[$p] = true;
                }

                // Never shorten a request silently: a problem means the report is refused, in words.
                return null;
            }
            $key = json_encode($sc['choices']);
            if (isset($cache[$key]) === false) {
                $cache[$key] = ['choices' => $sc['choices'], 'figures' => AttendanceReport::figures($db, $siteId, $sc['choices'])];
            }

            return $cache[$key];
        };

        $shown = [];
        foreach ($sections as $i => $sec) {
            $type    = (string) ($sec['type'] ?? '');
            $heading = trim((string) ($sec['heading'] ?? ''));
            if ($type === 'headcount-list') {
                $body .= self::sectionOpen($heading !== '' ? $heading : 'Every record') . self::listHtml($db, $siteId, $from, $to, $base['who']) . '</div>';
                continue;
            }
            $f = $figFor($sec);
            if ($f === null) {
                return ['html' => '', 'from' => $from, 'to' => $to, 'error' => 'This report cannot be made for those dates: ' . implode(' ', array_keys($notes))];
            }
            foreach ($f['figures']['main']['warnings'] as $w) {
                $shown[$w] = true;
            }
            $body .= self::section($sec, $heading, $f['choices'], $f['figures'], $charts, $chartW, $context);
        }

        $first = $cache === [] ? null : reset($cache);
        if ($first !== null) {
            $from = $first['choices']['from'];
            $to   = $first['choices']['to'];
        }
        $noteHtml = '';
        foreach (array_keys($shown) as $w) {
            $noteHtml .= '<div class="note">' . self::esc((string) $w) . '</div>';
        }
        if ($charts === false) {
            $noteHtml = '<div class="note">' . self::esc(self::NO_CHARTS_SENTENCE) . '</div>' . $noteHtml;
        }

        return ['html' => self::document($format, $context, $from, $to, $noteHtml, $body, $paper, $way), 'from' => $from, 'to' => $to, 'error' => ''];
    }

    /**
     * Builds and renders. Answers the PDF's bytes, or the reason there are none.
     * If dompdf throws with charts in, the report is made again without them.
     *
     * @return array{bytes: string, charts: bool, error: string, dompdf: bool, html: string, from: string, to: string}
     */
    public static function makeBytes(\mysqli $db, int $siteId, array $format, array $base, array $context): array
    {
        $out = ['bytes' => '', 'charts' => true, 'error' => '', 'dompdf' => Pdf::isInstalled(), 'html' => '', 'from' => '', 'to' => ''];
        $paper = (string) ($format['paper'] ?? 'A4') === 'Letter' ? 'Letter' : 'A4';
        $way   = (string) ($format['orientation'] ?? 'portrait') === 'landscape' ? 'landscape' : 'portrait';
        foreach ([true, false] as $withCharts) {
            $ctx   = ['charts' => $withCharts] + $context;
            $built = self::build($db, $siteId, $format, $base, $ctx);
            $out['html'] = $built['html'];
            $out['from'] = $built['from'];
            $out['to']   = $built['to'];
            $out['charts'] = $withCharts;
            if ($built['error'] !== '') {
                $out['error'] = $built['error'];

                return $out;
            }
            if ($out['dompdf'] === false) {
                return $out;
            }
            try {
                TimeLimit::atLeast(60);
                $bytes = Pdf::renderBytes($built['html'], $paper, $way);
            } catch (\Throwable $e) {
                Logger::errorPlatform('dompdf', 'Warning', 'ATTENDANCE_REPORT_PDF', $withCharts === true ? 'The attendance report PDF could not be made with charts' : 'The attendance report PDF could not be made', get_class($e));
                $bytes = false;
            }
            if (is_string($bytes) === true && str_starts_with($bytes, '%PDF-') === true) {
                $out['bytes'] = $bytes;

                return $out;
            }
        }
        $out['error'] = 'The PDF could not be made on this server.';

        return $out;
    }

    /**
     * The organisation's own logo as a data address, only if it is a PNG or
     * JPEG file of ours that can be read from disk: an address under `/assets/`
     * in the web folder, a real file inside it, small, and with the picture
     * type it claims. Anything else (an upload, an SVG, a missing file) gives
     * an empty string and the report simply has no logo.
     */
    public static function logoDataUri(): string
    {
        try {
            $shape = Site::logoShapeForContext('header');
            $addr  = $shape === null ? null : Site::logoFor($shape, 'normal');
            if ($addr === null || defined('PORTAL_WEBROOT') === false || str_starts_with($addr, '/assets/') === false
                || preg_match('/\.(png|jpe?g)$/i', $addr) !== 1 || str_contains($addr, '..') === true) {
                return '';
            }
            $root = realpath((string) PORTAL_WEBROOT);
            $file = realpath((string) PORTAL_WEBROOT . str_replace('/', DIRECTORY_SEPARATOR, $addr));
            if ($root === false || $file === false || str_starts_with($file, $root . DIRECTORY_SEPARATOR) === false || is_file($file) === false || filesize($file) > 400000) {
                return '';
            }
            $bytes = file_get_contents($file);
            $info  = $bytes === false ? false : getimagesizefromstring($bytes);
            if ($bytes === false || $info === false || in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true) === false) {
                return '';
            }

            return 'data:' . $info['mime'] . ';base64,' . base64_encode($bytes);
        } catch (\Throwable) {
            return '';
        }
    }

    // ── 🧱 the parts of the page ─────────────────────────────────────────────

    private static function document(array $format, array $context, string $from, string $to, string $notes, string $body, string $paper, string $way): string
    {
        $title  = self::esc((string) ($format['title'] ?? 'Attendance report'));
        $org    = self::esc((string) $context['organisation']);
        $intro  = trim((string) ($format['intro'] ?? ''));
        $logo   = (($format['logo'] ?? false) === true && ($context['logo'] ?? '') !== '')
            ? '<img src="' . self::esc((string) $context['logo']) . '" style="height:34px;float:right;" alt="">' : '';
        $dates  = self::day($from) . ' to ' . self::day($to);
        $css = 'body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#111;}'
            . '@page{margin:15mm 15mm 20mm 15mm;}'
            . 'h1{font-size:17px;margin:0 0 2px 0;} h2{font-size:12px;margin:14px 0 4px 0;} .sub{color:#444;font-size:9px;margin-bottom:6px;}'
            . '.org{font-size:10px;font-weight:bold;color:#333;} .intro{margin:6px 0;font-size:9px;}'
            . '.note{border-left:3px solid #f2a600;background:#fff6e0;padding:3px 6px;margin:4px 0;font-size:8px;}'
            . '.sec{margin-bottom:6px;} .ac-empty{padding:8px;border:1px solid #ccc;color:#444;font-size:9px;}'
            . '.t{display:table;width:100%;border-collapse:collapse;margin:3px 0 4px 0;} .th-g{display:table-header-group;} .tr{display:table-row;}'
            . '.th,.td{display:table-cell;padding:2px 4px;border-bottom:1px solid #ddd;font-size:8px;} .th{font-weight:bold;background:#eeeeee;border-bottom:1px solid #999;}'
            . '.r{text-align:right;} .small{font-size:8px;color:#444;margin:2px 0;}'
            . '.card{display:inline-block;width:23%;border:1px solid #bbb;padding:4px 6px;margin:0 1% 4px 0;} .card b{font-size:14px;display:block;}'
            . '.ac-swatch{display:inline-block;width:7px;height:7px;border:1px solid #444;} .ac-row{margin-bottom:2px;}'
            . '#foot{position:fixed;left:0;right:0;bottom:-12mm;font-size:8px;color:#555;border-top:1px solid #bbb;padding-top:2px;}'
            . '.pn:after{content:"Page " counter(page);}';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $title . '</title><style>' . $css . '</style></head><body>'
            . '<div id="foot"><span class="pn" style="float:right;"></span>' . $org . ' · ' . $title . ' · ' . self::esc($dates) . '</div>'
            . $logo . '<div class="org">' . $org . '</div><h1>' . $title . '</h1>'
            . '<div class="sub">' . self::esc($dates) . ' · Made on ' . self::esc((string) $context['madeOn']) . '</div>'
            . ($intro !== '' ? '<div class="intro">' . nl2br(self::esc($intro), false) . '</div>' : '')
            . $notes . $body . '</body></html>';
    }

    private static function sectionOpen(string $heading): string
    {
        return '<div class="sec"><h2>' . self::esc($heading) . '</h2>';
    }

    /**
     * One section.
     *
     * @param array<string, mixed>  $sec
     * @param array<string, string> $choices
     * @param array<string, mixed>  $figures `AttendanceReport::figures()`
     */
    private static function section(array $sec, string $heading, array $choices, array $figures, bool $charts, int $chartW, array $context): string
    {
        $type = (string) $sec['type'];
        $main = $figures['main'];
        $kind = (string) ($sec['chart'] ?? 'bar');
        $out  = '';
        $defaults = [
            'cards' => 'In figures', 'chart-time' => 'Over time', 'chart-type' => 'By service type', 'tree' => 'By service type',
            'classes' => 'By class', 'age-groups' => 'By age group', 'comparison' => 'Comparison', 'headcount-groups' => 'By headcount group',
        ];
        // 📆 A ready-made heading that names a month or a year is only true for the format's own
        // usual dates; once the dates chosen on the page replace them it says "period" instead.
        if (($context['datesChosen'] ?? false) === true) {
            $heading = ['The month in figures' => 'The period in figures', 'The year in figures' => 'The period in figures', 'Against the month before' => 'Against the period before'][$heading] ?? $heading;
        }
        // 📈 "A line for each year" is drawn only for a few years; over that, one plain line is drawn and the heading says so.
        if ($type === 'chart-time' && $heading === 'By month, a line for each year' && self::lineForEachYearDrawn($main, $figures, $kind) === false) {
            $heading = 'By month';
        }
        $out .= self::sectionOpen($heading !== '' ? $heading : ($defaults[$type] ?? 'Attendance'));
        $out .= '<div class="small">' . self::esc(self::day($main['from']) . ' to ' . self::day($main['to'])) . ($choices['who'] === 'no-helpers' ? ' · without teachers and parents' : '') . '</div>';

        if ($type === 'cards') {
            $out .= self::cards($main);
        } elseif ($type === 'chart-time') {
            $out .= self::chartTime($main, $figures, $choices, $kind, $charts, $chartW, $context);
        } elseif ($type === 'chart-type') {
            $top = [];
            foreach ($main['tree'] as $r) {
                if ($r['kind'] === 'type' && $r['level'] === 0) {
                    $top[] = $r;
                }
            }
            $kind = in_array($kind, ['bar', 'pie', 'doughnut'], true) === true ? $kind : 'bar';
            $out .= self::chartOf($charts, $kind, array_column($top, 'label'), [['name' => 'Headcount', 'values' => array_map(static fn (array $r): int => (int) $r['total']['headcount'], $top)]], $chartW, 240);
            $out .= self::treeTable($main);
        } elseif ($type === 'tree') {
            $out .= self::treeTable($main);
        } elseif ($type === 'classes' || $type === 'age-groups') {
            $out .= self::partsHtml($main, $kind, $charts, $chartW, $type === 'classes' ? 'class' : 'age');
        } elseif ($type === 'comparison') {
            $out .= self::comparisonHtml($main, $figures, $kind, $charts, $chartW);
        } elseif ($type === 'headcount-groups') {
            $out .= self::groupsTable($main);
        }

        return $out . '</div>';
    }

    /** The cards: records, dates, headcount and the two averages. */
    private static function cards(array $main): string
    {
        $t   = $main['totals'];
        $avg = static fn (?float $v): string => $v === null ? 'no records' : I18n::formatNumber($v, 1);
        $card = static fn (string $label, string $value): string => '<div class="card">' . self::esc($label) . '<b>' . self::esc($value) . '</b></div>';

        return '<div>' . $card('Records', I18n::formatNumber((int) $t['records'])) . $card('Different dates', I18n::formatNumber((int) $t['dates']))
            . $card('Headcount', I18n::formatNumber((int) $t['headcount'])) . $card('Average per record', $avg($t['averagePerRecord'])) . '</div>'
            . '<div class="small">Average per date: ' . self::esc($avg($t['averagePerDate'])) . '. A date can hold several records (a Sabbath School class each, for one), '
            . 'so the average per date is the more useful one when comparing weeks.</div>';
    }

    /** The chart over time and the table beneath it. */
    private static function chartTime(array $main, array $figures, array $choices, string $kind, bool $charts, int $chartW, array $context): string
    {
        if (($context['onScreen'] ?? false) === true && in_array((string) ($context['chart'] ?? ''), self::SCREEN_CHARTS, true) === true) {
            $kind = (string) $context['chart'];
        }
        $hide    = is_array($context['hide'] ?? null) === true ? $context['hide'] : [];
        $series  = $main['series'];
        $parts   = $main['parts'];
        $hasComp = $figures['comparison'] !== null;
        $byType  = ($main['group'] ?? '') === 'type';
        $note    = '';
        $labels  = array_column($series, 'label');
        $lines   = [];
        $out     = '';

        // Every line carries the SAME stable key the page's legend uses (`main`, `compare`,
        // `headcount`, a part's `type:12` / `class:5` / `age:youth`, `other`, or `slice:<name>`
        // for a pie slice), so "hidden on the page" means the same thing here.
        $keyed   = static fn (array $l, string $key): array => ['key' => $key] + $l;
        $isHidden = static fn (array $l): bool => in_array((string) ($l['key'] ?? ''), $hide, true) === true;

        // What this chart can be, by what it shows. A kind that cannot be drawn becomes bars, and the page says so.
        $wanted = $kind;
        $why    = '';
        if ($hasComp === true) {
            $kind = in_array($kind, ['bar', 'line'], true) === true && ($byType === false || $kind === 'bar') ? $kind : 'bar';
            $why  = $byType === true ? 'service types are shown, which are not points in time' : 'a comparison is shown';
        } elseif ($byType === true) {
            $kind = in_array($kind, ['bar', 'pie', 'doughnut'], true) === true ? $kind : 'bar';
            $why  = 'the figures are grouped by service type, which are not points in time';
        } elseif ($parts === [] && in_array($kind, ['stacked', 'pie', 'doughnut'], true) === true) {
            $kind = 'bar';
            $why  = 'the figures are not split into parts';
        }
        if ($wanted !== $kind) {
            $note = '<div class="small">Shown as bars because ' . $why . ', so a ' . self::esc($wanted) . ' chart is not offered.</div>';
        }

        if ($hasComp === true && $byType === true) {
            $top    = array_values(array_filter($figures['comparison']['tree'], static fn (array $r): bool => (int) $r['level'] === 0));
            $labels = array_column($top, 'label');
            $lines  = [
                $keyed(['name' => self::day($main['from']) . ' to ' . self::day($main['to']), 'values' => array_map('intval', array_column($top, 'headcount'))], 'main'),
                $keyed(['name' => self::day($figures['compare']['from']) . ' to ' . self::day($figures['compare']['to']), 'values' => array_map('intval', array_column($top, 'compareHeadcount'))], 'compare'),
            ];
        } elseif ($hasComp === true) {
            $bars   = $figures['comparison']['bars'];
            $labels = [];
            foreach ($bars as $b) {
                $labels[] = $b['mainLabel'] !== '' ? $b['mainLabel'] : $b['compareLabel'];
            }
            $lines = [
                $keyed(['name' => self::day($main['from']) . ' to ' . self::day($main['to']), 'values' => array_map('intval', array_column($bars, 'headcount'))], 'main'),
                $keyed(['name' => self::day($figures['compare']['from']) . ' to ' . self::day($figures['compare']['to']), 'values' => array_map('intval', array_column($bars, 'compareHeadcount'))], 'compare'),
            ];
        } elseif ($byType === true) {
            $top = array_values(array_filter($main['tree'], static fn (array $r): bool => $r['kind'] === 'type' && (int) $r['level'] === 0));
            if (in_array($kind, ['pie', 'doughnut'], true) === true) {
                // One slice for each top service type; a slice switched off on the page is left out.
                $slices = [];
                foreach ($top as $r) {
                    $slices[] = ['key' => 'slice:' . $r['label'], 'name' => (string) $r['label'], 'values' => [(int) $r['total']['headcount']]];
                }
                $slices = array_values(array_filter($slices, static fn (array $l): bool => $isHidden($l) === false));
                $labels = array_column($slices, 'name');
                $lines  = [['key' => 'headcount', 'name' => 'Headcount', 'values' => array_map(static fn (array $l): int => $l['values'][0], $slices)]];
                $hide   = [];
            } else {
                $labels = array_column($top, 'label');
                $lines  = [$keyed(['name' => 'Headcount', 'values' => array_map(static fn (array $r): int => (int) $r['total']['headcount'], $top)], 'headcount')];
            }
        } elseif (in_array($kind, ['stacked', 'pie', 'doughnut'], true) === true) {
            $lines = [];
            foreach ($parts as $p) {
                $lines[] = $keyed(['name' => $p['label'], 'values' => array_map(static fn (array $b): int => (int) ($b['parts'][$p['key']] ?? 0), $series)], (string) $p['key']);
            }
            $lines = array_map(static fn (array $l): array => isset($l['key']) === true ? $l : ['key' => 'other'] + $l, AttendanceCharts::foldTail($lines));
            if ($kind !== 'stacked') {
                // A pie slice is hidden by its part's key or by `slice:<name>`, whichever the page sent.
                $lines  = array_values(array_filter($lines, static fn (array $l): bool => $isHidden($l) === false && in_array('slice:' . $l['name'], $hide, true) === false));
                $labels = array_column($lines, 'name');
                $lines  = [['key' => 'headcount', 'name' => 'Headcount', 'values' => array_map(static fn (array $l): int => (int) array_sum($l['values']), $lines)]];
                $hide   = [];
            }
        } elseif (self::lineForEachYearDrawn($main, $figures, $kind) === true) {
            [$labels, $lines] = self::lineForEachYear($main);
            $lines = array_map(static fn (array $l): array => ['key' => 'year:' . $l['name']] + $l, $lines);
            $note .= '<div class="small">One line for each year, January to December.</div>';
        } else {
            $lines = [$keyed(['name' => 'Headcount', 'values' => array_map('intval', array_column($series, 'headcount'))], 'headcount')];
        }
        $lines = array_values(array_filter($lines, static fn (array $l): bool => $isHidden($l) === false));

        $out .= $note . self::chartOf($charts, $kind, $labels, $lines, $chartW, 250);

        // the table beneath
        if ($byType === true) {
            return $out . ($hasComp === true ? self::comparisonTreeTable($figures['comparison']) : self::treeTable($main));
        }
        if ($hasComp === true) {
            $rows = '';
            foreach ($figures['comparison']['bars'] as $b) {
                $rows .= self::tr([$b['mainLabel'], I18n::formatNumber((int) $b['headcount']), $b['compareLabel'], I18n::formatNumber((int) $b['compareHeadcount']), self::changeWords($b)], [0, 1, 0, 1, 1]);
            }

            return $out . self::table(['This period', 'Headcount', 'Compared with', 'Headcount', 'Change'], $rows, [0, 1, 0, 1, 1])
                . ($figures['comparison']['lengthNote'] !== '' ? '<div class="note">' . self::esc($figures['comparison']['lengthNote']) . '</div>' : '');
        }
        $partCols = $main['parts'] === [] ? [] : AttendanceCharts::foldTail(array_map(
            static fn (array $p): array => ['name' => $p['label'], 'values' => array_map(static fn (array $b): int => (int) ($b['parts'][$p['key']] ?? 0), $series)],
            $main['parts']
        ));
        $head  = ['Period', 'Records', 'Headcount', 'Average per record'];
        $align = [0, 1, 1, 1];
        foreach ($partCols as $pc) {
            $head[]  = $pc['name'];
            $align[] = 1;
        }
        $rows = '';
        foreach ($series as $i => $b) {
            $cells = [$b['label'] . ($b['partial'] === true ? ' (part)' : ''), I18n::formatNumber((int) $b['records']), I18n::formatNumber((int) $b['headcount']),
                $b['averagePerRecord'] === null ? 'none' : I18n::formatNumber($b['averagePerRecord'], 1)];
            foreach ($partCols as $pc) {
                $cells[] = I18n::formatNumber((int) ($pc['values'][$i] ?? 0));
            }
            $rows .= self::tr($cells, $align);
        }
        $t = $main['totals'];
        $cells = ['Whole period', I18n::formatNumber((int) $t['records']), I18n::formatNumber((int) $t['headcount']), $t['averagePerRecord'] === null ? 'none' : I18n::formatNumber($t['averagePerRecord'], 1)];
        foreach ($partCols as $pc) {
            $cells[] = I18n::formatNumber((int) array_sum($pc['values']));
        }
        $rows .= self::tr($cells, $align, true);
        $out .= self::table($head, $rows, $align);
        if ($main['parts'] !== []) {
            $out .= self::partsTotals($main);
        }

        return $out;
    }

    /**
     * Whether a month chart is drawn as one line for each year (twelve months
     * across, a colour for each year): only for a plain month chart over more
     * than one year, and only while every year can have its own colour.
     */
    private static function lineForEachYearDrawn(array $main, array $figures, string $kind): bool
    {
        return $figures['comparison'] === null && ($main['group'] ?? '') === 'month' && self::spansYears($main) === true && $kind !== 'stacked'
            && in_array($kind, ['pie', 'doughnut'], true) === false && count(self::yearsOf($main)) <= count(AttendanceCharts::PALETTE);
    }

    private static function spansYears(array $main): bool
    {
        return substr($main['from'], 0, 4) !== substr($main['to'], 0, 4);
    }

    /** @return list<string> */
    private static function yearsOf(array $main): array
    {
        $y = [];
        foreach ($main['series'] as $b) {
            $y[substr($b['key'], 0, 4)] = true;
        }

        return array_map('strval', array_keys($y));
    }

    /**
     * Twelve month names and one line for each year.
     *
     * @return array{0: list<string>, 1: list<array{name: string, values: list<int>}>}
     */
    private static function lineForEachYear(array $main): array
    {
        $labels = [];
        for ($m = 1; $m <= 12; $m++) {
            $labels[] = I18n::formatClockDateTime(sprintf('2001-%02d-01 00:00:00', $m), 'M');
        }
        $lines = [];
        foreach (self::yearsOf($main) as $y) {
            $lines[$y] = ['name' => $y, 'values' => array_fill(0, 12, 0)];
        }
        foreach ($main['series'] as $b) {
            $lines[substr($b['key'], 0, 4)]['values'][(int) substr($b['key'], 5, 2) - 1] = (int) $b['headcount'];
        }

        return [$labels, array_values($lines)];
    }

    /** Classes or age groups: a chart of the parts and the table beneath. */
    private static function partsHtml(array $main, string $kind, bool $charts, int $chartW, string $split): string
    {
        $parts = $main['parts'];
        if ($parts === []) {
            return '<div class="ac-empty">Nothing was recorded ' . ($split === 'class' ? 'for a class' : 'with an age group') . ' in these dates.</div>';
        }
        $kind  = in_array($kind, ['bar', 'pie', 'doughnut'], true) === true ? $kind : 'bar';
        $lines = AttendanceCharts::foldTail(array_map(static fn (array $p): array => ['name' => $p['label'], 'values' => [(int) $p['headcount']]], $parts));
        $out   = self::chartOf($charts, $kind, array_column($lines, 'name'), [['name' => 'Headcount', 'values' => array_map(static fn (array $l): int => $l['values'][0], $lines)]], $chartW, 240);

        return $out . self::partsTotals($main)
            . '<div class="small">' . ($split === 'class'
                ? 'A line with no class (the whole service counted together) is "Not by class", so the rows add up to the headcount.'
                : 'An age group is the one set on the class, or on the nearest type above it; "No age group" has none.') . '</div>';
    }

    /** Each part's headcount and its share of all the parts. */
    private static function partsTotals(array $main): string
    {
        $sum = 0;
        foreach ($main['parts'] as $p) {
            $sum += (int) $p['headcount'];
        }
        $rows = '';
        foreach ($main['parts'] as $p) {
            $rows .= self::tr([$p['label'], I18n::formatNumber((int) $p['headcount']), $sum > 0 ? sprintf('%.1F', $p['headcount'] / $sum * 100) . '%' : '0%'], [0, 1, 1]);
        }

        return self::table(['Part', 'Headcount', 'Share'], $rows, [0, 1, 1]);
    }

    /** The tree of service types, with its figures. */
    private static function treeTable(array $main): string
    {
        if ($main['tree'] === []) {
            return '<div class="ac-empty">No attendance was recorded in these dates.</div>';
        }
        $trusted = $main['selfCheck']['ok'] === true;
        $head    = ['Service type', 'Records', 'Dates', $trusted ? 'Headcount' : 'Headcount (this row only)', 'Average per record', 'Average per date'];
        $align   = [0, 1, 1, 1, 1, 1];
        $rows    = '';
        foreach ($main['tree'] as $r) {
            $f = $trusted === true ? $r['total'] : $r['direct'];
            $rows .= self::tr([
                ['indent' => (int) $r['level'], 'text' => $r['label'] . ($r['code'] !== '' && $r['kind'] === 'type' ? ' (' . $r['code'] . ')' : '') . ($r['isActive'] === false ? ' - switched off' : '')],
                I18n::formatNumber((int) $f['records']), I18n::formatNumber((int) $f['dates']), I18n::formatNumber((int) $f['headcount']),
                $f['averagePerRecord'] === null ? 'none' : I18n::formatNumber($f['averagePerRecord'], 1),
                $f['averagePerDate'] === null ? 'none' : I18n::formatNumber($f['averagePerDate'], 1),
            ], $align, $r['level'] === 0 && $r['kind'] === 'type');
        }

        return self::table($head, $rows, $align)
            . ($trusted === false ? '<div class="note">The figures for each service type do not add up to the overall total, so the subtotals are not shown. This has been noted.</div>' : '')
            . '<div class="small">Each row counts everything under it. "Records" counts different records, so a record with a count for each class is one record. '
            . '"Average per record" is the headcount divided by the records; for a type with classes, "average per date" is the better figure to compare.</div>';
    }

    /** Two periods side by side. */
    private static function comparisonHtml(array $main, array $figures, string $kind, bool $charts, int $chartW): string
    {
        $c = $figures['comparison'];
        if ($c === null) {
            return '<div class="ac-empty">There is no second period to compare with. Choose one in the address, or use a format that compares.</div>';
        }
        $kind = in_array($kind, ['bar', 'line'], true) === true ? $kind : 'bar';
        $bars = $c['bars'];
        $out  = self::chartOf($charts, $kind, array_map(static fn (array $b): string => $b['mainLabel'] !== '' ? $b['mainLabel'] : $b['compareLabel'], $bars), [
            ['name' => self::day($main['from']) . ' to ' . self::day($main['to']), 'values' => array_map('intval', array_column($bars, 'headcount'))],
            ['name' => self::day($figures['compare']['from']) . ' to ' . self::day($figures['compare']['to']), 'values' => array_map('intval', array_column($bars, 'compareHeadcount'))],
        ], $chartW, 250);
        $rows = '';
        foreach (['records' => 'Records', 'dates' => 'Different dates', 'headcount' => 'Headcount'] as $k => $label) {
            $t = $c['totals'][$k];
            $rows .= self::tr([$label, I18n::formatNumber((int) $t['now']), I18n::formatNumber((int) $t['earlier']), self::changeWords($t)], [0, 1, 1, 1]);
        }
        $out .= self::table(['', self::day($main['from']) . ' to ' . self::day($main['to']), self::day($figures['compare']['from']) . ' to ' . self::day($figures['compare']['to']), 'Change'], $rows, [0, 1, 1, 1]);
        if ($c['lengthNote'] !== '') {
            $out .= '<div class="note">' . self::esc($c['lengthNote']) . '</div>';
        }

        return $out . self::comparisonTreeTable($c);
    }

    /** Every service type of either period, with its headcount in each. */
    private static function comparisonTreeTable(array $c): string
    {
        $rows = '';
        foreach ($c['tree'] as $r) {
            $rows .= self::tr([['indent' => (int) $r['level'], 'text' => $r['label']], I18n::formatNumber((int) $r['headcount']), I18n::formatNumber((int) $r['compareHeadcount']), self::changeWords($r)], [0, 1, 1, 1]);
        }

        return $rows === '' ? '' : self::table(['Service type', 'Headcount', 'Headcount before', 'Change'], $rows, [0, 1, 1, 1]);
    }

    private static function groupsTable(array $main): string
    {
        $rows = '';
        foreach ($main['groups'] as $g) {
            $rows .= self::tr([$g['label'], I18n::formatNumber((int) $g['headcount'])], [0, 1]);
        }
        if ($rows === '') {
            return '<div class="ac-empty">No headcount was recorded in these dates.</div>';
        }

        return self::table(['Headcount group', 'Headcount'], $rows, [0, 1]) . '<div class="small">' . self::esc((string) $main['groupNote']) . '</div>';
    }

    // ── 📋 the headcount list ────────────────────────────────────────────────

    /** How many records the list would hold. Counts sessions only. */
    public static function listCount(\mysqli $db, int $siteId, string $from, string $to): int
    {
        $stmt = $db->prepare('SELECT COUNT(*) AS n FROM `tblAttendanceSessions` WHERE `siteID` = ? AND `isDeleted` = 0 AND `sessionDate` >= ? AND `sessionDate` <= ?');
        if ($stmt === false) {
            return 0;
        }
        $stmt->bind_param('iss', $siteId, $from, $to);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return (int) ($row['n'] ?? 0);
    }

    /**
     * A line for each record: day, service type (with its parent's short code),
     * headcount. ONE statement of its own, and it names NO notes column and no
     * event: an "Other" record is listed as "Other".
     */
    private static function listHtml(\mysqli $db, int $siteId, string $from, string $to, string $who): string
    {
        $join = $who === 'no-helpers' ? " AND (c.`who` IS NULL OR c.`who` NOT IN ('leaders','helpers'))" : '';
        $stmt = $db->prepare(
            'SELECT s.`sessionID`, s.`sessionDate`, s.`serviceTypeID`, COALESCE(SUM(c.`headcount`), 0) AS head '
            . 'FROM `tblAttendanceSessions` s LEFT JOIN `tblAttendanceCounts` c ON c.`sessionID` = s.`sessionID`' . $join . ' '
            . 'WHERE s.`siteID` = ? AND s.`isDeleted` = 0 AND s.`sessionDate` >= ? AND s.`sessionDate` <= ? '
            . 'GROUP BY s.`sessionID`, s.`sessionDate`, s.`serviceTypeID` ORDER BY s.`sessionDate`, s.`sessionID` LIMIT ' . (self::LIST_MAX + 1)
        );
        if ($stmt === false) {
            return '<div class="ac-empty">The records could not be read.</div>';
        }
        $stmt->bind_param('iss', $siteId, $from, $to);
        $stmt->execute();
        $res  = $stmt->get_result();
        $map  = AttendanceRules::typeMap($db, $siteId);
        $rows = '';
        $n    = 0;
        $sum  = 0;
        while ($r = $res->fetch_assoc()) {
            if (++$n > self::LIST_MAX) {
                break;
            }
            $label = AttendanceRules::typeLabel($map, (int) $r['serviceTypeID']);
            $sum  += (int) $r['head'];
            $rows .= self::tr([self::day((string) $r['sessionDate']), $label !== '' ? $label : 'Type not found', I18n::formatNumber((int) $r['head'])], [0, 0, 1]);
        }
        $stmt->close();
        if ($rows === '') {
            return '<div class="ac-empty">No attendance was recorded in these dates.</div>';
        }
        $rows .= self::tr(['Total', I18n::formatNumber($n) . ' records', I18n::formatNumber($sum)], [0, 0, 1], true);

        return self::table(['Day', 'Service type', 'Headcount'], $rows, [0, 0, 1]);
    }

    // ── 🧱 small helpers ─────────────────────────────────────────────────────

    /** A chart, or nothing at all when charts are off (the table beneath still says it all). */
    private static function chartOf(bool $charts, string $kind, array $labels, array $series, int $w, int $h): string
    {
        if ($charts === false) {
            return '';
        }

        return AttendanceCharts::draw($kind, $labels, $series, ['width' => $w, 'height' => $h, 'format' => static fn (int|float $n): string => I18n::formatNumber((int) $n)]);
    }

    /** "+12 (+4.5%)", "-3 (-1.0%)", or "+5 (no earlier figure)". */
    private static function changeWords(array $c): string
    {
        $sign = $c['change'] > 0 ? '+' : '';
        $pc   = $c['percent'] === null ? 'no earlier figure' : ($c['percent'] > 0 ? '+' : '') . sprintf('%.1F', $c['percent']) . '%';

        return $sign . I18n::formatNumber((int) $c['change']) . ' (' . $pc . ')';
    }

    /**
     * @param list<string> $head
     * @param list<int>    $align 1 = right
     */
    private static function table(array $head, string $rows, array $align): string
    {
        $h = '';
        foreach ($head as $i => $label) {
            $h .= '<div class="th' . (($align[$i] ?? 0) === 1 ? ' r' : '') . '">' . self::esc($label) . '</div>';
        }

        return '<div class="t"><div class="th-g"><div class="tr">' . $h . '</div></div>' . $rows . '</div>';
    }

    /**
     * @param list<string|array{indent: int, text: string}> $cells
     * @param list<int> $align
     */
    private static function tr(array $cells, array $align, bool $bold = false): string
    {
        $o = '';
        foreach ($cells as $i => $c) {
            $style = '';
            $text  = $c;
            if (is_array($c) === true) {
                $style = 'padding-left:' . (4 + 10 * $c['indent']) . 'px;';
                $text  = $c['text'];
            }
            $o .= '<div class="td' . (($align[$i] ?? 0) === 1 ? ' r' : '') . '" style="' . $style . ($bold === true ? 'font-weight:bold;' : '') . '">' . self::esc((string) $text) . '</div>';
        }

        return '<div class="tr" style="page-break-inside:avoid;">' . $o . '</div>';
    }

    private static function day(string $day): string
    {
        return I18n::formatClockDateTime($day . ' 00:00:00', 'j F Y');
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
