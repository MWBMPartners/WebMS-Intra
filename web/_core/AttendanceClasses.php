<?php
// Path: _core/AttendanceClasses.php
/**
 * -----------------------------------------------------------------------------
 * Attendance: classes inside a service type (D-295) 🏫
 * -----------------------------------------------------------------------------
 * A service type such as Sabbath School may have classes under it (Primary,
 * Youth / Young Adult ...), and those classes may have classes of their own:
 * types nest to ANY depth (D-296, D-297), so a "class" is simply any type that
 * has a parent. Recording is either one session per class (how the portal has
 * always worked) or one session for the parent with a count for each class;
 * a class may also split its count into who was counted (members, teachers or
 * leaders, parents or helpers).
 *
 * THIS CLASS IS THE ONE PLACE that decides what a class is and what may be
 * saved about one. The types page, the record form, its save handler and the
 * attendance API will all ask it (later packages); never write a second copy of
 * a rule, or a page and a handler will come to disagree.
 *
 *   judgeLines()   a posted list of count lines: classes must be THIS
 *                  organisation's, below the session's type, active (or already
 *                  on this record), not repeated, and `who` only where the class
 *                  has the split.
 *   judgeType()    a posted type: its parent must be this organisation's, the
 *                  tree may not loop or grow past TREE_DEPTH, and a type whose
 *                  records exist cannot be moved to another parent (that would
 *                  rewrite past totals).
 *   sameClass()    "is this default already there?" ignoring capitals, spaces
 *                  and hyphens, and the mark with or without `ss-`.
 *   missingDefaults() / addDefaults()   the Adventist Sabbath School classes.
 *   classOfLineSql() / parentOfLineSql()   the SQL that puts every count line
 *                  in exactly one class (or none), so a roll-up cannot add a
 *                  line twice.
 *   lineLabel()    the words written into `groupLabel`, so every old reader and
 *                  export still shows something sensible.
 *
 * WHAT IT DOES NOT DO: it changes no existing type, session or count. Old typed
 * lines ("Children") stay typed text and are NOT guessed into classes: on a
 * Sabbath School record "Children" could be any of six classes.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class AttendanceClasses
{
    /** The age groups a class may carry (an extra label, not a level). */
    public const AGE_GROUPS = ['children', 'youth', 'adult'];

    /** The ways a count may be split. */
    public const WHO = ['members', 'leaders', 'helpers'];

    /** The two ways a type that has classes can be recorded. */
    public const MODES = ['per-class', 'one-session'];

    /** Deepest a tree of types may grow (a type with no parent is level 1). */
    public const TREE_DEPTH = 8;

    /** Longest `groupLabel` the table keeps. */
    public const LABEL_MAX = 100;

    /** Where the Adventist defaults live. */
    private const DEFAULTS_FILE = 'data' . DIRECTORY_SEPARATOR . 'attendance-class-defaults.php';

    // ── 📖 reading the tree ──────────────────────────────────────────────────

    /**
     * This organisation's types, id => facts. Only this organisation's own rows
     * are read, so another organisation's type can never be named.
     *
     * @return array<int, array{parentID: ?int, typeName: string, typeSlug: string, isActive: bool, ageGroup: ?string, splitWho: bool, recordingMode: string}>
     */
    public static function typeMap(\mysqli $db, int $siteId): array
    {
        $map  = [];
        $stmt = $db->prepare(
            'SELECT `serviceTypeID`, `parentID`, `typeName`, `typeSlug`, `isActive`, `ageGroup`, `splitWho`, `recordingMode` '
            . 'FROM `tblAttendanceServiceTypes` WHERE `siteID` = ?'
        );
        if ($stmt === false) {
            return $map;
        }
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $map[(int) $r['serviceTypeID']] = [
                'parentID'      => $r['parentID'] === null ? null : (int) $r['parentID'],
                'typeName'      => (string) $r['typeName'],
                'typeSlug'      => (string) $r['typeSlug'],
                'isActive'      => (int) $r['isActive'] === 1,
                'ageGroup'      => $r['ageGroup'] === null ? null : (string) $r['ageGroup'],
                'splitWho'      => (int) $r['splitWho'] === 1,
                'recordingMode' => (string) $r['recordingMode'],
            ];
        }
        $stmt->close();

        return $map;
    }

    /**
     * The ids above a type, nearest parent FIRST. Cycle-safe (a type met twice
     * ends the walk) and depth-limited; a parent not in the map ends it.
     *
     * @param array<int, array{parentID: ?int}> $map
     * @return list<int>
     */
    public static function ancestorIds(array $map, int $typeId): array
    {
        $chain = [];
        $seen  = [$typeId => true];
        $next  = $map[$typeId]['parentID'] ?? null;
        while ($next !== null && isset($map[$next]) === true && isset($seen[$next]) === false && count($chain) < self::TREE_DEPTH) {
            $seen[$next] = true;
            $chain[]     = $next;
            $next        = $map[$next]['parentID'];
        }

        return $chain;
    }

    /**
     * Is $typeId somewhere below $ancestorId (any depth, never itself)?
     *
     * @param array<int, array{parentID: ?int}> $map
     */
    public static function isBelow(array $map, int $typeId, int $ancestorId): bool
    {
        return in_array($ancestorId, self::ancestorIds($map, $typeId), true);
    }

    /**
     * Every type below $typeId, any depth, cycle-safe and depth-limited.
     *
     * @param array<int, array{parentID: ?int}> $map
     * @return list<int>
     */
    public static function descendantIds(array $map, int $typeId): array
    {
        $found = [];
        $seen  = [$typeId => true];
        $level = [$typeId];
        for ($depth = 0; $depth < self::TREE_DEPTH && count($level) > 0; $depth++) {
            $nextLevel = [];
            foreach ($map as $id => $row) {
                if ($row['parentID'] !== null && in_array($row['parentID'], $level, true) === true && isset($seen[$id]) === false) {
                    $seen[$id]   = true;
                    $found[]     = $id;
                    $nextLevel[] = $id;
                }
            }
            $level = $nextLevel;
        }

        return $found;
    }

    /** How tall the subtree under a type is (a type with no children is 1). */
    private static function subtreeHeight(array $map, int $typeId): int
    {
        $height = 1;
        $seen   = [$typeId => true];
        $level  = [$typeId];
        while (count($level) > 0 && $height <= self::TREE_DEPTH + 1) {
            $nextLevel = [];
            foreach ($map as $id => $row) {
                if ($row['parentID'] !== null && in_array($row['parentID'], $level, true) === true && isset($seen[$id]) === false) {
                    $seen[$id]   = true;
                    $nextLevel[] = $id;
                }
            }
            if (count($nextLevel) > 0) {
                $height++;
            }
            $level = $nextLevel;
        }

        return $height;
    }

    // ── 🔤 words ─────────────────────────────────────────────────────────────

    /**
     * The words for one of the three "who" counts. Members of a children's
     * class read "Children"; everywhere else "Class members".
     */
    public static function whoLabel(string $who, ?string $ageGroup): string
    {
        $defaults = self::defaults()['who'];
        if (isset($defaults[$who]) === false) {
            return '';
        }
        if ($who === 'members' && $ageGroup === 'children') {
            return (string) $defaults['members']['childrenLabel'];
        }

        return (string) $defaults[$who]['label'];
    }

    /**
     * The text stored in `groupLabel` for a class line: the class's present
     * name, and for a split line the "who" words after it. Cut to LABEL_MAX
     * letters (the column's width). One place, so every reader and export
     * shows the same words.
     */
    public static function lineLabel(string $className, ?string $who, ?string $ageGroup): string
    {
        $label = trim($className);
        if ($who !== null && $who !== '') {
            $label .= ' - ' . self::whoLabel($who, $ageGroup);
        }

        return mb_substr($label, 0, self::LABEL_MAX);
    }

    /**
     * A name boiled down for comparing: capitals, spaces, hyphens and every
     * other mark dropped ("Real-Time Faith" and "RealTime Faith" agree).
     */
    public static function boil(string $text): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text)) ?? '';
    }

    /**
     * Do two class names mean the same class? True when the boiled names agree,
     * or when either mark (with or without a leading `ss-`) equals the other's
     * mark or name.
     */
    public static function sameClass(string $nameA, string $slugA, string $nameB, string $slugB): bool
    {
        $a = array_filter([self::boil($nameA), self::boil(self::stripSs($slugA))], static fn (string $s): bool => $s !== '');
        $b = array_filter([self::boil($nameB), self::boil(self::stripSs($slugB))], static fn (string $s): bool => $s !== '');

        return count(array_intersect($a, $b)) > 0;
    }

    private static function stripSs(string $slug): string
    {
        return preg_replace('/^ss-/i', '', trim($slug)) ?? $slug;
    }

    // ── 🗄️ SQL that puts every line in exactly one class ─────────────────────

    /**
     * SQL for "the class this count line belongs to": the line's own
     * `classTypeID`, else the session's type when that type has a parent, else
     * NULL (not recorded by class). Needs the count (`$c`), its session (`$s`)
     * and the session's type (`$t`) in the query. Aliases are letters, digits
     * and underscores only, because they go into the statement text.
     */
    public static function classOfLineSql(string $c = 'c', string $s = 's', string $t = 't'): string
    {
        foreach ([$c, $s, $t] as $alias) {
            self::assertAlias($alias);
        }

        return "COALESCE(`{$c}`.`classTypeID`, CASE WHEN `{$t}`.`parentID` IS NOT NULL THEN `{$s}`.`serviceTypeID` END)";
    }

    /**
     * SQL for "the parent that line rolls up to": the line's class's parent,
     * else the session's own type. Also needs the line's class row (`$ct`, a
     * LEFT JOIN on `ct.serviceTypeID = c.classTypeID`).
     */
    public static function parentOfLineSql(string $c = 'c', string $s = 's', string $t = 't', string $ct = 'ct'): string
    {
        foreach ([$c, $s, $t, $ct] as $alias) {
            self::assertAlias($alias);
        }

        return "CASE WHEN `{$c}`.`classTypeID` IS NOT NULL THEN `{$ct}`.`parentID` "
            . "WHEN `{$t}`.`parentID` IS NOT NULL THEN `{$t}`.`parentID` "
            . "ELSE `{$s}`.`serviceTypeID` END";
    }

    private static function assertAlias(string $alias): void
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $alias) !== 1) {
            throw new \InvalidArgumentException('A table alias may hold only letters, digits and underscores.');
        }
    }

    // ── ⚖️ judging posted lines ──────────────────────────────────────────────

    /**
     * Judges the class and who of a posted list of lines against one session.
     *
     * @param array<int, array{classTypeID?: mixed, who?: mixed}> $lines
     * @param int       $sessionTypeId The service type the session is for.
     * @param list<int> $alreadyOnRecord Classes already on this record, which
     *                  stay allowed even if switched off since.
     * @param list<array{classTypeID: ?int, who: ?string}> $linesOnRecord The class
     *                  and who lines this record already holds. A line in that
     *                  SHAPE stays allowed even if the class's "Count by who"
     *                  switch was changed since (a record keeps the shape it was
     *                  made in; switching the split never rewrites old counts).
     * @return array{ok: bool, errors: list<string>, lines: list<array{classTypeID: ?int, who: ?string}>}
     */
    public static function judgeLines(\mysqli $db, int $siteId, int $sessionTypeId, array $lines, array $alreadyOnRecord = [], array $linesOnRecord = []): array
    {
        $errors = [];
        $clean  = [];
        $shapeOnRecord = [];   // "class|who" shapes the record already holds
        foreach ($linesOnRecord as $held) {
            if (($held['who'] ?? null) !== null) {
                $shapeOnRecord[(int) ($held['classTypeID'] ?? 0) . '|' . (string) $held['who']] = true;
            }
        }
        $map    = self::typeMap($db, $siteId);
        if (isset($map[$sessionTypeId]) === false) {
            return ['ok' => false, 'errors' => ['That service type is not one of yours.'], 'lines' => []];
        }
        $seen      = [];   // "class|who" pairs already used
        $splitSeen = [];   // class id => true when a line with a who was seen
        $plainSeen = [];   // class id => true when a line with no who was seen

        foreach ($lines as $n => $line) {
            $rawClass = $line['classTypeID'] ?? null;
            $rawWho   = $line['who'] ?? null;
            $where    = 'Line ' . ((int) $n + 1);

            // A plain line: no class, no who. Nothing to judge here.
            if (($rawClass === null || $rawClass === '' || $rawClass === 0 || $rawClass === '0')) {
                if ($rawWho !== null && $rawWho !== '') {
                    // The one case where a "who" has no class on the line: the
                    // session is the CLASS'S OWN (a session per class) and that
                    // class has the split. The session already says which class,
                    // so `classTypeID` stays empty (plan, B4).
                    $own = $map[$sessionTypeId];
                    if ($own['parentID'] === null || ($own['splitWho'] === false && isset($shapeOnRecord['0|' . (is_string($rawWho) ? $rawWho : '')]) === false)) {
                        $errors[] = "{$where}: a count by who needs a class.";
                        continue;
                    }
                    if (is_string($rawWho) === false || in_array($rawWho, self::WHO, true) === false) {
                        $errors[] = "{$where}: that is not a kind of person counted.";
                        continue;
                    }
                    if (isset($seen['0|' . $rawWho]) === true) {
                        $errors[] = "{$where}: {$own['typeName']} is listed twice.";
                        continue;
                    }
                    $seen['0|' . $rawWho] = true;
                    $clean[] = ['classTypeID' => null, 'who' => $rawWho];
                    continue;
                }
                $clean[] = ['classTypeID' => null, 'who' => null];
                continue;
            }

            // A class must arrive as a whole number, never as other text.
            if (is_int($rawClass) === false && (is_string($rawClass) === false || preg_match('/^[1-9][0-9]{0,9}$/', $rawClass) !== 1)) {
                $errors[] = "{$where}: that is not a class.";
                continue;
            }
            $classId = (int) $rawClass;

            if (isset($map[$classId]) === false) {
                $errors[] = "{$where}: that class is not one of yours.";
                continue;
            }
            if ($classId === $sessionTypeId || self::isBelow($map, $classId, $sessionTypeId) === false) {
                $errors[] = "{$where}: {$map[$classId]['typeName']} is not a class of this service type.";
                continue;
            }
            if ($map[$classId]['isActive'] === false && in_array($classId, $alreadyOnRecord, true) === false) {
                $errors[] = "{$where}: {$map[$classId]['typeName']} is switched off.";
                continue;
            }

            $who = null;
            if ($rawWho !== null && $rawWho !== '') {
                if (is_string($rawWho) === false || in_array($rawWho, self::WHO, true) === false) {
                    $errors[] = "{$where}: that is not a kind of person counted.";
                    continue;
                }
                if ($map[$classId]['splitWho'] === false && isset($shapeOnRecord[$classId . '|' . $rawWho]) === false) {
                    $errors[] = "{$where}: {$map[$classId]['typeName']} is not counted by who.";
                    continue;
                }
                $who = $rawWho;
            }

            $key = $classId . '|' . ($who ?? '');
            if (isset($seen[$key]) === true) {
                $errors[] = "{$where}: {$map[$classId]['typeName']} is listed twice.";
                continue;
            }
            $seen[$key] = true;
            // A class is either counted by who or as one number on a record,
            // never both, so its total can only mean one thing.
            if ($who === null) {
                $plainSeen[$classId] = true;
            } else {
                $splitSeen[$classId] = true;
            }
            if (isset($plainSeen[$classId]) === true && isset($splitSeen[$classId]) === true) {
                $errors[] = "{$where}: {$map[$classId]['typeName']} is counted both as one number and by who.";
                continue;
            }
            $clean[] = ['classTypeID' => $classId, 'who' => $who];
        }

        return ['ok' => count($errors) === 0, 'errors' => $errors, 'lines' => $clean];
    }

    // ── 💾 turning posted lines into rows to store (page AND API) ────────────

    /**
     * The count lines a session holds NOW that are about a class or a "who"
     * (plain typed lines are left out). Read BEFORE an edit deletes and
     * re-writes every line, so the edit can carry them through (D-295: an edit
     * that forgot these two columns would silently turn every class line into
     * "no class, everybody"). Only a session of THIS organisation is read.
     *
     * @return array{typeId: int, lines: list<array{classTypeID: ?int, who: ?string, groupLabel: string}>}|null
     *         null when the session is not this organisation's or not live.
     */
    public static function existingLines(\mysqli $db, int $siteId, int $sessionId): ?array
    {
        $stmt = $db->prepare(
            'SELECT `serviceTypeID` FROM `tblAttendanceSessions` WHERE `sessionID` = ? AND `siteID` = ? AND `isDeleted` = 0'
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('ii', $sessionId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return null;
        }
        $out  = ['typeId' => (int) $row['serviceTypeID'], 'lines' => []];
        $stmt = $db->prepare(
            'SELECT `classTypeID`, `who`, `groupLabel` FROM `tblAttendanceCounts` WHERE `sessionID` = ? '
            . 'AND (`classTypeID` IS NOT NULL OR `who` IS NOT NULL) ORDER BY `sortOrder`, `countID`'
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('i', $sessionId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $out['lines'][] = [
                'classTypeID' => $r['classTypeID'] === null ? null : (int) $r['classTypeID'],
                'who'         => $r['who'] === null ? null : (string) $r['who'],
                'groupLabel'  => (string) $r['groupLabel'],
            ];
        }
        $stmt->close();

        return $out;
    }

    /**
     * A fingerprint of everything an edit of one session can change: its own
     * fields and every count line. The edit form carries it, and the save checks
     * it under the session's row lock, so a save made from a page that is older
     * than somebody else's save is refused instead of silently winning (D-109
     * is untouched: the value is never shown, only compared). No stored column
     * is needed: the timestamp alone would not move when only counts change.
     * Returns null when the session is not this organisation's or not live.
     */
    public static function versionOf(\mysqli $db, int $siteId, int $sessionId, bool $lock = false): ?string
    {
        $stmt = $db->prepare(
            'SELECT `serviceTypeID`, `eventID`, `sessionDate`, `sessionTime`, `notes`, `updatedAt`, `updatedByID` '
            . 'FROM `tblAttendanceSessions` WHERE `sessionID` = ? AND `siteID` = ? AND `isDeleted` = 0' . ($lock === true ? ' FOR UPDATE' : '')
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('ii', $sessionId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return null;
        }
        $stmt = $db->prepare(
            'SELECT `groupLabel`, `headcount`, `sortOrder`, `classTypeID`, `who` FROM `tblAttendanceCounts` WHERE `sessionID` = ? ORDER BY `countID`'
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('i', $sessionId);
        $stmt->execute();
        $lines = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return hash('sha256', json_encode([$row, $lines], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Changing the service type of a record that holds class lines is refused
     * unless every one of those classes sits below the NEW type (otherwise the
     * class counts would vanish or land under a type they are not part of).
     * Returns the reason, or null when the change is fine.
     *
     * @param array{typeId: int, lines: list<array{classTypeID: ?int}>} $existing
     */
    public static function whyTypeChangeRefused(\mysqli $db, int $siteId, int $newTypeId, array $existing): ?string
    {
        if ($existing['typeId'] === $newTypeId) {
            return null;
        }
        $map = self::typeMap($db, $siteId);
        foreach ($existing['lines'] as $line) {
            if ($line['classTypeID'] !== null && self::isBelow($map, $line['classTypeID'], $newTypeId) === false) {
                return 'This record holds counts for classes of its present service type, which are not classes of the one you chose. Change the counts first, or record this service as a new one.';
            }
            if ($line['classTypeID'] === null && ($line['who'] ?? null) !== null) {
                return 'This record holds counts by who for its own class, so its service type cannot be changed. Record the other one as a new session.';
            }
        }

        return null;
    }

    /**
     * Judges a whole posted list and gives back the rows to store. THE one
     * place both the record form and the API turn posted lines into rows.
     *
     * Each posted line is {classTypeID, who, groupLabel, headcount, sortOrder}.
     * A plain line (no class, no who) keeps the typed label; a class or who
     * line gets its label from lineLabel(), EXCEPT that a line already on the
     * record keeps the words it was saved with (the name of the day: renaming
     * a class later does not rewrite what an old record says).
     *
     * @param list<array<string, mixed>> $lines
     * @param array{typeId: int, lines: list<array{classTypeID: ?int, who: ?string, groupLabel: string}>}|null $existing
     * @return array{ok: bool, errors: list<string>, rows: list<array{groupLabel: string, headcount: int, sortOrder: int, classTypeID: ?int, who: ?string}>}
     */
    public static function resolveLines(\mysqli $db, int $siteId, int $sessionTypeId, array $lines, ?array $existing = null): array
    {
        $onRecord = [];
        $labels   = [];
        foreach (($existing['lines'] ?? []) as $e) {
            if ($e['classTypeID'] !== null) {
                $onRecord[] = $e['classTypeID'];
            }
            // The words of the day are kept for a class line always, and for the
            // session's own who lines only while the session is still the same type.
            if ($e['classTypeID'] !== null || (int) ($existing['typeId'] ?? 0) === $sessionTypeId) {
                $labels[(int) $e['classTypeID'] . '|' . (string) $e['who']] = $e['groupLabel'];
            }
        }
        // A record keeps the SHAPE it was made in only while it stays the same
        // service type. Moved to another type, its stored "who" lines are not a
        // licence for the new type (nor may their words be reused: a count by who
        // of one class's own session would come out still labelled with that class).
        $sameType = $existing !== null && (int) $existing['typeId'] === $sessionTypeId;
        $judged = self::judgeLines($db, $siteId, $sessionTypeId, $lines, $onRecord, $sameType === true ? ($existing['lines'] ?? []) : []);
        if ($judged['ok'] === false) {
            return ['ok' => false, 'errors' => $judged['errors'], 'rows' => []];
        }
        $map  = self::typeMap($db, $siteId);
        $rows = [];
        foreach ($judged['lines'] as $n => $j) {
            $line  = $lines[$n];
            $class = $j['classTypeID'];
            $who   = $j['who'];
            if ($class === null && $who === null) {
                $label = trim((string) ($line['groupLabel'] ?? ''));
                // A plain line must carry its own name. `classTypeID: 0` reads as
                // "no class", so it used to store an empty name (or, over the
                // column's width, throw): refused here, for the page and the API.
                if ($label === '') {
                    return ['ok' => false, 'errors' => ['Line ' . ((int) $n + 1) . ': a group name is needed.'], 'rows' => []];
                }
                if (mb_strlen($label) > self::LABEL_MAX) {
                    return ['ok' => false, 'errors' => ['Line ' . ((int) $n + 1) . ': the group name is longer than ' . self::LABEL_MAX . ' letters.'], 'rows' => []];
                }
            } else {
                $key = (int) $class . '|' . (string) $who;
                if (isset($labels[$key]) === true) {
                    $label = $labels[$key];
                } else {
                    $facts = $map[$class ?? $sessionTypeId];
                    $label = self::lineLabel($facts['typeName'], $who, $facts['ageGroup']);
                }
            }
            $rows[] = [
                'groupLabel'  => $label,
                'headcount'   => (int) $line['headcount'],
                'sortOrder'   => (int) $line['sortOrder'],
                'classTypeID' => $class,
                'who'         => $who,
            ];
        }

        return ['ok' => true, 'errors' => [], 'rows' => $rows];
    }

    /**
     * The facts the record form needs about one type: its classes (any depth),
     * in tree order, each with the words to show. Only this organisation's.
     *
     * @return array{mode: string, own: ?array{split: bool, ageGroup: ?string}, classes: list<array{id: int, name: string, path: string, depth: int, ageGroup: ?string, split: bool, active: bool}>}
     */
    public static function formFacts(array $map, int $typeId): array
    {
        $classes = [];
        $walk = static function (int $parent, int $depth, string $path) use (&$walk, &$classes, $map): void {
            if ($depth > self::TREE_DEPTH) {
                return;
            }
            foreach ($map as $id => $row) {
                if ($row['parentID'] === $parent) {
                    $here      = $path === '' ? $row['typeName'] : $path . ' › ' . $row['typeName'];
                    $classes[] = ['id' => $id, 'name' => $row['typeName'], 'path' => $here, 'depth' => $depth, 'ageGroup' => $row['ageGroup'], 'split' => $row['splitWho'], 'active' => $row['isActive']];
                    $walk($id, $depth + 1, $here);
                }
            }
        };
        $walk($typeId, 1, '');
        $me = $map[$typeId] ?? null;

        return [
            'mode'    => $me['recordingMode'] ?? 'per-class',
            'own'     => ($me !== null && $me['parentID'] !== null && $me['splitWho'] === true) ? ['split' => true, 'ageGroup' => $me['ageGroup']] : null,
            'classes' => $classes,
        ];
    }

    // ── ⚖️ judging a posted type ─────────────────────────────────────────────

    /**
     * Judges the class-related facts of a type being created or edited.
     *
     * @param int|null $typeId   The type being edited, or null for a new one.
     * @param int|null $parentId The posted parent, or null for top level.
     * @return array{ok: bool, errors: list<string>}
     */
    public static function judgeType(
        \mysqli $db,
        int $siteId,
        ?int $typeId,
        ?int $parentId,
        ?string $ageGroup,
        mixed $splitWho,
        string $recordingMode
    ): array {
        $errors = [];
        $map    = self::typeMap($db, $siteId);

        if ($typeId !== null && isset($map[$typeId]) === false) {
            return ['ok' => false, 'errors' => ['That service type is not one of yours.']];
        }
        if ($ageGroup !== null && $ageGroup !== '' && in_array($ageGroup, self::AGE_GROUPS, true) === false) {
            $errors[] = 'That is not an age group.';
        }
        if (in_array($recordingMode, self::MODES, true) === false) {
            $errors[] = 'That is not a way of recording.';
        }
        if (in_array($splitWho, [0, 1, '0', '1', true, false], true) === false) {
            $errors[] = 'Counting by who must be on or off.';
        }

        if ($parentId !== null) {
            if (isset($map[$parentId]) === false) {
                $errors[] = 'That parent is not one of yours.';
            } elseif ($typeId !== null) {
                if ($parentId === $typeId || self::isBelow($map, $parentId, $typeId) === true) {
                    $errors[] = 'A service type cannot sit under itself or under one of its own classes.';
                }
            }
            // Depth: the parent's own level, plus this type and everything under it.
            if (isset($map[$parentId]) === true && count($errors) === 0) {
                $above  = count(self::ancestorIds($map, $parentId)) + 1;
                $height = $typeId === null ? 1 : self::subtreeHeight($map, $typeId);
                if ($above + $height > self::TREE_DEPTH) {
                    $errors[] = 'Service types can only be nested ' . self::TREE_DEPTH . ' levels deep.';
                }
            }
        }

        // Moving a type that records already use would rewrite past totals.
        if ($typeId !== null && count($errors) === 0) {
            $current = $map[$typeId]['parentID'];
            if ($current !== $parentId && self::isUsed($db, $siteId, $typeId, $map) === true) {
                $errors[] = 'This type, or a class under it, already has attendance recorded, so it cannot be moved to another parent: past totals would change. Switch it off and add a new one instead.';
            }
        }

        return ['ok' => count($errors) === 0, 'errors' => $errors];
    }

    /**
     * Does any attendance record use this type or anything under it? A session
     * for it (deleted ones too: they can be restored), or a count line naming
     * it as a class.
     *
     * @param array<int, array{parentID: ?int}>|null $map
     */
    public static function isUsed(\mysqli $db, int $siteId, int $typeId, ?array $map = null): bool
    {
        $map ??= self::typeMap($db, $siteId);
        $ids   = array_merge([$typeId], self::descendantIds($map, $typeId));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $types = str_repeat('i', count($ids));

        $stmt = $db->prepare(
            "SELECT (SELECT COUNT(*) FROM `tblAttendanceSessions` WHERE `siteID` = ? AND `serviceTypeID` IN ({$marks})) "
            . "+ (SELECT COUNT(*) FROM `tblAttendanceCounts` c INNER JOIN `tblAttendanceSessions` s ON s.`sessionID` = c.`sessionID` "
            . "WHERE s.`siteID` = ? AND c.`classTypeID` IN ({$marks})) AS n"
        );
        if ($stmt === false) {
            return true; // "could not tell" must never read as "nobody uses it"
        }
        $args = array_merge([$siteId], $ids, [$siteId], $ids);
        $stmt->bind_param('i' . $types . 'i' . $types, ...$args);
        $stmt->execute();
        $n = (int) ($stmt->get_result()->fetch_assoc()['n'] ?? 1);
        $stmt->close();

        return $n > 0;
    }

    // ── 🌱 the Adventist defaults ────────────────────────────────────────────

    /**
     * The defaults file, read once per request.
     *
     * @return array{parent: array<string, mixed>, classes: list<array<string, mixed>>, who: array<string, array<string, string>>}
     */
    public static function defaults(): array
    {
        static $data = null;
        if ($data === null) {
            /** @var array{parent: array<string, mixed>, classes: list<array<string, mixed>>, who: array<string, array<string, string>>} $data */
            $data = require __DIR__ . DIRECTORY_SEPARATOR . self::DEFAULTS_FILE;
        }

        return $data;
    }

    /**
     * What the defaults would do for this organisation, changing nothing:
     * which are already there (switched-off ones included) and which are not.
     *
     * @return array{parentExists: bool, present: list<string>, missing: list<string>}
     */
    public static function missingDefaults(\mysqli $db, int $siteId): array
    {
        return self::compareDefaults(self::typeMap($db, $siteId));
    }

    /**
     * @param array<int, array{parentID: ?int, typeName: string, typeSlug: string}> $map
     * @return array{parentExists: bool, present: list<string>, missing: list<string>}
     */
    private static function compareDefaults(array $map): array
    {
        $d       = self::defaults();
        $parent  = self::findParent($map);
        $present = [];
        $missing = [];
        foreach ($d['classes'] as $class) {
            $found = false;
            // A class counts as "already there" anywhere below the Sabbath
            // School type, or (when there is none yet) not at all.
            if ($parent !== null) {
                foreach (self::descendantIds($map, $parent) as $id) {
                    if (self::sameClass((string) $class['name'], (string) $class['slug'], $map[$id]['typeName'], $map[$id]['typeSlug']) === true) {
                        $found = true;
                        break;
                    }
                }
            }
            if ($found === true) {
                $present[] = (string) $class['name'];
            } else {
                $missing[] = (string) $class['name'];
            }
        }

        return ['parentExists' => $parent !== null, 'present' => $present, 'missing' => $missing];
    }

    /**
     * The organisation's Sabbath School type: a top-level one by preference,
     * found by name or mark. Null when there is none.
     *
     * @param array<int, array{parentID: ?int, typeName: string, typeSlug: string}> $map
     */
    private static function findParent(array $map): ?int
    {
        $p     = self::defaults()['parent'];
        $first = null;
        foreach ($map as $id => $row) {
            if (self::sameClass((string) $p['name'], (string) $p['slug'], $row['typeName'], $row['typeSlug']) === true) {
                if ($row['parentID'] === null) {
                    return $id;
                }
                $first ??= $id;
            }
        }

        return $first;
    }

    /**
     * Adds the Sabbath School type (only if there is none) and each default
     * class that is missing, and NOTHING else: an existing type is never
     * renamed, re-ordered, moved or switched on. Two administrators at once are
     * kept in turn by locking the organisation's own row first; the per-site
     * unique mark is the backstop.
     *
     * @return array{added: list<string>, present: list<string>, parentAdded: bool}
     * @throws \RuntimeException when the work could not be done (nothing is kept)
     */
    public static function addDefaults(\mysqli $db, int $siteId): array
    {
        $d = self::defaults();
        $db->begin_transaction();
        try {
            $lock = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? FOR UPDATE');
            if ($lock === false) {
                throw new \RuntimeException('Could not lock the organisation.');
            }
            $lock->bind_param('i', $siteId);
            $lock->execute();
            $exists = $lock->get_result()->fetch_assoc() !== null;
            $lock->close();
            if ($exists === false) {
                throw new \RuntimeException('That organisation does not exist.');
            }

            // Read AFTER the lock, so a second administrator sees the first's work.
            $map         = self::typeMap($db, $siteId);
            $parentId    = self::findParent($map);
            $parentAdded = false;
            if ($parentId === null) {
                $p    = $d['parent'];
                $name = (string) $p['name'];
                $slug = (string) $p['slug'];
                $code = (string) $p['shortCode'];
                $desc = (string) $p['description'];
                $sort = (int) $p['sortOrder'];
                $ins  = $db->prepare(
                    'INSERT INTO `tblAttendanceServiceTypes` (`siteID`, `parentID`, `typeName`, `typeSlug`, `shortCode`, `description`, `sortOrder`) '
                    . 'VALUES (?, NULL, ?, ?, ?, ?, ?)'
                );
                if ($ins === false) {
                    throw new \RuntimeException('Could not add the service type.');
                }
                $ins->bind_param('issssi', $siteId, $name, $slug, $code, $desc, $sort);
                $ins->execute();
                $parentId = (int) $ins->insert_id;
                $ins->close();
                $parentAdded = true;
                $map         = self::typeMap($db, $siteId);
            }

            $status = self::compareDefaults($map);
            $added  = [];
            foreach ($d['classes'] as $class) {
                if (in_array((string) $class['name'], $status['missing'], true) === false) {
                    continue;
                }
                $name  = (string) $class['name'];
                $slug  = (string) $class['slug'];
                $age   = (string) $class['ageGroup'];
                $sort  = (int) $class['sortOrder'];
                $desc  = 'Sabbath School class';
                $ins   = $db->prepare(
                    'INSERT INTO `tblAttendanceServiceTypes` (`siteID`, `parentID`, `typeName`, `typeSlug`, `description`, `sortOrder`, `ageGroup`) '
                    . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                if ($ins === false) {
                    throw new \RuntimeException('Could not add a class.');
                }
                $ins->bind_param('iisssis', $siteId, $parentId, $name, $slug, $desc, $sort, $age);
                $ins->execute();
                $ins->close();
                $added[] = $name;
            }
            $db->commit();

            return ['added' => $added, 'present' => $status['present'], 'parentAdded' => $parentAdded];
        } catch (\Throwable $e) {
            $db->rollback();
            throw new \RuntimeException('The classes could not be added, and nothing was changed.', 0, $e);
        }
    }
}
