<?php
// Path: _core/NoticeboardColours.php
/**
 * -----------------------------------------------------------------------------
 * A noticeboard's own colours 🎨 (#1257, package P6)
 * -----------------------------------------------------------------------------
 * A board may have its own wall, heading, accent and text colours
 * (`tblNoticeboards.colourWall`, `colourHeading`, `colourAccent`, `colourText`).
 * THE OWNER'S RULES (D-268):
 *   - A board with NO colours chosen looks EXACTLY as it always did. There is
 *     NO fallback to the organisation's brand colour (that is the Dashboard
 *     tile's gold, not the board's look): a button on the settings page offers
 *     "use my organisation's colour" for the accent instead.
 *   - Readability: a text colour on the wall that reaches less than 3:1 is
 *     REFUSED; from 3:1 up to (not including) 4.5:1 it is allowed only with a
 *     tick box saying so. Nothing is quietly changed.
 *
 * WHY EVERY READ CHECKS AGAIN
 * ---------------------------
 * A colour is written into CSS and into script. A value that could close a
 * rule (`#fff;}body{`) or open a function (`url(`) would be an injection, so
 * `isValid()` is the ONE test — exactly `#` and six LOWER-CASE hexadecimal
 * digits — and it is asked when a colour is saved AND again whenever one is
 * read for use, so a value put into the database by any other route (a
 * restore, a hand-written statement) is simply not used. A value that fails
 * reads as "no colour chosen", never as an error.
 *
 * WHAT IT CANNOT DO
 * -----------------
 * It judges the colours as numbers. It cannot see how a poster's picture looks
 * on the wall, and the eight poster colours are not adjustable in this version.
 * The door's own pages sit on a website whose background is not known, so the
 * door's accent is used only where it reads at 3:1 on plain white (light) or
 * near-black (dark).
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardColours
{
    /** The four adjustable colours: short name => column on `tblNoticeboards`. */
    public const COLUMNS = [
        'wall'    => 'colourWall',
        'heading' => 'colourHeading',
        'accent'  => 'colourAccent',
        'text'    => 'colourText',
    ];

    /** What each colour is when none is chosen: the board's look before colours existed. */
    public const DEFAULTS = [
        'wall'    => '#241c14',
        'heading' => '#f1e7d4',
        'accent'  => '#e8c98a',
        'text'    => '#caa980',
    ];

    /** The words a person reads for each colour. */
    public const LABELS = [
        'wall'    => 'Wall (the background behind the board)',
        'heading' => 'Heading (the board\'s title)',
        'accent'  => 'Accent (the chosen filter button)',
        'text'    => 'Text (the line under the title)',
    ];

    /** Below this ratio a colour pair is refused. */
    public const MIN_RATIO = 3.0;

    /** From this ratio up a pair needs no tick. */
    public const COMFORT_RATIO = 4.5;

    /** Dark text and white on an accent, whichever reads better: the first is today's button text. */
    private const ON_ACCENT = ['#1c150c', '#ffffff'];

    /** What a website's page is assumed to be, for the door's accent colour. */
    private const DOOR_LIGHT = '#ffffff';
    private const DOOR_DARK  = '#0d1117';

    // =========================================================================
    // 1️⃣ The one test of what a colour is
    // =========================================================================

    /**
     * Is this exactly `#` and six lower-case hexadecimal digits? THE ONE TEST:
     * every save and every read asks it. `$` would accept a trailing newline,
     * so `\z`-style `D` is used; a non-string is no colour.
     */
    public static function isValid(mixed $value): bool
    {
        return is_string($value) === true && preg_match('/^#[0-9a-f]{6}$/D', $value) === 1;
    }

    /**
     * A colour somebody typed or a colour input sent: trimmed and put in lower
     * case, then judged by `isValid()`. '' (nothing chosen) is `null`; anything
     * that is not a colour is `false`.
     */
    public static function fromInput(mixed $raw): string|false|null
    {
        if (is_string($raw) === false) {
            return false;
        }
        $text = strtolower(trim($raw));
        if ($text === '') {
            return null;
        }
        return self::isValid($text) === true ? $text : false;
    }

    // =========================================================================
    // 2️⃣ Contrast (WCAG 2)
    // =========================================================================

    /** The relative luminance of a valid colour, 0 (black) to 1 (white). */
    private static function luminance(string $hex): float
    {
        $channels = [];
        foreach ([1, 3, 5] as $at) {
            $c = hexdec(substr($hex, $at, 2)) / 255;
            $channels[] = $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }
        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    /**
     * The WCAG contrast ratio of two colours, 1 (the same) to 21 (black on
     * white). Not rounded, so a pair at 2.99 is below 3 and stays below it.
     * A value that is not a valid colour has no ratio: 0.0, which is below
     * every limit, so a doubtful value can never pass.
     */
    public static function contrast(mixed $a, mixed $b): float
    {
        if (self::isValid($a) === false || self::isValid($b) === false) {
            return 0.0;
        }
        $la = self::luminance((string) $a);
        $lb = self::luminance((string) $b);
        $hi = max($la, $lb);
        $lo = min($la, $lb);
        return ($hi + 0.05) / ($lo + 0.05);
    }

    /** The text colour for something filled with `$accent`: the one of the two that reads better. */
    public static function onAccent(string $accent): string
    {
        if (self::isValid($accent) === false) {
            return self::ON_ACCENT[0];
        }
        return self::contrast(self::ON_ACCENT[0], $accent) >= self::contrast(self::ON_ACCENT[1], $accent)
            ? self::ON_ACCENT[0] : self::ON_ACCENT[1];
    }

    // =========================================================================
    // 3️⃣ What a board has, read again every time
    // =========================================================================

    /**
     * The colours a board has CHOSEN, each re-checked: a short name maps to a
     * colour, or to null where none is chosen or the stored value is not a
     * valid colour.
     *
     * @param array<string,mixed>|null $board A board row (`NoticeboardBoards::COLUMNS`).
     * @return array{wall:?string, heading:?string, accent:?string, text:?string}
     */
    public static function chosen(?array $board): array
    {
        $out = ['wall' => null, 'heading' => null, 'accent' => null, 'text' => null];
        if ($board === null) {
            return $out;
        }
        foreach (self::COLUMNS as $name => $column) {
            $value = $board[$column] ?? null;
            $out[$name] = self::isValid($value) === true ? (string) $value : null;
        }
        return $out;
    }

    /**
     * Each colour as it will be DRAWN: the chosen one, else today's.
     *
     * @param array<string,mixed>|null $board
     * @return array{wall:string, heading:string, accent:string, text:string}
     */
    public static function effective(?array $board): array
    {
        $chosen = self::chosen($board);
        $out    = [];
        foreach (self::DEFAULTS as $name => $default) {
            $out[$name] = $chosen[$name] ?? $default;
        }
        return $out;
    }

    /** Has the board chosen any colour at all? */
    public static function hasAny(?array $board): bool
    {
        return array_filter(self::chosen($board), static fn (?string $c): bool => $c !== null) !== [];
    }

    /**
     * What the board page hands the board's script: ONLY the colours chosen
     * (plus the text colour that reads on the accent), so a board with none
     * hands over an empty list and looks as it always did. Every value was
     * re-checked by `chosen()` and the script checks again.
     *
     * @param array<string,mixed>|null $board
     * @return array<string,string>
     */
    public static function propsFor(?array $board): array
    {
        $out = [];
        foreach (self::chosen($board) as $name => $colour) {
            if ($colour !== null) {
                $out[$name] = $colour;
            }
        }
        if (isset($out['accent']) === true) {
            $out['accentOn'] = self::onAccent($out['accent']);
        }
        return $out;
    }

    /**
     * The foyer screen's colour rule, as CSS custom properties on `:root`, or
     * '' when the board chose none. Built only from re-checked colours, so it
     * holds nothing but `#` and hexadecimal digits inside fixed names.
     *
     * @param array<string,mixed>|null $board
     */
    public static function foyerCss(?array $board): string
    {
        $props = self::propsFor($board);
        if ($props === []) {
            return '';
        }
        $names = ['wall' => '--nb-wall', 'heading' => '--nb-heading', 'accent' => '--nb-accent', 'text' => '--nb-text', 'accentOn' => '--nb-accent-on'];
        $css   = '';
        foreach ($names as $key => $custom) {
            if (isset($props[$key]) === true && self::isValid($props[$key]) === true) {
                $css .= $custom . ':' . $props[$key] . ';';
            }
        }
        return ':root{' . $css . '}';
    }

    /**
     * The accent the PUBLIC DOOR uses for a board, or null for the door's own.
     * A website's page colour is unknown, so the accent is used only where it
     * reads at 3:1 on plain white AND on near-black (the two a visitor's
     * light or dark setting could put behind it); otherwise the door keeps its
     * own accent rather than draw text a visitor cannot read.
     *
     * @param array<string,mixed>|null $board
     */
    public static function doorAccent(?array $board): ?string
    {
        $accent = self::chosen($board)['accent'];
        if ($accent === null) {
            return null;
        }
        if (self::contrast($accent, self::DOOR_LIGHT) < self::MIN_RATIO || self::contrast($accent, self::DOOR_DARK) < self::MIN_RATIO) {
            return null;
        }
        return $accent;
    }

    // =========================================================================
    // 4️⃣ Judging what somebody typed
    // =========================================================================

    /**
     * Judge a set of typed colours (name => text; a name missing or '' means
     * "use today's look" and stores NULL) together with whether the person
     * ticked "allow readable-but-weak".
     *
     * REFUSED (nothing saved): not a colour; a pair below 3:1.
     * NEEDS THE TICK: a pair from 3:1 up to but not including 4.5:1.
     * The pairs are heading, text and accent against the wall, each as it will
     * be DRAWN (a colour not chosen counts as today's).
     *
     * @param array<string,mixed> $typed
     * @return array{ok:bool, values:array<string,?string>, problems:list<string>, weak:list<string>, needsTick:bool}
     */
    public static function judge(array $typed, bool $tickedLow): array
    {
        $values   = [];
        $problems = [];
        foreach (self::COLUMNS as $name => $column) {
            $one = self::fromInput($typed[$name] ?? '');
            if ($one === false) {
                $problems[] = self::LABELS[$name] . ' must be a colour written as # and six letters or digits, such as #1a2b3c.';
                $values[$name] = null;
                continue;
            }
            $values[$name] = $one;
        }
        if ($problems !== []) {
            return ['ok' => false, 'values' => $values, 'problems' => $problems, 'weak' => [], 'needsTick' => false];
        }
        $drawn = [];
        foreach (self::DEFAULTS as $name => $default) {
            $drawn[$name] = $values[$name] ?? $default;
        }
        $weak = [];
        foreach (['heading' => 'The heading', 'text' => 'The text', 'accent' => 'The accent'] as $name => $words) {
            $ratio = self::contrast($drawn[$name], $drawn['wall']);
            $shown = number_format($ratio, 1);
            if ($ratio < self::MIN_RATIO) {
                $problems[] = $words . ' colour is too close to the wall colour (contrast ' . $shown . ' to 1; the least allowed is 3 to 1). Choose colours that stand out from each other.';
            } elseif ($ratio < self::COMFORT_RATIO) {
                $weak[] = $words . ' colour is hard to read on the wall (contrast ' . $shown . ' to 1; 4.5 to 1 reads comfortably).';
            }
        }
        if ($problems !== []) {
            return ['ok' => false, 'values' => $values, 'problems' => $problems, 'weak' => $weak, 'needsTick' => false];
        }
        if ($weak !== [] && $tickedLow === false) {
            return ['ok' => false, 'values' => $values, 'problems' => [], 'weak' => $weak, 'needsTick' => true];
        }
        return ['ok' => true, 'values' => $values, 'problems' => [], 'weak' => $weak, 'needsTick' => false];
    }
}
