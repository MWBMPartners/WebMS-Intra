<?php
// Path: _core/NoticeboardEvents.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — a notice that comes from a calendar event (#1257, package PE, D-278)
 * -----------------------------------------------------------------------------
 * The ONE place that decides, and does, everything about putting an event on a
 * noticeboard:
 *
 *   1. WHO MAY PRESS "Send to noticeboard". Three rules, chosen by the
 *      organisation within a limit the installation sets (the STRICTER wins,
 *      D-013): `manager-of-both` (somebody who manages the event AND the
 *      board, the default), `event-editor` (anybody who may change the event)
 *      and `administrator` (administrators only). Asked by the page for what
 *      it draws and AGAIN inside the transaction that writes, under the
 *      board's row lock, so a person whose access changed meanwhile is
 *      refused (#647).
 *   2. WHAT THE NOTICE SAYS. Its title, day, times, place, "Cancelled" or
 *      "Postponed" word and picture come FROM THE EVENT, written onto the
 *      notice row whenever the event is saved (`refreshEvent()`) and again by
 *      the sweep in the mail job's cycle (`sweep()`), so they cannot drift for
 *      long. The notice row is a COPY kept in step, not a second truth: a
 *      person cannot edit those fields on the board (the save handlers refuse,
 *      see `ownedWords()`), and removing the notice from the board never touches
 *      the event.
 *   3. WHEN IT ENDS. By the ONE live rule (`NoticeboardSchedule::liveRows()`).
 *      The row is written as a one-off date (or a run of days for an event
 *      lasting several days) with the end time, all in the ORGANISATION's
 *      clock: an event on another clock is converted once, here, and every
 *      reading is handled with `I18n::wallClock*` — never `strtotime()` or
 *      `date()` on a stored time (#777). On the morning the clocks go forward a
 *      reading inside the missing hour stays as it was written.
 *   4. WHO SEES IT. A notice shows only to somebody who may see the BOARD (the
 *      board's own audience) AND may see the EVENT (`EventVisibility::where()`,
 *      session mode): `visibleTo()` is asked by the board's list and the
 *      dashboard strip. An event reaches the public website only by the same
 *      tick as any notice, and that tick is refused unless the event itself is
 *      on the public website (`whyNotOnWebsite()`); the sweep and a refresh
 *      switch it off again when the event stops being. An automatic notice is
 *      NEVER ticked for the website.
 *   5. AUTOMATIC NOTICES. A board may be set to carry events of chosen
 *      categories (`tblNoticeboards.autoEvents`, `autoEventCategories`), where
 *      the installation and the organisation both allow it. They are the same
 *      linked notices, made by `sweep()`. A notice a manager removed is never
 *      made again: the removed row stays and is what the sweep looks for.
 *
 * WHAT IT DOES NOT DO, said so nobody assumes otherwise: it cannot refresh a
 * notice while the event is being changed by something that calls neither
 * `refreshEvent()` nor waits for the sweep; the board list shows the stored copy,
 * which is at most one job cycle behind in that case. An event hard-deleted from the database
 * (the portal soft-deletes) would leave the notice frozen as an ordinary one,
 * because the link is `ON DELETE SET NULL`.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardEvents
{
    public const RULE_MANAGER_OF_BOTH = 'manager-of-both';
    public const RULE_EVENT_EDITOR    = 'event-editor';
    public const RULE_ADMINISTRATOR   = 'administrator';

    /** The rules, loosest first. A higher number is stricter. */
    public const STRICTNESS = [
        self::RULE_EVENT_EDITOR    => 1,
        self::RULE_MANAGER_OF_BOTH => 2,
        self::RULE_ADMINISTRATOR   => 3,
    ];

    public const KEY_RULE         = 'noticeboard.sendEventRule';
    public const KEY_RULE_LIMIT   = 'noticeboard.sendEventRuleLimit';
    public const KEY_CARD_MODE    = 'noticeboard.eventCardMode';
    public const KEY_AUTO_ALLOWED = 'noticeboard.autoEventsAllowed';

    public const CARD_GENERATED    = 'generated';
    public const CARD_NEEDS_POSTER = 'needs-poster';

    /** The automatic sweep looks this many days ahead for an event to carry. */
    public const HORIZON_DAYS = 90;

    /** The most events one board's automatic pass adds in one run, and the most notices one organisation refreshes. */
    public const MAX_NEW_PER_BOARD = 100;
    public const MAX_REFRESH       = 2000;
    /** Event notices whose one-off day ended longer ago than this many days are not looked at by the sweep (they no longer matter). */
    public const ENDED_GRACE_DAYS  = 2;

    /** Pictures an event may bring with it. */
    private const PICTURE_TYPES = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    // =========================================================================
    // 1️⃣ The settings (and the limits on them)
    // =========================================================================

    /** One stored value at one level (`$siteId` null = the installation's row), or null for no row. */
    private static function settingRow(\mysqli $db, ?int $siteId, string $key): ?string
    {
        if ($siteId === null) {
            $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL');
            $stmt->bind_param('s', $key);
        } else {
            $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?');
            $stmt->bind_param('si', $key, $siteId);
        }
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (string) $row['settingValue'];
    }

    /** A rule word, or the strictest rule for a word nobody recognises (a bad value must never loosen anything). */
    private static function ruleWord(?string $stored, string $whenMissing): string
    {
        if ($stored === null) {
            return $whenMissing;
        }

        return isset(self::STRICTNESS[$stored]) === true ? $stored : self::RULE_ADMINISTRATOR;
    }

    /** The loosest rule the installation lets an organisation choose. Installation row only. */
    public static function ruleLimit(\mysqli $db): string
    {
        return self::ruleWord(self::settingRow($db, null, self::KEY_RULE_LIMIT), self::RULE_EVENT_EDITOR);
    }

    /** The rule this organisation chose (its own row, else the installation's, else the default), before the limit is applied. */
    public static function chosenRule(\mysqli $db, int $siteId): string
    {
        $own = self::settingRow($db, $siteId, self::KEY_RULE);

        return self::ruleWord($own ?? self::settingRow($db, null, self::KEY_RULE), self::RULE_MANAGER_OF_BOTH);
    }

    /**
     * The rule in force: the STRICTER of the organisation's choice and the
     * installation's limit. A fault in reading either answers the strictest.
     */
    public static function effectiveRule(\mysqli $db, int $siteId): string
    {
        try {
            $chosen = self::chosenRule($db, $siteId);
            $limit  = self::ruleLimit($db);

            return self::STRICTNESS[$chosen] >= self::STRICTNESS[$limit] ? $chosen : $limit;
        } catch (\Throwable $e) {
            return self::RULE_ADMINISTRATOR;
        }
    }

    /** The rules an organisation may choose under the installation's limit, loosest first. */
    public static function rulesOffered(\mysqli $db): array
    {
        $limit = self::STRICTNESS[self::ruleLimit($db)];
        $out   = [];
        foreach (self::STRICTNESS as $rule => $n) {
            if ($n >= $limit) {
                $out[] = $rule;
            }
        }

        return $out;
    }

    /** `generated` or `needs-poster`: the organisation's own row, else the installation's, else generated. Unknown = needs-poster (makes fewer notices). */
    public static function cardMode(\mysqli $db, int $siteId): string
    {
        try {
            $v = self::settingRow($db, $siteId, self::KEY_CARD_MODE) ?? self::settingRow($db, null, self::KEY_CARD_MODE) ?? self::CARD_GENERATED;
        } catch (\Throwable $e) {
            return self::CARD_NEEDS_POSTER;
        }

        return $v === self::CARD_GENERATED ? self::CARD_GENERATED : self::CARD_NEEDS_POSTER;
    }

    /** The installation's own answer to "may boards carry events automatically?" (shown on its settings card). */
    public static function installationAutoAllowed(\mysqli $db): bool
    {
        try {
            return (self::settingRow($db, null, self::KEY_AUTO_ALLOWED) ?? '1') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** May boards of this organisation carry events automatically? Both levels must say yes; anything unreadable is no. */
    public static function autoAllowed(\mysqli $db, int $siteId): bool
    {
        try {
            $installation = self::settingRow($db, null, self::KEY_AUTO_ALLOWED) ?? '1';
            $own          = self::settingRow($db, $siteId, self::KEY_AUTO_ALLOWED) ?? '1';

            return $installation === '1' && $own === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Save the ORGANISATION's three choices. `$sendRule` must be inside the limit; the installation's limit is
     * never loosened here. Refused with the reason, never quietly changed (#668).
     *
     * @param array{rule?:mixed, card?:mixed, auto?:mixed} $posted Only the keys that ARRIVED are written.
     * @return array{ok:bool, message:string}
     */
    public static function saveOrganisation(\mysqli $db, int $siteId, array $posted): array
    {
        $writes = [];
        if (array_key_exists('rule', $posted) === true) {
            $rule = is_string($posted['rule']) === true ? $posted['rule'] : '';
            if (in_array($rule, self::rulesOffered($db), true) === false) {
                return ['ok' => false, 'message' => 'That choice is not allowed here. This installation does not let an organisation choose a rule looser than "' . self::ruleWords(self::ruleLimit($db)) . '". Nothing was saved.'];
            }
            $writes[self::KEY_RULE] = $rule;
        }
        if (array_key_exists('card', $posted) === true) {
            $card = is_string($posted['card']) === true ? $posted['card'] : '';
            if (in_array($card, [self::CARD_GENERATED, self::CARD_NEEDS_POSTER], true) === false) {
                return ['ok' => false, 'message' => 'That card choice was not recognised. Nothing was saved.'];
            }
            $writes[self::KEY_CARD_MODE] = $card;
        }
        if (array_key_exists('auto', $posted) === true) {
            $auto = $posted['auto'] === '1' || $posted['auto'] === 1 || $posted['auto'] === true ? '1' : '0';
            if ($auto === '1' && (self::settingRow($db, null, self::KEY_AUTO_ALLOWED) ?? '1') !== '1') {
                return ['ok' => false, 'message' => 'This installation does not allow noticeboards to carry events automatically, so it cannot be switched on here. Nothing was saved.'];
            }
            $writes[self::KEY_AUTO_ALLOWED] = $auto;
        }
        foreach ($writes as $key => $value) {
            self::upsertRow($db, $siteId, $key, $value);
        }

        return ['ok' => true, 'message' => 'Saved.'];
    }

    /**
     * Save what the INSTALLATION lets organisations do: the loosest rule an organisation may choose, and whether
     * boards may carry events automatically at all. Only a global administrator of the installation.
     *
     * @return array{ok:bool, message:string}
     */
    public static function saveInstallation(\mysqli $db, array $posted, bool $isRootAdmin): array
    {
        if ($isRootAdmin === false) {
            return ['ok' => false, 'message' => 'Only a global administrator of the whole installation can change these limits. Nothing was saved.'];
        }
        $limit = is_string($posted['limit'] ?? null) === true ? $posted['limit'] : '';
        if (isset(self::STRICTNESS[$limit]) === false) {
            return ['ok' => false, 'message' => 'That choice was not recognised. Nothing was saved.'];
        }
        self::upsertRow($db, null, self::KEY_RULE_LIMIT, $limit);
        self::upsertRow($db, null, self::KEY_AUTO_ALLOWED, ($posted['auto'] ?? '') === '1' ? '1' : '0');

        return ['ok' => true, 'message' => 'Saved.'];
    }

    private static function upsertRow(\mysqli $db, ?int $siteId, string $key, string $value): void
    {
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0) '
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
        );
        $default = $value;
        $stmt->bind_param('isss', $siteId, $key, $value, $default);
        $stmt->execute();
        $stmt->close();
    }

    /** The rule in ordinary words. */
    public static function ruleWords(string $rule): string
    {
        return match ($rule) {
            self::RULE_EVENT_EDITOR    => 'anyone who can change the event',
            self::RULE_MANAGER_OF_BOTH => 'an event manager who also manages the noticeboard',
            default                    => 'administrators only',
        };
    }

    // =========================================================================
    // 2️⃣ Who may send
    // =========================================================================

    /**
     * May this person change this event? An administrator of the organisation, or somebody named as one of the
     * event's coordinators (the same people `Auth::isCoordinatorOf()` lets in, asked here from facts so it can be
     * asked inside a transaction). Where the organisation requires a coordinator to hold a valid DBS check, that is
     * required too.
     */
    public static function mayEditEvent(\mysqli $db, int $userId, int $siteId, int $eventId): bool
    {
        if ($userId <= 0 || $siteId <= 0 || $eventId <= 0) {
            return false;
        }
        $stmt = $db->prepare('SELECT 1 FROM `tblEvents` WHERE `eventID` = ? AND `siteID` = ? AND `isDeleted` = 0');
        $stmt->bind_param('ii', $eventId, $siteId);
        $stmt->execute();
        $there = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if ($there === false) {
            return false;
        }
        if (EventVisibility::isAdminOfSite($db, $userId, $siteId) === true) {
            return true;
        }
        $stmt = $db->prepare(
            'SELECT 1 FROM `tblEventCoordinators` c JOIN `tblUsers` u ON u.`userID` = c.`userID` AND u.`isActive` = 1 '
            . 'JOIN `tblUserSites` us ON us.`userID` = c.`userID` AND us.`siteID` = ? AND us.`isActive` = 1 '
            . 'WHERE c.`eventID` = ? AND c.`userID` = ? AND c.`revokedAt` IS NULL'
        );
        $stmt->bind_param('iii', $siteId, $eventId, $userId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if ($found === false) {
            return false;
        }
        if ((string) Settings::get('safeguarding.dbs_required_for_coordinators', '0') === '1') {
            $stmt = $db->prepare('SELECT 1 FROM `tblDbsChecks` WHERE `userID` = ? AND `status` = \'valid\' AND `expiresAt` >= CURDATE() LIMIT 1');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $valid = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();

            return $valid;
        }

        return true;
    }

    /**
     * One event of this organisation by number, with the columns a notice needs. Null when it is not here.
     *
     * @return array<string,mixed>|null
     */
    public static function readEvent(\mysqli $db, int $siteId, int $eventId, bool $lock = false): ?array
    {
        $stmt = $db->prepare(
            'SELECT `eventID`, `siteID`, `categoryID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `timezone`, `isAllDay`, '
            . '`locationName`, `posterImage`, `heroImage`, `status`, `isDeleted`, `externalFeedID`, `submissionStatus` '
            . 'FROM `tblEvents` WHERE `eventID` = ? AND `siteID` = ?' . ($lock === true ? ' FOR UPDATE' : '')
        );
        $stmt->bind_param('ii', $eventId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row;
    }

    /** May this person see this event at all (the portal's one rule, `EventVisibility::where()`, as a signed-in person)? */
    public static function mayViewEvent(\mysqli $db, int $userId, int $siteId, int $eventId): bool
    {
        return in_array($eventId, self::viewableEventIds($db, $userId, $siteId, [$eventId]), true);
    }

    /**
     * Of these event numbers, the ones this person may see.
     *
     * @param list<int> $eventIds
     * @return list<int>
     */
    public static function viewableEventIds(\mysqli $db, int $userId, int $siteId, array $eventIds): array
    {
        $eventIds = array_values(array_unique(array_filter(array_map('intval', $eventIds), static fn (int $n): bool => $n > 0)));
        if ($eventIds === [] || $userId <= 0) {
            return [];
        }
        $today = substr(I18n::wallClockNow(new \DateTimeZone(Site::timezone($siteId))), 0, 10);
        $w     = EventVisibility::where('e', EventVisibility::MODE_SESSION, $userId, $today);
        $marks = implode(',', array_fill(0, count($eventIds), '?'));
        $stmt  = $db->prepare('SELECT e.`eventID` FROM `tblEvents` e WHERE e.`siteID` = ? AND e.`isDeleted` = 0 AND e.`eventID` IN (' . $marks . ')' . $w['sql']);
        $stmt->bind_param('i' . str_repeat('i', count($eventIds)) . $w['types'], $siteId, ...$eventIds, ...$w['params']);
        $stmt->execute();
        $ids = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $ids[] = (int) $r['eventID'];
        }
        $stmt->close();

        return $ids;
    }

    /**
     * The reason this person may NOT send this event to this board, in ordinary words, or '' when they may.
     * Asked by the page and again inside the transaction that writes.
     *
     * @param array<string,mixed>|null $event From `readEvent()`.
     * @param array<string,mixed>|null $board From `NoticeboardManage::readBoard()`.
     */
    public static function whyNotSend(\mysqli $db, int $userId, int $siteId, ?array $event, ?array $board): string
    {
        if ($event === null || (int) $event['isDeleted'] === 1) {
            return 'That event is not here.';
        }
        if ($event['externalFeedID'] !== null) {
            return 'This event was copied in from another calendar, so it cannot be put on a noticeboard.';
        }
        if (in_array((string) $event['status'], ['published', 'postponed', 'cancelled'], true) === false) {
            return 'Only a published event can be put on a noticeboard. Publish it first.';
        }
        if ($event['submissionStatus'] !== null && (string) $event['submissionStatus'] !== 'approved') {
            return 'This event has not been approved yet, so it cannot be put on a noticeboard.';
        }
        if ($board === null || (int) $board['siteID'] !== $siteId || (string) $board['kind'] !== 'board' || (int) $board['isArchived'] === 1) {
            return 'That noticeboard cannot carry notices of its own.';
        }
        if (self::mayViewEvent($db, $userId, $siteId, (int) $event['eventID']) === false) {
            return 'You cannot see that event, so you cannot put it on a noticeboard.';
        }
        if (self::cardMode($db, $siteId) === self::CARD_NEEDS_POSTER && self::pictureFor($event) === '') {
            return 'This event has no picture of its own, and this organisation\'s settings do not make a plain card for an event without one.';
        }
        $rule = self::effectiveRule($db, $siteId);
        $ok   = false;
        if ($rule === self::RULE_ADMINISTRATOR) {
            $ok = EventVisibility::isAdminOfSite($db, $userId, $siteId);
        } elseif ($rule === self::RULE_EVENT_EDITOR) {
            $ok = self::mayEditEvent($db, $userId, $siteId, (int) $event['eventID']);
        } else {
            $ok = self::mayEditEvent($db, $userId, $siteId, (int) $event['eventID'])
                && NoticeboardBoards::mayEditNotices($db, $userId, $siteId, $board);
        }

        return $ok === true ? '' : 'You may not put this event on this noticeboard. This organisation lets ' . self::ruleWords($rule) . ' do that.';
    }

    /**
     * The boards a person could choose in the "Send to noticeboard" list: every board of the organisation that holds
     * notices of its own, not archived, that `whyNotSend()` would let them use.
     *
     * @param array<string,mixed> $event
     * @return list<array<string,mixed>>
     */
    public static function boardsToChooseFrom(\mysqli $db, int $userId, int $siteId, array $event): array
    {
        $out = [];
        foreach (NoticeboardManage::allBoardsWithArchived($db, $siteId) as $b) {
            if ((int) $b['isArchived'] === 0 && (string) $b['kind'] === 'board' && self::whyNotSend($db, $userId, $siteId, $event, $b) === '') {
                $out[] = $b;
            }
        }

        return $out;
    }

    // =========================================================================
    // 3️⃣ The notice's words, worked out from the event
    // =========================================================================

    /**
     * An address of the event's own picture that the portal already serves to its pages (the same address the event
     * page uses), or '' when it has no picture, the file is not a picture, or the file is not there.
     *
     * @param array<string,mixed> $event
     */
    public static function pictureFor(array $event, ?string $root = null): string
    {
        $root ??= defined('PORTAL_ROOT') === true ? (string) PORTAL_ROOT : '';
        foreach (['posterImage', 'heroImage'] as $col) {
            $path = (string) ($event[$col] ?? '');
            if ($path === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._\\/-]{0,200}$/', $path) !== 1 || str_contains($path, '..') === true) {
                continue;
            }
            if (in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::PICTURE_TYPES, true) === false) {
                continue;
            }
            if ($root !== '' && is_file($root . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'calendar' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path)) === true) {
                return '/assets/uploads/calendar/' . $path;
            }
        }

        return '';
    }

    /** A reading on the event's clock, as the same moment on the organisation's clock (`Y-m-d H:i:s`). Same zone: untouched. */
    private static function onOrganisationClock(?string $reading, \DateTimeZone $eventZone, \DateTimeZone $orgZone): ?string
    {
        if ($reading === null || $reading === '') {
            return null;
        }
        if ($eventZone->getName() === $orgZone->getName()) {
            return $reading;
        }
        $instant = I18n::wallClockInstant($reading, $eventZone);

        // 🕰️ #777: an unreadable reading gives NO answer. It used to fall back to the event's own reading, which
        //    would store an event-clock time as if it were the organisation's.
        return $instant === null ? null : $instant->setTimezone($orgZone)->format('Y-m-d H:i:s');
    }

    /**
     * Everything a notice takes from its event, as the columns it is stored in.
     *
     * @param array<string,mixed> $event From `readEvent()`.
     * @param list<string>        $boardCategories The words the board offers (empty = the nine it has always offered).
     * @return array<string,mixed>
     */
    public static function valuesFor(array $event, int $siteId, string $cardMode, array $boardCategories = [], ?string $eventCategoryName = null, ?string $root = null): array
    {
        $orgZone   = Site::zoneFor(Site::timezone($siteId), $siteId);
        $eventZone = Site::zoneFor((string) $event['timezone'], $siteId);
        // 📅 An ALL-DAY event is a DATE, not a moment: its 00:00 readings are days on the calendar and are never
        //    moved between clocks (a one-day all-day event in New York would otherwise become a two-day run from
        //    05:00 on a London organisation).
        if ((int) $event['isAllDay'] === 1) {
            $start = (string) $event['startDateTime'] === '' ? null : (string) $event['startDateTime'];
            $end   = $event['endDateTime'] !== null && (string) $event['endDateTime'] !== '' ? (string) $event['endDateTime'] : null;
        } else {
            $start = self::onOrganisationClock((string) $event['startDateTime'], $eventZone, $orgZone);
            $end   = self::onOrganisationClock($event['endDateTime'] !== null ? (string) $event['endDateTime'] : null, $eventZone, $orgZone);
        }
        $span      = I18n::wallClockDaySpan($start, $end);

        $allDay   = (int) $event['isAllDay'] === 1 ? 1 : 0;
        $type     = 'once';
        $day      = $span === null ? null : $span['first'];
        $time     = null;
        $endTime  = null;
        $ruleJson = null;
        if ($span !== null) {
            $startClock = substr((string) $start, 11, 8);
            $endClock   = $end === null ? null : substr($end, 11, 8);
            $nextDay    = I18n::wallClockMovedOn($span['first'] . ' 00:00:00', 'days', 1);
            $nextDay    = $nextDay === null ? '' : substr($nextDay, 0, 10);
            if ($span['first'] === $span['last'] || ($allDay === 0 && $span['last'] === $nextDay && $endClock !== null && strcmp($endClock, $startClock) < 0)) {
                // One day, or an evening that runs past midnight: the schedule's own overnight rule ends it.
                if ($allDay === 0) {
                    $time = $startClock;
                    if ($endClock !== null && $endClock !== $startClock) {
                        $endTime = $endClock;
                    }
                }
            } else {
                // Several days: a run of days, all day each day, ending at the end of the last day.
                $rule  = ['v' => 1, 'kind' => 'range', 'from' => $span['first'], 'to' => $span['last'], 'excludeWeekdays' => [], 'excludeDates' => []];
                $json  = json_encode($rule, JSON_UNESCAPED_SLASHES);
                $probe = ['scheduleType' => 'range', 'scheduleRule' => $json, 'eventDate' => $span['first'], 'eventTime' => null, 'endTime' => null, 'isAllDay' => 1, 'weekday' => null];
                if ($json !== false && NoticeboardSchedule::ruleFrom($json) !== null && NoticeboardSchedule::datesOf($probe, $span['first'], 1) !== []) {
                    $type     = 'range';
                    $ruleJson = $json;
                    $allDay   = 1;
                }
            }
        }

        $picture = self::pictureFor($event, $root);
        $word     = $eventCategoryName ?? '';
        $offered  = $boardCategories === [] ? NoticeboardPosters::CATEGORIES : $boardCategories;
        $category = in_array('Other', $offered, true) === true ? 'Other' : $offered[0];
        foreach ($offered as $name) {
            if ($word !== '' && strcasecmp($name, $word) === 0) {
                $category = $name;
                break;
            }
        }

        $status = (string) $event['status'];

        return [
            'title'        => mb_substr((string) $event['eventName'], 0, 255),
            'kicker'       => $status === 'cancelled' ? 'Cancelled' : ($status === 'postponed' ? 'Postponed' : ''),
            'category'     => $category,
            'scheduleType' => $type,
            'eventDate'    => $day,
            'eventTime'    => $time,
            'endTime'      => $endTime,
            'isAllDay'     => $allDay,
            'scheduleRule' => $ruleJson,
            'location'     => mb_substr((string) ($event['locationName'] ?? ''), 0, 255),
            'link'         => mb_substr(PortalAddress::forPage('calendar/event?slug=' . rawurlencode((string) $event['eventSlug']), $siteId), 0, 1024),
            'mediaType'    => $picture !== '' ? 'image' : 'text',
            'mediaUrl'     => $picture,
            'isEventCard'  => $picture === '' && $cardMode === self::CARD_GENERATED ? 1 : 0,
            'colorIndex'   => (int) $event['eventID'] % 8,
        ];
    }

    /** The columns `valuesFor()` writes, in one order, with the type letter each binds as. */
    private const MANAGED = [
        'title' => 's', 'kicker' => 's', 'category' => 's', 'scheduleType' => 's', 'eventDate' => 's', 'eventTime' => 's',
        'endTime' => 's', 'isAllDay' => 'i', 'scheduleRule' => 's', 'location' => 's', 'link' => 's', 'mediaType' => 's',
        'mediaUrl' => 's', 'isEventCard' => 'i', 'colorIndex' => 'i',
    ];

    /** The name of an event's category, or null. */
    private static function categoryName(\mysqli $db, int $siteId, mixed $categoryId): ?string
    {
        if ($categoryId === null || (int) $categoryId <= 0) {
            return null;
        }
        $id   = (int) $categoryId;
        $stmt = $db->prepare('SELECT `categoryName` FROM `tblEventCategories` WHERE `categoryID` = ? AND `siteID` = ?');
        $stmt->bind_param('ii', $id, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (string) $row['categoryName'];
    }

    // =========================================================================
    // 4️⃣ Sending, and keeping the notice in step
    // =========================================================================

    /**
     * Send one event to one board. Opens its own transaction, locks the board row, asks `whyNotSend()` again on facts
     * read inside, and writes. A notice the board once had and a manager removed is brought back; one that is already
     * live is left alone and said so.
     *
     * @return array{ok:bool, message:string, status:int, data?:int}
     */
    public static function send(\mysqli $db, int $userId, int $siteId, int $boardId, int $eventId): array
    {
        if (NoticeboardBoards::ready($db) === false) {
            return ['ok' => false, 'message' => 'Noticeboards are not ready on this installation yet. Ask an administrator to run the upgrade.', 'status' => 503];
        }
        $db->begin_transaction();
        try {
            $board = NoticeboardManage::readBoard($db, $siteId, $boardId, true);
            $event = self::readEvent($db, $siteId, $eventId, true);
            $why   = self::whyNotSend($db, $userId, $siteId, $event, $board);
            if ($why !== '') {
                $db->rollback();

                return ['ok' => false, 'message' => $why, 'status' => $board === null || $event === null ? 404 : 403];
            }
            $existing = self::findNotice($db, $siteId, $board, $eventId);
            if ($existing !== null && (int) $existing['isDeleted'] === 0) {
                $db->rollback();

                return ['ok' => false, 'message' => 'That event is already on this noticeboard.', 'status' => 422];
            }
            $values = self::valuesFor($event, $siteId, self::cardMode($db, $siteId), NoticeboardBoards::categoryNames($db, $boardId, $siteId), self::categoryName($db, $siteId, $event['categoryID']));
            if ($existing !== null) {
                self::updateRow($db, $siteId, (int) $existing['posterID'], $values, $userId, true);
                $posterId = (int) $existing['posterID'];
            } else {
                $posterId = self::insertRow($db, $siteId, $board, $eventId, $values, $userId);
            }
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
        Logger::activity('NoticeboardEventSent', 'Event #' . $eventId . ' sent to noticeboard #' . $boardId . ' as notice #' . $posterId . '.', $userId);

        return ['ok' => true, 'message' => 'The event is now on the noticeboard.', 'status' => 200, 'data' => $posterId];
    }

    /**
     * The notice (live or removed) that carries this event on this board, read under a lock, or null.
     *
     * @param array<string,mixed> $board
     * @return array<string,mixed>|null
     */
    private static function findNotice(\mysqli $db, int $siteId, array $board, int $eventId): ?array
    {
        $bw   = NoticeboardBoards::boardWhere('', $board);
        $stmt = $db->prepare(
            'SELECT `posterID`, `isDeleted` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `eventID` = ?' . $bw['sql']
            . ' ORDER BY `isDeleted` ASC, `posterID` DESC LIMIT 1 FOR UPDATE'
        );
        $stmt->bind_param('ii' . $bw['types'], $siteId, $eventId, ...$bw['params']);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row;
    }

    /** @param array<string,mixed> $board @param array<string,mixed> $values */
    private static function insertRow(\mysqli $db, int $siteId, array $board, int $eventId, array $values, ?int $userId): int
    {
        $bw   = NoticeboardBoards::boardWhere('', $board);
        $next = $db->prepare('SELECT COALESCE(MAX(`sortOrder`), 0) + 1 AS `n` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0' . $bw['sql']);
        $next->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
        $next->execute();
        $order = (int) $next->get_result()->fetch_assoc()['n'];
        $next->close();

        $cols  = ['siteID', 'boardID', 'eventID', 'sortOrder', 'createdByID', 'updatedByID', 'canvaUrl', 'thumbUrl', 'aspect'];
        $types = 'iiiiiisss';
        $boardId = (int) $board['boardID'];
        $args  = [$siteId, $boardId, $eventId, $order, $userId, $userId, '', '', '4/5'];
        foreach (self::MANAGED as $col => $t) {
            $cols[] = $col;
            $types .= $t;
            $args[] = $values[$col];
        }
        $sql  = 'INSERT INTO `tblNoticeboardPosters` (`' . implode('`, `', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $stmt = $db->prepare($sql);
        $stmt->bind_param($types, ...$args);
        $stmt->execute();
        $id = (int) $db->insert_id;
        $stmt->close();

        return $id;
    }

    /** @param array<string,mixed> $values */
    private static function updateRow(\mysqli $db, int $siteId, int $posterId, array $values, ?int $userId, bool $revive): void
    {
        $sets  = [];
        $types = '';
        $args  = [];
        foreach (self::MANAGED as $col => $t) {
            $sets[] = '`' . $col . '` = ?';
            $types .= $t;
            $args[] = $values[$col];
        }
        $sets[] = '`updatedByID` = ?';
        $types .= 'i';
        $args[] = $userId;
        if ($revive === true) {
            $sets[] = '`isDeleted` = 0';
            $sets[] = '`deletedAt` = NULL';
        }
        $sets[] = '`revision` = `revision` + 1';
        $stmt = $db->prepare('UPDATE `tblNoticeboardPosters` SET ' . implode(', ', $sets) . ' WHERE `posterID` = ? AND `siteID` = ?');
        $stmt->bind_param($types . 'ii', ...[...$args, $posterId, $siteId]);
        $stmt->execute();
        $stmt->close();
    }

    /** Take a notice off its board (the event stays), website tick cleared. */
    private static function takeDown(\mysqli $db, int $siteId, int $posterId): void
    {
        $stmt = $db->prepare(
            'UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1, `showOnWebsite` = 0, `deletedAt` = UTC_TIMESTAMP(), `revision` = `revision` + 1 '
            . 'WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0'
        );
        $stmt->bind_param('ii', $posterId, $siteId);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Bring one notice in step with its event. Takes the notice down when the event is gone (or no longer
     * qualifies); otherwise writes only what changed, and switches the public-website tick off when the event is not
     * on the public website. Runs in its own transaction with the notice row locked.
     *
     * @return string 'same', 'updated' or 'removed'
     */
    public static function refreshNotice(\mysqli $db, int $siteId, int $posterId): string
    {
        $db->begin_transaction();
        try {
            $cols = '`posterID`, `boardID`, `eventID`, `showOnWebsite`, `isFallback`, `isDeleted`, `' . implode('`, `', array_keys(self::MANAGED)) . '`';
            $stmt = $db->prepare('SELECT ' . $cols . ' FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ? AND `eventID` IS NOT NULL FOR UPDATE');
            $stmt->bind_param('ii', $posterId, $siteId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row === null || (int) $row['isDeleted'] === 1) {
                $db->rollback();

                return 'same';
            }
            $event = self::readEvent($db, $siteId, (int) $row['eventID']);
            $mode  = self::cardMode($db, $siteId);
            $gone  = $event === null || (int) $event['isDeleted'] === 1 || $event['externalFeedID'] !== null
                || ($event['submissionStatus'] !== null && (string) $event['submissionStatus'] === 'rejected');
            if ($gone === false && (string) $event['status'] === 'draft') {
                $gone = true;   // an event taken back to a draft is not for the board; it is not made again by itself
            }
            if ($gone === false && $mode === self::CARD_NEEDS_POSTER && self::pictureFor($event) === '') {
                $gone = true;
            }
            if ($gone === true) {
                self::takeDown($db, $siteId, $posterId);
                $db->commit();

                return 'removed';
            }
            $boardIds = $row['boardID'] === null ? [] : NoticeboardBoards::categoryNames($db, (int) $row['boardID'], $siteId);
            $values   = self::valuesFor($event, $siteId, $mode, $boardIds, self::categoryName($db, $siteId, $event['categoryID']));
            $changed  = false;
            foreach (array_keys(self::MANAGED) as $col) {
                if ((string) ($row[$col] ?? '') !== (string) ($values[$col] ?? '')) {
                    $changed = true;
                    break;
                }
            }
            if ($changed === true) {
                self::updateRow($db, $siteId, $posterId, $values, null, false);
            }
            if ((int) $row['showOnWebsite'] === 1 && self::eventIsOnWebsite($db, $siteId, (int) $row['eventID']) === false) {
                $off = $db->prepare('UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = 0, `revision` = `revision` + 1 WHERE `posterID` = ? AND `siteID` = ?');
                $off->bind_param('ii', $posterId, $siteId);
                $off->execute();
                $off->close();
                $changed = true;
            }
            if ((int) $row['isFallback'] === 1) {
                // A notice that follows its event ends with it: a fallback mark (one made before this was refused) is cleared.
                $fb = $db->prepare('UPDATE `tblNoticeboardPosters` SET `isFallback` = 0, `revision` = `revision` + 1 WHERE `posterID` = ? AND `siteID` = ?');
                $fb->bind_param('ii', $posterId, $siteId);
                $fb->execute();
                $fb->close();
                $changed = true;
            }
            self::stampLooked($db, $siteId, $posterId);
            $db->commit();

            return $changed === true ? 'updated' : 'same';
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
    }

    /** Is the column that records when a notice was last looked at there yet (migration 502)? Files reach a server before "Run migrations". */
    public static function syncColumnReady(\mysqli $db): bool
    {
        $key = (string) spl_object_id($db);
        if (isset(self::$syncReady[$key]) === true) {
            return self::$syncReady[$key];
        }
        $ready = false;
        try {
            $c     = $db->query("SHOW COLUMNS FROM `tblNoticeboardPosters` LIKE 'eventSyncedAtUtc'");
            $ready = $c !== false && $c->num_rows > 0;
        } catch (\Throwable $e) {
            $ready = false;
        }
        self::$syncReady[$key] = $ready;

        return $ready;
    }

    /** @var array<string,bool> */
    private static array $syncReady = [];

    /** Record that this notice was just looked at (the sweep takes the least recently looked-at first). Inside the caller's transaction. */
    private static function stampLooked(\mysqli $db, int $siteId, int $posterId): void
    {
        if (self::syncColumnReady($db) === false) {
            return;
        }
        $st = $db->prepare('UPDATE `tblNoticeboardPosters` SET `eventSyncedAtUtc` = UTC_TIMESTAMP(), `updatedAt` = `updatedAt` WHERE `posterID` = ? AND `siteID` = ?');
        $st->bind_param('ii', $posterId, $siteId);
        $st->execute();
        $st->close();
    }

    /**
     * Bring every live notice of one event in step, after the event was saved. Never throws: a fault in the board's
     * copy must not undo or hide the event's own save.
     *
     * @return int How many notices changed.
     */
    public static function refreshEvent(\mysqli $db, int $siteId, int $eventId): int
    {
        $n = 0;
        try {
            if (NoticeboardBoards::ready($db) === false) {
                return 0;
            }
            $stmt = $db->prepare('SELECT `posterID` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `eventID` = ? AND `isDeleted` = 0');
            $stmt->bind_param('ii', $siteId, $eventId);
            $stmt->execute();
            $ids = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'posterID');
            $stmt->close();
            foreach ($ids as $id) {
                if (self::refreshNotice($db, $siteId, (int) $id) !== 'same') {
                    $n++;
                }
            }
        } catch (\Throwable $e) {
            error_log('Noticeboard events: a refresh stopped: ' . get_class($e));
        }

        return $n;
    }

    // =========================================================================
    // 5️⃣ Who sees it, and the public website
    // =========================================================================

    /**
     * Is this event on the PUBLIC WEBSITE by the website's own rule (`EventVisibility::where()` in website mode)?
     * A notice built from an event may be ticked for the website only while this is true.
     */
    public static function eventIsOnWebsite(\mysqli $db, int $siteId, int $eventId): bool
    {
        $today  = substr(I18n::wallClockNow(new \DateTimeZone(Site::timezone($siteId))), 0, 10);
        $copied = PublicWebsite::copiedRuleFor($db, $siteId);
        $w      = EventVisibility::where('e', EventVisibility::MODE_WEBSITE, 0, $today, $copied);
        $stmt   = $db->prepare('SELECT 1 FROM `tblEvents` e WHERE e.`siteID` = ? AND e.`eventID` = ? AND e.`isDeleted` = 0' . $w['sql']);
        $stmt->bind_param('ii' . $w['types'], $siteId, $eventId, ...$w['params']);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();

        return $found;
    }

    /**
     * The reason this notice may NOT be ticked for the public website, or '' when it may. An ordinary notice is
     * always '' (the ordinary rules judge it); one built from an event needs the event itself to be on the website.
     */
    public static function whyNotOnWebsite(\mysqli $db, int $siteId, int $posterId): string
    {
        $stmt = $db->prepare('SELECT `eventID` FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ?');
        $stmt->bind_param('ii', $posterId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null || $row['eventID'] === null) {
            return '';
        }

        return self::eventIsOnWebsite($db, $siteId, (int) $row['eventID']) === true
            ? ''
            : 'This notice comes from an event that is not on the public website, so it cannot go on the public website either. Put the event on the website first.';
    }

    /**
     * Take out of a list the notices built from an event the viewer may not see. A notice with no event is kept.
     * With nobody signed in (an API key), every event notice is left out.
     *
     * @param list<array<string,mixed>> $rows Rows holding `eventID`.
     * @return list<array<string,mixed>>
     */
    public static function visibleTo(\mysqli $db, int $userId, int $siteId, array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if (($r['eventID'] ?? null) !== null && $r['eventID'] !== '') {
                $ids[] = (int) $r['eventID'];
            }
        }
        if ($ids === []) {
            return $rows;
        }
        $ok  = array_flip(self::viewableEventIds($db, $userId, $siteId, $ids));
        $out = [];
        foreach ($rows as $r) {
            $e = $r['eventID'] ?? null;
            if ($e === null || $e === '' || isset($ok[(int) $e]) === true) {
                $out[] = $r;
            }
        }

        return $out;
    }

    /**
     * Of these event numbers, the ones open to a given KIND of reader with nobody signed in: `EventVisibility::where()`
     * in the one mode that describes that reader. Imported events, deleted ones and other organisations' are never in.
     *
     * @param list<int> $eventIds
     * @return list<int>
     */
    private static function eventIdsOpenTo(\mysqli $db, int $siteId, array $eventIds, string $mode): array
    {
        $eventIds = array_values(array_unique(array_filter(array_map('intval', $eventIds), static fn (int $n): bool => $n > 0)));
        if ($eventIds === []) {
            return [];
        }
        $today = substr(I18n::wallClockNow(new \DateTimeZone(Site::timezone($siteId))), 0, 10);
        $w     = EventVisibility::where('e', $mode, 0, $today);
        $marks = implode(',', array_fill(0, count($eventIds), '?'));
        $stmt  = $db->prepare('SELECT e.`eventID` FROM `tblEvents` e WHERE e.`siteID` = ? AND e.`isDeleted` = 0 AND e.`eventID` IN (' . $marks . ')' . $w['sql']);
        $stmt->bind_param('i' . str_repeat('i', count($eventIds)) . $w['types'], $siteId, ...$eventIds, ...$w['params']);
        $stmt->execute();
        $ids = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $ids[] = (int) $r['eventID'];
        }
        $stmt->close();

        return $ids;
    }

    /**
     * Keep only the rows whose event is open to the given kind of reader (rows with no event are all kept).
     *
     * @param list<array<string,mixed>> $rows Rows that may hold `eventID`.
     * @return array{rows:list<array<string,mixed>>, hidden:int}
     */
    private static function filterByOpenness(\mysqli $db, int $siteId, array $rows, string $mode): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if (($r['eventID'] ?? null) !== null && $r['eventID'] !== '') {
                $ids[] = (int) $r['eventID'];
            }
        }
        if ($ids === []) {
            return ['rows' => $rows, 'hidden' => 0];
        }
        $ok  = array_flip(self::eventIdsOpenTo($db, $siteId, $ids, $mode));
        $out = [];
        foreach ($rows as $r) {
            $e = $r['eventID'] ?? null;
            if ($e === null || $e === '' || isset($ok[(int) $e]) === true) {
                $out[] = $r;
            }
        }

        return ['rows' => $out, 'hidden' => count($rows) - count($out)];
    }

    /**
     * 🏛️ THE RULE FOR A BOARD'S AUDIENCE (#1257 PE fix). A board is read by members of the organisation (all of them, a
     * role's holders, or only its managers: every one of those is a subset of the organisation's members), so the one
     * test is "is this event one the organisation's members' broadcast would carry" — `EventVisibility::where()` in
     * its members-broadcast mode. Asked by the automatic sweep before it carries an event, and by the manage pages.
     */
    public static function boardMayCarry(\mysqli $db, int $siteId, int $eventId): bool
    {
        return in_array($eventId, self::eventIdsOpenTo($db, $siteId, [$eventId], EventVisibility::MODE_BULK_MEMBERS), true);
    }

    /**
     * Take out of a manager's list the notices whose event the board's audience may not see.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{rows:list<array<string,mixed>>, hidden:int}
     */
    public static function forBoardAudience(\mysqli $db, int $siteId, array $rows): array
    {
        return self::filterByOpenness($db, $siteId, $rows, EventVisibility::MODE_BULK_MEMBERS);
    }

    /**
     * 📺 THE RULE FOR A FOYER SCREEN (#1257 PE fix). A foyer screen is open to anybody in the room who can see it,
     * and it needs no sign-in, so an event's notice is on it only when the event is open to a VISITOR
     * (`EventVisibility` in its anonymous mode: a public event). A members-only event's name, day and place never
     * reach a screen, whatever the screen otherwise shows. Applied in every mode of the foyer, and to a combined board.
     *
     * @param list<array<string,mixed>> $rows Rows holding `eventID`.
     * @return list<array<string,mixed>>
     */
    public static function forFoyer(\mysqli $db, int $siteId, array $rows): array
    {
        return self::filterByOpenness($db, $siteId, $rows, EventVisibility::MODE_ANONYMOUS)['rows'];
    }

    /** Is this notice built from an event? (Then its title, day, times and place belong to the event.) */
    public static function isLinked(\mysqli $db, int $siteId, int $posterId): bool
    {
        $stmt = $db->prepare('SELECT 1 FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ? AND `eventID` IS NOT NULL');
        $stmt->bind_param('ii', $posterId, $siteId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();

        return $found;
    }

    /** What a person is told when they try to mark an event's notice as a fallback. */
    public static function fallbackWords(): string
    {
        return 'This notice comes from an event and ends when the event ends, so it cannot be marked as a fallback notice (a fallback notice stays up after it ends).';
    }

    /** What a person is told when they try to edit an event-owned notice. */
    public static function ownedWords(): string
    {
        return 'This notice comes from an event, so its title, date, time and place are the event\'s own. Change them on the event itself and the notice follows. '
            . 'You can still remove the notice from the board; that does not delete the event.';
    }

    // =========================================================================
    // 6️⃣ Boards that carry events by category
    // =========================================================================

    /**
     * The categories a board carries, and whether its switch is on, read with a lock when `$lock` is true.
     *
     * @return array{on:bool, categories:list<int>}|null Null when the board is not this organisation's.
     */
    public static function autoSettingsOf(\mysqli $db, int $siteId, int $boardId, bool $lock = false): ?array
    {
        $stmt = $db->prepare('SELECT `autoEvents`, `autoEventCategories` FROM `tblNoticeboards` WHERE `boardID` = ? AND `siteID` = ?' . ($lock === true ? ' FOR UPDATE' : ''));
        $stmt->bind_param('ii', $boardId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return null;
        }
        $list = [];
        $decoded = $row['autoEventCategories'] === null ? null : json_decode((string) $row['autoEventCategories'], true);
        if (is_array($decoded) === true) {
            foreach ($decoded as $n) {
                if (is_int($n) === true && $n > 0) {
                    $list[] = $n;
                }
            }
        }

        return ['on' => (int) $row['autoEvents'] === 1, 'categories' => array_values(array_unique($list))];
    }

    /** Active event categories of the organisation, by number => name. @return array<int,string> */
    public static function eventCategories(\mysqli $db, int $siteId): array
    {
        $stmt = $db->prepare('SELECT `categoryID`, `categoryName` FROM `tblEventCategories` WHERE `siteID` = ? AND `isActive` = 1 ORDER BY `sortOrder`, `categoryName`');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $out = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $out[(int) $r['categoryID']] = (string) $r['categoryName'];
        }
        $stmt->close();

        return $out;
    }

    /**
     * Switch a board's automatic events on or off and choose its categories. The right to manage boards is asked
     * inside the transaction, under the board's lock; switching ON is refused where the installation or the
     * organisation does not allow automatic events (switching OFF always works).
     *
     * @param list<int> $categoryIds
     * @return array{ok:bool, message:string, status:int}
     */
    public static function saveBoardAuto(\mysqli $db, int $userId, int $siteId, int $boardId, bool $on, array $categoryIds): array
    {
        return NoticeboardManage::inBoard($db, $userId, $siteId, $boardId, 'boards', function (array $board) use ($db, $siteId, $boardId, $on, $categoryIds): array {
            if ((string) $board['kind'] !== 'board') {
                return ['ok' => false, 'message' => 'A combined board holds no notices of its own, so it cannot carry events.'];
            }
            $known = self::eventCategories($db, $siteId);
            $keep  = [];
            foreach ($categoryIds as $n) {
                if (isset($known[(int) $n]) === false) {
                    return ['ok' => false, 'message' => 'One of the chosen categories is not one of this organisation\'s event categories. Nothing was saved.'];
                }
                $keep[] = (int) $n;
            }
            $keep = array_values(array_unique($keep));
            sort($keep);
            if ($on === true) {
                if (self::autoAllowed($db, $siteId) === false) {
                    return ['ok' => false, 'message' => 'Automatic events are not allowed here. An administrator of this organisation or of the whole installation has switched them off. Nothing was saved.'];
                }
                if ($keep === []) {
                    return ['ok' => false, 'message' => 'Choose at least one event category to carry, or leave automatic events switched off.'];
                }
            }
            $json = $keep === [] ? null : json_encode($keep);
            $flag = $on === true ? 1 : 0;
            $stmt = $db->prepare('UPDATE `tblNoticeboards` SET `autoEvents` = ?, `autoEventCategories` = ?, `updatedAtUtc` = UTC_TIMESTAMP() WHERE `boardID` = ? AND `siteID` = ?');
            $stmt->bind_param('isii', $flag, $json, $boardId, $siteId);
            $stmt->execute();
            $stmt->close();

            return ['ok' => true, 'message' => $on === true ? 'This noticeboard now carries the chosen events by itself.' : 'This noticeboard no longer carries events by itself. Notices already made stay until you remove them.'];
        });
    }

    // =========================================================================
    // 7️⃣ The sweep (the mail job's cycle)
    // =========================================================================

    /**
     * One pass over every active organisation: bring each linked notice in step with its event, and make the notices
     * the boards set to carry events by category are missing. Never throws. Numbers only come back.
     *
     * @return array{refreshed:int, removed:int, added:int, failed:int}
     */
    public static function sweep(\mysqli $db, ?int $limit = null): array
    {
        $limit = $limit === null || $limit < 1 ? self::MAX_REFRESH : $limit;
        $out = ['refreshed' => 0, 'removed' => 0, 'added' => 0, 'failed' => 0];
        try {
            if (NoticeboardBoards::ready($db) === false) {
                return $out;
            }
            $sites = array_column($db->query('SELECT `siteID` FROM `tblSites` WHERE `isActive` = 1')->fetch_all(MYSQLI_ASSOC), 'siteID');
        } catch (\Throwable $e) {
            error_log('Noticeboard events: the sweep could not start: ' . get_class($e));
            $out['failed']++;

            return $out;
        }
        foreach ($sites as $sid) {
            $siteId = (int) $sid;
            try {
                // 🔁 Only notices that still matter (a one-off whose day ended more than a couple of days ago is left),
                //    the LEAST recently looked-at first, in a bounded batch: over several cycles every one is reached,
                //    where "the first 2,000 by number" looked at the oldest for ever and the newest never (#1257 PE fix).
                $oldest = I18n::wallClockReading(substr(I18n::wallClockNow(new \DateTimeZone(Site::timezone($siteId))), 0, 10) . ' 00:00:00');
                $cutoff = $oldest === null ? '1000-01-01' : $oldest->modify('-' . self::ENDED_GRACE_DAYS . ' days')->format('Y-m-d');
                $order  = self::syncColumnReady($db) === true ? '`eventSyncedAtUtc` IS NOT NULL, `eventSyncedAtUtc`, `posterID`' : '`posterID`';
                $stmt = $db->prepare(
                    'SELECT `posterID` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `eventID` IS NOT NULL AND `isDeleted` = 0 '
                    . "AND (`scheduleType` <> 'once' OR `eventDate` IS NULL OR `eventDate` >= ?) ORDER BY " . $order . ' LIMIT ' . $limit
                );
                $stmt->bind_param('is', $siteId, $cutoff);
                $stmt->execute();
                $ids = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'posterID');
                $stmt->close();
                foreach ($ids as $id) {
                    try {
                        $r = self::refreshNotice($db, $siteId, (int) $id);
                        if ($r === 'updated') {
                            $out['refreshed']++;
                        } elseif ($r === 'removed') {
                            $out['removed']++;
                        }
                    } catch (\Throwable $e) {
                        $out['failed']++;
                    }
                }
                if (self::autoAllowed($db, $siteId) === true) {
                    $out['added'] += self::addAutomatic($db, $siteId, $out['failed']);
                }
            } catch (\Throwable $e) {
                $out['failed']++;
                error_log('Noticeboard events: an organisation\'s pass stopped: ' . get_class($e));
            }
        }

        return $out;
    }

    /** The automatic half of the sweep for one organisation. @return int How many notices were made. */
    private static function addAutomatic(\mysqli $db, int $siteId, int &$failed): int
    {
        $stmt = $db->prepare('SELECT `boardID` FROM `tblNoticeboards` WHERE `siteID` = ? AND `kind` = \'board\' AND `isArchived` = 0 AND `autoEvents` = 1');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $boardIds = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'boardID');
        $stmt->close();
        $added = 0;
        foreach ($boardIds as $bid) {
            try {
                $added += self::addAutomaticToBoard($db, $siteId, (int) $bid);
            } catch (\Throwable $e) {
                $failed++;
                error_log('Noticeboard events: a board\'s automatic pass stopped: ' . get_class($e));
            }
        }

        return $added;
    }

    private static function addAutomaticToBoard(\mysqli $db, int $siteId, int $boardId): int
    {
        $zone  = Site::timezone($siteId);
        $now   = I18n::wallClockNow(new \DateTimeZone($zone));
        $today = substr($now, 0, 10);
        // Readings built in UTC (no clock change can move them); two days back is slack for an event on a clock far from ours.
        $reading = I18n::wallClockReading($today . ' 00:00:00');
        if ($reading === null) {
            return 0;
        }
        $first = $reading->modify('-2 days')->format('Y-m-d H:i:s');
        $last  = $reading->modify('+' . self::HORIZON_DAYS . ' days')->format('Y-m-d H:i:s');
        $db->begin_transaction();
        try {
            $board = NoticeboardManage::readBoard($db, $siteId, $boardId, true);
            $auto  = self::autoSettingsOf($db, $siteId, $boardId, true);
            if ($board === null || $auto === null || $auto['on'] === false || $auto['categories'] === [] || self::autoAllowed($db, $siteId) === false) {
                $db->rollback();

                return 0;
            }
            $marks = implode(',', array_fill(0, count($auto['categories']), '?'));
            // A loose bound on the stored (event-clock) readings; the exact "has it ended" test is the live rule below.
            $stmt = $db->prepare(
                'SELECT `eventID` FROM `tblEvents` WHERE `siteID` = ? AND `isDeleted` = 0 AND `externalFeedID` IS NULL '
                . 'AND `status` IN (\'published\', \'postponed\', \'cancelled\') AND (`submissionStatus` IS NULL OR `submissionStatus` = \'approved\') '
                . 'AND `categoryID` IN (' . $marks . ') AND `startDateTime` >= ? AND `startDateTime` <= ? ORDER BY `startDateTime`, `eventID` LIMIT 400'
            );
            $from = $first;
            $to   = substr($last, 0, 10) . ' 23:59:59';
            $stmt->bind_param('i' . str_repeat('i', count($auto['categories'])) . 'ss', $siteId, ...$auto['categories'], ...[$from, $to]);
            $stmt->execute();
            $candidates = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'eventID');
            $stmt->close();
            $mode       = self::cardMode($db, $siteId);
            $categories = NoticeboardBoards::categoryNames($db, $boardId, $siteId);
            $made       = 0;
            foreach ($candidates as $eid) {
                if ($made >= self::MAX_NEW_PER_BOARD) {
                    break;
                }
                $event = self::readEvent($db, $siteId, (int) $eid);
                if ($event === null) {
                    continue;
                }
                if (self::boardMayCarry($db, $siteId, (int) $eid) === false) {
                    continue;   // the board's audience may not see this event, so the board never carries it
                }
                if (self::findNotice($db, $siteId, $board, (int) $eid) !== null) {
                    continue;   // already there, or removed by a manager: never made again
                }
                if ($mode === self::CARD_NEEDS_POSTER && self::pictureFor($event) === '') {
                    continue;
                }
                $values = self::valuesFor($event, $siteId, $mode, $categories, self::categoryName($db, $siteId, $event['categoryID']));
                // Already over by the live rule: not worth a notice.
                $st = NoticeboardSchedule::state($values, $zone, $now);
                if ($st['ended'] === true) {
                    continue;
                }
                self::insertRow($db, $siteId, $board, (int) $eid, $values, null);
                $made++;
            }
            $db->commit();

            return $made;
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
    }
}
