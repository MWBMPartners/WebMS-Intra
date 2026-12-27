<?php
// Path: _core/AttendanceCharts.php
/**
 * -----------------------------------------------------------------------------
 * Attendance charts for a PDF: shapes drawn by the portal, words by HTML 📈
 * -----------------------------------------------------------------------------
 * The ONE place that draws a chart for an attendance report PDF (D-297). A
 * chart here is two layers laid on top of each other:
 *
 *   1. the SHAPES (bars, lines, shaded areas, pie and doughnut slices) as an
 *      SVG picture, put into the page as a data address so nothing is fetched;
 *   2. the WORDS (axis numbers, month names, the figures above the bars, the
 *      legend, the middle of a doughnut) as ordinary HTML placed over it.
 *
 * WHY IT IS BUILT THIS WAY (all measured by the planner on dompdf 3.1.5, and
 * re-checked by `tools/attendance-report-pdf-selftest.php`):
 *   * Curved arcs (`A` in a path) do NOT draw in dompdf: a faint line comes out.
 *     So a pie or doughnut slice is a polygon with a point every two degrees.
 *   * Words INSIDE the drawing lose letters: "Łódź" came out as "?ód?" because
 *     the drawing part only knows the three basic PDF fonts. So there is never
 *     a `<text>` in the picture; the words are HTML in DejaVu Sans.
 *   * `gd` is not something this product requires, and a picture made by it
 *     would need a font file and print blurred. The shapes stay sharp lines.
 *
 * The output is DETERMINISTIC: the same figures always give the same bytes (no
 * random numbers, no clock, numbers written with a fixed format), so a test can
 * compare two runs and a changed chart is a changed figure.
 *
 * WHAT IT DOES NOT DO: it reads no database, no setting and no person. It is
 * given labels and numbers and returns HTML. It never takes a note or an event
 * name: whatever the caller hands over is all it can print.
 *
 * COLOURS: eight, taken from the report page's light set; four are pale against
 * white, so every shape also has a thin dark outline and the figures are always
 * printed in words (the table under each chart, and the legend), never by
 * colour alone.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class AttendanceCharts
{
    /** The kinds of chart this class can draw. */
    public const KINDS = ['bar', 'line', 'area', 'stacked', 'pie', 'doughnut'];

    /** Colours for the parts, in order. A part keeps its colour by its position, never by its size. */
    public const PALETTE = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'];

    /** The most parts that keep a colour of their own; the rest are folded into "Other". */
    public const MAX_PARTS = 7;

    /** Colour of the outline round every shape, and of the axis lines. */
    private const OUTLINE = '#444444';

    /** The pale grid lines behind a bar, line or area chart. */
    private const GRID = '#d9d9d9';

    /** One slice of a pie or ring is a straight edge every this many degrees. */
    private const DEGREES_PER_POINT = 2;

    /**
     * Folds every part past the seventh into one "Other (n types)" part, so
     * only the chart changes (the table beneath always lists every one).
     *
     * @param list<array{name: string, values: list<int>}> $parts In their proper order.
     *
     * @return list<array{name: string, values: list<int>}>
     */
    public static function foldTail(array $parts, string $otherWord = 'types'): array
    {
        if (count($parts) <= self::MAX_PARTS) {
            return array_values($parts);
        }
        $keep = array_slice($parts, 0, self::MAX_PARTS);
        $rest = array_slice($parts, self::MAX_PARTS);
        $sum  = [];
        foreach ($rest as $p) {
            foreach ($p['values'] as $i => $v) {
                $sum[$i] = ($sum[$i] ?? 0) + $v;
            }
        }
        ksort($sum);
        $keep[] = ['name' => 'Other (' . count($rest) . ' ' . $otherWord . ')', 'values' => array_values($sum)];

        return $keep;
    }

    /**
     * One finished chart as HTML for dompdf: a block holding the picture, the
     * words over it, and a legend. When there is nothing to draw it is one
     * plain sentence instead.
     *
     * @param string                                          $kind       One of KINDS.
     * @param list<string>                                    $labels     One per category (month, week, type...), already in words.
     * @param list<array{name: string, values: list<int>}>    $series     One per line/bar colour; `values` has one number per label. A pie or ring uses the FIRST series' values as the slices.
     * @param array{width?: int, height?: int, format?: callable(int|float): string} $options Size in pixels (96 to a screen inch) and a number writer.
     */
    public static function draw(string $kind, array $labels, array $series, array $options = []): string
    {
        $kind = in_array($kind, self::KINDS, true) === true ? $kind : 'bar';
        $w    = max(240, min(900, (int) ($options['width'] ?? 640)));
        $h    = max(140, min(500, (int) ($options['height'] ?? 260)));
        $fmt  = $options['format'] ?? static fn (int|float $n): string => number_format((float) $n, 0, '.', ',');

        $total = 0;
        foreach ($series as $s) {
            foreach ($s['values'] as $v) {
                $total += max(0, (int) $v);
            }
        }
        if (count($labels) === 0 || count($series) === 0 || $total <= 0) {
            return '<div class="ac-empty">There is nothing to chart: no attendance was recorded in these dates.</div>';
        }

        if ($kind === 'pie' || $kind === 'doughnut') {
            return self::pie($kind, $labels, $series[0]['values'], $w, $h, $fmt);
        }

        return self::axes($kind, $labels, $series, $w, $h, $fmt);
    }

    // ── 📊 bars, lines, areas, stacks ────────────────────────────────────────

    /**
     * @param list<string>                                 $labels
     * @param list<array{name: string, values: list<int>}> $series
     */
    private static function axes(string $kind, array $labels, array $series, int $w, int $h, callable $fmt): string
    {
        $n      = count($labels);
        $series = array_slice($series, 0, count(self::PALETTE));
        $left   = 46;
        $right  = 10;
        $top    = 14;
        $bottom = 30;
        $pw     = $w - $left - $right;
        $ph     = $h - $top - $bottom;

        // The tallest thing drawn: a stack adds its series, the rest stand beside each other.
        $max = 0;
        for ($i = 0; $i < $n; $i++) {
            if ($kind === 'stacked') {
                $sum = 0;
                foreach ($series as $s) {
                    $sum += max(0, (int) ($s['values'][$i] ?? 0));
                }
                $max = max($max, $sum);
            } else {
                foreach ($series as $s) {
                    $max = max($max, max(0, (int) ($s['values'][$i] ?? 0)));
                }
            }
        }
        [$axisMax, $step] = self::niceScale($max);
        $y = static fn (float $v): float => $top + $ph - ($v / $axisMax) * $ph;
        $slot = $pw / $n;

        $svg   = '';
        $words = '';

        // grid lines and the numbers beside them
        for ($t = 0; $t <= $axisMax; $t += $step) {
            $gy   = self::f($y((float) $t));
            $svg .= '<line x1="' . self::f((float) $left) . '" y1="' . $gy . '" x2="' . self::f((float) ($w - $right)) . '" y2="' . $gy
                . '" stroke="' . ($t === 0 ? self::OUTLINE : self::GRID) . '" stroke-width="1"/>';
            $words .= self::box(0, (float) $y((float) $t) - 5, (float) ($left - 5), 10, self::esc($fmt($t)), 'text-align:right;');
        }

        $count = count($series);
        $showValues = $n <= 14 && $count === 1 && $kind !== 'stacked';
        if ($kind === 'bar' || $kind === 'stacked') {
            $groupW = $slot * 0.72;
            $barW   = $kind === 'stacked' ? $groupW : $groupW / max(1, $count);
            for ($i = 0; $i < $n; $i++) {
                $x0     = $left + $i * $slot + ($slot - $groupW) / 2;
                $stackY = 0;
                foreach ($series as $si => $s) {
                    $v = max(0, (int) ($s['values'][$i] ?? 0));
                    if ($v === 0) {
                        continue;
                    }
                    $bh = ($v / $axisMax) * $ph;
                    if ($kind === 'stacked') {
                        $by = $top + $ph - $stackY - $bh;
                        $bx = $x0;
                        $stackY += $bh;
                    } else {
                        $by = $top + $ph - $bh;
                        $bx = $x0 + $si * $barW;
                    }
                    $svg .= '<rect x="' . self::f($bx) . '" y="' . self::f($by) . '" width="' . self::f($barW) . '" height="' . self::f($bh)
                        . '" fill="' . self::PALETTE[$si] . '" stroke="' . self::OUTLINE . '" stroke-width="0.6"/>';
                    if ($showValues === true) {
                        $words .= self::box($left + $i * $slot, $by - 11, $slot, 10, self::esc($fmt($v)), 'text-align:center;');
                    }
                }
                if ($kind === 'stacked' && $count > 0) {
                    $sumV = 0;
                    foreach ($series as $s) {
                        $sumV += max(0, (int) ($s['values'][$i] ?? 0));
                    }
                    if ($n <= 14 && $sumV > 0) {
                        $words .= self::box($left + $i * $slot, $top + $ph - $stackY - 11, $slot, 10, self::esc($fmt($sumV)), 'text-align:center;');
                    }
                }
            }
        } else {
            foreach ($series as $si => $s) {
                $pts  = [];
                for ($i = 0; $i < $n; $i++) {
                    $pts[] = [$left + ($i + 0.5) * $slot, $y((float) max(0, (int) ($s['values'][$i] ?? 0)))];
                }
                if ($kind === 'area') {
                    $poly = self::f($pts[0][0]) . ',' . self::f($y(0.0));
                    foreach ($pts as $p) {
                        $poly .= ' ' . self::f($p[0]) . ',' . self::f($p[1]);
                    }
                    $poly .= ' ' . self::f($pts[$n - 1][0]) . ',' . self::f($y(0.0));
                    $svg  .= '<polygon points="' . $poly . '" fill="' . self::PALETTE[$si] . '" fill-opacity="0.35" stroke="none"/>';
                }
                $line = '';
                foreach ($pts as $p) {
                    $line .= ($line === '' ? '' : ' ') . self::f($p[0]) . ',' . self::f($p[1]);
                }
                if ($n === 1) {
                    $line .= ' ' . self::f($pts[0][0] + 0.01) . ',' . self::f($pts[0][1]);
                }
                $svg .= '<polyline points="' . $line . '" fill="none" stroke="' . self::PALETTE[$si] . '" stroke-width="2.2" stroke-linejoin="round"/>';
                if ($n <= 40) {
                    foreach ($pts as $p) {
                        // A square marker: a circle would need arcs, which do not draw here.
                        $svg .= '<rect x="' . self::f($p[0] - 2.2) . '" y="' . self::f($p[1] - 2.2) . '" width="4.4" height="4.4" fill="'
                            . self::PALETTE[$si] . '" stroke="' . self::OUTLINE . '" stroke-width="0.5"/>';
                    }
                }
                if ($count === 1 && $n <= 14) {
                    for ($i = 0; $i < $n; $i++) {
                        $words .= self::box($left + $i * $slot, $pts[$i][1] - 14, $slot, 10, self::esc($fmt((int) ($s['values'][$i] ?? 0))), 'text-align:center;');
                    }
                }
            }
        }

        // the names under the axis: every label if they fit, otherwise every few
        $every = max(1, (int) ceil($n / max(1, (int) floor($pw / 46))));
        for ($i = 0; $i < $n; $i += $every) {
            $span   = $slot * $every;
            $words .= self::box($left + $i * $slot - ($span - $slot) / 2, (float) ($top + $ph + 4), $span, 24, self::esc($labels[$i]), 'text-align:center;line-height:9px;');
        }

        $legend = '';
        if ($count > 1) {
            foreach ($series as $si => $s) {
                $legend .= self::legendItem(self::PALETTE[$si], $s['name']);
            }
        }

        return self::wrap($w, $h, $svg, $words, $legend);
    }

    // ── 🥧 pie and doughnut ──────────────────────────────────────────────────

    /**
     * @param list<string> $labels
     * @param list<int>    $values
     */
    private static function pie(string $kind, array $labels, array $values, int $w, int $h, callable $fmt): string
    {
        $slices = [];
        $total  = 0;
        foreach ($labels as $i => $label) {
            $v = max(0, (int) ($values[$i] ?? 0));
            if ($v > 0) {
                $slices[] = ['label' => $label, 'value' => $v, 'colour' => self::PALETTE[count($slices) % count(self::PALETTE)]];
                $total   += $v;
            }
        }
        $diameter = min($h - 20, (int) ($w * 0.42));
        $r        = $diameter / 2;
        $cx       = 10 + $r;
        $cy       = $h / 2;
        $inner    = $kind === 'doughnut' ? $r * 0.55 : 0.0;

        $svg   = '';
        $angle = -90.0;
        foreach ($slices as $s) {
            $sweep = $s['value'] / $total * 360.0;
            $end   = $angle + $sweep;
            $steps = max(1, (int) ceil($sweep / self::DEGREES_PER_POINT));
            $outer = [];
            for ($k = 0; $k <= $steps; $k++) {
                $a       = deg2rad($angle + $sweep * $k / $steps);
                $outer[] = [$cx + $r * cos($a), $cy + $r * sin($a)];
            }
            $pts = [];
            if ($inner > 0) {
                foreach ($outer as $p) {
                    $pts[] = $p;
                }
                for ($k = $steps; $k >= 0; $k--) {
                    $a     = deg2rad($angle + $sweep * $k / $steps);
                    $pts[] = [$cx + $inner * cos($a), $cy + $inner * sin($a)];
                }
            } else {
                $pts[] = [$cx, $cy];
                foreach ($outer as $p) {
                    $pts[] = $p;
                }
            }
            $poly = '';
            foreach ($pts as $p) {
                $poly .= ($poly === '' ? '' : ' ') . self::f($p[0]) . ',' . self::f($p[1]);
            }
            // A white edge is the gap between slices, so two pale ones never run together.
            $svg  .= '<polygon points="' . $poly . '" fill="' . $s['colour'] . '" stroke="#ffffff" stroke-width="1.5" stroke-linejoin="round"/>';
            $angle = $end;
        }

        $words = '';
        if ($kind === 'doughnut') {
            $words .= self::box($cx - $inner, $cy - 12, $inner * 2, 24, '<b>' . self::esc($fmt($total)) . '</b><br>in all', 'text-align:center;line-height:12px;');
        }
        $legend = '';
        $rows   = '';
        foreach ($slices as $s) {
            $pc    = sprintf('%.1F', $s['value'] / $total * 100);
            $rows .= '<div class="ac-row"><span class="ac-swatch" style="background:' . $s['colour'] . ';"></span> '
                . self::esc($s['label']) . ': ' . self::esc($fmt($s['value'])) . ' (' . $pc . '%)</div>';
        }
        $words .= '<div style="position:absolute;left:' . self::f($cx + $r + 22) . 'px;top:10px;width:' . self::f($w - ($cx + $r + 28))
            . 'px;font-size:8px;line-height:12px;color:#222;">' . $rows . '</div>';

        return self::wrap($w, $h, $svg, $words, $legend);
    }

    // ── 🧱 helpers ───────────────────────────────────────────────────────────

    /** The picture and the words over it, as one block of fixed size. */
    private static function wrap(int $w, int $h, string $svg, string $words, string $legend): string
    {
        $picture = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '">' . $svg . '</svg>';
        $uri     = 'data:image/svg+xml;base64,' . base64_encode($picture);

        return '<div class="ac-chart" style="position:relative;width:' . $w . 'px;height:' . $h . 'px;font-size:8px;color:#222;">'
            . '<img src="' . $uri . '" width="' . $w . '" height="' . $h . '" style="position:absolute;left:0;top:0;" alt="">'
            . $words . '</div>'
            . ($legend !== '' ? '<div class="ac-legend" style="font-size:8px;margin-top:3px;">' . $legend . '</div>' : '');
    }

    /** A small box of words at a place on the chart. `$html` must already be safe. */
    private static function box(float $x, float $y, float $w, float $h, string $html, string $style = ''): string
    {
        return '<div style="position:absolute;left:' . self::f($x) . 'px;top:' . self::f($y) . 'px;width:' . self::f($w) . 'px;height:'
            . self::f($h) . 'px;overflow:hidden;font-size:8px;' . $style . '">' . $html . '</div>';
    }

    private static function legendItem(string $colour, string $name): string
    {
        return '<span class="ac-key"><span class="ac-swatch" style="background:' . $colour . ';"></span> ' . self::esc($name) . '</span> &nbsp; ';
    }

    /**
     * A top of scale and a step that give four to six round-numbered lines.
     *
     * @return array{0: int, 1: int}
     */
    private static function niceScale(int $max): array
    {
        if ($max <= 0) {
            return [1, 1];
        }
        $raw  = $max / 4;
        $mag  = 10 ** (int) floor(log10($raw));
        $step = 10;
        foreach ([1, 2, 5, 10] as $m) {
            $step = (int) ($m * $mag);
            if ($step >= $raw) {
                break;
            }
        }
        $step = max(1, $step);

        return [(int) (ceil($max / $step) * $step), $step];
    }

    /** A number for the picture: always the same shape, never the machine's locale. */
    private static function f(float $n): string
    {
        return rtrim(rtrim(sprintf('%.2F', $n), '0'), '.') === '' ? '0' : rtrim(rtrim(sprintf('%.2F', $n), '0'), '.');
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
