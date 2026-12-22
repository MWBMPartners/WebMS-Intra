<?php
// Path: _core/AttendanceRules.php
/**
 * -----------------------------------------------------------------------------
 * Attendance: which kinds of session must say what they were 📝
 * -----------------------------------------------------------------------------
 * The seeded service type "Other" has no name of its own that says what the
 * gathering was, so the Notes box is how a person says it ("Small Groups
 * Worship"). For such a type the Notes are therefore REQUIRED, and the
 * attendance listing shows them in its Event column when no event is linked.
 *
 * THIS CLASS IS THE ONE PLACE that decides it. The record page, its save
 * handler, the attendance API (create and update) and the listing all ask it;
 * never write a second copy of the test, or a page and a handler will come to
 * disagree about what is allowed.
 *
 * Which type "needs a note": the one whose slug is `other` (slugs are unique
 * per organisation, `typeSlug` in `tblAttendanceServiceTypes`). Sub-types such
 * as the Sabbath School classes are NOT affected — they have names of their
 * own. To widen the rule later, change typeNeedsNote() and nothing else.
 *
 * What it does not do: it does not touch sessions already stored. An old
 * "Other" session with empty Notes keeps showing a dash, and is only asked for
 * its Notes when somebody edits it.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class AttendanceRules
{
    /** The slug of the seeded "Other" service type. */
    public const NOTE_REQUIRED_SLUG = 'other';

    /** The one sentence every refusal uses (page, handler and API). */
    public const NOTE_REQUIRED_MESSAGE = 'Please say what this was in the Notes box.';

    /** How many characters of a note the listing shows before cutting it. */
    public const LISTING_LENGTH = 80;

    /** Does a service type with this slug need its Notes filled in? */
    public static function typeNeedsNote(string $typeSlug): bool
    {
        return strtolower(trim($typeSlug)) === self::NOTE_REQUIRED_SLUG;
    }

    /**
     * Asks the database for the type's slug (this organisation's own type
     * only) and applies typeNeedsNote(). An unknown type answers false: the
     * caller's own "invalid service type" refusal comes first.
     */
    public static function typeIdNeedsNote(\mysqli $db, int $serviceTypeId, int $siteId): bool
    {
        $stmt = $db->prepare(
            'SELECT `typeSlug` FROM `tblAttendanceServiceTypes` WHERE `serviceTypeID` = ? AND `siteID` = ? LIMIT 1'
        );
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('ii', $serviceTypeId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row !== null && self::typeNeedsNote((string) $row['typeSlug']);
    }

    /** Is this note empty, or only spaces (of any kind)? */
    public static function noteIsMissing(?string $notes): bool
    {
        return $notes === null || preg_match('/^[\s\p{Z}]*$/u', $notes) === 1;
    }

    /**
     * What the listing's Event column shows for one session.
     *
     * The linked event's name wins. Otherwise, for a session whose type needs
     * a note, its Notes (one line, cut at LISTING_LENGTH with an ellipsis, the
     * whole text in `title`). Otherwise a dash. The caller escapes both.
     *
     * @return array{text: string, title: string}
     */
    public static function listingEvent(?string $eventName, bool $needsNote, ?string $notes): array
    {
        if ($eventName !== null && $eventName !== '') {
            return ['text' => $eventName, 'title' => ''];
        }
        if ($needsNote === true && self::noteIsMissing($notes) === false) {
            $oneLine = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', (string) $notes));
            $text    = mb_strlen($oneLine) > self::LISTING_LENGTH
                ? rtrim(mb_substr($oneLine, 0, self::LISTING_LENGTH - 1)) . '…'
                : $oneLine;

            return ['text' => $text, 'title' => $oneLine];
        }

        return ['text' => '—', 'title' => ''];
    }

    // -------------------------------------------------------------------------
    // 🏷️ Short codes and badge labels (D-296)
    // -------------------------------------------------------------------------
    // A service type may carry a short code an administrator entered. When none
    // is entered one is WORKED OUT from the name every time and never stored, so
    // renaming a type changes it, and an entered code always wins. A class under
    // a parent is labelled with its ancestors' codes: "SS: Youth / Young Adult".

    /** Longest code that can be entered (the column is VARCHAR(8)). */
    public const CODE_MAX = 8;

    /** How many levels up the chain is followed (also stops a loop). */
    public const CHAIN_DEPTH = 6;

    /**
     * Tidies a typed code: trims, uppercases. '' means "none entered".
     * Returns null when the text is not allowed (letters, digits, dots and
     * hyphens only, at most CODE_MAX characters).
     */
    public static function cleanEnteredCode(string $typed): ?string
    {
        $code = mb_strtoupper(trim($typed));
        if ($code === '') {
            return '';
        }
        if (mb_strlen($code) > self::CODE_MAX || preg_match('/^[\p{L}\p{N}.\-]+$/u', $code) !== 1) {
            return null;
        }

        return $code;
    }

    /**
     * The code worked out from a name: the first letter of each word, in
     * capitals, at most 4 ("Sabbath School" gives SS). A one-word name gives
     * its first up to 3 letters. A name with no letters gives ''.
     */
    public static function workedOutCode(string $name): string
    {
        preg_match_all('/\p{L}[\p{L}\p{N}\']*/u', $name, $m);
        $words = $m[0];
        if (count($words) === 0) {
            return '';
        }
        if (count($words) === 1) {
            return mb_strtoupper(mb_substr($words[0], 0, 3));
        }
        $code = '';
        foreach (array_slice($words, 0, 4) as $w) {
            $code .= mb_strtoupper(mb_substr($w, 0, 1));
        }

        return $code;
    }

    /** The code to show: the entered one if there is one, else worked out. */
    public static function shortCodeFor(string $name, ?string $entered): string
    {
        $entered = $entered === null ? '' : trim($entered);

        return $entered !== '' ? $entered : self::workedOutCode($name);
    }

    /**
     * This organisation's types as id => [parentID, typeName, shortCode].
     * Only this organisation's own rows are read.
     *
     * @return array<int, array{parentID: ?int, typeName: string, shortCode: ?string}>
     */
    public static function typeMap(\mysqli $db, int $siteId): array
    {
        $map  = [];
        $stmt = $db->prepare(
            'SELECT `serviceTypeID`, `parentID`, `typeName`, `shortCode` FROM `tblAttendanceServiceTypes` WHERE `siteID` = ?'
        );
        if ($stmt === false) {
            return $map;
        }
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $map[(int) $r['serviceTypeID']] = [
                'parentID'  => $r['parentID'] === null ? null : (int) $r['parentID'],
                'typeName'  => (string) $r['typeName'],
                'shortCode' => $r['shortCode'] === null ? null : (string) $r['shortCode'],
            ];
        }
        $stmt->close();

        return $map;
    }

    /**
     * The ancestors of a type, nearest parent LAST (grand-parent first), as
     * type rows. Cycle-safe and depth-limited; a parent not in the map ends it.
     *
     * @param array<int, array{parentID: ?int, typeName: string, shortCode: ?string}> $map
     * @return list<array{parentID: ?int, typeName: string, shortCode: ?string}>
     */
    private static function ancestors(array $map, int $typeId): array
    {
        $chain = [];
        $seen  = [$typeId => true];
        $next  = $map[$typeId]['parentID'] ?? null;
        while ($next !== null && isset($map[$next]) && isset($seen[$next]) === false && count($chain) < self::CHAIN_DEPTH) {
            $seen[$next] = true;
            array_unshift($chain, $map[$next]);
            $next = $map[$next]['parentID'];
        }

        return $chain;
    }

    /**
     * The badge text: "SS: Youth / Young Adult". A top-level type shows its
     * own name unchanged. An unknown id gives ''. Caller escapes.
     *
     * @param array<int, array{parentID: ?int, typeName: string, shortCode: ?string}> $map
     */
    public static function typeLabel(array $map, int $typeId): string
    {
        if (isset($map[$typeId]) === false) {
            return '';
        }
        $parts = [];
        foreach (self::ancestors($map, $typeId) as $a) {
            $parts[] = self::shortCodeFor($a['typeName'], $a['shortCode']);
        }
        $parts[] = $map[$typeId]['typeName'];

        return implode(': ', $parts);
    }

    /**
     * The whole path for hover text and screen readers:
     * "Sabbath School: Youth / Young Adult". Caller escapes.
     *
     * @param array<int, array{parentID: ?int, typeName: string, shortCode: ?string}> $map
     */
    public static function typeFullPath(array $map, int $typeId): string
    {
        if (isset($map[$typeId]) === false) {
            return '';
        }
        $parts = [];
        foreach (self::ancestors($map, $typeId) as $a) {
            $parts[] = $a['typeName'];
        }
        $parts[] = $map[$typeId]['typeName'];

        return implode(': ', $parts);
    }
}
