<?php
// Path: _core/HolidaySources.php
/**
 * -----------------------------------------------------------------------------
 * Public holidays: where the lists come from, and how each is read 🎉 (D-288, D-290)
 * -----------------------------------------------------------------------------
 * A public-holiday source is one more row in `tblExternalFeeds`, so the
 * outside-calendar importer (#514, `FeedImporter`) does the writing, removing,
 * visibility and history. This class holds the part that is about HOLIDAYS:
 * which lists exist, what each one's answer looks like, and how an answer
 * becomes the dates the importer writes. It talks to no database (except to
 * ask whether the database is a self-test one, and, for the UK list, whether the
 * organisation's Bank Holidays service is on, see fetchFor()) and builds no
 * moment: a holiday is a DAY, stored as text `<date> 00:00:00` to
 * `<date> 23:59:59` (#777).
 *
 * THE FOUR KINDS OF SOURCE, in the order the owner chose (D-288, D-290):
 *   uk-official       the UK government's bank-holidays list, built in. It
 *                     ALWAYS wins for a country that has a built-in source.
 *   official-address  a calendar (.ics) address the administrator gives for
 *                     an official source. Read by the ordinary calendar reader.
 *   data-service      a data service the administrator describes: the web
 *                     address and where in its answer the date and the name
 *                     are (`holidayMapping`, JSON).
 *   general-list      OpenHolidays, used ONLY where no official source is
 *                     known for the place AND the administrator ticks that
 *                     they know of none. Never called "worldwide": it covers
 *                     only some countries, and the pages say so.
 *
 * WHAT THIS HAS NEVER BEEN RUN AGAINST. No installation has made a live call.
 * The readers were written from the published descriptions of each answer and
 * tested on hand-made fixtures (`tools/fixtures/holidays/`, labelled as such);
 * on 25 December 2026 (#1272) real GOV.UK and OpenHolidays answers were saved
 * there and read once by these readers. No official calendar address or data
 * service has been tried. A wrong guess about a shape fails SAFE: the answer is
 * refused as a whole, nothing is written or removed, and the run history says
 * so. Nothing here may be described as tested against the live services.
 *
 * COMPLETE OR REFUSED (#645). An answer is read only if it is whole: it
 * decodes, the chosen nation or country list is present and not empty, and
 * EVERY entry has a real calendar date (`checkdate`, on text) and a name. One
 * bad entry refuses the whole answer, because a half-read list is exactly
 * what a clear-out must never be based on.
 *
 * IDENTITY. `uid = public-holiday:<date>:<n>`, where n numbers the holidays
 * sharing a day in title order. The source is deliberately NOT in the uid:
 * changing Scotland to England and Wales, or a general list to an official
 * one, keeps the shared days (and their event numbers) and changes only the
 * rest. A holiday renamed by its source updates in place; one moved to another
 * date is removed and added. Known limit: if two share a day and one is
 * renamed or withdrawn, they may swap numbers; the day stays right.
 *
 * ADDRESSES. The built-in addresses are constants here and nothing else under
 * `web/` writes them (D-058, D-158): `OutsideServices` names the hosts on both
 * privacy pages. A built-in source NEVER fetches the row's `url` (it is shown,
 * not used). An address an administrator typed goes through `SafeFetch` like
 * every such address, https only. No address, nor any part of one, is put in a
 * message or a log line.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/514
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'UkGovServices.php';

final class HolidaySources
{
    /** The UK government's published list of bank holidays (three lists in one answer). */
    public const UK_URL = 'https://www.gov.uk/bank-holidays.json';

    /** The general list's address; the country, language and years are added to it. */
    public const GENERAL_URL = 'https://openholidaysapi.org/PublicHolidays';

    // =========================================================================
    // 📜 The credit lines the data licences require
    // =========================================================================
    // The UK government's list is under the Open Government Licence v3.0, and
    // OpenHolidays' data is under the Open Database License (ODbL, section 4.3).
    // Both require words naming the source to reach anybody who sees the data.
    // These constants are the ONE copy of those words: every page takes them
    // from here (through creditFor()), never types them again. The other two
    // kinds (an address or data service an administrator typed) have no credit
    // here, because the portal cannot know their terms.

    public const OPENHOLIDAYS_HOME = 'https://www.openholidaysapi.org/';
    public const ODBL_URL          = 'https://opendatacommons.org/licenses/odbl/1-0/';
    public const OGL_URL           = 'https://www.nationalarchives.gov.uk/doc/open-government-licence/version/3/';

    public const UK_CREDIT = 'Contains public sector information licensed under the Open Government Licence v3.0 ('
        . self::OGL_URL . ').';

    /** The sentence after the licence says what parseGeneral() does to the data. */
    public const GENERAL_CREDIT = 'Contains information from OpenHolidays (' . self::OPENHOLIDAYS_HOME . '), which is '
        . 'made available here under the Open Database License (ODbL) (' . self::ODBL_URL . '). Changed: only the '
        . 'public holidays for this place are kept, one entry for each day, with the English name where there is one.';

    /** The same credits for print, where the sheet has little room (the year planner). */
    public const UK_CREDIT_SHORT = 'Contains public sector information licensed under the Open Government Licence v3.0.';

    public const GENERAL_CREDIT_SHORT = 'Contains information from OpenHolidays (openholidaysapi.org), made available '
        . 'under the Open Database License (opendatacommons.org/licenses/odbl/1-0/).';

    /** The credit for one kind of source, or null where the portal has none to give. */
    public static function creditFor(string $source, bool $short = false): ?string
    {
        return match ($source) {
            'uk-official'  => $short === true ? self::UK_CREDIT_SHORT : self::UK_CREDIT,
            'general-list' => $short === true ? self::GENERAL_CREDIT_SHORT : self::GENERAL_CREDIT,
            default        => null,
        };
    }

    /** Every kind of source a holiday row can have. */
    public const KINDS = ['uk-official', 'official-address', 'data-service', 'general-list'];

    /** The most an answer may be: a year's list is a few kilobytes; this is generous. */
    public const MAX_BYTES = 1048576;

    /** How many days one multi-day holiday in the general list may cover. */
    private const MAX_SPAN_DAYS = 31;

    /**
     * The countries that have a built-in official source, and the lists each
     * one offers. Not a default country (D-133): a country appears here only
     * because the portal can read an official list for it.
     *
     * @var array<string, array{source:string, label:string, regions:array<string,string>}>
     */
    public const BUILT_IN = [
        'GB' => [
            'source'  => 'uk-official',
            'label'   => 'The UK government\'s bank holidays list',
            'regions' => [
                'england-and-wales' => 'England and Wales',
                'scotland'          => 'Scotland',
                'northern-ireland'  => 'Northern Ireland',
            ],
        ],
    ];

    /**
     * 🧪 TEST ONLY: where a self-test database is allowed to fetch each kind
     * from, instead of the real address. Set by a tool under `tools/`, never by
     * the running portal. See fetchFor() for the guard that stops a test
     * database reaching the real services when this is not set.
     *
     * @var array<string, string>
     */
    public static array $selfTestUrls = [];

    // =========================================================================
    // 🧭 Which source for which place
    // =========================================================================

    /** The built-in entry for a country, or null. @return array<string,mixed>|null */
    public static function builtInFor(string $country): ?array
    {
        return self::BUILT_IN[strtoupper($country)] ?? null;
    }

    /** May the general list be used for this country? Never where a built-in source exists. */
    public static function generalListAllowedFor(string $country): bool
    {
        return self::builtInFor($country) === null && preg_match('/^[A-Z]{2}$/', $country) === 1;
    }

    /** Is this the address of a built-in source (so a row holding it that lost its columns is recognisable)? */
    public static function isBuiltInAddress(string $url): bool
    {
        return $url === self::UK_URL || str_starts_with($url, self::GENERAL_URL);
    }

    /**
     * The one fingerprint of a row's choice: source, place and, for the two
     * kinds that use one, the address and the described fields. It is how the
     * importer knows the place has changed since the last complete import.
     *
     * @param array<string,mixed> $feed
     */
    public static function fingerprint(array $feed): string
    {
        $source = (string) ($feed['holidaySource'] ?? '');
        $useUrl = ($source === 'official-address' || $source === 'data-service');

        return hash('sha256', implode("\n", [
            $source,
            (string) ($feed['holidayCountry'] ?? ''),
            (string) ($feed['holidayRegion'] ?? ''),
            $useUrl === true ? (string) ($feed['url'] ?? '') : '',
            $source === 'data-service' ? (string) ($feed['holidayMapping'] ?? '') : '',
        ]));
    }

    // =========================================================================
    // 📥 Fetching
    // =========================================================================

    /**
     * The address a row's list is fetched from, or null when it has none.
     *
     * A BUILT-IN source ignores the row's own `url` entirely (it is only shown
     * on the page): the address is a constant here, so nothing a database row
     * says can send the portal somewhere else. Only the two kinds an
     * administrator described use the row's address.
     *
     * @param array<string,mixed> $feed
     */
    public static function addressFor(array $feed, int $firstYear): ?string
    {
        switch ((string) ($feed['holidaySource'] ?? '')) {
            case 'uk-official':
                return self::UK_URL;
            case 'general-list':
                $country = (string) ($feed['holidayCountry'] ?? '');
                if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
                    return null;
                }

                return self::GENERAL_URL . '?countryIsoCode=' . $country . '&languageIsoCode=EN&validFrom='
                    . sprintf('%04d-01-01', $firstYear) . '&validTo=' . sprintf('%04d-12-31', $firstYear + 2);
            case 'official-address':
            case 'data-service':
                return (string) ($feed['url'] ?? '');
            default:
                return null;
        }
    }

    /**
     * Fetch one row's list. Never throws; the message is plain English and
     * never holds an address.
     *
     * A SELF-TEST DATABASE NEVER REACHES THE REAL SERVICES (the guard
     * `ExchangeRates::refresh()` has): a database named `selftest_...` may
     * fetch only from an address a test set in `$selfTestUrls`; without one the
     * answer is `test-blocked`.
     *
     * @param array<string,mixed> $feed A `tblExternalFeeds` row with the holiday columns.
     *
     * @return array{ok:bool, status:int, bytes:int, body:string, message:string}
     */
    public static function fetchFor(?\mysqli $db, array $feed, float $deadline, int $firstYear): array
    {
        $source = (string) ($feed['holidaySource'] ?? '');
        $https  = true;
        $url    = self::addressFor($feed, $firstYear);
        if ($url === null) {
            return self::refusal($source === 'general-list'
                ? 'This public-holiday source has no country chosen.'
                : 'This calendar is not a public-holiday source.');
        }

        // 🇬🇧 The UK list is the Bank Holidays service on the UK government services page
        //    (D-291). It is asked only when that service is on for this organisation and
        //    not withheld, whoever asks (a preview, a refresh, a check by hand). With no
        //    organisation or no connection named, nothing is asked: the rule cannot be applied.
        if ($source === 'uk-official') {
            $siteId = (int) ($feed['siteID'] ?? 0);
            if ($db === null || $siteId < 1) {
                return self::refusal('The Bank Holidays service could not be checked, so the UK list was not asked.');
            }
            $refused = UkGovServices::bankHolidaysRefusal($db, $siteId);
            if ($refused !== null) {
                return self::refusal($refused);
            }
        }

        if ($db !== null && self::isSelfTestDatabase($db) === true) {
            if (isset(self::$selfTestUrls[$source]) === false) {
                return self::refusal('test-blocked');
            }
            // The test's own address REPLACES the real one, but the general list's
            // question (country and years) is kept, so a test can see what was asked.
            $query = ($source === 'general-list' && str_contains($url, '?') === true) ? substr($url, (int) strpos($url, '?')) : '';
            $url   = self::$selfTestUrls[$source] . $query;
            $https = false;
        }

        $check = SafeFetch::check($url);
        if ($check['ok'] !== true) {
            return self::refusal(($check['message'] ?? '') !== '' ? (string) $check['message'] : SafeFetch::REFUSED_MESSAGE);
        }

        // ⚠️ SafeFetch::get() and nothing else, and never CURLOPT_ENCODING (#716).
        $got = SafeFetch::get($url, [
            'maxBytes'              => self::MAX_BYTES,
            'timeoutSeconds'        => 15,
            'connectTimeoutSeconds' => 5,
            'maxRedirects'          => 2,
            'httpsOnly'             => $https,
            'accept'                => ($source === 'official-address') ? 'text/calendar, */*' : 'application/json',
            'deadline'              => $deadline,
            'purpose'               => 'public holidays',
        ]);

        return [
            'ok'      => ($got['ok'] === true),
            'status'  => (int) $got['status'],
            'bytes'   => (int) $got['bytes'],
            'body'    => ($got['ok'] === true) ? (string) $got['body'] : '',
            'message' => ($got['ok'] === true) ? '' : (string) $got['message'],
        ];
    }

    /** Is this connection's database one a self-test made (its name starts selftest_)? */
    private static function isSelfTestDatabase(\mysqli $db): bool
    {
        try {
            $row = $db->query('SELECT DATABASE() AS `d`')->fetch_assoc();

            return str_starts_with((string) ($row['d'] ?? ''), 'selftest_') === true;
        } catch (\Throwable $ignored) {
            return false;
        }
    }

    /** @return array{ok:bool, status:int, bytes:int, body:string, message:string} */
    private static function refusal(string $message): array
    {
        return ['ok' => false, 'status' => 0, 'bytes' => 0, 'body' => '', 'message' => $message];
    }

    // =========================================================================
    // 📖 Reading each answer
    // =========================================================================

    /**
     * The UK government's list, for one of its three nations.
     *
     * Tolerant of the two shapes its answer may have: the three lists at the
     * top level (`england-and-wales`, `scotland`, `northern-ireland`), or the
     * same under a `divisions` wrapper. Each list has `events` of `title`,
     * `date`, `notes` and `bunting` (ignored).
     *
     * @return array{complete:bool, entries:list<array{date:string,title:string,notes:string}>, message:string}
     */
    public static function parseUk(string $json, string $region): array
    {
        $data = json_decode($json, true);
        if (is_array($data) === false) {
            return self::notComplete('The list was not in the form expected, so nothing was changed.');
        }
        $list = $data[$region] ?? ($data['divisions'][$region] ?? null);
        if (is_array($list) === false || is_array($list['events'] ?? null) === false || $list['events'] === []) {
            return self::notComplete('The list did not hold the chosen nation, or it was empty, so nothing was changed.');
        }
        $entries = [];
        foreach ($list['events'] as $event) {
            if (is_array($event) === false) {
                return self::notComplete('One entry in the list was not readable, so none of it was used.');
            }
            $date  = $event['date'] ?? null;
            $title = $event['title'] ?? null;
            if (is_string($date) === false || self::isRealDay($date) === false || is_string($title) === false || trim($title) === '') {
                return self::notComplete('One entry in the list had no real date or no name, so none of it was used.');
            }
            $entries[] = [
                'date'  => $date,
                'title' => trim($title),
                // The note becomes the event's description, so the credit the
                // licence requires goes with each holiday (into the calendar
                // feeds too). An existing holiday gains it at its next check,
                // which rewrites every description.
                'notes' => trim((is_string($event['notes'] ?? null) === true ? trim((string) $event['notes']) : '')
                    . "\n\n" . self::UK_CREDIT),
            ];
        }

        return ['complete' => true, 'entries' => $entries, 'message' => ''];
    }

    /**
     * The general list (OpenHolidays). A list of holidays; each has `startDate`,
     * `endDate`, `type`, `name` (a list of `language` and `text`), `nationwide`
     * and `subdivisions`. Only ordinary public holidays are kept: nationwide
     * ones, and those naming the chosen region.
     *
     * @return array{complete:bool, entries:list<array{date:string,title:string,notes:string}>, message:string}
     */
    public static function parseGeneral(string $json, ?string $region): array
    {
        $data = json_decode($json, true);
        if (is_array($data) === false || array_is_list($data) === false || $data === []) {
            return self::notComplete('The list was not in the form expected, or was empty, so nothing was changed.');
        }
        $entries = [];
        foreach ($data as $item) {
            if (is_array($item) === false) {
                return self::notComplete('One entry in the list was not readable, so none of it was used.');
            }
            $start = $item['startDate'] ?? null;
            $end   = $item['endDate'] ?? $start;
            if (is_string($start) === false || is_string($end) === false || self::isRealDay($start) === false
                || self::isRealDay($end) === false || $end < $start) {
                return self::notComplete('One entry in the list had no real date, so none of it was used.');
            }
            $name = self::generalName($item['name'] ?? null);
            if ($name === '') {
                return self::notComplete('One entry in the list had no name, so none of it was used.');
            }
            if (($item['type'] ?? '') !== 'Public') {
                continue; // school holidays, observances and the like are not public holidays
            }
            $keep = (($item['nationwide'] ?? false) === true);
            if ($keep === false && $region !== null && is_array($item['subdivisions'] ?? null) === true) {
                foreach ($item['subdivisions'] as $sub) {
                    if (is_array($sub) === true && strcasecmp((string) ($sub['code'] ?? ''), $region) === 0) {
                        $keep = true;
                        break;
                    }
                }
            }
            if ($keep === false) {
                continue;
            }
            $day  = $start;
            $span = 0;
            while ($day <= $end) {
                if ($span >= self::MAX_SPAN_DAYS) {
                    return self::notComplete('One entry in the list covered far too many days, so none of it was used.');
                }
                $entries[] = ['date' => $day, 'title' => $name, 'notes' => self::GENERAL_CREDIT];
                $day = gmdate('Y-m-d', (int) strtotime($day . ' 12:00:00 UTC') + 86400);
                $span++;
            }
        }
        if ($entries === []) {
            return self::notComplete('The list held no public holidays for that place, so nothing was changed.');
        }

        return ['complete' => true, 'entries' => $entries, 'message' => ''];
    }

    /**
     * A data service the administrator described: `mapping` names, by a path of
     * keys separated by dots, where the list of entries is (`listPath`, empty
     * for an answer that is itself the list), and where in each entry the date
     * (`datePath`) and the name (`titlePath`, and optionally `notesPath`) are.
     * A number in a path is a position in a list. A date is read from its first
     * ten characters when they are `YYYY-MM-DD` and are followed by nothing or
     * by `T` or a space.
     *
     * @param array<string,mixed> $mapping
     *
     * @return array{complete:bool, entries:list<array{date:string,title:string,notes:string}>, message:string}
     */
    public static function parseDescribed(string $json, array $mapping, ?\DateTimeZone $zone = null): array
    {
        $why = self::whyMappingUnusable($mapping);
        if ($why !== null) {
            return self::notComplete($why);
        }
        $data = json_decode($json, true);
        if (is_array($data) === false) {
            return self::notComplete('The answer was not in the form expected, so nothing was changed.');
        }
        $list = ((string) $mapping['listPath'] === '') ? $data : self::walk($data, (string) $mapping['listPath']);
        if (is_array($list) === false || array_is_list($list) === false || $list === []) {
            return self::notComplete('The answer did not hold the list of holidays where it was described, or it was empty, so nothing was changed.');
        }
        $entries = [];
        foreach ($list as $item) {
            $date  = is_array($item) === true ? self::walk($item, (string) $mapping['datePath']) : null;
            $title = is_array($item) === true ? self::walk($item, (string) $mapping['titlePath']) : null;
            $day = is_string($date) === true ? self::dayOf($date, $zone) : null;
            if ($day === null || is_string($title) === false || trim($title) === '') {
                return self::notComplete('One entry had no real date or no name where they were described, so none of it was used.');
            }
            $m = [1 => $day];
            $notes = '';
            if ((string) ($mapping['notesPath'] ?? '') !== '' && is_array($item) === true) {
                $found = self::walk($item, (string) $mapping['notesPath']);
                $notes = is_string($found) === true ? trim($found) : '';
            }
            $entries[] = ['date' => $m[1], 'title' => trim($title), 'notes' => $notes];
        }

        return ['complete' => true, 'entries' => $entries, 'message' => ''];
    }

    /**
     * The calendar day a described service's date text names, or null.
     *
     * Three kinds of text are understood, and nothing else (rubbish after the
     * date is refused, never ignored):
     *   * a plain date, `2026-12-25`: that day, never moved;
     *   * a date with a time and NO zone, `2026-12-25T00:00:00`: the day written,
     *     because the service is describing the organisation's own clock;
     *   * a MOMENT, a time with `Z` or an offset (`2026-12-24T23:00:00Z`): the
     *     instant is turned into the organisation's own calendar day. Cutting the
     *     first ten characters off that text gave 24 December for what is
     *     25 December in Paris.
     */
    private static function dayOf(string $text, ?\DateTimeZone $zone): ?string
    {
        $text = trim($text);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})$/', $text, $m) === 1) {
            return self::isRealDay($m[1]) === true ? $m[1] : null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ]([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d)(?:\.(\d{1,6}))?)?(Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)?$/', $text, $m) !== 1
            || self::isRealDay($m[1]) === false) {
            return null;
        }
        if (isset($m[6]) === false || $m[6] === '') {
            return $m[1];
        }
        // A holiday written as exactly midnight with a zone (`2026-12-25T00:00:00Z`, or
        // midnight in the service's own offset) is a service writing a plain DATE the long
        // way. Turning it into a moment moved it to the day before for every organisation
        // west of that zone, so the day as WRITTEN is kept. Only other times are moved.
        $isMidnight = ($m[2] === '00' && $m[3] === '00'
            && in_array((string) ($m[4] ?? ''), ['', '00'], true) === true
            && trim((string) ($m[5] ?? ''), '0') === '');
        if ($isMidnight === true) {
            return $m[1];
        }
        try {
            $moment = new \DateTimeImmutable($text);
        } catch (\Throwable $unreadable) {
            return null;
        }

        return $moment->setTimezone($zone ?? new \DateTimeZone('UTC'))->format('Y-m-d');
    }

    /** Why a description of a data service cannot be used, or null. @param array<string,mixed> $mapping */
    public static function whyMappingUnusable(array $mapping): ?string
    {
        foreach (['listPath', 'datePath', 'titlePath', 'notesPath'] as $key) {
            if (isset($mapping[$key]) === true && (is_string($mapping[$key]) === false
                || preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+){0,7}$|^$/', $mapping[$key]) !== 1)) {
                return 'Where the list, date and name are found must be plain names separated by dots.';
            }
        }
        if (is_string($mapping['datePath'] ?? null) === false || $mapping['datePath'] === ''
            || is_string($mapping['titlePath'] ?? null) === false || $mapping['titlePath'] === '') {
            return 'Say where the date and the name are found in each entry.';
        }
        if (is_string($mapping['listPath'] ?? null) === false) {
            return 'Say where the list of entries is found (leave it empty if the answer is the list).';
        }

        return null;
    }

    /** Follow a dotted path through decoded JSON, or null. */
    private static function walk(mixed $data, string $path): mixed
    {
        foreach (explode('.', $path) as $step) {
            if (is_array($data) === false) {
                return null;
            }
            if (array_key_exists($step, $data) === true) {
                $data = $data[$step];
            } elseif (ctype_digit($step) === true && array_key_exists((int) $step, $data) === true) {
                $data = $data[(int) $step];
            } else {
                return null;
            }
        }

        return $data;
    }

    /** The English name from a general-list entry's names, else the first one. */
    private static function generalName(mixed $names): string
    {
        if (is_array($names) === false) {
            return '';
        }
        $first = '';
        foreach ($names as $name) {
            if (is_array($name) === false || is_string($name['text'] ?? null) === false || trim((string) $name['text']) === '') {
                continue;
            }
            if (strtoupper((string) ($name['language'] ?? '')) === 'EN') {
                return trim((string) $name['text']);
            }
            if ($first === '') {
                $first = trim((string) $name['text']);
            }
        }

        return $first;
    }

    /** A real calendar day written YYYY-MM-DD (text only: no moment is built). */
    public static function isRealDay(string $text): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) === true && (int) $m[1] >= 1000;
    }

    /** @return array{complete:bool, entries:list<array{date:string,title:string,notes:string}>, message:string} */
    private static function notComplete(string $message): array
    {
        return ['complete' => false, 'entries' => [], 'message' => $message];
    }

    // =========================================================================
    // 🧱 From entries to the dates the importer writes
    // =========================================================================

    /**
     * Entries in years `$firstYear` to `$lastYear` become the importer's own
     * occurrences. Nothing outside those years is written (and nothing is
     * REMOVED for being outside them: see `FeedImporter::removeUnseenHolidays()`).
     *
     * @param list<array{date:string,title:string,notes:string}> $entries
     *
     * @return array{occurrences:list<array<string,mixed>>, years:list<int>}
     */
    public static function occurrencesFor(array $entries, int $firstYear, int $lastYear): array
    {
        $byDay = [];
        foreach ($entries as $entry) {
            $year = (int) substr($entry['date'], 0, 4);
            if ($year < $firstYear || $year > $lastYear) {
                continue;
            }
            $byDay[$entry['date']][] = $entry;
        }
        ksort($byDay);

        $occurrences = [];
        $years       = [];
        foreach ($byDay as $date => $day) {
            usort($day, static fn (array $a, array $b): int => strcmp($a['title'], $b['title']));
            $n = 0;
            foreach ($day as $entry) {
                $n++;
                $uid = 'public-holiday:' . $date . ':' . $n;
                $occurrences[] = [
                    'uidHash'       => hash('sha256', $uid, true),
                    'recurrenceKey' => '',
                    'uid'           => $uid,
                    'title'         => $entry['title'],
                    'description'   => $entry['notes'],
                    'location'      => '',
                    'url'           => null,
                    'start'         => $date . ' 00:00:00',
                    'end'           => $date . ' 23:59:59',
                    'isAllDay'      => true,
                    'private'       => false,
                    'duplicate'     => false,
                    'cancelled'     => false,
                    'isSeries'      => false,
                    'categories'    => [],
                ];
            }
            $years[(int) substr($date, 0, 4)] = true;
        }
        $yearList = array_keys($years);
        sort($yearList);

        return ['occurrences' => $occurrences, 'years' => $yearList];
    }
}
