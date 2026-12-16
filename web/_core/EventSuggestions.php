<?php
// Path: _core/EventSuggestions.php
/**
 * -----------------------------------------------------------------------------
 * Telling somebody their event suggestion was approved ✉️📅 (#859, D-134)
 * -----------------------------------------------------------------------------
 * Somebody who is NOT signed in can suggest an event on the public form
 * (`/calendar/submit`). They give a name and an e-mail address, and the form
 * tells them they will be e-mailed when it is approved. Until #859 nothing
 * sent that e-mail: `admin/calendar/moderate.php` recorded the approval and
 * raised the webhook, and nothing more. D-134 (the owner, 11 November 2026):
 * send it, and use the address for nothing else.
 *
 * THIS CLASS IS THE ONE PLACE THAT DECIDES IT. `approvalMessage()` holds the
 * words; `tellSuggesterApproved()` reads the approved suggestion and sends.
 * The moderation handler calls the second and keeps no copy of either.
 *
 * WHAT MAKES IT "ONCE ONLY". Not this class: the handler's approval is ONE
 * conditional statement (`... WHERE submissionStatus = 'pending'`), and only
 * the request whose statement changed the row calls this. A second press, a
 * double click or a stale page changes nothing and so sends nothing; and
 * nothing in the portal ever puts a decided suggestion back to `pending`:
 * `git grep -n "submissionStatus" d420b561 -- web/ ':!web/_sql/*'` finds
 * `pending` written only by the form's INSERT, and `approved`/`rejected` only
 * by the moderation handler (series-repattern names the column only to leave
 * it OFF a date it adds). If that ever changes, a re-approval WOULD send
 * again, so whatever reopens a suggestion must say so.
 *
 * WHAT IT DOES NOT DO, on purpose:
 *   - It sends nothing on a REJECTION. D-134 covers approval only, and the
 *     form promises nothing else.
 *   - It sends nothing to a suggestion made by somebody SIGNED IN: the form
 *     takes no address from them (`submitterEmail` is stored NULL), and was
 *     never told it would write.
 *   - It never throws, and it is called AFTER the approval is stored, so a
 *     mail route that is broken or not set up never stops an approval.
 *   - It never writes the address into the activity log or the error log.
 *     The mail system's own send log records the recipient, as it does for
 *     every message; that is catalogued (`tblEmailLog`, `tblMailQueue`).
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/859
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class EventSuggestions
{
    /** The suggestion holds no usable address (none given, signed in, or not an address). Nothing was tried. */
    public const TOLD_NO_ADDRESS = 'no-address';

    /** A mail service took the message. Not the same as delivered. */
    public const TOLD_SENT = 'sent';

    /** The message is kept in the mail queue (queued or held) and will be tried again. */
    public const TOLD_WAITING = 'waiting';

    /** It did not go and is not kept: the route is not set up, refused it, or threw. */
    public const TOLD_NOT_SENT = 'not-sent';

    /**
     * ✉️ The approval e-mail's subject, and the ONE place it is written.
     *
     * It is also how an erasure finds this e-mail again (#964, D-140). The
     * send log and the mail queue keep no note of WHY a message was sent, so
     * `GdprEraser` asks for messages to the address carrying exactly this
     * subject: the one message the portal sends BECAUSE OF a suggestion made
     * without signing in (D-134). (The address may also be a member's, who is
     * sent other mail too; that mail has other subjects.) A member's own mail to the same address
     * has other subjects and is left alone.
     *
     * ⚠️ CHANGE IT AND THE ERASURE STOPS FINDING EVERY APPROVAL E-MAIL SENT
     *    BEFORE THE CHANGE. If it ever has to change, keep the old wording as a
     *    second subject the erasure looks for; do not just edit this line.
     *    `tools/gdpr-coverage-selftest.php` pins it.
     */
    public const APPROVAL_SUBJECT = 'Your event suggestion has been approved';

    /**
     * 🚪 May this person send a suggestion through the form right now?
     *
     * The owner decided on 16 December 2026: until an anti-robot provider is
     * set up and working, only signed-in members of the organisation may
     * suggest an event. Before that the form stayed open to anybody with no
     * check at all, and the only trace was a line in the activity log.
     *
     * The page asks this to decide what to draw and the handler asks it again
     * before it reads anything that was posted, so the refusal does not rest
     * on a form not being shown. "Working" is `Captcha::activeProvider()`: a
     * provider whose stored keys cannot be read is not one.
     *
     * This adds to the existing switches (`calendar.publicSubmit.enabled`,
     * `.allowAnonymous`, `.requireCaptcha`) and replaces none of them.
     *
     * @param int $userId The signed-in person's number, or 0 for a visitor.
     */
    public static function mayUseForm(\mysqli $db, int $siteId, int $userId, bool $checkWillRun = true): bool
    {
        // `$checkWillRun` is false where the form has its own "ask for the
        // anti-robot check" switch and an administrator has turned it off
        // (#1219). A provider that is set up but not asked for protects
        // nothing, so that is the same as having none: members only.
        if ($checkWillRun === true && Captcha::activeProvider() !== '') {
            return true;
        }

        return $userId > 0 && Site::isOwnOrganisation($userId, $siteId, $db) === true;
    }

    /**
     * How many suggested events are waiting for an administrator's decision:
     * the number on the "Suggestions waiting" badges. The same rows the
     * moderation page's "Pending" tab counts.
     */
    public static function waitingCount(\mysqli $db, int $siteId): int
    {
        // The same rows the moderation page's "Pending" tab counts. A failure
        // to count shows no badge rather than breaking the page it is on.
        try {
            $stmt = $db->prepare(
                'SELECT COUNT(*) AS `cnt` FROM `tblEvents` '
                . "WHERE `siteID` = ? AND `submissionStatus` = 'pending' AND `isDeleted` = 0 AND `externalFeedID` IS NULL"
            );
            if ($stmt === false) {
                return 0;
            }
            $stmt->bind_param('i', $siteId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            return (int) ($row['cnt'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * ➖ A stranger's one-line value, made one line (#972, #1020). The ONE
     * rule for the two things a visitor types that the approval e-mail
     * repeats: the event's name and their own name. `calendar/submit-save.php`
     * applies it before storing, and approvalMessage() applies it again to
     * whatever the row holds.
     *
     * WHY. Both boxes are single-line on the form, but a request made by hand
     * can carry line breaks, and the form only trimmed the ends. The e-mail is
     * plain text, so a stranger could lay it out: a name such as
     * "Pat\n\nClick https://… to confirm" became its own paragraph holding a
     * link, in a message from the organisation's own mailbox. The approving
     * administrator never saw that layout, because the moderation page shows
     * the same text inside one heading, where a browser folds every line break
     * and run of spaces into a single space.
     *
     * SO IT DOES WHAT THE ADMINISTRATOR'S BROWSER DID, in three steps:
     *   1. Text that is not valid UTF-8 has each broken byte sequence replaced
     *      by "?" (mb_scrub(), with the replacement character set to "?" HERE
     *      rather than left to the `mbstring.substitute_character` setting,
     *      which an installation can change). A browser never sends such text
     *      from this form; a request made by hand can. Without this step the Unicode patterns
     *      below refuse the whole string, and the first version then fell back
     *      to a byte pattern that KEPT U+2028 and every multi-byte control - so
     *      the rule was different for exactly the text built by hand to get
     *      round it. One rule now, for every input.
     *   2. The characters that change the ORDER a line reads in are removed
     *      (#1020): the embeddings and overrides U+202A-U+202E and the isolates
     *      U+2066-U+2069. An override (U+202E) makes "Pat" display as "taP".
     *      A name in Arabic or Hebrew normally reads correctly without any of
     *      them: the order of letters comes from the letters themselves.
     *      KEPT, deliberately: the zero-width joiner and non-joiner (U+200D,
     *      U+200C), which emoji sequences and several scripts (Persian, the
     *      Indian scripts) need to be spelled right; and the left-to-right and
     *      right-to-left MARKS (U+200E, U+200F) and the Arabic letter mark
     *      (U+061C). A mark acts like an invisible letter with a direction. It
     *      CAN reorder things inside the visitor's own text - groups of digits
     *      and right-to-left words (round 2 of the check measured
     *      "Meeting<U+200F> 12 34 end" shown as "Meeting34 12  end" in Edge) -
     *      but it never reverses the letters of a word. In this e-mail what
     *      comes after each value is punctuation (`,` after the name, `", on `
     *      after the event's name) and then either a left-to-right letter or the
     *      end of the paragraph, which takes the paragraph's left-to-right
     *      direction; so a mark inside the value did not reach the fixed words
     *      around it. That was measured for the example in round 2 of the
     *      check, not proven for every possible value.
     *      People writing in right-to-left scripts type marks on purpose, so
     *      they stay, and this does NOT remove every "format" character
     *      (\p{Cf}).
     *   3. Every run of control characters (line breaks, tabs, every C0/C1
     *      control: \p{Cc}) and of Unicode spaces and line or paragraph
     *      separators (\p{Z}: the no-break space, the en and em spaces, U+2028,
     *      U+2029 and the rest) becomes ONE ordinary space, and the ends are
     *      trimmed.
     * The stored value, the moderation page and the e-mail then read the same,
     * word for word. A link stays as text: the administrator sees it, on one
     * line, before approving, which is the point.
     */
    public static function oneLine(string $text): string
    {
        // "?" for a broken byte sequence, said here: mb_scrub() otherwise uses
        // whatever `mbstring.substitute_character` is set to. Put back after.
        $was = mb_substitute_character();
        mb_substitute_character(0x3F);
        try {
            $valid = mb_scrub($text, 'UTF-8');
        } finally {
            mb_substitute_character($was);
        }
        $flat  = preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', $valid);
        $flat  = preg_replace('/[\p{Cc}\p{Z}]+/u', ' ', (string) $flat);

        // Neither pattern can refuse text mb_scrub() has made valid; `(string)`
        // is only there so a null could never reach trim().
        return trim((string) $flat);
    }

    /**
     * ✉️ The subject and the plain-text body of the e-mail.
     *
     * THE SUBJECT NAMES NOTHING, deliberately. The send log keeps a message's
     * subject for as long as it keeps the row, and an erasure empties the
     * recipient but NOT the subject (see `tblEmailLog` in
     * personal-data-catalogue.php). The event's name is the suggester's own
     * typing, so it goes in the body only.
     *
     * TWO WHOLE BODIES, one for each answer to "can people who are not signed
     * in see it?", spelled out in full rather than built from a clause in the
     * middle of a sentence (#694's lesson). Under D-092 approving keeps a
     * suggestion for members only, so the first is the usual one; the second
     * is for an administrator who ticked "Public" on it before approving.
     *
     * The body is PLAIN TEXT, and it holds two things a member of the public
     * typed: the event's name and their own name. It is therefore sent with
     * `Mailer::send()`'s `bodyIsText` option, which makes Mailer escape it and
     * wrap it in the organisation's branded layout WHATEVER it contains.
     *
     * ⚠️ ROUND 1 OF #859's CHECK FOUND THIS SENTENCE UNTRUE. It said "Mailer
     *    escapes it", and without the option Mailer GUESSES whether a body is
     *    HTML (Mailer::looksLikeHtml()) and sends one it takes for HTML
     *    exactly as written, with no escaping and no footer. Since #971 the
     *    guess needs a real HTML element, so `Fish & Chips <Supper>` no longer
     *    trips it - but a name carrying `<a href="https://evil.example/…">` or
     *    an `<img src="https://tracker.example/…">` still would, and would go
     *    out from the organisation's own mailbox as a working link or a
     *    tracking image. Never drop the option from this send.
     *
     * @param string $eventName    The suggestion's title, as stored.
     * @param string $startReading `tblEvents.startDateTime`: a reading of the
     *                             event's own clock, 'Y-m-d H:i:s' (#777). It
     *                             is put into words without becoming a moment.
     * @param bool   $isAllDay     True: the time of day is left out.
     * @param bool   $isPublic     `tblEvents.isPublic` at the moment of approval.
     * @param string $organisation The organisation's name, as its footer says it.
     * @param string $name         The suggester's own name, as they typed it; '' for none.
     *
     * @return array{subject: string, body: string}
     */
    public static function approvalMessage(
        string $eventName,
        string $startReading,
        bool $isAllDay,
        bool $isPublic,
        string $organisation,
        string $name
    ): array {
        $when = I18n::formatClockDateTime($startReading, $isAllDay === true ? 'l j F Y' : 'l j F Y \a\t H:i');
        // ➖ #972: the two things a stranger typed, one line each, exactly as
        //    the moderation page showed them (see oneLine()). Asked here too,
        //    not only at the form, because a row can reach approval having been
        //    written some other way.
        $eventName = self::oneLine($eventName);
        $name      = self::oneLine($name);
        $hello = $name === '' ? 'Hello,' : 'Hello ' . $name . ',';

        if ($isPublic === true) {
            $body = $hello . "\n\n"
                . 'Thank you for suggesting "' . $eventName . '", on ' . $when . '. ' . $organisation
                . ' has approved it, and it is now on their calendar.' . "\n\n"
                . 'Anyone can see it on the calendar, without signing in.' . "\n\n"
                . 'We will not send you any other e-mail about this suggestion.';
        } else {
            $body = $hello . "\n\n"
                . 'Thank you for suggesting "' . $eventName . '", on ' . $when . '. ' . $organisation
                . ' has approved it, and it is now on their calendar.' . "\n\n"
                . 'For now it is shown only to ' . $organisation . '\'s members, who see it when they sign in. '
                . 'It will not appear on the calendar for anybody who is not signed in unless ' . $organisation
                . ' later chooses to make it public.' . "\n\n"
                . 'We will not send you any other e-mail about this suggestion.';
        }

        return ['subject' => self::APPROVAL_SUBJECT, 'body' => $body];
    }

    /**
     * 📮 E-mail the person who suggested an event that has JUST been approved.
     *
     * Call it only from the request whose statement moved the suggestion from
     * `pending` to `approved`, and only after that statement is stored: that
     * is what makes it once only (see the file header). It reads the row back
     * by its number AND its organisation AND `submissionStatus = 'approved'`,
     * so a wrong number cannot make it write to anybody.
     *
     * It NEVER THROWS. A failed read, a route that is not set up, and a route
     * that throws (the Microsoft 365 route does when it has no sender) all
     * come back as an answer, and the fault's own words are never recorded,
     * because a mail server's refusal can quote the recipient's address.
     *
     * @return string One of the TOLD_* constants.
     */
    public static function tellSuggesterApproved(\mysqli $db, int $eventId, int $siteId): string
    {
        try {
            $stmt = $db->prepare(
                'SELECT `eventName`, `startDateTime`, `isAllDay`, `isPublic`, `submitterName`, `submitterEmail` '
                . 'FROM `tblEvents` '
                // `externalFeedID IS NULL`: a suggestion is always the portal's
                // own event, never one copied in from an outside calendar, and
                // saying so is how check_event_visibility.py knows this read
                // shows nothing to a viewer that the visibility rule decides.
                . 'WHERE `eventID` = ? AND `siteID` = ? AND `submissionStatus` = \'approved\' AND `submittedByID` IS NULL '
                . '  AND `externalFeedID` IS NULL '
                // `isDeleted = 0` (round 1 of the check): a deleted suggestion
                // must never be told "it is now on their calendar". The
                // handler refuses to approve one too; this is the second ask.
                . '  AND `isDeleted` = 0 '
                . 'LIMIT 1'
            );
            if ($stmt === false) {
                throw new \RuntimeException('prepare');
            }
            $stmt->bind_param('ii', $eventId, $siteId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable $e) {
            Logger::errorPlatform('Calendar', 'Warning', 'SUGGESTION_MAIL_READ', 'The approved suggestion could not be read, so its suggester was not told', '');

            return self::TOLD_NOT_SENT;
        }

        // 📭 No address, or not one: nothing is tried. `submit-save.php` checks
        //    the address when the suggestion is made, so "not an address" here
        //    means a row written some other way; it is still refused, because
        //    Mailer must never be handed something that is not one address.
        $address = trim((string) ($row['submitterEmail'] ?? ''));
        if ($row === null || $address === '' || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return self::TOLD_NO_ADDRESS;
        }

        $words = self::approvalMessage(
            (string) $row['eventName'],
            (string) $row['startDateTime'],
            (int) $row['isAllDay'] === 1,
            (int) $row['isPublic'] === 1,
            Mailer::organisationNameFor($siteId),
            (string) ($row['submitterName'] ?? '')
        );

        try {
            // 🏷️ `siteId`: the footer names the EVENT's organisation (#683),
            //    which on this page is also the request's — said rather than
            //    left to the merged settings, so it stays right if the caller
            //    ever changes.
            // 🛡️ `bodyIsText`: ALWAYS plain text, escaped, with the footer —
            //    see approvalMessage(). This is the security half of this send.
            $kept = Mailer::send($address, $words['subject'], $words['body'], [], ['siteId' => $siteId, 'bodyIsText' => true]);
            $outcome = $kept === false
                ? self::TOLD_NOT_SENT
                : (Mailer::lastIsWaiting() === true ? self::TOLD_WAITING : self::TOLD_SENT);
        } catch (\Throwable $e) {
            Logger::errorPlatform('Mailer', 'Warning', 'SUGGESTION_MAIL_FAIL', 'The "your event suggestion was approved" e-mail could not be sent', '');
            $outcome = self::TOLD_NOT_SENT;
        }

        // 📝 The record names the event and what became of the message, never
        //    the address: an activity record is read by every administrator,
        //    and D-134 allows the address to be used for this e-mail alone.
        Logger::activity('EventSuggesterTold', 'Event #' . $eventId . ': the e-mail telling the person who suggested it that it was approved: ' . $outcome);

        return $outcome;
    }

    /**
     * 🚦 THE ONE STATUS a suggestion still waiting to be approved may hold
     * (#965, D-169). The public form stores every suggestion as `draft` with
     * `submissionStatus = 'pending'`; it leaves `draft` only through the
     * moderation handler's approval, which is what e-mails the person who
     * suggested it (D-134).
     */
    public const STATUS_WHILE_PENDING = 'draft';

    /**
     * 🚫 May an event's status be set to `$newStatus` while its suggestion is
     * in `$submissionStatus`? Null when it may, else the plain reason it may
     * not (#965; the owner, 12 November 2026 — D-169).
     *
     * D-169: publishing a pending suggestion is REFUSED, with a message to
     * approve it first, so moderation and the approval e-mail always happen;
     * it rules OUT treating a publish as an approval. Before #965 three writers
     * could do exactly that — Manage Events' edit, the events API's update and
     * the series bulk edit — and the suggestion went live, e-mailed nobody and
     * stayed in the moderation queue, so approving it later sent the e-mail
     * for an event that had been on the calendar for days.
     *
     * WHY EVERY STATUS BUT `draft`, NOT ONLY `published`. Members are shown
     * `cancelled` and `postponed` events too (`calendar/event.php`,
     * `calendar/feed.php` and `calendar/rsvp.php` all list the three), so
     * setting a pending suggestion to "Cancelled" would put it in front of
     * members just as surely, still unapproved. A suggestion nobody wants is
     * REJECTED on the moderation page, which is the route that records it.
     *
     * Taken as FACTS (the stored `submissionStatus`, read by the caller under
     * its own lock, and the status about to be written), so the three writers
     * ask one rule and cannot disagree (#647). A suggestion that has been
     * approved or rejected, and every event that was never a suggestion
     * (`submissionStatus` NULL), is not this rule's business.
     */
    public static function whyStatusRefused(?string $submissionStatus, string $newStatus): ?string
    {
        if ($submissionStatus !== 'pending' || $newStatus === self::STATUS_WHILE_PENDING) {
            return null;
        }

        return 'This event is a suggestion that is still waiting to be approved, so it cannot be published, cancelled '
            . 'or postponed yet. Approve it first on Admin, Calendar, Moderation: approving is what publishes it and '
            . 'tells the person who suggested it. Nothing was saved.';
    }

    /**
     * 🚦 THE ONE LIST (#1081; the owner, 16 November 2026 — D-197 for
     * cancelled, D-198 for postponed): each status which, held by a waiting
     * suggestion at ANY point, means approving it needs a warning and a ticked
     * box — beside the `tblEvents` column that keeps the fact once the status
     * itself has moved on. Approving publishes a suggestion whatever its
     * status, so one members were told was cancelled or postponed would
     * otherwise go live as though it were going ahead as planned.
     *
     * The SQL rule, the PHP rule, `HiddenSeriesDates::restore()`'s mark, the
     * words and migration 300 all follow this list. ONE COLUMN PER STATUS, not
     * one flag, because the words must say WHICH (D-198), and a suggestion
     * can have been both (cancelled once, then postponed).
     *
     * Why a column at all: the status and its reason do not last. An edit
     * page may set such a suggestion back to Draft (#965 allows Draft), and
     * bringing a hidden one back makes it a draft and empties its reason
     * (D-196). The change history cannot answer instead: nothing that writes a
     * suggestion's status records it in `tblAuditTrail` (checked with
     * `grep -n "Logger::audit"` over calendar/manage/save.php,
     * events/api/update.php, calendar/manage/series-edit.php,
     * admin/calendar/moderate.php and HiddenSeriesDates.php: no match).
     * Each column is set by migration 300 for every waiting suggestion holding
     * that status, and by `restore()`. Nothing clears one.
     *
     * @var array<string, string> status => column
     */
    public const WARN_IF_EVER = ['cancelled' => 'cancelledWhileWaiting', 'postponed' => 'postponedWhileWaiting'];

    /**
     * ⚠️ The SQL spelling of the rule: was this suggestion cancelled or
     * postponed earlier? Asked by the approval's own conditional UPDATE, so
     * the check and the write are one statement and cannot be raced.
     *
     * `$alias` is the name `tblEvents` has in the query ('' for none), so the
     * clause stays unambiguous in a query that joins another table. Every
     * word written in comes from `WARN_IF_EVER`, never from a request.
     */
    public static function cancelledOrPostponedEarlierSql(string $alias): string
    {
        $on    = $alias === '' ? '' : '`' . str_replace('`', '', $alias) . '`.';
        $parts = [$on . '`status` IN (' . implode(', ', array_map(static fn (string $s): string => "'" . $s . "'", array_keys(self::WARN_IF_EVER))) . ')'];
        foreach (self::WARN_IF_EVER as $column) {
            $parts[] = $on . '`' . $column . '` = 1';
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * The PHP spelling: WHICH of the listed statuses this row's history holds,
     * in the list's order — its status now, and every kept mark. Empty when
     * none, so `!== []` is the yes/no the SQL spelling answers. The moderation
     * list, the edit form and the handler's refusal ask it for their words.
     *
     * @return list<string>
     */
    public static function earlierStatuses(array $event): array
    {
        $now = (string) ($event['status'] ?? '');
        $out = [];
        foreach (self::WARN_IF_EVER as $status => $column) {
            if ($now === $status || (int) ($event[$column] ?? 0) === 1) {
                $out[] = $status;
            }
        }

        return $out;
    }

    /**
     * The posted field that carries the moderator's confirmation (D-197,
     * D-198). A checkbox the moderator ticks; the handler refuses an approval
     * of such a suggestion without it. The PAGE does not decide whether it is
     * needed — the handler asks the row itself, so a form that leaves the box
     * out, or a request built by hand, cannot skip it.
     */
    public const CONFIRM_FIELD = 'confirmCancelledOrPostponed';

    /**
     * The statuses in words: "cancelled", "postponed", or "cancelled and
     * postponed". Built from the list so a sentence names what really happened.
     * An empty list cannot reach a sentence (each is drawn only when
     * `earlierStatuses()` found one); if it ever did, every listed status is
     * named with "or", which stays true.
     *
     * @param list<string> $statuses
     */
    private static function statusWords(array $statuses, string $join): string
    {
        $statuses = array_values(array_intersect(array_keys(self::WARN_IF_EVER), $statuses));
        if ($statuses === []) {
            $statuses = array_keys(self::WARN_IF_EVER);
            $join     = 'or';
        }
        if (count($statuses) === 1) {
            return $statuses[0];
        }
        $last = array_pop($statuses);

        return implode(', ', $statuses) . ' ' . $join . ' ' . $last;
    }

    /**
     * The warning beside Approve on the moderation page, the ONE place it is
     * worded. "May have seen" because a suggestion brought back as a draft
     * (D-196) shows nothing to members now, while it once showed the status.
     *
     * @param list<string> $statuses from `earlierStatuses()`
     */
    public static function earlierStatusWarning(array $statuses): string
    {
        return 'This suggestion was ' . self::statusWords($statuses, 'and') . ' earlier, while it was waiting to be approved, '
            . 'so members may have seen it marked as ' . self::statusWords($statuses, 'or') . '. Approving it publishes it: '
            . 'members will see it on the calendar as an event that is going ahead. '
            . 'If that is what you want, tick the box to confirm before you press Approve.';
    }

    /**
     * The same warning on the suggestion's own edit form, which has neither
     * the box nor the Approve button, so it says where it is approved.
     *
     * @param list<string> $statuses
     */
    public static function earlierStatusEditFormWarning(array $statuses): string
    {
        return 'This suggestion was ' . self::statusWords($statuses, 'and') . ' earlier, while it was waiting to be approved, '
            . 'so members may have seen it marked as ' . self::statusWords($statuses, 'or') . '. Approving it publishes it: '
            . 'members will see it on the calendar as an event that is going ahead. '
            . 'It is approved on Admin, Calendar, Moderation, which asks you to tick a box to confirm first.';
    }

    /**
     * The checkbox's label.
     *
     * @param list<string> $statuses
     */
    public static function earlierStatusConfirmLabel(array $statuses): string
    {
        return 'I know this suggestion was ' . self::statusWords($statuses, 'and') . ' earlier, and I want to publish it';
    }

    /**
     * What the moderation page says when such an approval arrives unconfirmed.
     *
     * @param list<string> $statuses
     */
    public static function earlierStatusRefusal(array $statuses): string
    {
        return 'Not approved. This suggestion was ' . self::statusWords($statuses, 'and') . ' earlier, so approving it needs '
            . 'the box beside Approve ticked, to confirm that you want to publish it. Nothing was changed and nobody was e-mailed.';
    }

    /**
     * 🗣️ The same refusal for the series bulk edit, which changes several
     * dates at once and so must say how many of the chosen dates are waiting
     * (the whole change is refused, never applied to the others alone, so the
     * page never reports a success it only partly delivered).
     */
    public static function bulkStatusRefusal(int $pending): string
    {
        return ($pending === 1 ? 'One of the chosen dates is a suggestion' : $pending . ' of the chosen dates are suggestions')
            . ' still waiting to be approved, so the status cannot be changed to published, cancelled or postponed '
            . 'yet. Approve ' . ($pending === 1 ? 'it' : 'them') . ' first on Admin, Calendar, Moderation, or leave '
            . ($pending === 1 ? 'it' : 'them') . ' unticked here. Nothing was changed.';
    }

    /**
     * 🗣️ What the moderation page says after an approval about the e-mail,
     * one whole sentence per outcome. "Sent" is never said of a message that
     * was only kept (`Mailer::send()` answers true for both).
     *
     * It says nothing about who can see the event: the page's own
     * introduction says that approving keeps it for members (D-092), and a
     * sentence here would be untrue for the one an administrator had already
     * ticked "Public" on.
     */
    public static function approvedWords(string $outcome): string
    {
        return match ($outcome) {
            self::TOLD_SENT       => 'Approved. The person who suggested it has been e-mailed to say so.',
            self::TOLD_WAITING    => 'Approved. The e-mail telling the person who suggested it is kept in the mail queue to be tried again; Admin, Integrations, Email shows whether anything is holding it up.',
            self::TOLD_NO_ADDRESS => 'Approved. Nobody was e-mailed: the suggestion holds no e-mail address to write to.',
            default               => 'Approved, but the e-mail telling the person who suggested it could not be sent. Admin, Integrations, Email shows whether e-mail is set up.',
        };
    }
}
