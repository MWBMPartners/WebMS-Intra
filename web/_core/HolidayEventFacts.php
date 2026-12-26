<?php
// Path: _core/HolidayEventFacts.php
/**
 * -----------------------------------------------------------------------------
 * Is this event a public holiday? 🎌 (D-288, public-holidays plan, package P4)
 * -----------------------------------------------------------------------------
 * A public holiday is not a kind of event of its own. It is an ordinary copied
 * event (#514) whose outside calendar is a holiday source: the calendar row has
 * `tblExternalFeeds.holidaySource` filled in. The three calendar pages that
 * answer people (the event page, the RSVP handler and the invitation page) ask
 * THIS class, so there is one answer to "is it a holiday?" and one place that
 * words it.
 *
 * WHAT IT DECIDES, and nothing else: whether the page shows an answer box (it
 * does not: nobody RSVPs to Christmas Day) and what it says about where the date
 * came from. Who may SEE the event is still `EventVisibility::where()`'s call,
 * made before this is asked.
 *
 * SAFE BEFORE THE UPGRADE. The column is added by the holidays migration. Files
 * reach a server before somebody presses "Run migrations" (#694), and a database
 * restored from an older snapshot has no such column either, so the column is
 * looked for first (once per request) and, where it is missing, every answer is
 * "not a holiday": the event pages go on working exactly as they did. It never
 * throws.
 *
 * WHAT IT CANNOT DO. It judges the calendar the event was copied from, so an
 * event that a hand-made calendar also lists on the same day is not a holiday.
 * It does not look at the event's title: a hand-made event called "Christmas
 * Day" is an ordinary event and keeps its RSVP box.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/288-public-holidays-from-official-sources.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

// Loaded here as well as by the portal's autoloader: some self-tests load
// classes by hand.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'LiturgicalCalendar.php';

final class HolidayEventFacts
{
    /** The three kinds of source (the column's own words). */
    public const SOURCE_UK_OFFICIAL      = 'uk-official';
    public const SOURCE_OFFICIAL_ADDRESS = 'official-address';
    public const SOURCE_DATA_SERVICE     = 'data-service';
    public const SOURCE_GENERAL_LIST     = 'general-list';

    /** The sentence a page prints when a refused answer is for a holiday. */
    public const NO_ANSWERS_WORDS = 'This is a public holiday, so it does not take answers.';

    /** The kind of a day from the Catholic liturgical calendar (D-299). */
    public const SOURCE_LITURGICAL = 'liturgical';

    /** @var bool|null whether the liturgical column exists, worked out once per request */
    private static ?bool $litcalThere = null;

    /** @var bool|null whether the holiday column exists, worked out once per request */
    private static ?bool $columnThere = null;

    /**
     * 🔎 The facts of one event that takes no answers: a public holiday, or a day
     * of the Catholic liturgical calendar (`source` = `liturgical`, D-299). Null
     * for every other event. `badge` and `noAnswers` are the words a page shows.
     *
     * Works with either set of columns missing.
     *
     * @return array{source:string, official:bool, sourceName:string, words:string, badge:string, noAnswers:string}|null
     */
    public static function forEvent(\mysqli $db, int $eventId, int $siteId): ?array
    {
        $liturgical = self::liturgicalFor($db, $eventId, $siteId);
        if ($liturgical !== null) {
            return $liturgical;
        }
        if (self::columnExists($db) === false) {
            return null;
        }
        try {
            $stmt = $db->prepare(
                'SELECT ef.holidaySource, ef.name FROM tblEvents e '
                . 'JOIN tblExternalFeeds ef ON ef.feedID = e.externalFeedID AND ef.siteID = e.siteID '
                . 'WHERE e.eventID = ? AND e.siteID = ? AND e.externalFeedID IS NOT NULL AND ef.holidaySource IS NOT NULL LIMIT 1'
            );
            if ($stmt === false) {
                return null;
            }
            $stmt->bind_param('ii', $eventId, $siteId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable) {
            return null;
        }
        if (is_array($row) === false) {
            return null;
        }
        $source   = (string) $row['holidaySource'];
        $official = $source === self::SOURCE_UK_OFFICIAL || $source === self::SOURCE_OFFICIAL_ADDRESS;

        return [
            'source'     => $source,
            'official'   => $official,
            'sourceName' => (string) $row['name'],
            'badge'      => 'Public holiday',
            'noAnswers'  => self::NO_ANSWERS_WORDS,
            'words'      => $official === true
                ? 'The date comes from an official source.'
                : ($source === self::SOURCE_DATA_SERVICE
                    ? 'The date comes from a data service that an administrator of this organisation set up. Please check anything important.'
                    : 'The date comes from a general list of public holidays, not from an official government source. Please check anything important.'),
        ];
    }

    /** The same question for the liturgical calendar. Never throws. */
    private static function liturgicalFor(\mysqli $db, int $eventId, int $siteId): ?array
    {
        try {
            if (self::$litcalThere === null) {
                $result = $db->query("SHOW COLUMNS FROM tblExternalFeeds LIKE 'litcalNation'");
                self::$litcalThere = $result instanceof \mysqli_result && $result->num_rows > 0;
            }
            if (self::$litcalThere !== true) {
                return null;
            }
            $stmt = $db->prepare(
                'SELECT ef.name FROM tblEvents e '
                . 'INNER JOIN tblExternalFeeds ef ON ef.feedID = e.externalFeedID AND ef.siteID = e.siteID '
                . 'WHERE e.eventID = ? AND e.siteID = ? AND e.externalFeedID IS NOT NULL AND ef.litcalNation IS NOT NULL LIMIT 1'
            );
            $stmt->bind_param('ii', $eventId, $siteId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable) {
            return null;
        }
        if (is_array($row) === false) {
            return null;
        }

        return [
            'source'     => self::SOURCE_LITURGICAL,
            'official'   => false,
            'sourceName' => (string) $row['name'],
            'badge'      => 'Liturgical calendar',
            'noAnswers'  => LiturgicalCalendar::NO_ANSWERS_WORDS,
            'words'      => 'The date comes from the Liturgical Calendar API, a volunteer-run service. A diocese may keep some days differently.',
        ];
    }

    /**
     * 📜 The licence credit for one event, as a list of none or one. For places
     * that show a single event by name and may not show its description (which
     * is where the importer writes the credit).
     *
     * @return list<string>
     */
    public static function creditsForEvent(\mysqli $db, int $eventId, int $siteId, bool $short = false): array
    {
        $facts  = self::forEvent($db, $eventId, $siteId);
        $credit = $facts === null ? null : HolidaySources::creditFor($facts['source'], $short);

        return $credit === null ? [] : [$credit];
    }

    /**
     * 📜 The licence credits for a page that lists events by name: only for the
     * sources of the rows actually shown. Give it the `externalFeedID` of every
     * row on the page (nulls and repeats are fine). An empty list means no
     * credit is needed, and is also the answer before the holidays upgrade has
     * run or when the question fails: it never throws.
     *
     * @param array<int, mixed> $feedIds
     *
     * @return list<string> The plain-text credits, from HolidaySources::creditFor().
     */
    public static function creditForFeeds(\mysqli $db, int $siteId, array $feedIds, bool $short = false): array
    {
        $ids = [];
        foreach ($feedIds as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }
        if ($ids === [] || self::columnExists($db) === false) {
            return [];
        }
        $sources = [];
        try {
            $stmt = $db->prepare(
                'SELECT DISTINCT holidaySource FROM tblExternalFeeds WHERE siteID = ? AND holidaySource IS NOT NULL '
                . 'AND feedID IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY holidaySource'
            );
            if ($stmt === false) {
                return [];
            }
            $values = array_values($ids);
            $stmt->bind_param('i' . str_repeat('i', count($values)), $siteId, ...$values);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $sources[] = (string) $row['holidaySource'];
            }
            $stmt->close();
        } catch (\Throwable) {
            return [];
        }
        $credits = [];
        foreach ($sources as $source) {
            $credit = HolidaySources::creditFor($source, $short);
            if ($credit !== null) {
                $credits[] = $credit;
            }
        }

        return $credits;
    }

    /**
     * The same words as HTML: one paragraph, one line per credit, with the
     * addresses as links. Empty when there is nothing to credit.
     *
     * @param list<string> $credits
     */
    public static function creditHtml(array $credits, string $attributes = 'class="small text-muted"'): string
    {
        if ($credits === []) {
            return '';
        }
        $lines = [];
        foreach ($credits as $credit) {
            $line = htmlspecialchars($credit, ENT_QUOTES, 'UTF-8');
            foreach ([HolidaySources::OPENHOLIDAYS_HOME, HolidaySources::ODBL_URL, HolidaySources::OGL_URL] as $url) {
                $line = str_replace($url, '<a href="' . $url . '" rel="noopener noreferrer">' . $url . '</a>', $line);
            }
            $lines[] = $line;
        }

        return '<p ' . $attributes . ' data-holiday-credit>' . implode('<br>', $lines) . '</p>';
    }

    /** Forget the column answer (for a test that adds or drops the column). */
    public static function forgetColumnAnswer(): void
    {
        self::$columnThere = null;
        self::$litcalThere = null;
    }

    /** Is the column there? A failed question counts as "no". */
    private static function columnExists(\mysqli $db): bool
    {
        if (self::$columnThere !== null) {
            return self::$columnThere;
        }
        $there = false;
        try {
            $result = $db->query("SHOW COLUMNS FROM tblExternalFeeds LIKE 'holidaySource'");
            if ($result instanceof \mysqli_result) {
                $there = $result->num_rows > 0;
                $result->free();
            }
        } catch (\Throwable) {
            $there = false;
        }
        self::$columnThere = $there;

        return $there;
    }
}
