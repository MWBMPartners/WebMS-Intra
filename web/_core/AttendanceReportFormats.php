<?php
// Path: _core/AttendanceReportFormats.php
/**
 * -----------------------------------------------------------------------------
 * Attendance report formats: the ONE place they are read, checked and saved 🗂️
 * -----------------------------------------------------------------------------
 * A FORMAT is the design of an attendance report PDF: a title, paper, and up to
 * twelve sections (cards, a chart over time, a chart by type, the tree, classes,
 * age groups, a comparison, headcount groups, a headcount list). It is a saved
 * choice of KNOWN WORDS and BOUNDED NUMBERS, never SQL, and it is checked again
 * every time it is read (the same idea as the report builder's definitions).
 *
 * Two kinds:
 *   * ready-made formats, in code (`BUILT_IN`). A row exists for one only once
 *     somebody switched it on or off. "As on screen" starts SWITCHED OFF
 *     (D-297: configurable), so no separate setting is needed.
 *   * an organisation's own, in `tblAttendanceReportFormats`, with every earlier
 *     version kept in `tblAttendanceReportFormatVersions` (the last 20), at most
 *     50 per organisation.
 *
 * SAVING locks the format's row (inside a transaction), refuses when the
 * version the form was opened with is not the one stored ("somebody else
 * changed this"), files the old version, then writes the new one. Another
 * organisation's format answers exactly as one that does not exist.
 *
 * The ONLY link to a person is `updatedByID`, emptied on an erasure. The shape
 * of a stored format is described in `data/attendance-report-format.schema.json`;
 * `validate()` is what actually runs, and the test compares the two.
 *
 * Who may use or change formats is decided by the PAGES (an organisation's
 * administrators change them; anybody passing AttendanceAccess::mayViewTotals()
 * uses them). This class does not check a person.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class AttendanceReportFormats
{
    public const MAX_FORMATS  = 50;
    public const MAX_VERSIONS = 20;
    public const MAX_SECTIONS = 12;
    public const NAME_MAX     = 150;
    public const TITLE_MAX    = 150;
    public const INTRO_MAX    = 500;
    public const HEADING_MAX  = 100;

    public const PAPERS       = ['A4', 'Letter'];
    public const ORIENTATIONS = ['portrait', 'landscape'];
    public const DATES        = ['as-asked', 'this-month', 'last-month', 'this-year', 'last-year', 'last-12-months'];
    public const SECTION_TYPES = ['cards', 'chart-time', 'chart-type', 'tree', 'classes', 'age-groups', 'comparison', 'headcount-groups', 'headcount-list'];
    public const CHARTS       = ['bar', 'line', 'area', 'stacked', 'pie', 'doughnut'];
    public const GROUPS       = ['month', 'week', 'year'];
    public const SPLITS       = ['none', 'type', 'class', 'age'];
    public const COMPARES     = ['none', 'previous', 'last-year'];

    /** The ready-made format that is the page's own choices; it starts switched off. */
    public const AS_ON_SCREEN = 'as-screen';

    /** Ready-made formats that begin switched off. */
    public const OFF_BY_DEFAULT = [self::AS_ON_SCREEN];

    /** The keys a stored format may hold (the test compares this with the schema file). */
    public const FORMAT_KEYS  = ['title', 'intro', 'paper', 'orientation', 'logo', 'dates', 'sections'];
    public const SECTION_KEYS = ['type', 'heading', 'chart', 'group', 'split', 'compare'];

    /** Where the schema describing the saved shape lives. */
    public static function schemaFile(): string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'attendance-report-format.schema.json';
    }

    // ── 📦 the ready-made formats ────────────────────────────────────────────

    /**
     * @return array<string, array{name: string, needsClasses: bool, definition: array<string, mixed>}>
     */
    public static function builtIn(): array
    {
        $s = static fn (string $type, string $heading, string $chart = 'bar', string $group = 'month', string $split = 'none', string $compare = 'none'): array
            => ['type' => $type, 'heading' => $heading, 'chart' => $chart, 'group' => $group, 'split' => $split, 'compare' => $compare];
        $base = ['intro' => '', 'paper' => 'A4', 'orientation' => 'portrait', 'logo' => false];

        return [
            'monthly-summary' => ['name' => 'Monthly summary', 'needsClasses' => false, 'definition' => $base + [
                'title' => 'Attendance: monthly summary', 'dates' => 'last-month', 'sections' => [
                    $s('cards', 'The month in figures'),
                    $s('chart-time', 'By week', 'bar', 'week'),
                    $s('tree', 'By service type'),
                    $s('comparison', 'Against the month before', 'bar', 'week', 'none', 'previous'),
                ],
            ]],
            'year-at-a-glance' => ['name' => 'Year at a glance', 'needsClasses' => false, 'definition' => $base + [
                'title' => 'Attendance: year at a glance', 'dates' => 'this-year', 'sections' => [
                    $s('cards', 'The year in figures'),
                    $s('chart-time', 'By month', 'line', 'month', 'none', 'last-year'),
                    $s('tree', 'By service type'),
                ],
            ]],
            'several-years' => ['name' => 'Several years', 'needsClasses' => false, 'definition' => $base + [
                'title' => 'Attendance: several years', 'dates' => 'as-asked', 'sections' => [
                    $s('chart-time', 'One bar for each year', 'bar', 'year'),
                    $s('chart-time', 'By month, a line for each year', 'line', 'month'),
                ],
            ]],
            'by-service-type' => ['name' => 'By service type', 'needsClasses' => false, 'definition' => $base + [
                'title' => 'Attendance: by service type', 'dates' => 'as-asked', 'sections' => [
                    $s('chart-type', 'Headcount by service type', 'bar'),
                    $s('tree', 'Service types, with subtotals'),
                ],
            ]],
            'by-class-and-age-group' => ['name' => 'By class and age group', 'needsClasses' => true, 'definition' => $base + [
                'title' => 'Attendance: by class and age group', 'dates' => 'as-asked', 'sections' => [
                    $s('age-groups', 'By age group', 'doughnut', 'month', 'age'),
                    $s('classes', 'By class', 'bar', 'month', 'class'),
                ],
            ]],
            'two-periods' => ['name' => 'Two periods side by side', 'needsClasses' => false, 'definition' => $base + [
                'title' => 'Attendance: two periods side by side', 'dates' => 'as-asked', 'sections' => [
                    $s('comparison', 'The two periods', 'bar', 'month', 'none', 'previous'),
                    $s('cards', 'Totals'),
                ],
            ]],
            // A listing, not a chart report: a line for each record. Any format may also use this section.
            'headcount-list' => ['name' => 'Headcount list', 'needsClasses' => false, 'definition' => $base + [
                'title' => 'Attendance: headcount list', 'dates' => 'as-asked', 'sections' => [
                    $s('headcount-list', 'Every record'),
                ],
            ]],
            // The page's own choices (chart type and hidden series) sent in the address. Off until an administrator allows it.
            self::AS_ON_SCREEN => ['name' => 'As on screen', 'needsClasses' => false, 'definition' => $base + [
                'title' => 'Attendance report', 'dates' => 'as-asked', 'sections' => [
                    $s('cards', 'In figures'),
                    $s('chart-time', 'The chart on the page'),
                    $s('tree', 'By service type'),
                ],
            ]],
        ];
    }

    // ── ✅ checking a design ─────────────────────────────────────────────────

    /**
     * Checks a design. Returns the CLEAN design (only known keys, every value
     * from its list or cut to its length) and the problems in words. A design
     * with problems is not saved by `saveOwn()`.
     *
     * @return array{definition: array<string, mixed>, problems: list<string>}
     */
    public static function validate(mixed $raw): array
    {
        $problems = [];
        if (is_array($raw) === false) {
            return ['definition' => [], 'problems' => ['The format could not be read.']];
        }
        $title = self::text($raw['title'] ?? '', self::TITLE_MAX);
        if ($title === '') {
            $problems[] = 'The report needs a title.';
        }
        $intro = self::text($raw['intro'] ?? '', self::INTRO_MAX, true);
        if (mb_strlen(trim((string) ($raw['intro'] ?? ''))) > self::INTRO_MAX) {
            $problems[] = 'The introduction is longer than ' . self::INTRO_MAX . ' letters.';
        }
        $paper = self::pick($raw['paper'] ?? 'A4', self::PAPERS, 'A4', 'paper', $problems);
        $orient = self::pick($raw['orientation'] ?? 'portrait', self::ORIENTATIONS, 'portrait', 'orientation', $problems);
        $dates = self::pick($raw['dates'] ?? 'as-asked', self::DATES, 'as-asked', 'usual dates', $problems);
        $logo  = ($raw['logo'] ?? false) === true || ($raw['logo'] ?? '') === '1' || ($raw['logo'] ?? '') === 1;

        $sections = [];
        $given    = $raw['sections'] ?? [];
        if (is_array($given) === false) {
            $problems[] = 'The sections could not be read.';
            $given      = [];
        }
        if (count($given) === 0) {
            $problems[] = 'A report needs at least one section.';
        }
        if (count($given) > self::MAX_SECTIONS) {
            $problems[] = 'A report may have at most ' . self::MAX_SECTIONS . ' sections.';
            $given      = array_slice($given, 0, self::MAX_SECTIONS);
        }
        foreach (array_values($given) as $i => $sec) {
            $n = $i + 1;
            if (is_array($sec) === false) {
                $problems[] = "Section {$n} could not be read.";
                continue;
            }
            $type = $sec['type'] ?? '';
            if (is_string($type) === false || in_array($type, self::SECTION_TYPES, true) === false) {
                $problems[] = "Section {$n} is not a kind of section this portal knows.";
                continue;
            }
            $sections[] = [
                'type'    => $type,
                'heading' => self::text($sec['heading'] ?? '', self::HEADING_MAX),
                'chart'   => self::pick($sec['chart'] ?? 'bar', self::CHARTS, 'bar', "section {$n}'s chart", $problems),
                'group'   => self::pick($sec['group'] ?? 'month', self::GROUPS, 'month', "section {$n}'s grouping", $problems),
                'split'   => self::pick($sec['split'] ?? 'none', self::SPLITS, 'none', "section {$n}'s split", $problems),
                'compare' => self::pick($sec['compare'] ?? 'none', self::COMPARES, 'none', "section {$n}'s comparison", $problems),
            ];
        }

        return [
            'definition' => ['title' => $title, 'intro' => $intro, 'paper' => $paper, 'orientation' => $orient, 'logo' => $logo, 'dates' => $dates, 'sections' => $sections],
            'problems'   => $problems,
        ];
    }

    private static function text(mixed $v, int $max, bool $multiline = false): string
    {
        if (is_string($v) === false) {
            return '';
        }
        $v = $multiline === true ? str_replace(["\r\n", "\r"], "\n", $v) : preg_replace('/\s+/u', ' ', $v);
        $v = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $v));

        return mb_substr($v, 0, $max);
    }

    private static function pick(mixed $v, array $allowed, string $default, string $what, array &$problems): string
    {
        if (is_string($v) === true && in_array($v, $allowed, true) === true) {
            return $v;
        }
        $problems[] = 'The value for ' . $what . ' is not one of the choices.';

        return $default;
    }

    // ── 📚 reading ───────────────────────────────────────────────────────────

    /**
     * Every format this organisation can see: the ready-made ones with their
     * on/off state, then its own. A saved format that can no longer be read is
     * listed with `readable` false and never breaks the list.
     *
     * @return list<array<string, mixed>> kind, key, formatID, name, isActive, versionNo, readable, definition, needsClasses
     */
    public static function listFor(\mysqli $db, int $siteId): array
    {
        $rows = self::rows($db, $siteId);
        $out  = [];
        foreach (self::builtIn() as $key => $b) {
            $row = null;
            foreach ($rows as $r) {
                if ($r['builtInKey'] === $key) {
                    $row = $r;
                }
            }
            $out[] = [
                'kind' => 'built-in', 'key' => $key, 'formatID' => $row['formatID'] ?? null, 'name' => $b['name'],
                'isActive' => $row === null ? in_array($key, self::OFF_BY_DEFAULT, true) === false : $row['isActive'],
                'versionNo' => 0, 'readable' => true, 'definition' => $b['definition'], 'needsClasses' => $b['needsClasses'],
            ];
        }
        foreach ($rows as $r) {
            if ($r['builtInKey'] !== null) {
                continue;
            }
            $decoded = self::decode($r['definition']);
            $out[]   = [
                'kind' => 'own', 'key' => (string) $r['formatID'], 'formatID' => $r['formatID'], 'name' => $r['formatName'],
                'isActive' => $r['isActive'], 'versionNo' => $r['versionNo'], 'readable' => $decoded !== null,
                'definition' => $decoded ?? [], 'needsClasses' => false,
            ];
        }

        return $out;
    }

    /**
     * One format by its key: a ready-made key, or an own format's number.
     * Null for anything not found, not this organisation's, unreadable or
     * switched off, so every one of those looks the same to the caller.
     *
     * @return array<string, mixed>|null
     */
    public static function find(\mysqli $db, int $siteId, string $key): ?array
    {
        foreach (self::listFor($db, $siteId) as $f) {
            if ($f['key'] === $key) {
                // A format that needs classes is not available where there are none (same answer as "not found").
                if ($f['needsClasses'] === true && self::hasClasses($db, $siteId) === false) {
                    return null;
                }

                return ($f['readable'] === true && $f['isActive'] === true) ? $f : null;
            }
        }

        return null;
    }

    /**
     * Whether this organisation has any class: a service type with a type above it.
     * The ONE answer for "offered only where you have classes" (the report page's
     * list, the PDF address and the formats page all ask it). Unreadable counts as none.
     */
    public static function hasClasses(\mysqli $db, int $siteId): bool
    {
        $stmt = $db->prepare('SELECT 1 FROM `tblAttendanceServiceTypes` WHERE `siteID` = ? AND `parentID` IS NOT NULL LIMIT 1');
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $found = $stmt->get_result()->num_rows > 0;
        $stmt->close();

        return $found;
    }

    /** One of this organisation's own formats for editing, even if switched off. Null if not found. */
    public static function findOwn(\mysqli $db, int $siteId, int $formatId): ?array
    {
        foreach (self::listFor($db, $siteId) as $f) {
            if ($f['kind'] === 'own' && $f['formatID'] === $formatId) {
                return $f;
            }
        }

        return null;
    }

    /** @return list<array{formatID: int, builtInKey: ?string, formatName: string, definition: ?string, versionNo: int, isActive: bool}> */
    private static function rows(\mysqli $db, int $siteId): array
    {
        $out  = [];
        $stmt = $db->prepare(
            'SELECT `formatID`, `builtInKey`, `formatName`, `definition`, `versionNo`, `isActive` '
            . 'FROM `tblAttendanceReportFormats` WHERE `siteID` = ? ORDER BY `formatName`, `formatID`'
        );
        if ($stmt === false) {
            return $out;
        }
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $out[] = [
                'formatID' => (int) $r['formatID'], 'builtInKey' => $r['builtInKey'] === null ? null : (string) $r['builtInKey'],
                'formatName' => (string) $r['formatName'], 'definition' => $r['definition'] === null ? null : (string) $r['definition'],
                'versionNo' => (int) $r['versionNo'], 'isActive' => (int) $r['isActive'] === 1,
            ];
        }
        $stmt->close();

        return $out;
    }

    /** Stored text to a checked design, or null if it cannot be read. */
    private static function decode(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $data = json_decode($json, true);
        if (is_array($data) === false) {
            return null;
        }
        $v = self::validate($data);

        return count($v['problems']) === 0 ? $v['definition'] : null;
    }

    // ── ✍️ writing ───────────────────────────────────────────────────────────

    /**
     * Switches a ready-made format on or off (a row is made the first time).
     */
    public static function setBuiltInActive(\mysqli $db, int $siteId, int $userId, string $key, bool $active): bool
    {
        if (isset(self::builtIn()[$key]) === false) {
            return false;
        }
        $a    = $active === true ? 1 : 0;
        $stmt = $db->prepare(
            'INSERT INTO `tblAttendanceReportFormats` (`siteID`, `builtInKey`, `formatName`, `isActive`, `updatedByID`) VALUES (?, ?, \'\', ?, ?) '
            . 'ON DUPLICATE KEY UPDATE `isActive` = VALUES(`isActive`), `updatedByID` = VALUES(`updatedByID`)'
        );
        if ($stmt === false) {
            return false;
        }
        $uid = $userId > 0 ? $userId : null;
        $stmt->bind_param('isii', $siteId, $key, $a, $uid);
        $ok = $stmt->execute();
        $stmt->close();

        return $ok;
    }

    /**
     * Makes (formatID 0) or changes one of the organisation's own formats.
     *
     * @param int $expectedVersion The version the form was opened with (ignored for a new one).
     *
     * @return array{ok: bool, error: string, message: string, formatID: int, versionNo: int, problems: list<string>}
     *         error: '' | 'invalid' | 'name' | 'not-found' | 'conflict' | 'too-many' | 'failed'
     */
    public static function saveOwn(\mysqli $db, int $siteId, int $userId, int $formatId, int $expectedVersion, string $name, mixed $definition): array
    {
        $fail = static fn (string $error, string $message, array $problems = []): array
            => ['ok' => false, 'error' => $error, 'message' => $message, 'formatID' => $formatId, 'versionNo' => 0, 'problems' => $problems];

        $name = self::text($name, self::NAME_MAX);
        if ($name === '') {
            return $fail('name', 'The format needs a name.');
        }
        $v = self::validate($definition);
        if (count($v['problems']) > 0) {
            return $fail('invalid', 'The format was not saved: ' . $v['problems'][0], $v['problems']);
        }
        $json = json_encode($v['definition'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $uid  = $userId > 0 ? $userId : null;

        $db->begin_transaction();
        try {
            if ($formatId === 0) {
                // The organisation's own row serialises two people adding at once, so the limit holds.
                $lock = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? FOR UPDATE');
                $lock->bind_param('i', $siteId);
                $lock->execute();
                $lock->get_result()->free();
                $lock->close();
                $cnt = $db->prepare('SELECT COUNT(*) AS n FROM `tblAttendanceReportFormats` WHERE `siteID` = ? AND `builtInKey` IS NULL');
                $cnt->bind_param('i', $siteId);
                $cnt->execute();
                $n = (int) ($cnt->get_result()->fetch_assoc()['n'] ?? 0);
                $cnt->close();
                if ($n >= self::MAX_FORMATS) {
                    $db->rollback();

                    return $fail('too-many', 'An organisation may have at most ' . self::MAX_FORMATS . ' formats of its own. Delete one first.');
                }
                $ins = $db->prepare('INSERT INTO `tblAttendanceReportFormats` (`siteID`, `formatName`, `definition`, `versionNo`, `isActive`, `updatedByID`) VALUES (?, ?, ?, 1, 1, ?)');
                $ins->bind_param('issi', $siteId, $name, $json, $uid);
                $ins->execute();
                $newId = (int) $db->insert_id;
                $ins->close();
                $db->commit();

                return ['ok' => true, 'error' => '', 'message' => '', 'formatID' => $newId, 'versionNo' => 1, 'problems' => []];
            }

            $sel = $db->prepare('SELECT `formatName`, `definition`, `versionNo`, `updatedByID` FROM `tblAttendanceReportFormats` WHERE `formatID` = ? AND `siteID` = ? AND `builtInKey` IS NULL FOR UPDATE');
            $sel->bind_param('ii', $formatId, $siteId);
            $sel->execute();
            $cur = $sel->get_result()->fetch_assoc();
            $sel->close();
            if ($cur === null) {
                $db->rollback();

                return $fail('not-found', 'That format was not found.');
            }
            if ((int) $cur['versionNo'] !== $expectedVersion) {
                $db->rollback();

                return $fail('conflict', 'Somebody else changed this format since you opened it. Nothing was saved. Open it again to see their changes.');
            }
            $oldNo = (int) $cur['versionNo'];
            $old   = $db->prepare('INSERT INTO `tblAttendanceReportFormatVersions` (`formatID`, `versionNo`, `formatName`, `definition`, `updatedByID`) VALUES (?, ?, ?, ?, ?)');
            $oldName = (string) $cur['formatName'];
            $oldDef  = $cur['definition'] === null ? null : (string) $cur['definition'];
            $oldBy   = $cur['updatedByID'] === null ? null : (int) $cur['updatedByID'];
            $old->bind_param('iissi', $formatId, $oldNo, $oldName, $oldDef, $oldBy);
            $old->execute();
            $old->close();

            $newNo = $oldNo + 1;
            $upd   = $db->prepare('UPDATE `tblAttendanceReportFormats` SET `formatName` = ?, `definition` = ?, `versionNo` = ?, `updatedByID` = ? WHERE `formatID` = ? AND `siteID` = ?');
            $upd->bind_param('ssiiii', $name, $json, $newNo, $uid, $formatId, $siteId);
            $upd->execute();
            $upd->close();

            // Keep the last MAX_VERSIONS earlier versions.
            $cut = $newNo - 1 - self::MAX_VERSIONS;
            if ($cut > 0) {
                $del = $db->prepare('DELETE FROM `tblAttendanceReportFormatVersions` WHERE `formatID` = ? AND `versionNo` <= ?');
                $del->bind_param('ii', $formatId, $cut);
                $del->execute();
                $del->close();
            }
            $db->commit();

            return ['ok' => true, 'error' => '', 'message' => '', 'formatID' => $formatId, 'versionNo' => $newNo, 'problems' => []];
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
                // The connection may already be gone; the answer below is the same.
            }

            return $fail('failed', 'The format could not be saved. Nothing was changed.');
        }
    }

    /**
     * The earlier versions of one of this organisation's own formats, newest first.
     *
     * @return list<array{versionNo: int, formatName: string, createdAt: string}>
     */
    public static function versions(\mysqli $db, int $siteId, int $formatId): array
    {
        $out  = [];
        $stmt = $db->prepare(
            'SELECT v.`versionNo`, v.`formatName`, v.`createdAt` FROM `tblAttendanceReportFormatVersions` v '
            . 'INNER JOIN `tblAttendanceReportFormats` f ON f.`formatID` = v.`formatID` '
            . 'WHERE v.`formatID` = ? AND f.`siteID` = ? AND f.`builtInKey` IS NULL ORDER BY v.`versionNo` DESC'
        );
        if ($stmt === false) {
            return $out;
        }
        $stmt->bind_param('ii', $formatId, $siteId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $out[] = ['versionNo' => (int) $r['versionNo'], 'formatName' => (string) $r['formatName'], 'createdAt' => (string) $r['createdAt']];
        }
        $stmt->close();

        return $out;
    }

    /**
     * Saves an earlier version as the newest. The old text is read, checked
     * again and saved through `saveOwn()`, so everything it checks applies.
     *
     * @return array{ok: bool, error: string, message: string, formatID: int, versionNo: int, problems: list<string>}
     */
    public static function useVersionAgain(\mysqli $db, int $siteId, int $userId, int $formatId, int $expectedVersion, int $versionNo): array
    {
        $stmt = $db->prepare(
            'SELECT v.`formatName`, v.`definition` FROM `tblAttendanceReportFormatVersions` v '
            . 'INNER JOIN `tblAttendanceReportFormats` f ON f.`formatID` = v.`formatID` '
            . 'WHERE v.`formatID` = ? AND v.`versionNo` = ? AND f.`siteID` = ? AND f.`builtInKey` IS NULL'
        );
        $row = null;
        if ($stmt !== false) {
            $stmt->bind_param('iii', $formatId, $versionNo, $siteId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
        if ($row === null || $row['definition'] === null) {
            return ['ok' => false, 'error' => 'not-found', 'message' => 'That version was not found.', 'formatID' => $formatId, 'versionNo' => 0, 'problems' => []];
        }

        return self::saveOwn($db, $siteId, $userId, $formatId, $expectedVersion, (string) $row['formatName'], json_decode((string) $row['definition'], true));
    }

    /** Switches one of the organisation's own formats on or off. */
    public static function setOwnActive(\mysqli $db, int $siteId, int $userId, int $formatId, bool $active): bool
    {
        $a    = $active === true ? 1 : 0;
        $uid  = $userId > 0 ? $userId : null;
        $stmt = $db->prepare('UPDATE `tblAttendanceReportFormats` SET `isActive` = ?, `updatedByID` = ? WHERE `formatID` = ? AND `siteID` = ? AND `builtInKey` IS NULL');
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('iiii', $a, $uid, $formatId, $siteId);
        $stmt->execute();
        $changed = $stmt->affected_rows > 0;
        $stmt->close();

        return $changed;
    }

    /** Deletes one of the organisation's own formats and, with it, its versions. */
    public static function deleteOwn(\mysqli $db, int $siteId, int $formatId): bool
    {
        $stmt = $db->prepare('DELETE FROM `tblAttendanceReportFormats` WHERE `formatID` = ? AND `siteID` = ? AND `builtInKey` IS NULL');
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('ii', $formatId, $siteId);
        $stmt->execute();
        $gone = $stmt->affected_rows > 0;
        $stmt->close();

        return $gone;
    }
}
