<?php
// Path: web/_core/ukgov/src/BankHolidays.php
/**
 * -----------------------------------------------------------------------------
 * BankHolidays — the UK government's list of bank holidays 🏦
 * -----------------------------------------------------------------------------
 * Asks the one published list (England and Wales, Scotland, Northern Ireland in
 * one answer) and reads it. NOTHING about anybody is sent: it is a plain
 * request for a public file. No key is needed. The government lets others keep
 * the list for an hour; an application should ask no more than about daily.
 *
 * THE SHAPE OF THE ANSWER (read from the program that makes it; a real answer
 * saved on 25 December 2026, #1272, has the same shape). An object with exactly the
 * three keys `england-and-wales`, `scotland` and `northern-ireland`; each holds
 * `division` and `events`, and each event has `title`, `date` (YYYY-MM-DD),
 * `notes` and `bunting`. There is NO wrapping `divisions` key in this answer.
 * The data runs from 2021 to 2029 at the time of writing.
 *
 * READING RULES. All three lists must be there and must hold events, and ONE
 * bad entry (no real date, no name) refuses the WHOLE answer: a list with a
 * hole in it must not be used as if it were complete. Titles and notes are
 * kept as plain text only.
 *
 * SAME ANSWER AS THE HOLIDAYS FEATURE. The portal's own holiday reader
 * (`HolidaySources`) asks this same address and reads this same answer.
 * `entriesFor()` gives one nation's list in exactly the shape that reader
 * returns, so that it can ask this class instead of keeping its own copy.
 *
 * @package   MWBM\UkServices
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace MWBM\UkServices;

use MWBM\Connections\Fetcher;
use MWBM\Connections\Outcome;
use MWBM\Connections\Reading;

final class BankHolidays
{
    /** The one fixed address. */
    public const ADDRESS = 'https://www.gov.uk/bank-holidays.json';

    /** The three lists the answer must hold. */
    public const NATIONS = ['england-and-wales', 'scotland', 'northern-ireland'];

    /** A year's list is a few kilobytes; the whole answer is far under this. */
    public const MAX_BYTES = 1048576;

    /** The whole time allowed, and how many redirects (GOV.UK documents up to two). */
    public const SECONDS = 15;
    public const REDIRECTS = 2;

    public function __construct(private readonly Fetcher $fetcher)
    {
    }

    /**
     * Ask for the list.
     *
     * @return Outcome On success its data is `[nation => list<{date,title,notes,bunting}>]`.
     */
    public function fetch(): Outcome
    {
        $got = Reading::body($this->fetcher, self::ADDRESS, self::MAX_BYTES, self::SECONDS, self::REDIRECTS);
        if ($got->ok !== true) {
            return $got;
        }

        return self::parse((string) $got->data);
    }

    /** Test the connection: ask for the list, say whether it could be read. Nothing is kept. */
    public function test(): Outcome
    {
        $outcome = $this->fetch();

        return $outcome->ok === true ? Outcome::success(null) : $outcome;
    }

    /**
     * Read the answer. Can be tested alone, with no connection.
     *
     * @return Outcome On success `[nation => list<array{date:string,title:string,notes:string,bunting:bool}>]`.
     */
    public static function parse(string $json): Outcome
    {
        $data = Reading::json($json);
        if ($data === null || array_is_list($data) === true) {
            return Outcome::failed(Outcome::NOT_UNDERSTOOD);
        }
        $result = [];
        foreach (self::NATIONS as $nation) {
            $list = $data[$nation] ?? null;
            if (is_array($list) !== true || is_array($list['events'] ?? null) !== true || $list['events'] === [] || array_is_list($list['events']) !== true) {
                return Outcome::failed(Outcome::NOT_UNDERSTOOD);
            }
            $entries = [];
            foreach ($list['events'] as $event) {
                if (is_array($event) !== true) {
                    return Outcome::failed(Outcome::NOT_UNDERSTOOD);
                }
                $date = $event['date'] ?? null;
                $title = Reading::plainText($event['title'] ?? null, 200);
                if (is_string($date) !== true || Reading::isRealDay($date) !== true || $title === '') {
                    return Outcome::failed(Outcome::NOT_UNDERSTOOD);
                }
                $entries[] = [
                    'date'    => $date,
                    'title'   => $title,
                    'notes'   => Reading::plainText($event['notes'] ?? null, 300),
                    'bunting' => ($event['bunting'] ?? false) === true,
                ];
            }
            $result[$nation] = $entries;
        }

        return Outcome::success($result);
    }

    /**
     * One nation's list in the shape the portal's holiday reader returns:
     * `list<array{date:string,title:string,notes:string}>`. Empty for a nation
     * that is not one of the three.
     *
     * @param array<string,list<array<string,mixed>>> $parsed The data of a successful `parse()`.
     *
     * @return list<array{date:string,title:string,notes:string}>
     */
    public static function entriesFor(array $parsed, string $nation): array
    {
        $entries = [];
        foreach ($parsed[$nation] ?? [] as $entry) {
            $entries[] = ['date' => (string) $entry['date'], 'title' => (string) $entry['title'], 'notes' => (string) $entry['notes']];
        }

        return $entries;
    }
}
