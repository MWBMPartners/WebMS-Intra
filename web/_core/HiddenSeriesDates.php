<?php
// Path: web/_core/HiddenSeriesDates.php
/**
 * -----------------------------------------------------------------------------
 * Hidden dates of a series, and bringing one back ♻️ (#691)
 * -----------------------------------------------------------------------------
 * Changing a series' pattern HIDES a date the new pattern no longer wants
 * (`isDeleted = 1`) rather than deleting the row, so nothing attached to it is
 * destroyed. Until #691 nothing in the portal could undo that: the only code
 * that ever cleared `isDeleted` on an event was `FeedImporter`, for imported
 * rows, so a date hidden by mistake needed somebody with direct database
 * access — which a customer on shared hosting may not have.
 *
 * This class is the ONE place that lists a series' hidden dates and the ONE
 * place that brings one back. `calendar/manage/series-edit.php` (the series'
 * bulk edit page) draws the list and posts the button; it holds no rule of its
 * own.
 *
 * WHICH DATES ARE LISTED — every hidden date of the series, however it was
 * hidden (the owner, 11 November 2026 — D-143). That is broader than "the
 * dates a pattern change hid", and on purpose: three things hide an event (the
 * pattern page, the Delete button on the Manage Events page, and the events
 * API), and NOTHING ON THE EVENT ROW says which one did it. Be exact about
 * the rest, because an earlier version of this comment said "none of them
 * records which", and that was not true: the Delete button logs
 * `EventDeleted` with the event's number and the API logs `ApiEventDelete`,
 * while the pattern page logs only COUNTS (`SeriesRepatterned`), and
 * `calendar/manage/delete.php` leaves `deletedAt` empty. So the activity log
 * can sometimes name the Delete button but can never name the pattern page
 * for a particular date. Narrowing the list on that would be a guess — and a
 * guess that hid a date somebody wanted back would put them where #691
 * started. The page says, in words, that both kinds are listed.
 *
 * WHAT BRINGING ONE BACK DOES, AND WHY
 * -----------------------------------------------------------------------------
 *   • The row is un-hidden IN PLACE: same number, same address, same name,
 *     venue, registrations and everything attached. Nothing is copied.
 *   • IT COMES BACK AS A DRAFT (the owner, 11 November 2026 — D-145). That is
 *     D-033's reasoning applied to a date coming back: a date nobody has
 *     looked at since it vanished should not reappear in front of members
 *     unasked. A draft is one tick from right on the same page (Status →
 *     Published); a wrongly published service is already in front of
 *     everybody.
 *   • EXCEPT A DATE THAT WAS CANCELLED OR POSTPONED before it was hidden,
 *     which comes back STILL CANCELLED or STILL POSTPONED, with its reason
 *     untouched (the owner, 11 November 2026 — D-146 for cancelled, D-147 for
 *     postponed, each superseding D-145 for that case). As a draft it would be
 *     one bulk "Publish" away from putting a service that is not happening
 *     live again, and its reason would be sitting on a row that no longer says
 *     why. `KEEPS_STATUS` is the one list of the statuses that survive; every
 *     other status — published, draft — comes back as a draft. The status is
 *     the one read UNDER THE LOCK in step 3, so it is the status the row
 *     really has at the moment of writing.
 *
 *   • AND EXCEPT A VISITOR'S SUGGESTION STILL WAITING TO BE APPROVED, which
 *     ALWAYS comes back as a draft, with any reason emptied (#1081; the owner,
 *     16 November 2026 — D-196, a NARROW exception inside D-146 for a
 *     suggestion still waiting to be approved and nothing else). D-169
 *     says such a suggestion cannot be published before it is approved, and
 *     #965 refuses cancelled and postponed for it too, because members see
 *     both. Before #965 a suggestion COULD be cancelled; hidden like that,
 *     the rule above would have brought it back cancelled, in front of
 *     members and unapproved. `statusOnReturn()` asks
 *     `EventSuggestions::whyStatusRefused()`, the one rule, rather than
 *     knowing about suggestions itself.
 *
 *     SAID PLAINLY, BECAUSE IT IS NOT RISK-FREE. D-146 kept a cancellation so
 *     a cancelled date could not go live again by accident. A waiting
 *     suggestion cannot be PUBLISHED from the edit pages, but APPROVING it on
 *     the moderation page does publish it: `admin/calendar/moderate.php`
 *     writes `published` whatever the status was. So a suggestion cancelled,
 *     hidden, brought back and then approved goes live, with its reason gone.
 *     That is not new: the old "still cancelled" state could be approved
 *     exactly the same way, and went live just the same. Two things answer
 *     it. D-146 rules out clearing a cancellation reason on the way back, and
 *     D-196 makes the exception for a waiting suggestion on purpose (the old
 *     path left a row "waiting and cancelled", which #965 refuses from every
 *     writer). And D-197 (cancelled) and D-198 (postponed) make approving
 *     such a suggestion need a warning and a confirmation: the fact is kept
 *     in `tblEvents.cancelledWhileWaiting` or `postponedWhileWaiting`
 *     (`EventSuggestions::WARN_IF_EVER`), which this method sets when it
 *     empties the reason, so the moderation page can still see it. A
 *     postponed one's reason is emptied the same way (D-196 speaks of the
 *     cancellation reason; the column is one and the same, and #998's rule
 *     is that a draft carries none).
 *
 *     "WITH ITS REASON" MEANS THE REASON IS LEFT ALONE, not that there is one:
 *     a reason is optional (`EventCancelReason`, #998, is the one writer, and
 *     it never touches a hidden date), so the words say "with its reason if it
 *     was given one".
 *   • The series' repeat rule (`tblRecurrenceRules`) is NOT touched. The
 *     calendar feed already re-checks that a rule matches the series' PUBLISHED
 *     dates before it collapses them into one entry (`calendar/export.php`), so
 *     a restored date — a draft, and later perhaps published — can never be
 *     hidden from subscribers by a rule that does not describe it.
 *
 * WHAT IT REFUSES, each with its own plain sentence (`words()`)
 * -----------------------------------------------------------------------------
 *   • NOT_FOUND — the number is not a hidden, portal-owned date of THIS series
 *     in THIS organisation. ONE answer for "does not exist", "another
 *     organisation's", "another series'", "imported" and "the series has gone",
 *     so the answer can never tell anybody whether another organisation has an
 *     event with that number (#514's rule).
 *   • ALREADY_BACK — the date is a live date of this series already (another
 *     administrator brought it back a moment earlier). Said separately because
 *     it is this organisation's own date, so naming it leaks nothing, and "not
 *     found" would send somebody looking for a fault.
 *   • DAY_TAKEN — the series already has a live date on that DAY, and the
 *     person has NOT confirmed they want two. That is the case that really
 *     happens: shorten a series, then extend it over the same weeks again, and
 *     the pattern page makes NEW rows for those days (the hidden ones keep
 *     their addresses for ever). Bringing the old one back would put the same
 *     service in the diary twice, and `SeriesRepattern` refuses to touch two
 *     dates on one day afterwards (`KEPT_SAME_DAY`).
 *
 *     BUT IT IS NOT A WALL (the owner, 11 November 2026 — D-144). A series can
 *     legitimately hold two dates on one day (a morning and an evening
 *     service), so the first press is refused with the reason and the page
 *     then offers a separate "Bring it back anyway" button, whose form carries
 *     `confirmSameDay=1`. With that confirmation the date comes back — as a
 *     draft, or still cancelled / still postponed (D-146, D-147) — and the
 *     answer is RESTORED_SAME_DAY, RESTORED_SAME_DAY_CANCELLED or
 *     RESTORED_SAME_DAY_POSTPONED, whose words say plainly that the series now
 *     has two dates on that day.
 *
 *     THE CONFIRMATION IS JUDGED UNDER THE LOCK, never before it. Whether the
 *     day is taken is read inside the locked transaction, so it is the state
 *     at the moment of writing that decides: a confirmation sent for a day
 *     that has since been freed is an ordinary restore (RESTORED), and a plain
 *     press for a day that became taken while it waited is refused. The
 *     confirmation only ever ANSWERS the refusal; it never skips the check.
 *
 *     SAID PLAINLY, SO NOBODY READS MORE INTO IT: THE FIRST PRESS CAN BE
 *     SKIPPED. A post built by hand with `confirmSameDay=1` brings a date back
 *     onto a taken day without ever having been refused. The session offer the
 *     page keeps after a refusal only decides whether the "Bring it back
 *     anyway" BUTTON is drawn; it is not checked here and is not a permission.
 *     That is acceptable because the only person who can send such a post is
 *     one who passed the page's administrator gate and form token — somebody
 *     who could press the button anyway — and the day is still read under the
 *     lock, so the answer and its words still say there are now two dates on
 *     that day. What the two presses protect against is an ACCIDENT, not a
 *     determined administrator.
 *   • ADDRESS_TAKEN — another event in the organisation holds this date's web
 *     address (`eventSlug`). BE PRECISE ABOUT HOW LIKELY THAT IS: while
 *     `uq_event_site_slug (siteID, eventSlug)` exists it CANNOT happen — the
 *     key covers hidden rows, so a hidden date keeps its address for ever and
 *     nothing else can take it (measured: section T of
 *     `tools/event-repeat-pages-selftest.php` asks the database to give a
 *     second row that address and it refuses). The check is kept because #691
 *     asked for it and because a database whose key has been lost — a
 *     one-table restore, a hand-made copy — must still not end up with two
 *     events at one address. Section T reaches it only by dropping the key, a
 *     state the portal itself never makes, and says so.
 *
 * TWO ADMINISTRATORS AT ONCE
 * -----------------------------------------------------------------------------
 * `restore()` opens its transaction FIRST and then takes `SELECT … FOR UPDATE`
 * on the SERIES row before anything else (#697: a lock outside a transaction is
 * decoration — and it does not LOOK like decoration: a locking read outside a
 * transaction still WAITS for another holder, so a test that only watches it
 * wait passes, while the lock it then takes is released at the end of that
 * one statement. Check T33c asks whether the series row is still held while
 * the restore is part-way through, which is the property that matters.) That
 * row is the one thing every restore of this series must pass through, so two
 * restores into the same day queue behind it and the second sees the first's
 * committed date and is refused as DAY_TAKEN.
 *
 * EVERY read in the transaction is a locking read — the organisation's row is
 * read `LOCK IN SHARE MODE`, the rest `FOR UPDATE` — because a plain SELECT
 * reads the transaction's SNAPSHOT, and a snapshot would not see what another
 * restore committed while this one waited. (An earlier version read the
 * organisation with a plain SELECT under a comment claiming every read was a
 * locking one. It did no harm — it came after the series lock, so its
 * snapshot was taken late enough — but the claim was untrue, and the next
 * read added below it would have trusted it.) `LOCK IN SHARE MODE` is the
 * older spelling, chosen because both MySQL and MariaDB accept it; whether
 * every MariaDB version accepts the newer `FOR SHARE` was not checked.
 *
 * THE PATTERN PAGE TAKES THE SAME LOCK, IN THE SAME ORDER. Its transaction's
 * first statement is the same `SELECT … FOR UPDATE` on the series row, and it
 * then re-reads the series' live dates and refuses if they differ from the
 * ones its plan was worked out from. Without that, a restore committed between
 * the pattern page working out its plan and writing it could leave two live
 * dates on one day: the plan would add a date onto a day the restore had just
 * filled. Both writers take the series row first, so whichever is second sees
 * what the first committed, and neither can deadlock the other on it.
 *
 * EDITING A HIDDEN DATE IS REFUSED (#1000)
 * -----------------------------------------------------------------------------
 * A hidden date's STATUS decides what it comes back as (D-145 to D-147), so
 * changing it while it is hidden changes what "Bring back" will do — and the
 * Manage Events edit page used to load a date with no `isDeleted` test, so an
 * administrator who typed its edit address could do exactly that. The edit
 * page and its save handler now refuse a hidden date, and `editRefusalWords()`
 * is the one sentence both show: bring it back first, from this class's card.
 * The series bulk update and the events API already refused one.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/691
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

use mysqli;

final class HiddenSeriesDates
{
    // 🏷️ What `restore()` answers. `words()` is the only place each becomes
    //    English, so the page can never say something the class did not mean.
    public const RESTORED      = 'restored';
    // Brought back WITH the confirmation, onto a day the series already had a
    // live date on (D-144). Its own answer, because its words must say that
    // the series now has two dates on that day.
    public const RESTORED_SAME_DAY = 'restored-same-day';
    // The same two, for a date that was CANCELLED before it was hidden and so
    // comes back still cancelled (D-146). Their own answers, because "back as
    // a draft, members cannot see it" would be untrue of them.
    public const RESTORED_CANCELLED          = 'restored-cancelled';
    public const RESTORED_SAME_DAY_CANCELLED = 'restored-same-day-cancelled';
    // And for a date that was POSTPONED (D-147), each with its own complete
    // sentence rather than a word slotted into a shared one.
    public const RESTORED_POSTPONED          = 'restored-postponed';
    public const RESTORED_SAME_DAY_POSTPONED = 'restored-same-day-postponed';
    // And for a visitor's SUGGESTION still waiting to be approved (#1081),
    // which always comes back as a draft: the words for RESTORED tell the
    // administrator to publish it from the list, and the bulk edit refuses
    // exactly that for a suggestion (D-169), so they would be untrue here.
    public const RESTORED_SUGGESTION          = 'restored-suggestion';
    public const RESTORED_SAME_DAY_SUGGESTION = 'restored-same-day-suggestion';

    /**
     * 🚦 The statuses a date KEEPS when it is brought back (D-146, D-147).
     * Every other status comes back as a draft (D-145). The ONE list: the
     * write, the answer, the log line and the page's button all ask it.
     *
     * @var list<string>
     */
    public const KEEPS_STATUS = ['cancelled', 'postponed'];

    /**
     * The status a hidden date with status `$was` comes back with.
     *
     * `$submissionStatus` is the row's own `tblEvents.submissionStatus`, and it
     * is REQUIRED (no default) on purpose: a caller that forgot it would
     * silently get the old answer for a suggestion. A suggestion still waiting
     * to be approved (`'pending'`) comes back as a draft WHATEVER it was before
     * it was hidden (#1081; D-196, a narrow exception inside D-146 and D-147).
     * Before #965 a pending suggestion could be set to "Cancelled" or
     * "Postponed"; hidden like that, D-146/D-147 would have brought it back
     * still cancelled or postponed — in front of members, unapproved, which
     * D-169 rules out. D-146's own reason for keeping the status (a cancelled
     * date must not go live by accident) is NOT met by this alone: the edit
     * pages refuse to publish one, but approving it on the moderation page
     * publishes it whatever its status. That risk was there while it was
     * "still cancelled" too; D-197's confirmation is what answers it (see the
     * class comment). The rule for what a pending suggestion may hold is not
     * made here: `EventSuggestions::whyStatusRefused()` is the ONE rule, and
     * is asked.
     */
    public static function statusOnReturn(string $was, ?string $submissionStatus): string
    {
        $keeps = in_array($was, self::KEEPS_STATUS, true) === true ? $was : 'draft';

        return EventSuggestions::whyStatusRefused($submissionStatus, $keeps) === null
            ? $keeps
            : EventSuggestions::STATUS_WHILE_PENDING;
    }

    /** Whether a row's `submissionStatus` marks a suggestion still waiting to be approved. */
    private static function isWaitingSuggestion(?string $submissionStatus): bool
    {
        return EventSuggestions::whyStatusRefused($submissionStatus, 'published') !== null;
    }
    public const NOT_FOUND     = 'not-found';
    public const ALREADY_BACK  = 'already-back';
    public const DAY_TAKEN     = 'day-taken';
    public const ADDRESS_TAKEN = 'address-taken';
    public const FAILED        = 'failed';

    /**
     * Every hidden, portal-owned date of one series in one organisation,
     * earliest first.
     *
     * The series is asked about in the SAME statement (it must still exist,
     * belong to this organisation and hold no imported date), so a series that
     * has gone lists nothing — its dates' `seriesID` is NULL by then anyway,
     * through `fk_event_series … ON DELETE SET NULL`.
     *
     * `submissionStatus` is returned so the page's button can say what the date
     * will really come back as (`statusOnReturn()` needs it, #1081).
     *
     * @return list<array{eventID:int, eventName:string, startDateTime:string, endDateTime:?string, status:string, submissionStatus:?string, dayTaken:bool}>
     */
    public static function listFor(mysqli $db, int $siteId, int $seriesId): array
    {
        $stmt = $db->prepare(
            'SELECT `e`.`eventID`, `e`.`eventName`, `e`.`startDateTime`, `e`.`endDateTime`, `e`.`status`, `e`.`submissionStatus`, '
            // 📅 Does a LIVE date of the series already sit on this day? Asked
            //    here only so the page can say so beside the button; the
            //    restore asks again, under its lock, and that answer is the one
            //    that counts. `DATE()` of a DATETIME is the text's own date —
            //    no time zone is applied, so a wall-clock reading stays one.
            . '(SELECT COUNT(*) FROM `tblEvents` `live` WHERE `live`.`seriesID` = `e`.`seriesID` '
            . '   AND `live`.`siteID` = `e`.`siteID` AND `live`.`isDeleted` = 0 AND `live`.`externalFeedID` IS NULL '
            . '   AND DATE(`live`.`startDateTime`) = DATE(`e`.`startDateTime`)) AS `dayTaken` '
            . 'FROM `tblEvents` `e` '
            . 'JOIN `tblEventSeries` `s` ON `s`.`seriesID` = `e`.`seriesID` AND `s`.`siteID` = `e`.`siteID` '
            . 'WHERE `e`.`seriesID` = ? AND `e`.`siteID` = ? AND `e`.`isDeleted` = 1 AND `e`.`externalFeedID` IS NULL '
            . '  AND NOT EXISTS (SELECT 1 FROM `tblEvents` `xi` WHERE `xi`.`seriesID` = `s`.`seriesID` AND `xi`.`externalFeedID` IS NOT NULL) '
            . 'ORDER BY `e`.`startDateTime` ASC, `e`.`eventID` ASC'
        );
        if ($stmt === false) {
            // Only reachable if the connection stops throwing on a fault.
            return [];
        }
        $stmt->bind_param('ii', $seriesId, $siteId);
        $stmt->execute();
        $result = $stmt->get_result();
        $out    = [];
        while ($row = $result->fetch_assoc()) {
            $out[] = [
                'eventID'       => (int) $row['eventID'],
                'eventName'     => (string) $row['eventName'],
                'startDateTime' => (string) $row['startDateTime'],
                'endDateTime'   => $row['endDateTime'] === null ? null : (string) $row['endDateTime'],
                'status'        => (string) $row['status'],
                'submissionStatus' => $row['submissionStatus'] === null ? null : (string) $row['submissionStatus'],
                'dayTaken'      => (int) $row['dayTaken'] > 0,
            ];
        }
        $stmt->close();

        return $out;
    }

    /**
     * Bring one hidden date of a series back: as a draft, or still cancelled or
     * still postponed if it was so before it was hidden (D-145, D-146, D-147).
     *
     * The caller has already decided that the person may manage this series
     * (the series pages ask `App::isAdmin()`) and has checked the form token;
     * this method decides only whether THIS date may come back, and does it.
     *
     * Never throws: a fault rolls back, is recorded without its own words (a
     * database error can quote a value, here an event's name), and answers
     * FAILED.
     *
     * `$sameDayConfirmed` is the deliberate second press of D-144: true only
     * when the posted form carried `confirmSameDay=1`. It matters ONLY when
     * the day turns out to be taken, which is decided below, under the lock.
     */
    public static function restore(
        mysqli $db,
        int $siteId,
        int $seriesId,
        int $eventId,
        ?int $userId,
        bool $sameDayConfirmed = false
    ): string {
        if ($seriesId <= 0 || $eventId <= 0) {
            return self::NOT_FOUND;
        }

        // 🔒 THE TRANSACTION FIRST, THEN THE LOCKS. Taking `FOR UPDATE` before
        //    `begin_transaction()` locks nothing that outlives the statement.
        $db->begin_transaction();
        try {
            // 1️⃣ The series, locked. Still there, still this organisation's,
            //    and holding no imported date — the same test the series pages
            //    make, so a series they would refuse to open is refused here
            //    too. The lock lands on the series row alone: the subquery has
            //    no locking clause of its own, so it locks nothing. The
            //    organisation is NOT joined in here, because a joined row is
            //    locked as well and `FOR UPDATE OF` (which would narrow it) is
            //    MySQL-only; it is asked on its own in step 2.
            $series = $db->prepare(
                'SELECT `s`.`seriesID` FROM `tblEventSeries` `s` '
                . 'WHERE `s`.`seriesID` = ? AND `s`.`siteID` = ? '
                . '  AND NOT EXISTS (SELECT 1 FROM `tblEvents` `xi` WHERE `xi`.`seriesID` = `s`.`seriesID` AND `xi`.`externalFeedID` IS NOT NULL) '
                . 'FOR UPDATE'
            );
            if ($series === false) {
                throw new \RuntimeException('the series could not be read');
            }
            $series->bind_param('ii', $seriesId, $siteId);
            $series->execute();
            $seriesRow = $series->get_result()->fetch_row();
            $series->close();
            if ($seriesRow === null) {
                $db->rollback();

                return self::NOT_FOUND;
            }

            // 2️⃣ The organisation, which must still be an active one. Never
            //    bring a date back into an organisation that has been switched
            //    off: nobody could see it, and it would come back to life the
            //    day the organisation was switched on again, unasked.
            //    A LOCKING read (shared), like every read in this transaction:
            //    see "TWO ADMINISTRATORS AT ONCE" in the class comment.
            $site = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? AND `isActive` = 1 LOCK IN SHARE MODE');
            if ($site === false) {
                throw new \RuntimeException('the organisation could not be read');
            }
            $site->bind_param('i', $siteId);
            $site->execute();
            $siteRow = $site->get_result()->fetch_row();
            $site->close();
            if ($siteRow === null) {
                $db->rollback();

                return self::NOT_FOUND;
            }

            // 3️⃣ The date itself, locked, scoped to THIS organisation and THIS
            //    series and never an imported row. Anything else — including
            //    another organisation's event number — is NOT_FOUND, the same
            //    answer as a number that does not exist.
            $event = $db->prepare(
                'SELECT `eventID`, `eventSlug`, `startDateTime`, `isDeleted`, `status`, `submissionStatus` FROM `tblEvents` '
                . 'WHERE `eventID` = ? AND `siteID` = ? AND `seriesID` = ? AND `externalFeedID` IS NULL '
                . 'FOR UPDATE'
            );
            if ($event === false) {
                throw new \RuntimeException('the date could not be read');
            }
            $event->bind_param('iii', $eventId, $siteId, $seriesId);
            $event->execute();
            $row = $event->get_result()->fetch_assoc();
            $event->close();
            if ($row === null) {
                $db->rollback();

                return self::NOT_FOUND;
            }
            if ((int) $row['isDeleted'] !== 1) {
                $db->rollback();

                return self::ALREADY_BACK;
            }

            // 4️⃣ Nobody else holds its web address. See the class comment:
            //    unreachable while the unique key exists, kept for a database
            //    that has lost it. No `isDeleted` and no `externalFeedID` here —
            //    the question is "would two rows share an address", and a hidden
            //    or imported row holds an address exactly as a live one does.
            $slug     = (string) $row['eventSlug'];
            $slugTest = $db->prepare(
                'SELECT `eventID` FROM `tblEvents` WHERE `siteID` = ? AND `eventSlug` = ? AND `eventID` <> ? LIMIT 1 FOR UPDATE'
            );
            if ($slugTest === false) {
                throw new \RuntimeException('the web address could not be checked');
            }
            $slugTest->bind_param('isi', $siteId, $slug, $eventId);
            $slugTest->execute();
            $slugTaken = $slugTest->get_result()->fetch_row() !== null;
            $slugTest->close();
            if ($slugTaken === true) {
                $db->rollback();

                return self::ADDRESS_TAKEN;
            }

            // 5️⃣ No live date of this series on the same DAY. A locking read,
            //    so a restore that committed while this one waited for the
            //    series lock is seen. The day is the reading's own first ten
            //    characters — a date on the event's own clock, never a moment.
            $day     = substr((string) $row['startDateTime'], 0, 10);
            $dayTest = $db->prepare(
                'SELECT `eventID` FROM `tblEvents` '
                . 'WHERE `seriesID` = ? AND `siteID` = ? AND `isDeleted` = 0 AND `externalFeedID` IS NULL '
                . '  AND `eventID` <> ? AND DATE(`startDateTime`) = ? LIMIT 1 FOR UPDATE'
            );
            if ($dayTest === false) {
                throw new \RuntimeException('the series\' other dates could not be checked');
            }
            $dayTest->bind_param('iiis', $seriesId, $siteId, $eventId, $day);
            $dayTest->execute();
            $dayTaken = $dayTest->get_result()->fetch_row() !== null;
            $dayTest->close();
            // 🤝 D-144: a taken day is refused UNLESS this press is the
            //    deliberate second one. Asked here, on the locked read, so the
            //    answer is about the day as it is now and not as it was when
            //    the page was drawn.
            if ($dayTaken === true && $sameDayConfirmed === false) {
                $db->rollback();

                return self::DAY_TAKEN;
            }

            // 6️⃣ The write. Every condition the reads established is repeated
            //    on the statement itself, so it changes this one row or none.
            //    `deletedAt` is emptied because the column means "when it was
            //    hidden", and a live row was not. Status: a DRAFT (D-145), or
            //    still CANCELLED / still POSTPONED if it was before it was
            //    hidden (D-146, D-147) — but ALWAYS a draft for a suggestion
            //    still waiting to be approved (#1081, D-169, D-196), both read
            //    from the row locked in step 3. Such a date keeps its
            //    `cancelReason` and who changed its status, untouched.
            //
            //    ⚠️ D-197, D-198: when a WAITING suggestion that was CANCELLED
            //    or POSTPONED comes back as a draft, that status is about to
            //    vanish from the row (the status becomes draft, the reason is
            //    emptied below), so it is recorded in its own column from
            //    `EventSuggestions::WARN_IF_EVER` in this same statement — one
            //    `GREATEST` per listed status, which only ever sets a mark:
            //    nothing clears one. That matters for a suggestion ALREADY
            //    marked (by migration 300) and then set back to Draft before it
            //    was hidden: it is a draft here, so its mark value is 0, and
            //    `= ?` would wipe the mark and let it be approved with no
            //    warning (round 2 of the check; section B's B10 holds that case).
            $submission   = $row['submissionStatus'] === null ? null : (string) $row['submissionStatus'];
            $suggestion   = self::isWaitingSuggestion($submission);
            $newStatus    = self::statusOnReturn((string) $row['status'], $submission);
            $markSql      = '';
            $marks        = [];
            foreach (EventSuggestions::WARN_IF_EVER as $markStatus => $markColumn) {
                $markSql .= ', `' . $markColumn . '` = GREATEST(`' . $markColumn . '`, ?)';
                $marks[]  = ($suggestion === true && (string) $row['status'] === $markStatus) ? 1 : 0;
            }
            $write        = $db->prepare(
                'UPDATE `tblEvents` SET `isDeleted` = 0, `deletedAt` = NULL, `status` = ?, `updatedByID` = ?' . $markSql . ' '
                . 'WHERE `eventID` = ? AND `siteID` = ? AND `seriesID` = ? AND `isDeleted` = 1 AND `externalFeedID` IS NULL'
            );
            if ($write === false) {
                throw new \RuntimeException('the date could not be brought back');
            }
            $write->bind_param('si' . str_repeat('i', count($marks)) . 'iii', $newStatus, $userId, ...[...$marks, $eventId, $siteId, $seriesId]);
            $write->execute();
            $changed = $write->affected_rows;
            $write->close();
            if ($changed !== 1) {
                // Cannot happen under the lock taken in step 3; if it ever
                // does, nothing is claimed.
                $db->rollback();

                return self::NOT_FOUND;
            }

            // ✍️ The reason, through its ONE writer (`EventCancelReason`, #998),
            //    which decides from the status the row now holds: a cancelled
            //    or postponed date keeps its own reason untouched, and a date
            //    that came back as a draft — a pending suggestion that had been
            //    cancelled before #965 (#1081, D-196) — has its reason emptied, so it
            //    can never reappear under a later cancellation it does not
            //    belong to. In this transaction, after the write, so the two
            //    land together; the row is live now, which is what it touches.
            EventCancelReason::write($db, $siteId, [$eventId], false, null, $seriesId);

            $db->commit();
            $answer = match (true) {
                $suggestion === true       => $dayTaken === true ? self::RESTORED_SAME_DAY_SUGGESTION : self::RESTORED_SUGGESTION,
                $newStatus === 'cancelled' => $dayTaken === true ? self::RESTORED_SAME_DAY_CANCELLED : self::RESTORED_CANCELLED,
                $newStatus === 'postponed' => $dayTaken === true ? self::RESTORED_SAME_DAY_POSTPONED : self::RESTORED_POSTPONED,
                default                    => $dayTaken === true ? self::RESTORED_SAME_DAY : self::RESTORED,
            };
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
                // The original fault is the one worth recording.
            }
            Logger::errorPlatform(
                'Calendar',
                'Error',
                'SERIES_DATE_RESTORE_FAILED',
                'a hidden date of a series could not be brought back, so nothing was changed',
                'seriesID=' . $seriesId . ' eventID=' . $eventId
            );

            return self::FAILED;
        }

        // 📅 #1257 PE: any notice still built from this date follows it. Never throws.
        NoticeboardEvents::refreshEvent($db, $siteId, $eventId);

        // 📝 Numbers only: an event's name can carry somebody's details.
        Logger::activity(
            'SeriesDateRestored',
            'Event #' . $eventId . ' of series #' . $seriesId . ' brought back '
            . ($newStatus === 'draft' ? 'as a draft' : 'still ' . $newStatus)
            . ($suggestion === true ? ', a suggestion still waiting to be approved' : '')
            . ($dayTaken === true ? ', confirmed onto a day the series already had a date on' : ''),
            $userId
        );

        return $answer;
    }

    /**
     * 🚫 The plain sentence for an attempt to EDIT a hidden date on the Manage
     * Events page (#1000) — shown on the page when its edit address is opened,
     * and as the message when its form is posted anyway. The ONLY place these
     * words are written.
     *
     * Said truthfully to this organisation's own administrator, because a
     * hidden date of THEIR organisation is not a secret from them (another
     * organisation's number is answered as an ordinary "not found" by the
     * pages, never with these words).
     *
     * A date with no series has no "Hidden dates" card — that card is on a
     * series' bulk-edit page and lists that series' dates (D-143) — and
     * nothing else in the portal un-hides an event: the only statement under
     * web/ that sets `isDeleted = 0` on `tblEvents` is `restore()` here
     * (established with `grep -rnE "SET[^;]*isDeleted\`? *= *0" web/_apps web/_core`,
     * which also finds only other tables). So that case says so plainly
     * rather than sending somebody to look for a card that is not there.
     *
     * @param bool $posted true when a SAVE was refused, which adds "Nothing was
     *                     saved." — the page drawn on opening the address has
     *                     saved nothing to speak of.
     */
    public static function editRefusalWords(?int $seriesId, bool $posted): string
    {
        $words = $seriesId !== null && $seriesId > 0
            ? 'This date is hidden, so it cannot be edited. Bring it back first, from the "Hidden dates" card at the foot '
                . 'of its series\' bulk-edit page, and then edit it.'
            : 'This event is hidden, so it cannot be edited. It is not part of a series, so it has no "Hidden dates" card, '
                . 'and no page in the portal can bring it back.';

        return $posted === true ? $words . ' Nothing was saved.' : $words;
    }

    /**
     * The plain sentence for one answer of `restore()`, and whether it is good
     * news. The ONLY place these words are written.
     *
     * @return array{type:string, words:string}
     */
    public static function words(string $outcome): array
    {
        return match ($outcome) {
            self::RESTORED => [
                'type'  => 'success',
                'words' => 'That date is back in the series as a draft, so members cannot see it yet. '
                    . 'Tick it in the list below and set Status to Published when it is ready.',
            ],
            self::RESTORED_SAME_DAY => [
                'type'  => 'warning',
                'words' => 'That date is back in the series as a draft, as you confirmed. This series now has two dates '
                    . 'on that day — hide or move one of them if that is not what you want. Members cannot see the date '
                    . 'you brought back until you publish it.',
            ],
            self::RESTORED_CANCELLED => [
                'type'  => 'success',
                'words' => 'That date is back in the series, still cancelled, because it had been cancelled before it was '
                    . 'hidden. Members see it as cancelled, with its reason if it was given one.',
            ],
            self::RESTORED_SAME_DAY_CANCELLED => [
                'type'  => 'warning',
                'words' => 'That date is back in the series, still cancelled, as you confirmed, because it had been '
                    . 'cancelled before it was hidden. Members see it as cancelled, with its reason if it was given one. '
                    . 'This series now has two dates on that day — hide or move one of them if that is not what you want.',
            ],
            self::RESTORED_POSTPONED => [
                'type'  => 'success',
                'words' => 'That date is back in the series, still postponed, because it had been postponed before it was '
                    . 'hidden. Members see it as postponed, with its reason if it was given one.',
            ],
            self::RESTORED_SAME_DAY_POSTPONED => [
                'type'  => 'warning',
                'words' => 'That date is back in the series, still postponed, as you confirmed, because it had been '
                    . 'postponed before it was hidden. Members see it as postponed, with its reason if it was given one. '
                    . 'This series now has two dates on that day — hide or move one of them if that is not what you want.',
            ],
            self::RESTORED_SUGGESTION => [
                'type'  => 'success',
                'words' => 'That date is back in the series as a draft, so members cannot see it yet. It is a suggestion '
                    . 'still waiting to be approved, so it comes back as a draft whatever it was before it was hidden. '
                    . 'Approve it on Admin, Calendar, Moderation when it is ready: approving is what publishes it and '
                    . 'tells the person who suggested it.',
            ],
            self::RESTORED_SAME_DAY_SUGGESTION => [
                'type'  => 'warning',
                'words' => 'That date is back in the series as a draft, as you confirmed, so members cannot see it yet. It '
                    . 'is a suggestion still waiting to be approved, so it comes back as a draft whatever it was before it '
                    . 'was hidden. This series now has two dates on that day — hide or move one of them if that is not '
                    . 'what you want. Approve it on Admin, Calendar, Moderation when it is ready: approving is what '
                    . 'publishes it and tells the person who suggested it.',
            ],
            self::ALREADY_BACK => [
                'type'  => 'info',
                'words' => 'That date is already back in the series — somebody else may have just brought it back. Nothing was changed.',
            ],
            self::DAY_TAKEN => [
                'type'  => 'warning',
                'words' => 'Nothing was changed. This series already has a date on that day, so bringing the hidden one back '
                    . 'would put two dates on the same day. If that is what you want — a morning and an evening service, '
                    . 'say — press "Bring it back anyway" beside it below. If you want the old one back instead, hide or '
                    . 'move the date that is there now first.',
            ],
            self::ADDRESS_TAKEN => [
                'type'  => 'warning',
                'words' => 'Nothing was changed. Another event in this organisation now uses that date\'s web address, so '
                    . 'bringing it back would give two events the same address.',
            ],
            self::NOT_FOUND => [
                'type'  => 'danger',
                'words' => 'That date could not be brought back: it is not a hidden date of this series. Nothing was changed.',
            ],
            default => [
                'type'  => 'danger',
                'words' => 'Something went wrong, so nothing was changed. Please try again.',
            ],
        };
    }
}
