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
}
