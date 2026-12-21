<?php
/**
 * -----------------------------------------------------------------------------
 * 📅 What the room-booking form says about the bookings already on a day (M16)
 * -----------------------------------------------------------------------------
 * Path: web/_core/BookingDayList.php
 *
 * The owner's decision (D-276, 21 December 2026): by default the form shows
 * ONLY the taken times. An organisation's own administrator may choose a wider
 * setting; the installation's choice is only a CEILING on that (D-013) and
 * never makes an organisation that chose nothing show more.
 *
 *   times  taken times only (the default, and the only thing ever shown when
 *          anything is unknown)
 *   title  taken times and the booking's "what for" line
 *   who    taken times and the name of the person who booked
 *
 * The order of MODES is the order of width, narrowest first. "Narrower" is
 * judged by position in that list and nowhere else.
 *
 * ⚠️ The "what for" line is the booker's own words (D-016), so `title` is the
 *    wider setting and not the default. Nothing here ever shows the notes.
 *
 * ONE PLACE: this class decides the mode in force (`modeFor()`), what to say
 * the installation allows (`installationMode()`) and whether a choice may be
 * made (`whyRefused()`). The booking page and the settings card both ask it.
 *
 * Reads the installation's choice through InstallationSettings::layer()-based
 * `value()`, never the merged `$SETTINGS` (which already holds an
 * organisation's own row — #674). An unknown or unreadable value means the
 * narrowest mode: a wrong guess must never show more.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

namespace Portal\Core;

final class BookingDayList
{
    /** Narrowest first. */
    public const MODES = ['times', 'title', 'who'];

    public const KEY_INSTALLATION = 'resources.dayList.mode';
    public const KEY_ORGANISATION = 'resources.dayList.orgMode';

    /** What the installation allows; the narrowest when it says nothing usable. */
    public static function installationMode(): string
    {
        $value = InstallationSettings::value(self::KEY_INSTALLATION);
        if (is_string($value) === true && in_array(trim($value), self::MODES, true) === true) {
            return trim($value);
        }

        return 'times';
    }

    /** The organisation's OWN choice, or '' for "has chosen nothing" (times only). */
    public static function ownChoice(\mysqli $db, int $siteId): string
    {
        $own  = '';
        $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ? LIMIT 1');
        if ($stmt === false) {
            return '';
        }
        $key = self::KEY_ORGANISATION;
        $stmt->bind_param('si', $key, $siteId);
        $stmt->execute();
        $value = null;
        $stmt->bind_result($value);
        if ($stmt->fetch() === true && is_string($value) === true) {
            $own = trim($value);
        }
        $stmt->close();

        return in_array($own, self::MODES, true) === true ? $own : '';
    }

    /**
     * 🔒 The mode in force for ONE organisation (owner's decision, 21 December
     * 2026: the installation's choice is ONLY A CEILING, never a default).
     * An organisation that has chosen nothing shows times only, whatever the
     * installation allows. An organisation's own wider choice applies only up
     * to the installation's ceiling. The organisation's row is read here, not
     * from the merged settings, so the merge cannot be a way round the cap.
     */
    public static function modeFor(\mysqli $db, int $siteId): string
    {
        $installation = self::installationMode();
        $own          = self::ownChoice($db, $siteId);
        if ($own === '') {
            return 'times';
        }

        return self::rank($own) <= self::rank($installation) ? $own : $installation;
    }

    /** Why a choice may not be made, or '' when it may. '' as the choice means "follow". */
    public static function whyRefused(string $choice, ?string $ceiling = null): string
    {
        // $ceiling lets a save that has JUST changed the installation's choice
        // judge the organisation's against the new one: the layer was read when
        // the request began, so asking it again would give the old answer.
        $ceiling = $ceiling !== null && in_array($ceiling, self::MODES, true) === true ? $ceiling : self::installationMode();
        if ($choice === '') {
            return '';
        }
        if (in_array($choice, self::MODES, true) === false) {
            return 'That is not one of the choices.';
        }
        if (self::rank($choice) > self::rank($ceiling)) {
            return 'This organisation may choose the same as the installation or something narrower, not wider.';
        }

        return '';
    }

    /** Plain-English name of a mode, for the settings card. */
    public static function words(string $mode): string
    {
        return match ($mode) {
            'title' => 'Taken times and what each booking is for',
            'who'   => 'Taken times and who booked',
            default => 'Taken times only',
        };
    }

    /**
     * The day's window as TEXT, `[date 00:00:00, next day 00:00:00)`, or null
     * when the date is not a real one. Wall-clock text only: the stored values
     * are wall-clock readings compared as text (#435, migration 252); no moment
     * is built, so a clock-change day cannot shift anything. The next day is
     * made in UTC, which has no transitions.
     *
     * @return array{0:string,1:string}|null
     */
    public static function windowFor(mixed $date): ?array
    {
        if (is_string($date) === false || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1) {
            return null;
        }
        if (checkdate((int) $m[2], (int) $m[3], (int) $m[1]) === false) {
            return null;
        }
        $next = (new \DateTimeImmutable($date . 'T00:00:00', new \DateTimeZone('UTC')))->modify('+1 day');

        return [$date . ' 00:00:00', $next->format('Y-m-d H:i:s')];
    }

    /**
     * That day's approved and waiting bookings of one resource, soonest first.
     * Only the columns the mode allows are read at all, so a wider column can
     * never reach the page by a slip in the template.
     *
     * @return list<array{startAt:string,endAt:string,status:string,purpose:?string,who:?string}>
     */
    public static function bookingsOn(\mysqli $db, int $resourceId, string $date, string $mode): array
    {
        $window = self::windowFor($date);
        if ($window === null) {
            return [];
        }
        $purposeSql = $mode === 'title' ? 'b.`purpose`' : 'NULL';
        $whoSql     = $mode === 'who' ? 'u.`fullName`' : 'NULL';
        $stmt = $db->prepare(
            'SELECT b.`startAt`, b.`endAt`, b.`status`, ' . $purposeSql . ' AS `purpose`, ' . $whoSql . ' AS `who` '
            . 'FROM `tblResourceBooking` b '
            . 'LEFT JOIN `tblUsers` u ON u.`userID` = b.`bookedByID` '
            . "WHERE b.`resourceID` = ? AND b.`status` IN ('pending','approved') "
            . 'AND b.`startAt` < ? AND b.`endAt` > ? '
            . 'ORDER BY b.`startAt` ASC, b.`bookingID` ASC LIMIT 200'
        );
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('iss', $resourceId, $window[1], $window[0]);
        $stmt->execute();
        $rows = [];
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $rows[] = [
                'startAt' => (string) $row['startAt'],
                'endAt'   => (string) $row['endAt'],
                'status'  => (string) $row['status'],
                'purpose' => $row['purpose'] === null ? null : (string) $row['purpose'],
                'who'     => $row['who'] === null ? null : (string) $row['who'],
            ];
        }
        $stmt->close();

        return $rows;
    }

    private static function rank(string $mode): int
    {
        $at = array_search($mode, self::MODES, true);

        return $at === false ? 0 : (int) $at;
    }
}
