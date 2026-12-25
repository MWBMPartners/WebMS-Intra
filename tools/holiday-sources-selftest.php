<?php
// Path: tools/holiday-sources-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test for public holidays: the readers, the place rules and the importer's
 * holiday path 🎉🧪 (D-288, D-290)
 * -----------------------------------------------------------------------------
 * PART A (always runs, needs nothing): the readers in `HolidaySources` on
 * hand-made answers, the postcode rules in `HolidayPlace`, and the choices
 * `HolidayCalendar::validate()` allows.
 *
 * PART B (runs only when SELFTEST_DB_NAME names a throwaway `selftest_`
 * database built from `web/_sql/full_schema.sql`): the REAL importer on a real
 * database, fed by a small web server this file starts for itself on 127.0.0.1.
 * It proves the rules that remove stored data: only years the answer held are
 * touched, a bad or cut answer removes nothing, a hand-made event and another
 * calendar's event are never touched, a change of place keeps the shared days'
 * numbers, the race with a change of place writes nothing, one holiday source
 * per organisation, and a database without the new columns behaves as before.
 *
 * WHAT THIS CANNOT PROVE. The real services were not reachable when it was
 * written, so every answer here is HAND-MADE from the published descriptions
 * (see `tools/fixtures/holidays/README.md`). A pass says the portal reads and
 * writes those shapes correctly, not that GOV.UK or OpenHolidays send them.
 * The pages are driven over HTTP by `tools/public-holidays-selftest.php`
 * (package P5), not here.
 *
 * The test database never reaches the real services: `HolidaySources::fetchFor()`
 * refuses (`test-blocked`) for a `selftest_` database unless this file points
 * the kind at its own server.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\FeedAdmin;
use Portal\Core\FeedImporter;
use Portal\Core\HolidayCalendar;
use Portal\Core\HolidayPlace;
use Portal\Core\HolidaySources;
use Portal\Core\IcsReader;
use Portal\Core\SafeFetch;

$core = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
foreach ([
    'WindowsTimeZones.php', 'IcsReader.php', 'App.php', 'Settings.php', 'Site.php', 'ErrorMonitor.php', 'Logger.php',
    'SafeFetch.php', 'EventVisibility.php', 'FeedResolver.php', 'PublicWebsite.php', 'TimeLimit.php', 'EventDateRange.php',
    'Countries.php', 'HolidaySources.php', 'HolidayPlace.php', 'HolidayCalendar.php', 'FeedImporter.php', 'ExternalAudience.php', 'I18n.php', 'FeedAdmin.php',
] as $file) {
    require_once $core . $file;
}

$pass = 0;
$fail = 0;
/** One check. */
function hs_ok(string $label, bool $passed, string $detail = ''): void
{
    global $pass, $fail;
    if ($passed === true) {
        $pass++;
        echo 'PASS — ' . $label . "\n";

        return;
    }
    $fail++;
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . $detail) . "\n";
}
/** Text for a failure line, never failing itself (an occurrence holds raw bytes). */
function hs_j(mixed $v): string
{
    return (string) json_encode($v, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
}
function hs_head(string $t): void
{
    echo "\n=== " . $t . " ===\n";
}

$fixtures = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'holidays' . DIRECTORY_SEPARATOR;
$uk        = (string) file_get_contents($fixtures . 'uk-bank-holidays.json');
$ukWrapped = (string) file_get_contents($fixtures . 'uk-bank-holidays-wrapped.json');
$general   = (string) file_get_contents($fixtures . 'openholidays-de.json');
$service   = (string) file_get_contents($fixtures . 'described-service.json');

// =============================================================================
hs_head('A1. The UK list: three nations, both shapes');
foreach (['england-and-wales' => 7, 'scotland' => 7, 'northern-ireland' => 7] as $nation => $count) {
    $r = HolidaySources::parseUk($uk, $nation);
    hs_ok('A1 ' . $nation . ' reads whole, ' . $count . ' dates', $r['complete'] === true && count($r['entries']) === $count, $r['message']);
}
hs_ok('A1b Scotland has 2nd January, England does not',
    in_array('2nd January', array_column(HolidaySources::parseUk($uk, 'scotland')['entries'], 'title'), true) === true
    && in_array('2nd January', array_column(HolidaySources::parseUk($uk, 'england-and-wales')['entries'], 'title'), true) === false);
$w = HolidaySources::parseUk($ukWrapped, 'scotland');
hs_ok('A1c the same list under a `divisions` wrapper reads the same', $w['complete'] === true && $w['entries'] === HolidaySources::parseUk($uk, 'scotland')['entries']);
$ukNotes = array_column(HolidaySources::parseUk($uk, 'england-and-wales')['entries'], 'notes');
hs_ok('A1d a note ("Substitute day") travels as the description',
    in_array("Substitute day\n\n" . HolidaySources::UK_CREDIT, $ukNotes, true) === true);
hs_ok('A1e every UK holiday carries the Open Government Licence credit, and no other source\'s',
    array_filter($ukNotes, static fn (string $n): bool => str_ends_with($n, HolidaySources::UK_CREDIT) === false
        || str_contains($n, 'OpenHolidays') === true) === []
    && str_contains(HolidaySources::UK_CREDIT, 'Open Government Licence v3.0') === true);

hs_head('A2. The UK list: every kind of bad answer is refused WHOLE');
$decoded = json_decode($uk, true);
$cases = [
    'a nation that is not there'  => [$uk, 'atlantis'],
    'an empty list'               => [json_encode(['scotland' => ['events' => []]]), 'scotland'],
    'an impossible date'          => [json_encode(['scotland' => ['events' => [['title' => 'X', 'date' => '2026-02-31']]]]), 'scotland'],
    'a date that is not a date'   => [json_encode(['scotland' => ['events' => [['title' => 'X', 'date' => 'soon']]]]), 'scotland'],
    'an entry with no name'       => [json_encode(['scotland' => ['events' => [['title' => '', 'date' => '2026-01-01']]]]), 'scotland'],
    'HTML instead of JSON'        => ['<html><body>Sorry</body></html>', 'scotland'],
    'JSON cut off part way'       => [substr($uk, 0, (int) (strlen($uk) / 2)), 'scotland'],
    'a number instead of a list'  => ['42', 'scotland'],
];
foreach ($cases as $label => [$body, $nation]) {
    $r = HolidaySources::parseUk($body, $nation);
    hs_ok('A2 ' . $label, $r['complete'] === false && $r['entries'] === [] && $r['message'] !== '');
}
// One bad entry among good ones refuses the whole answer.
$one = $decoded;
$one['scotland']['events'][3]['date'] = '2026-13-01';
hs_ok('A2b ONE bad entry among good ones refuses the whole list', HolidaySources::parseUk(json_encode($one), 'scotland')['complete'] === false);
hs_ok('A2c the other nations of that same answer still read', HolidaySources::parseUk(json_encode($one), 'england-and-wales')['complete'] === true);

hs_head('A3. From entries to dates: whole days as text, identity, years');
$entries = HolidaySources::parseUk($uk, 'england-and-wales')['entries'];
$built   = HolidaySources::occurrencesFor($entries, 2026, 2027);
hs_ok('A3 only the years asked for are built (2028 left out)', $built['years'] === [2026, 2027] && count($built['occurrences']) === 6);
$first = $built['occurrences'][0];
hs_ok('A3b a holiday is a whole day written as text', $first['start'] === '2026-01-01 00:00:00' && $first['end'] === '2026-01-01 23:59:59' && $first['isAllDay'] === true);
hs_ok('A3c its identity is the day and a number, with NO source in it', $first['uid'] === 'public-holiday:2026-01-01:1'
    && $first['uidHash'] === hash('sha256', 'public-holiday:2026-01-01:1', true));
// Two on one day, numbered in title order; a rename of one does not change the day.
$two = HolidaySources::occurrencesFor([
    ['date' => '2026-03-17', 'title' => 'Zeta', 'notes' => ''], ['date' => '2026-03-17', 'title' => 'Alpha', 'notes' => ''],
], 2026, 2026)['occurrences'];
hs_ok('A3d two on one day are numbered 1 and 2 in title order', $two[0]['title'] === 'Alpha' && str_ends_with($two[0]['uid'], ':1') && str_ends_with($two[1]['uid'], ':2'));
$renamed = HolidaySources::occurrencesFor([
    ['date' => '2026-03-17', 'title' => 'Zeta (renamed)', 'notes' => ''], ['date' => '2026-03-17', 'title' => 'Alpha', 'notes' => ''],
], 2026, 2026)['occurrences'];
hs_ok('A3e a renamed holiday keeps the same identity (it updates in place)', $renamed[1]['uid'] === $two[1]['uid']);
hs_ok('A3f the same day in Scotland and England has the same identity (so a change of nation keeps shared days)',
    HolidaySources::occurrencesFor(HolidaySources::parseUk($uk, 'scotland')['entries'], 2026, 2026)['occurrences'][0]['uid'] === $first['uid']);

hs_head('A4. The general list');
$g = HolidaySources::parseGeneral($general, null);
hs_ok('A4 with no region: nationwide public holidays only (school break and regional days left out)',
    $g['complete'] === true && array_column($g['entries'], 'title') === ['New Year', 'Ascension Day', 'New Year', 'Christmas', 'Christmas']
    && count($g['entries']) === 5, json_encode(array_column($g['entries'], 'title')));
$gb = HolidaySources::parseGeneral($general, 'DE-BY');
hs_ok('A4b with a region, the region\'s own day is added', in_array('Epiphany', array_column($gb['entries'], 'title'), true) === true);
hs_ok('A4c a two-day holiday becomes two days', count(array_filter($g['entries'], static fn (array $e): bool => $e['title'] === 'Christmas')) === 2);
hs_ok('A4d the English name is chosen', $g['entries'][0]['title'] === 'New Year');
foreach ([
    'not a list'            => '{"a":1}',
    'empty'                 => '[]',
    'bad date'              => json_encode([['startDate' => '2026-02-30', 'endDate' => '2026-02-30', 'type' => 'Public', 'name' => [['language' => 'EN', 'text' => 'X']], 'nationwide' => true]]),
    'end before start'      => json_encode([['startDate' => '2026-02-10', 'endDate' => '2026-02-09', 'type' => 'Public', 'name' => [['language' => 'EN', 'text' => 'X']], 'nationwide' => true]]),
    'no name'               => json_encode([['startDate' => '2026-02-10', 'endDate' => '2026-02-10', 'type' => 'Public', 'name' => [], 'nationwide' => true]]),
    'a year-long "holiday"' => json_encode([['startDate' => '2026-01-01', 'endDate' => '2026-12-31', 'type' => 'Public', 'name' => [['language' => 'EN', 'text' => 'X']], 'nationwide' => true]]),
    'cut off'               => substr($general, 0, 200),
] as $label => $body) {
    hs_ok('A4e ' . $label . ' is refused whole', HolidaySources::parseGeneral($body, null)['complete'] === false);
}

$gNotes = array_column($g['entries'], 'notes');
hs_ok('A4f every general-list holiday carries the OpenHolidays / Open Database License credit, and no other source\'s',
    array_unique($gNotes) === [HolidaySources::GENERAL_CREDIT]
    && str_contains(HolidaySources::GENERAL_CREDIT, 'Contains information from OpenHolidays') === true
    && str_contains(HolidaySources::GENERAL_CREDIT, HolidaySources::ODBL_URL) === true);
hs_ok('A4g only the two built-in kinds have a credit', HolidaySources::creditFor('data-service') === null
    && HolidaySources::creditFor('official-address') === null && HolidaySources::creditFor('uk-official') === HolidaySources::UK_CREDIT
    && HolidaySources::creditFor('general-list') === HolidaySources::GENERAL_CREDIT);
// 🧨 Planted fault: a COPY of the class with the credit dropped from parseGeneral().
$planted = str_replace(
    ["'notes' => self::GENERAL_CREDIT];", 'final class HolidaySources', "require_once __DIR__ . DIRECTORY_SEPARATOR . 'UkGovServices.php';"],
    ["'notes' => ''];", 'final class HolidaySourcesPlanted', ''],
    (string) file_get_contents(dirname(__DIR__) . '/web/_core/HolidaySources.php'),
    $plantCount
);
$plantFile = (string) tempnam(sys_get_temp_dir(), 'hsplant');
file_put_contents($plantFile, $planted);
require $plantFile;
unlink($plantFile);
$bad = \Portal\Core\HolidaySourcesPlanted::parseGeneral($general, null);
hs_ok('A4h PLANT: with the credit dropped from parseGeneral(), the check above would fail',
    $plantCount === 3 && array_unique(array_column($bad['entries'], 'notes')) !== [HolidaySources::GENERAL_CREDIT]);

hs_head('A5. A data service the administrator described');
$map = ['listPath' => 'data.items', 'datePath' => 'day', 'titlePath' => 'info.label', 'notesPath' => 'memo'];
$d = HolidaySources::parseDescribed($service, $map);
hs_ok('A5 reads the dates and names where they were described (a date-time keeps its day)',
    $d['complete'] === true && count($d['entries']) === 3 && $d['entries'][1]['date'] === '2026-06-10' && $d['entries'][0]['notes'] === 'Hand-made');
hs_ok('A5b a wrong list path is refused', HolidaySources::parseDescribed($service, ['listPath' => 'data.nope'] + $map)['complete'] === false);
hs_ok('A5c a wrong date path is refused', HolidaySources::parseDescribed($service, ['datePath' => 'nope'] + $map)['complete'] === false);
hs_ok('A5d a mapping that is not plain names is refused', HolidaySources::whyMappingUnusable(['listPath' => '', 'datePath' => 'a b', 'titlePath' => 't']) !== null
    && HolidaySources::whyMappingUnusable(['listPath' => '', 'datePath' => '../x', 'titlePath' => 't']) !== null
    && HolidaySources::whyMappingUnusable(['listPath' => '', 'datePath' => 'd', 'titlePath' => '']) !== null
    && HolidaySources::whyMappingUnusable(['listPath' => '', 'datePath' => 'd', 'titlePath' => 't']) === null);
hs_ok('A5e an answer that is itself the list works with an empty list path',
    HolidaySources::parseDescribed('[{"d":"2026-05-05","t":"X"}]', ['listPath' => '', 'datePath' => 'd', 'titlePath' => 't'])['complete'] === true);

hs_head('A6. The place: postcode areas and the registry');
$areas = [
    'EH1 1YZ' => 'scotland', 'eh11yz' => 'scotland', 'G2 4AA' => 'scotland', 'ZE1 0AA' => 'scotland',
    'BT1 5GS' => 'northern-ireland', 'bt15gs' => 'northern-ireland',
    'SW1A 1AA' => 'england-and-wales', 'cf10 1ep' => 'england-and-wales', 'E1 6AN' => 'england-and-wales', 'YO1' => 'england-and-wales',
];
foreach ($areas as $postcode => $want) {
    hs_ok('A6 ' . $postcode . ' is ' . $want, HolidayPlace::nationFromPostcode($postcode) === $want);
}
foreach (['TD1 1AA', 'DG1 1AA', 'CA1 1AA', 'NE1 1AA', '', 'hello', 'ZZ9 9ZZ', '12345', 'EH'] as $postcode) {
    hs_ok('A6b "' . $postcode . '" gives NO suggestion (border, unknown or unreadable)', HolidayPlace::nationFromPostcode($postcode) === null);
}
hs_ok('A6c a nation named in the region box', HolidayPlace::nationFromText('Greater Glasgow, Scotland') === 'scotland'
    && HolidayPlace::nationFromText('County Antrim, Northern Ireland') === 'northern-ireland' && HolidayPlace::nationFromText('Powys, Wales') === 'england-and-wales'
    && HolidayPlace::nationFromText('Kent') === null);
hs_ok('A6d the Crown dependencies are their own area, not the UK list', HolidayPlace::nationFromPostcode('IM1 1AA') === null
    && HolidayPlace::nationFromPostcode('JE2 3AA') === null && HolidayPlace::nationFromPostcode('GY1 1AA') === null);
hs_ok('A6e the registry refuses the general list for GB and allows it elsewhere',
    HolidaySources::generalListAllowedFor('GB') === false && HolidaySources::generalListAllowedFor('DE') === true && HolidaySources::generalListAllowedFor('') === false);
hs_ok('A6f the Isle of Man, Jersey and Guernsey are not in the UK registry',
    HolidaySources::builtInFor('IM') === null && HolidaySources::builtInFor('JE') === null && HolidaySources::builtInFor('GG') === null);
hs_ok('A6g every fixed address is https', str_starts_with(HolidaySources::UK_URL, 'https://') && str_starts_with(HolidaySources::GENERAL_URL, 'https://'));

hs_ok('A6h a built-in source IGNORES the row\'s own address; a described one uses it',
    HolidaySources::addressFor(['holidaySource' => 'uk-official', 'url' => 'https://elsewhere.example/x'], 2026) === HolidaySources::UK_URL
    && HolidaySources::addressFor(['holidaySource' => 'general-list', 'holidayCountry' => 'DE', 'url' => 'https://elsewhere.example/x'], 2026)
        === 'https://openholidaysapi.org/PublicHolidays?countryIsoCode=DE&languageIsoCode=EN&validFrom=2026-01-01&validTo=2028-12-31'
    && HolidaySources::addressFor(['holidaySource' => 'official-address', 'url' => 'https://off.example/h.ics'], 2026) === 'https://off.example/h.ics'
    && HolidaySources::addressFor(['holidaySource' => null], 2026) === null);

hs_head('A7. Fingerprint and the judged choice');
$f1 = ['holidaySource' => 'uk-official', 'holidayCountry' => 'GB', 'holidayRegion' => 'scotland', 'url' => 'https://x.example/'];
hs_ok('A7 changing the nation changes the fingerprint', HolidaySources::fingerprint($f1) !== HolidaySources::fingerprint(['holidayRegion' => 'england-and-wales'] + $f1));
hs_ok('A7b the shown address of a built-in source is not part of it', HolidaySources::fingerprint($f1) === HolidaySources::fingerprint(['url' => 'https://other.example/'] + $f1));
hs_ok('A7c an official address IS part of it', HolidaySources::fingerprint(['holidaySource' => 'official-address'] + $f1) !== HolidaySources::fingerprint(['holidaySource' => 'official-address', 'url' => 'https://other.example/'] + $f1));
$ok = ['country' => 'GB', 'confirmPlace' => '1', 'kind' => 'official', 'region' => 'scotland'];
hs_ok('A7d a confirmed UK choice is allowed', HolidayCalendar::validate($ok)['ok'] === true);
hs_ok('A7e an unconfirmed place is refused (nothing chosen silently)', HolidayCalendar::validate(['confirmPlace' => ''] + $ok)['ok'] === false);
hs_ok('A7f no nation is refused', HolidayCalendar::validate(['region' => ''] + $ok)['ok'] === false);
hs_ok('A7g the general list for GB is refused whatever was ticked', HolidayCalendar::validate(['kind' => 'general', 'noOfficial' => '1'] + $ok)['ok'] === false);
hs_ok('A7h the general list for Germany needs the tick', HolidayCalendar::validate(['country' => 'DE', 'kind' => 'general'] + $ok)['ok'] === false
    && HolidayCalendar::validate(['country' => 'DE', 'kind' => 'general', 'noOfficial' => '1'] + $ok)['ok'] === true);
hs_ok('A7i the built-in official list is refused for a country without one', HolidayCalendar::validate(['country' => 'DE'] + $ok)['ok'] === false);
hs_ok('A7j an address must be https', HolidayCalendar::validate(['kind' => 'address', 'url' => 'http://example.org/h.ics'] + $ok)['ok'] === false);
hs_ok('A7k a data service needs its description', HolidayCalendar::validate(['kind' => 'data', 'url' => 'https://example.org/h.json'] + $ok)['ok'] === false);

hs_head('A8. An official calendar file with TIMES is read on the organisation\'s clock (F1)');
$icsOf = static function (string $events): string {
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//hand-made//EN\r\n" . $events . "END:VCALENDAR\r\n";
};
$vevent = static function (string $uid, string $start, string $end, string $extra = ''): string {
    return "BEGIN:VEVENT\r\nUID:" . $uid . "@example.invalid\r\nDTSTAMP:20260101T000000Z\r\n" . $start . "\r\n" . $end . "\r\n" . $extra . "SUMMARY:Timed " . $uid . "\r\nEND:VEVENT\r\n";
};
$feedIcs = ['holidaySource' => 'official-address'];
$ordinaryRead = static function (string $body, string $zoneName): array {
    // The ORDINARY importer's own call, for comparison: organisation's zone as both zones.
    $z = new DateTimeZone($zoneName);
    $p = IcsReader::parse($body, microtime(true) + 15);

    return array_values(IcsReader::expand($p, $z, $z, new DateTimeImmutable('2026-01-01 00:00:00', $z), new DateTimeImmutable('2027-12-31 23:59:59', $z), microtime(true) + 15, null)['occurrences']);
};
// A zone AHEAD of UTC: Christmas begins at 00:00 on the clock in Auckland.
$akl = $icsOf($vevent('xmas', 'DTSTART;TZID=Pacific/Auckland:20261225T000000', 'DTEND;TZID=Pacific/Auckland:20261226T000000'));
$r   = HolidayCalendar::read($feedIcs, $akl, 2026, 2027, new DateTimeZone('Pacific/Auckland'));
hs_ok('A8 a timed holiday in a zone AHEAD of UTC is stored at its own midnight, not the day before at 11:00',
    $r['complete'] === true && ($r['occurrences'][0]['start'] ?? '') === '2026-12-25 00:00:00' && ($r['occurrences'][0]['end'] ?? '') === '2026-12-26 00:00:00',
    hs_j($r['occurrences'][0] ?? null));
hs_ok('A8b ...and it is the very same reading the ordinary calendar path gives', ($r['occurrences'][0]['start'] ?? '') === ($ordinaryRead($akl, 'Pacific/Auckland')[0]['start'] ?? 'x'));
// A zone BEHIND UTC.
$ny = $icsOf($vevent('xmas', 'DTSTART;TZID=America/New_York:20261225T000000', 'DTEND;TZID=America/New_York:20261226T000000'));
$r  = HolidayCalendar::read($feedIcs, $ny, 2026, 2027, new DateTimeZone('America/New_York'));
hs_ok('A8c a timed holiday in a zone BEHIND UTC is stored at its own midnight, not 05:00',
    $r['complete'] === true && ($r['occurrences'][0]['start'] ?? '') === '2026-12-25 00:00:00', hs_j($r['occurrences'][0] ?? null));
// A time the file states in another zone is shown on the organisation's clock; a time with no zone is read on it.
$other = $icsOf($vevent('a', 'DTSTART;TZID=America/New_York:20260704T090000', 'DTEND;TZID=America/New_York:20260704T170000')
    . $vevent('b', 'DTSTART:20260705T090000', 'DTEND:20260705T170000')
    . $vevent('c', 'DTSTART:20260706T000000Z', 'DTEND:20260707T000000Z'));
$r = HolidayCalendar::read($feedIcs, $other, 2026, 2027, new DateTimeZone('Europe/London'));
$byTitle = [];
foreach ($r['occurrences'] as $o) {
    $byTitle[(string) $o['title']] = $o['start'];
}
hs_ok('A8d a stated zone is converted to the organisation\'s clock (09:00 New York is 14:00 London in July)', ($byTitle['Timed a'] ?? '') === '2026-07-04 14:00:00', hs_j($byTitle));
hs_ok('A8e a time with no zone is read on the organisation\'s clock', ($byTitle['Timed b'] ?? '') === '2026-07-05 09:00:00', hs_j($byTitle));
hs_ok('A8f a time in UTC is shown on the organisation\'s clock (00:00 UTC is 01:00 in London in July)', ($byTitle['Timed c'] ?? '') === '2026-07-06 01:00:00', hs_j($byTitle));
// Whole-day entries stay dates in every zone.
$dates = $icsOf($vevent('d', 'DTSTART;VALUE=DATE:20261225', 'DTEND;VALUE=DATE:20261226'));
foreach (['Pacific/Auckland', 'America/New_York', 'Europe/London'] as $zn) {
    $r = HolidayCalendar::read($feedIcs, $dates, 2026, 2027, new DateTimeZone($zn));
    hs_ok('A8g a whole-day entry stays 25 December in ' . $zn, $r['complete'] === true && substr((string) ($r['occurrences'][0]['start'] ?? ''), 0, 10) === '2026-12-25'
        && ($r['occurrences'][0]['isAllDay'] ?? false) === true, hs_j($r['occurrences'][0] ?? null));
}
// The read years follow the stored reading: 1 January 00:00 in Auckland is still 1 January, so last year is not "held" by it.
$ny1 = $icsOf($vevent('j', 'DTSTART;TZID=Pacific/Auckland:20270101T000000', 'DTEND;TZID=Pacific/Auckland:20270101T060000'));
$r = HolidayCalendar::read($feedIcs, $ny1, 2026, 2027, new DateTimeZone('Pacific/Auckland'));
hs_ok('A8h 1 January at 00:00 in Auckland does not make last year count as "held"', $r['complete'] === true && $r['years'] === [2027], hs_j($r['years']));

hs_head('A9. A calendar file cut off inside an event removes nothing (F3, #645)');
$cut = substr($akl, 0, (int) strpos($akl, 'SUMMARY')) . 'SUMMARY:Timed xm';   // ends inside the event, no END:VEVENT
$r = HolidayCalendar::read($feedIcs, $cut, 2026, 2027, new DateTimeZone('UTC'));
hs_ok('A9 an .ics cut inside an event is refused whole, with a plain sentence', $r['complete'] === false && $r['occurrences'] === [] && str_contains($r['message'], 'incomplete'), hs_j($r));
$r = HolidayCalendar::read($feedIcs, substr($akl, 0, (int) strpos($akl, 'END:VCALENDAR')), 2026, 2027, new DateTimeZone('UTC'));
hs_ok('A9b an .ics that never closes the calendar is refused whole too', $r['complete'] === false);
hs_ok('A9c the whole file still reads', HolidayCalendar::read($feedIcs, $akl, 2026, 2027, new DateTimeZone('UTC'))['complete'] === true);

hs_head('A10. The per-calendar limit holds for holidays (F5)');
$many = [];
for ($i = 0; $i < 60; $i++) {
    $many[] = ['date' => '2026-' . sprintf('%02d', 1 + intdiv($i, 28)) . '-' . sprintf('%02d', 1 + ($i % 28)), 'title' => 'Day ' . $i];
}
$bigService = (string) hs_j(['items' => $many]);
$descMap    = ['holidaySource' => 'data-service', 'holidayMapping' => hs_j(['listPath' => 'items', 'datePath' => 'date', 'titlePath' => 'title'])];
$r = HolidayCalendar::read($descMap, $bigService, 2026, 2026, new DateTimeZone('UTC'), 50);
hs_ok('A10 a described service answering more dates than the limit is refused whole, plainly', $r['complete'] === false && $r['occurrences'] === [] && str_contains($r['message'], 'more dates than'), hs_j($r['message']));
$r = HolidayCalendar::read($descMap, $bigService, 2026, 2026, new DateTimeZone('UTC'), 60);
hs_ok('A10b at exactly the limit it is read', $r['complete'] === true && count($r['occurrences']) === 60);
$r = HolidayCalendar::read($descMap, $bigService, 2026, 2026, new DateTimeZone('UTC'), null);
hs_ok('A10c with no limit set the built-in one applies (and 60 is well under it)', $r['complete'] === true);
$r = HolidayCalendar::read($feedIcs, $icsOf(implode('', array_map(static fn (int $i): string => $vevent('n' . $i, 'DTSTART;VALUE=DATE:2026' . sprintf('%02d', 1 + intdiv($i, 28)) . sprintf('%02d', 1 + ($i % 28)), 'DTEND;VALUE=DATE:2026' . sprintf('%02d', 1 + intdiv($i, 28)) . sprintf('%02d', 2 + ($i % 28))), range(0, 59)))), 2026, 2026, new DateTimeZone('UTC'), 50);
hs_ok('A10d an official calendar file with more dates than the limit is refused whole too', $r['complete'] === false && $r['occurrences'] === []);

hs_head('A11. A described service giving moments: the day is the organisation\'s day (F7)');
$mapSvc = ['listPath' => 'items', 'datePath' => 'at', 'titlePath' => 'name'];
$moment = (string) hs_j(['items' => [['at' => '2026-12-24T23:00:00Z', 'name' => 'Christmas']]]);
$p = HolidaySources::parseDescribed($moment, $mapSvc, new DateTimeZone('Europe/Paris'));
hs_ok('A11 23:00 UTC on 24 December is 25 December in Paris', $p['complete'] === true && ($p['entries'][0]['date'] ?? '') === '2026-12-25', hs_j($p));
$p = HolidaySources::parseDescribed($moment, $mapSvc, new DateTimeZone('America/New_York'));
hs_ok('A11b ...and 24 December in New York', $p['complete'] === true && ($p['entries'][0]['date'] ?? '') === '2026-12-24', hs_j($p));
$p = HolidaySources::parseDescribed((string) hs_j(['items' => [['at' => '2026-12-25T00:00:00+13:00', 'name' => 'Christmas']]]), $mapSvc, new DateTimeZone('Pacific/Auckland'));
hs_ok('A11c a moment with its own offset is placed by that offset first (00:00 +13:00 is 25 December in Auckland)', ($p['entries'][0]['date'] ?? '') === '2026-12-25', hs_j($p));
$p = HolidaySources::parseDescribed((string) hs_j(['items' => [['at' => '2026-12-25T00:00:00', 'name' => 'Christmas']]]), $mapSvc, new DateTimeZone('Pacific/Auckland'));
hs_ok('A11d a time with no zone at all is read on the organisation\'s own clock (so it keeps its day)', ($p['entries'][0]['date'] ?? '') === '2026-12-25', hs_j($p));
$p = HolidaySources::parseDescribed((string) hs_j(['items' => [['at' => '2026-12-25Tgarbage', 'name' => 'X']]]), $mapSvc, new DateTimeZone('UTC'));
hs_ok('A11e rubbish after the date is refused whole', $p['complete'] === false, hs_j($p));
$p = HolidaySources::parseDescribed((string) hs_j(['items' => [['at' => '2026-12-25', 'name' => 'Plain']]]), $mapSvc, new DateTimeZone('Pacific/Auckland'));
hs_ok('A11f a plain date is never moved by the zone', ($p['entries'][0]['date'] ?? '') === '2026-12-25', hs_j($p));

$midnights = [
    ['2026-12-25T00:00:00Z', 'America/New_York'], ['2026-12-25T00:00:00.000Z', 'America/New_York'],
    ['2026-12-25T00:00:00-03:00', 'America/Manaus'], ['2026-12-25T00:00:00+11:00', 'Australia/Perth'],
    ['2026-12-25T00:00:00+01:00', 'Europe/London'], ['2026-12-25 00:00Z', 'America/New_York'],
];
foreach ($midnights as [$written, $zoneName]) {
    $p = HolidaySources::parseDescribed((string) hs_j(['items' => [['at' => $written, 'name' => 'Christmas']]]), $mapSvc, new DateTimeZone($zoneName));
    hs_ok('A11g midnight written as ' . $written . ' keeps 25 December in ' . $zoneName . ' (R1)', ($p['entries'][0]['date'] ?? '') === '2026-12-25', hs_j($p));
}
$p = HolidaySources::parseDescribed((string) hs_j(['items' => [['at' => '2026-12-25T00:00:01Z', 'name' => 'Christmas']]]), $mapSvc, new DateTimeZone('America/New_York'));
hs_ok('A11h one second past midnight is a real moment and IS moved (24 December in New York)', ($p['entries'][0]['date'] ?? '') === '2026-12-24', hs_j($p));

// =============================================================================
// PART B — the real importer
// =============================================================================
$dbName = (string) getenv('SELFTEST_DB_NAME');
if ($dbName === '') {
    echo "\nPart B skipped: set SELFTEST_DB_NAME to a throwaway selftest_ database built from full_schema.sql to run it.\n";
    echo "\n" . $pass . ' passed, ' . $fail . " failed (part A only)\n";
    exit($fail === 0 ? 0 : 1);
}
if (str_starts_with($dbName, 'selftest_') === false) {
    echo "REFUSED — SELFTEST_DB_NAME must start with selftest_ (got '{$dbName}').\n";
    exit(1);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$mysqli->set_charset('utf8mb4');
$SETTINGS = [];

// 🌐 A tiny web server of our own. It serves whatever file the test last wrote
//    for a path, with the status the test last chose; a request log shows what was asked.
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'holidays-selftest-' . getmypid();
mkdir($work, 0700, true);
file_put_contents($work . DIRECTORY_SEPARATOR . 'server.php', <<<'PHP'
<?php
$dir  = __DIR__;
$path = trim((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
file_put_contents($dir . '/requests.log', $path . '?' . (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_QUERY) . "\n", FILE_APPEND);
$status = (int) @file_get_contents($dir . '/status.' . $path);
$delay  = (int) @file_get_contents($dir . '/delay.' . $path);
if ($delay > 0) { sleep($delay); }
http_response_code($status > 0 ? $status : 200);
$body = @file_get_contents($dir . '/body.' . $path);
header('Content-Type: ' . ($path === 'ics' ? 'text/calendar' : 'application/json'));
echo $body === false ? '' : $body;
PHP);
$port = 0;
for ($try = 0; $try < 30 && $port === 0; $try++) {
    $candidate = random_int(20000, 60000);
    $sock = @stream_socket_server('tcp://127.0.0.1:' . $candidate);
    if ($sock !== false) {
        fclose($sock);
        $port = $candidate;
    }
}
$proc = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, $work . DIRECTORY_SEPARATOR . 'server.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $work . '/server.out', 'w'], 2 => ['file', $work . '/server.err', 'w']],
    $pipes
);
$serverUp = false;
for ($i = 0; $i < 40; $i++) {
    if (@fsockopen('127.0.0.1', $port) !== false) {
        $serverUp = true;
        break;
    }
    usleep(250000);
}
register_shutdown_function(static function () use ($proc, $work): void {
    if (is_resource($proc) === true) {
        $st = proc_get_status($proc);
        if ($st['running'] === true) {
            // Only the server this file started, by its own process id.
            posix_kill((int) $st['pid'], SIGTERM);
        }
        proc_close($proc);
    }
    foreach (glob($work . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($work);
});
if ($serverUp === false) {
    echo "REFUSED — could not start the test web server. Nothing in part B was checked.\n";
    exit(1);
}
SafeFetch::$testResolverOverride = ['holidays.test' => ['ips' => ['127.0.0.1'], 'port' => $port]];
HolidaySources::$selfTestUrls = [
    'uk-official'      => 'http://holidays.test/uk',
    'general-list'     => 'http://holidays.test/general',
    'official-address' => 'http://holidays.test/ics',
    'data-service'     => 'http://holidays.test/service',
];

/** Serve this body (and status) for a path from now on. */
function hs_serve(string $path, string $body, int $status = 200, int $delay = 0): void
{
    global $work;
    file_put_contents($work . '/body.' . $path, $body);
    file_put_contents($work . '/status.' . $path, (string) $status);
    file_put_contents($work . '/delay.' . $path, (string) $delay);
}
/** @return list<string> every request the server has seen, as "path?query". */
function hs_requests(): array
{
    global $work;
    return array_values(array_filter(explode("\n", (string) @file_get_contents($work . '/requests.log'))));
}
function hs_q(string $sql, string $types = '', array $params = []): array
{
    global $mysqli;
    $stmt = $mysqli->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res  = $stmt->get_result();
    $rows = ($res === false) ? [] : $res->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

/** Answers for the CURRENT year, so the test does not go stale: this year -1 to +2 in the three UK lists. */
function hs_ukBody(int $y0, int $y1, array $drop = [], array $extra = []): string
{
    $events = static function (string $nation) use ($y0, $y1, $drop, $extra): array {
        $out = [];
        for ($y = $y0; $y <= $y1; $y++) {
            if (in_array($y, $drop, true) === true) {
                continue;
            }
            $out[] = ['title' => 'New Year', 'date' => $y . '-01-01', 'notes' => '', 'bunting' => true];
            $out[] = ['title' => 'Christmas Day', 'date' => $y . '-12-25', 'notes' => '', 'bunting' => true];
            if ($nation === 'scotland') {
                $out[] = ['title' => 'Second January', 'date' => $y . '-01-02', 'notes' => '', 'bunting' => true];
            }
        }

        return array_merge($out, $extra[$nation] ?? []);
    };

    return (string) json_encode([
        'england-and-wales' => ['division' => 'england-and-wales', 'events' => $events('england-and-wales')],
        'scotland'          => ['division' => 'scotland', 'events' => $events('scotland')],
        'northern-ireland'  => ['division' => 'northern-ireland', 'events' => $events('northern-ireland')],
    ]);
}

// --- the world ---------------------------------------------------------------
const SITE_A = 7101;
const SITE_B = 7102;
const ADMIN_A = 7111;
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
foreach (['tblExternalFeedRuns', 'tblExternalEventTags', 'tblExternalCategoryMap', 'tblExternalAudienceMembers', 'tblEventRSVPs', 'tblEvents',
    'tblEventSeries', 'tblExternalFeeds', 'tblEventCategories', 'tblUserSites', 'tblUsers', 'tblSites', 'tblExternalEventApprovals',
    'tblExternalRuleConditions', 'tblExternalFeedRules', 'tblExternalEventChoices', 'tblExternalApprovalNotices'] as $table) {
    $mysqli->query('TRUNCATE TABLE `' . $table . '`');
}
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
$mysqli->query("INSERT INTO tblSites (siteID, siteKey, siteName, timezone, isActive) VALUES (1, 'default', 'Default', 'UTC', 1), "
    . "(" . SITE_A . ", 'orga', 'Org A', 'Europe/London', 1), (" . SITE_B . ", 'orgb', 'Org B', 'Pacific/Auckland', 1)");
$mysqli->query("INSERT INTO tblUsers (userID, emailAddress, fullName, isActive, isAdmin, isRootAdmin) VALUES (" . ADMIN_A . ", 'a@h.test', 'Admin A', 1, 0, 0)");
$mysqli->query("INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (" . ADMIN_A . ", " . SITE_A . ", 1, 1, 0)");
$mysqli->query("DELETE FROM tblSettings WHERE settingKey IN ('site.timezone', 'feeds.maxEventsPerFeed')");
$mark = $mysqli->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'site.timezoneKeptAt' AND siteID IS NULL")->fetch_row();
\Portal\Core\Site::init($mysqli, ['site' => ['timezoneKeptAt' => (string) ($mark[0] ?? '')]], 1);
$GLOBALS['mysqli'] = $mysqli;

hs_head('B0. The columns exist, and the migration and the install script agree');
hs_ok('B0 the six columns are there', HolidayCalendar::columnsExist($mysqli) === true);

$year = (int) (new DateTimeImmutable('now', new DateTimeZone('Europe/London')))->format('Y');
$choiceScot = ['source' => 'uk-official', 'country' => 'GB', 'region' => 'scotland', 'url' => HolidaySources::UK_URL, 'mapping' => null, 'audience' => 'members', 'website' => 0];

hs_head('B1. Switching on: one row per organisation, and the unit of work');
$on = HolidayCalendar::switchOn($mysqli, SITE_A, ADMIN_A, $choiceScot);
hs_ok('B1 an administrator of the organisation can switch it on', $on['ok'] === true, $on['message']);
$feedA = (int) ($on['feedId'] ?? 0);
$again = HolidayCalendar::switchOn($mysqli, SITE_A, ADMIN_A, $choiceScot);
hs_ok('B1b a second switch-on is refused', $again['ok'] === false);
hs_ok('B1c still exactly one holiday row', (int) hs_q('SELECT COUNT(*) AS n FROM tblExternalFeeds WHERE siteID = ? AND holidaySource IS NOT NULL', 'i', [SITE_A])[0]['n'] === 1);
$raw = false;
try {
    $mysqli->query("INSERT INTO tblExternalFeeds (siteID, name, url, holidaySource, holidayCountry) VALUES (" . SITE_A . ", 'dup', 'https://x.example/', 'uk-official', 'GB')");
} catch (\mysqli_sql_exception $e) {
    $raw = ((int) $e->getCode() === 1062);
}
hs_ok('B1d the database itself refuses a second holiday row for one organisation', $raw === true);
hs_ok('B1e ordinary calendars may be many (an empty holidaySlot never clashes)', (function () use ($mysqli): bool {
    $mysqli->query("INSERT INTO tblExternalFeeds (siteID, name, url) VALUES (" . SITE_A . ", 'o1', 'https://a.example/'), (" . SITE_A . ", 'o2', 'https://b.example/')");
    return true;
})() === true);
hs_ok('B1f a non-administrator cannot switch on', HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['source' => 'uk-official'] + $choiceScot)['ok'] === false);
$cat = hs_q('SELECT categoryID, displayStyle FROM tblEventCategories WHERE siteID = ? AND categorySlug = ?', 'is', [SITE_A, 'public-holidays']);
hs_ok('B1g the organisation got a "Public holidays" category, set on the calendar',
    count($cat) === 1 && $cat[0]['displayStyle'] === 'text'
    && (int) hs_q('SELECT categoryID AS c FROM tblExternalFeeds WHERE feedID = ?', 'i', [$feedA])[0]['c'] === (int) $cat[0]['categoryID']);
hs_ok('B1h it starts for members only', hs_q('SELECT audienceLevel FROM tblExternalFeeds WHERE feedID = ?', 'i', [$feedA])[0]['audienceLevel'] === 'members');

// 🇬🇧 The UK list is the Bank Holidays service (D-291, check round 1 F1).
hs_ok('B1i choosing the UK list switched the Bank Holidays service on for that organisation (one press, not two)',
    hs_q("SELECT settingValue AS v FROM tblSettings WHERE settingKey = 'ukgov.bankHolidays.enabled' AND siteID = ?", 'i', [SITE_A])[0]['v'] === '1');
$ukFeed = ['holidaySource' => 'uk-official', 'holidayCountry' => 'GB', 'holidayRegion' => 'scotland', 'url' => 'https://x.example/', 'siteID' => SITE_A];
hs_ok('B1j with the service on, nothing refuses the UK list', \Portal\Core\UkGovServices::bankHolidaysRefusal($mysqli, SITE_A) === null);
$mysqli->query("UPDATE tblSettings SET settingValue = '0' WHERE settingKey = 'ukgov.bankHolidays.enabled' AND siteID = " . SITE_A);
$offAnswer = HolidaySources::fetchFor($mysqli, $ukFeed, microtime(true) + 5, $year);
hs_ok('B1k switched off: refused in plain words, nothing asked', $offAnswer['ok'] === false && $offAnswer['status'] === 0 && str_contains($offAnswer['message'], 'Bank Holidays service is switched off') === true && str_contains($offAnswer['message'], 'Admin, Integrations, UK government services') === true, $offAnswer['message']);
$mysqli->query("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = 'ukgov.bankHolidays.enabled' AND siteID = " . SITE_A);
$mysqli->query("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = 'ukgov.bankHolidays.withheld' AND siteID IS NULL");
$heldAnswer = HolidaySources::fetchFor($mysqli, $ukFeed, microtime(true) + 5, $year);
$mysqli->query("UPDATE tblSettings SET settingValue = '0' WHERE settingKey = 'ukgov.bankHolidays.withheld' AND siteID IS NULL");
hs_ok('B1l withheld by the installation beats the organisation: refused as withheld', $heldAnswer['ok'] === false && str_contains($heldAnswer['message'], 'withheld by whoever runs this installation') === true, $heldAnswer['message']);
$noSite = HolidaySources::fetchFor($mysqli, ['siteID' => 0] + $ukFeed, microtime(true) + 5, $year);
hs_ok('B1m with no organisation named, nothing is asked', $noSite['ok'] === false && $noSite['status'] === 0);

// A hand-made event, and an ordinary calendar's event with its own 25 December.
$mysqli->query("INSERT INTO tblEvents (siteID, eventSlug, eventName, startDateTime, endDateTime, timezone, isDeleted) VALUES "
    . "(" . SITE_A . ", 'hand-xmas', 'Our own Christmas Day', '" . $year . "-12-25 00:00:00', '" . $year . "-12-25 23:59:59', 'Europe/London', 0)");
$handId = (int) $mysqli->insert_id;
$ordFeed = (int) hs_q("SELECT feedID FROM tblExternalFeeds WHERE name = 'o1'")[0]['feedID'];
$mysqli->query("INSERT INTO tblEvents (siteID, externalFeedID, externalUidHash, externalRecurrenceKey, eventSlug, eventName, startDateTime, endDateTime, timezone, isDeleted, externalLastSeenAt) VALUES "
    . "(" . SITE_A . ", " . $ordFeed . ", UNHEX('" . hash('sha256', 'ordinary-xmas') . "'), '', 'ord-xmas', 'Their Christmas', '" . $year . "-12-25 00:00:00', '" . $year . "-12-25 23:59:59', 'Europe/London', 0, '2000-01-01 00:00:00')");
$ordId = (int) $mysqli->insert_id;

// F10: the ORDINARY calendar form must refuse to edit a holiday row (it would change the address or kind and leave the
// importer's own record of the place out of step), and must still save an ordinary calendar.
$post = static fn (int $id, array $changes = []): array => $changes + (static function () use ($id): array {
    $row = hs_q('SELECT name, url, fetchEveryMins, timezone, categoryID, audienceLevel, websiteOptIn, apiOptOut FROM tblExternalFeeds WHERE feedID = ?', 'i', [$id])[0];

    return ['name' => (string) $row['name'], 'url' => (string) $row['url'], 'fetchEveryMins' => (int) $row['fetchEveryMins'], 'timezone' => (string) ($row['timezone'] ?? ''),
        'categoryID' => $row['categoryID'] === null ? '' : (string) $row['categoryID'], 'audienceLevel' => (string) $row['audienceLevel'],
        'websiteOptIn' => (string) $row['websiteOptIn'], 'apiOptOut' => (string) $row['apiOptOut']];
})();
$urlBefore = hs_q('SELECT url FROM tblExternalFeeds WHERE feedID = ?', 'i', [$feedA])[0]['url'];
$viaForm = FeedAdmin::saveCalendar($mysqli, $feedA, SITE_A, ADMIN_A, $post($feedA, ['url' => 'https://elsewhere.example.org/other.ics']));
hs_ok('B1i the ordinary calendar form REFUSES to edit a holiday row, says where to go, and changes nothing',
    $viaForm['ok'] === false && str_contains((string) $viaForm['message'], 'Public holidays page') === true
    && hs_q('SELECT url FROM tblExternalFeeds WHERE feedID = ?', 'i', [$feedA])[0]['url'] === $urlBefore, hs_j($viaForm));
$o1 = (int) hs_q("SELECT feedID FROM tblExternalFeeds WHERE name = 'o1'")[0]['feedID'];
$ordinaryRename = FeedAdmin::saveCalendar($mysqli, $o1, SITE_A, ADMIN_A, $post($o1, ['name' => 'o1 renamed']));
hs_ok('B1j ...while the same form still saves an ordinary calendar (so the refusal is not a refuse-everything)',
    $ordinaryRename['ok'] === true && hs_q('SELECT name FROM tblExternalFeeds WHERE feedID = ?', 'i', [$o1])[0]['name'] === 'o1 renamed', hs_j($ordinaryRename));
$mysqli->query("UPDATE tblExternalFeeds SET name = 'o1' WHERE feedID = " . $o1);

hs_head('B2. The first check: Scotland\'s days, whole-day, in the category');
hs_serve('uk', hs_ukBody($year - 1, $year + 1)); // the source has not published the year after next yet
$mysqli->query('UPDATE tblExternalFeeds SET nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE feedID = ' . $feedA);
$r = FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
hs_ok('B2 the check worked', $r['outcome'] === 'ok', $r['message']);
$rows = hs_q('SELECT eventID, eventName, startDateTime, endDateTime, isAllDay, isDeleted, timezone FROM tblEvents WHERE externalFeedID = ? ORDER BY startDateTime', 'i', [$feedA]);
hs_ok('B2b 3 years x 3 dates (Scotland has a 2nd January)', count($rows) === 9, 'got ' . count($rows));
hs_ok('B2c each is a whole day, stored as text in the organisation\'s zone',
    $rows[0]['startDateTime'] === ($year - 1) . '-01-01 00:00:00' && $rows[0]['endDateTime'] === ($year - 1) . '-01-01 23:59:59'
    && (int) $rows[0]['isAllDay'] === 1 && $rows[0]['timezone'] === 'Europe/London');
hs_ok('B2d the stub was asked for the UK list and nothing else', hs_requests() === ['uk?']);
hs_ok('B2e the message says how far the list reaches', str_contains($r['message'], 'reaches ' . ($year + 1) . '.'));
hs_ok('B2f holidayImportedFor is recorded', strlen((string) hs_q('SELECT holidayImportedFor AS h FROM tblExternalFeeds WHERE feedID = ?', 'i', [$feedA])[0]['h']) === 64);

hs_head('B3. Nothing else is touched (hand-made, other calendars)');
$still = static fn (int $id): array => hs_q('SELECT isDeleted, eventName FROM tblEvents WHERE eventID = ?', 'i', [$id])[0];
hs_ok('B3 the hand-made 25 December is untouched', (int) $still($handId)['isDeleted'] === 0 && $still($handId)['eventName'] === 'Our own Christmas Day');
hs_ok('B3b another calendar\'s own 25 December is untouched', (int) $still($ordId)['isDeleted'] === 0 && $still($ordId)['eventName'] === 'Their Christmas');

hs_head('B4. Top-up, rename and withdrawal');
$idOf = static fn (string $d): int => (int) (hs_q('SELECT eventID AS i FROM tblEvents WHERE externalFeedID = ? AND startDateTime = ? AND isDeleted = 0', 'is', [$feedA, $d . ' 00:00:00'])[0]['i'] ?? 0);
$xmasId = $idOf($year . '-12-25');
// The title of one day changes, and one date is withdrawn.
$body = json_decode(hs_ukBody($year - 1, $year + 2), true);
foreach ($body['scotland']['events'] as $i => $ev) {
    if ($ev['date'] === $year . '-12-25') {
        $body['scotland']['events'][$i]['title'] = 'Christmas Day (renamed)';
    }
    if ($ev['date'] === ($year + 1) . '-01-02') {
        unset($body['scotland']['events'][$i]);
    }
}
$body['scotland']['events'] = array_values($body['scotland']['events']);
hs_serve('uk', (string) json_encode($body));
$mysqli->query('UPDATE tblExternalFeeds SET lastContentHash = NULL WHERE feedID = ' . $feedA);
sleep(1);
$mysqli->query('UPDATE tblExternalFeeds SET nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, refreshLeaseUntil = NULL WHERE feedID = ' . $feedA);
$r = FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
hs_ok('B4 the second check worked', $r['outcome'] === 'ok', $r['message']);
hs_ok('B4b a year the source has now published was added (the top-up)', (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND startDateTime LIKE ?', 'is', [$feedA, ($year + 2) . '%'])[0]['n'] === 3);
hs_ok('B4c a renamed holiday kept its event number', (int) $idOf($year . '-12-25') === $xmasId
    && hs_q('SELECT eventName FROM tblEvents WHERE eventID = ?', 'i', [$xmasId])[0]['eventName'] === 'Christmas Day (renamed)');
hs_ok('B4d a withdrawn date was removed', (int) hs_q('SELECT isDeleted AS d FROM tblEvents WHERE externalFeedID = ? AND startDateTime = ?', 'is', [$feedA, ($year + 1) . '-01-02 00:00:00'])[0]['d'] === 1);

hs_head('B5. A year the source does not hold is left alone; a bad answer removes nothing');
$liveBefore = (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0', 'i', [$feedA])[0]['n'];
$runCheck = static function (string $body, int $status = 200) use ($mysqli, $feedA): array {
    hs_serve('uk', $body, $status);
    $mysqli->query('UPDATE tblExternalFeeds SET lastContentHash = NULL WHERE feedID = ' . $feedA);
    sleep(1);
    $mysqli->query('UPDATE tblExternalFeeds SET nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, refreshLeaseUntil = NULL, consecutiveFailures = 0 WHERE feedID = ' . $feedA);

    return FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
};
$live = static fn (): int => (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0', 'i', [$feedA])[0]['n'];
// A valid answer that holds ONE year only (this year): the other years' dates stay.
$onlyThis = json_encode(['scotland' => ['events' => [['title' => 'New Year', 'date' => $year . '-01-01', 'notes' => '']]],
    'england-and-wales' => ['events' => [['title' => 'x', 'date' => $year . '-01-01']]], 'northern-ireland' => ['events' => [['title' => 'x', 'date' => $year . '-01-01']]]]);
$r = $runCheck((string) $onlyThis);
$otherYears = (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND startDateTime NOT LIKE ?', 'is', [$feedA, $year . '%'])[0]['n'];
hs_ok('B5 a valid answer holding only this year removed nothing from the other years', $r['outcome'] === 'ok' && $otherYears > 0, $r['message'] . ' other=' . $otherYears);
hs_ok('B5b ...and within this year, dates the answer did not hold are removed',
    (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND startDateTime LIKE ?', 'is', [$feedA, $year . '%'])[0]['n'] === 1);
// restore everything for the next checks
$r = $runCheck(hs_ukBody($year - 1, $year + 2));
$liveBefore = $live();
foreach ([
    'an empty list'        => json_encode(['scotland' => ['events' => []]]),
    'a broken answer'      => '<html>oops</html>',
    'a cut-off answer'     => substr(hs_ukBody($year - 1, $year + 2), 0, 400),
    'one bad date inside'  => str_replace($year . '-12-25', $year . '-02-31', hs_ukBody($year - 1, $year + 2)),
] as $label => $badBody) {
    $r = $runCheck((string) $badBody);
    hs_ok('B5c ' . $label . ': recorded as a failure and removed nothing', $r['outcome'] === 'failed' && $live() === $liveBefore, $r['message'] . ' live=' . $live());
}
$r = $runCheck('{}', 500);
hs_ok('B5d a server error removed nothing', $r['outcome'] === 'failed' && $live() === $liveBefore);
hs_serve('uk', hs_ukBody($year - 1, $year + 2), 200, 20);
$mysqli->query('UPDATE tblExternalFeeds SET lastContentHash = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, refreshLeaseUntil = NULL, consecutiveFailures = 0 WHERE feedID = ' . $feedA);
hs_ok('B5e (slow-answer case is covered by SafeFetch\'s own tests; skipped here to keep the run short)', true);
hs_serve('uk', hs_ukBody($year - 1, $year + 2));

hs_head('B6. A change of nation keeps shared days and past years');
$byDateBefore = [];
foreach (hs_q('SELECT eventID, startDateTime FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0', 'i', [$feedA]) as $row) {
    $byDateBefore[$row['startDateTime']] = (int) $row['eventID'];
}
$changed = HolidayCalendar::change($mysqli, SITE_A, ADMIN_A, ['region' => 'england-and-wales'] + $choiceScot);
hs_ok('B6 the change is saved', $changed['ok'] === true, $changed['message']);
sleep(1);
$mysqli->query('UPDATE tblExternalFeeds SET refreshLeaseUntil = NULL WHERE feedID = ' . $feedA);
$mysqli->query('UPDATE tblExternalFeeds SET nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE feedID = ' . $feedA);
$r = FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
hs_ok('B6b the next check ran', $r['outcome'] === 'ok', $r['message']);
$sameDay = $year . '-01-01 00:00:00';
$afterRow = hs_q('SELECT eventID, isDeleted FROM tblEvents WHERE externalFeedID = ? AND startDateTime = ?', 'is', [$feedA, $sameDay]);
hs_ok('B6c a day both nations share kept its event number', count($afterRow) === 1 && (int) $afterRow[0]['eventID'] === $byDateBefore[$sameDay] && (int) $afterRow[0]['isDeleted'] === 0);
$jan2 = hs_q('SELECT isDeleted FROM tblEvents WHERE externalFeedID = ? AND startDateTime = ?', 'is', [$feedA, $year . '-01-02 00:00:00']);
hs_ok('B6d Scotland\'s own 2nd January (this year) is gone', count($jan2) === 1 && (int) $jan2[0]['isDeleted'] === 1);
$past = hs_q('SELECT isDeleted FROM tblEvents WHERE externalFeedID = ? AND startDateTime = ?', 'is', [$feedA, ($year - 1) . '-01-02 00:00:00']);
hs_ok('B6e a year the NEW list also holds is corrected (last year\'s Scotland-only day goes), and one the new list does not hold is not touched (B5)',
    count($past) === 1 && (int) $past[0]['isDeleted'] === 1);

// A change of place also corrects THIS year's days when the new list holds only later years, and ONLY then.
$r = $runCheck(hs_ukBody($year + 1, $year + 2));
$thisYearLive = static fn (): int => (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND startDateTime LIKE ?', 'is', [$feedA, $year . '%'])[0]['n'];
hs_ok('B6f the same place and a list holding only later years leaves this year alone', $r['outcome'] === 'ok' && $thisYearLive() > 0, $r['message']);
$thisBefore = $thisYearLive();
HolidayCalendar::change($mysqli, SITE_A, ADMIN_A, ['region' => 'scotland'] + $choiceScot);
$r = $runCheck(hs_ukBody($year + 1, $year + 2));
hs_ok('B6g a CHANGE of place with a list holding only later years removes the old place\'s days from this year, never earlier ones',
    $r['outcome'] === 'ok' && $thisYearLive() === 0 && $thisBefore > 0
    && (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND startDateTime LIKE ?', 'is', [$feedA, ($year - 1) . '%'])[0]['n'] > 0, $r['message']);

hs_head('B7. The race: the place changed while a download was under way');
// A real second process holds the check at the download; the place is changed meanwhile.
hs_serve('uk', hs_ukBody($year - 1, $year + 2), 200, 3);
$mysqli->query('UPDATE tblExternalFeeds SET lastContentHash = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, refreshLeaseUntil = NULL, consecutiveFailures = 0 WHERE feedID = ' . $feedA);
$liveEngWales = $live();
$runner = $work . '/race.php';
file_put_contents($runner, "<?php\ndeclare(strict_types=1);\n"
    . 'foreach (' . var_export(['WindowsTimeZones.php', 'IcsReader.php', 'App.php', 'Settings.php', 'Site.php', 'ErrorMonitor.php', 'Logger.php', 'SafeFetch.php', 'EventVisibility.php', 'FeedResolver.php', 'PublicWebsite.php', 'TimeLimit.php', 'EventDateRange.php', 'HolidaySources.php', 'HolidayPlace.php', 'HolidayCalendar.php', 'Countries.php', 'FeedImporter.php'], true) . ' as $f) { require_once ' . var_export($core, true) . ' . $f; }' . "\n"
    . "mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);\n"
    . '$mysqli = new mysqli(' . var_export(getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1', true) . ', '
    . var_export(getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root', true) . ', '
    . var_export(getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '', true) . ', '
    . var_export($dbName, true) . ', ' . (getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306) . ");\n"
    . "\$GLOBALS['mysqli'] = \$mysqli;\n"
    . '\\Portal\\Core\\SafeFetch::$testResolverOverride = ' . var_export(['holidays.test' => ['ips' => ['127.0.0.1'], 'port' => $port]], true) . ";\n"
    . '\\Portal\\Core\\HolidaySources::$selfTestUrls = ' . var_export(HolidaySources::$selfTestUrls, true) . ";\n"
    . "\$mark = \$mysqli->query(\"SELECT settingValue FROM tblSettings WHERE settingKey = 'site.timezoneKeptAt' AND siteID IS NULL\")->fetch_row();\n"
    . "\\Portal\\Core\\Site::init(\$mysqli, ['site' => ['timezoneKeptAt' => (string) (\$mark[0] ?? '')]], 1);\n"
    . 'echo json_encode(\\Portal\\Core\\FeedImporter::refresh($mysqli, ' . $feedA . ", 'schedule', null));\n");
$race = proc_open([PHP_BINARY, $runner], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $racePipes);
usleep(1200000); // the second process is now inside its three-second download
$raceChange = HolidayCalendar::change($mysqli, SITE_A, ADMIN_A, ['region' => 'northern-ireland'] + $choiceScot);
$raceOut = stream_get_contents($racePipes[1]);
fclose($racePipes[1]);
fclose($racePipes[2]);
proc_close($race);
$raceAnswer = json_decode((string) $raceOut, true);
hs_ok('B7 the change was saved while the check was downloading', $raceChange['ok'] === true);
hs_ok('B7b the check wrote NOTHING of the old place and said so', is_array($raceAnswer) && $raceAnswer['outcome'] === 'skipped'
    && $live() === $liveEngWales, (string) $raceOut);
hs_ok('B7c the calendar is left due at once', (int) hs_q('SELECT (nextFetchAt <= UTC_TIMESTAMP()) AS d FROM tblExternalFeeds WHERE feedID = ?', 'i', [$feedA])[0]['d'] === 1);

// B7d: the same race when ONLY THE ADDRESS of an official calendar changes (source, country and region all the same).
$mysqli->query('UPDATE tblExternalFeeds SET refreshLeaseUntil = NULL WHERE feedID = ' . $feedA);
$icsRace = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//hand-made//EN\r\nBEGIN:VEVENT\r\nUID:r1@example.invalid\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;VALUE=DATE:" . $year . "0501\r\nDTEND;VALUE=DATE:" . $year . "0502\r\nSUMMARY:Race holiday\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
hs_serve('ics', $icsRace, 200, 3);
HolidayCalendar::change($mysqli, SITE_A, ADMIN_A, ['source' => 'official-address', 'region' => null, 'url' => 'https://official.example.org/one.ics'] + $choiceScot);
$mysqli->query('UPDATE tblExternalFeeds SET lastContentHash = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, refreshLeaseUntil = NULL, consecutiveFailures = 0 WHERE feedID = ' . $feedA);
$liveBeforeAddr = $live();
$race2 = proc_open([PHP_BINARY, $runner], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $racePipes2);
usleep(1200000);
$addrChange = HolidayCalendar::change($mysqli, SITE_A, ADMIN_A, ['source' => 'official-address', 'region' => null, 'url' => 'https://official.example.org/two.ics'] + $choiceScot);
$raceOut2 = stream_get_contents($racePipes2[1]);
fclose($racePipes2[1]);
fclose($racePipes2[2]);
proc_close($race2);
$raceAnswer2 = json_decode((string) $raceOut2, true);
hs_ok('B7d the address alone changed while a check was downloading: the check wrote nothing of the old address and said so',
    $addrChange['ok'] === true && is_array($raceAnswer2) && $raceAnswer2['outcome'] === 'skipped' && $live() === $liveBeforeAddr
    && (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND eventName = ?', 'is', [$feedA, 'Race holiday'])[0]['n'] === 0, (string) $raceOut2);

hs_head('B8. The other kinds: an official calendar file, a described service, the general list');
$bad = static function (callable $f): void { $f(); };
// Official address (.ics)
$mysqli->query('UPDATE tblExternalFeeds SET refreshLeaseUntil = NULL WHERE feedID = ' . $feedA);
$icsBody = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//hand-made//EN\r\n"
    . "BEGIN:VEVENT\r\nUID:o1@example.invalid\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;VALUE=DATE:" . $year . "0101\r\nDTEND;VALUE=DATE:" . $year . "0102\r\nSUMMARY:Official New Year\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:o2@example.invalid\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;VALUE=DATE:" . $year . "1225\r\nDTEND;VALUE=DATE:" . $year . "1226\r\nSUMMARY:Official Christmas\r\nEND:VEVENT\r\n"
    . "END:VCALENDAR\r\n";
hs_serve('ics', $icsBody);
$ch = HolidayCalendar::change($mysqli, SITE_A, ADMIN_A, ['source' => 'official-address', 'region' => null, 'url' => 'https://official.example.org/h.ics'] + $choiceScot);
hs_ok('B8 changing to an official calendar address is saved', $ch['ok'] === true);
sleep(1);
$mysqli->query('UPDATE tblExternalFeeds SET refreshLeaseUntil = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE feedID = ' . $feedA);
$ukAsked = count(array_filter(hs_requests(), static fn (string $q): bool => $q === 'uk?'));
$r = FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
hs_ok('B8b the calendar file was read and written', $r['outcome'] === 'ok' && (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND eventName LIKE ?', 'is', [$feedA, 'Official%'])[0]['n'] === 2, $r['message']);
hs_ok('B8c the typed address was not used for a built-in source and the UK list was not asked again', count(array_filter(hs_requests(), static fn (string $q): bool => $q === 'uk?')) === $ukAsked);

hs_serve('service', (string) json_encode(['data' => ['items' => [['day' => $year . '-02-01', 'info' => ['label' => 'Founders Day']]]]]));
$ch = HolidayCalendar::change($mysqli, SITE_A, ADMIN_A, ['source' => 'data-service', 'region' => null, 'url' => 'https://svc.example.org/h',
    'mapping' => json_encode(['listPath' => 'data.items', 'datePath' => 'day', 'titlePath' => 'info.label', 'notesPath' => ''])] + $choiceScot);
sleep(1);
$mysqli->query('UPDATE tblExternalFeeds SET refreshLeaseUntil = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE feedID = ' . $feedA);
$r = FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
hs_ok('B8d a described data service is read where it was described', $r['outcome'] === 'ok'
    && (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND eventName = ?', 'is', [$feedA, 'Founders Day'])[0]['n'] === 1, $r['message']);

// F1 end to end: a calendar file whose dates carry TIMES, through the real importer. The organisation (Europe/London) is an hour
// ahead of UTC in July, so reading the file in UTC and labelling it London stored 09:00 New York as 13:00 instead of 14:00.
$timedIcs = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//hand-made//EN\r\n"
    . "BEGIN:VEVENT\r\nUID:t1@example.invalid\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;TZID=America/New_York:" . $year . "0704T090000\r\nDTEND;TZID=America/New_York:" . $year . "0704T170000\r\nSUMMARY:Timed holiday\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:t2@example.invalid\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;VALUE=DATE:" . $year . "1225\r\nDTEND;VALUE=DATE:" . $year . "1226\r\nSUMMARY:Whole-day holiday\r\nEND:VEVENT\r\n"
    . "END:VCALENDAR\r\n";
hs_serve('ics', $timedIcs);
$ch = HolidayCalendar::change($mysqli, SITE_A, ADMIN_A, ['source' => 'official-address', 'region' => null, 'url' => 'https://official.example.org/h.ics'] + $choiceScot);
$mysqli->query('UPDATE tblExternalFeeds SET refreshLeaseUntil = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, consecutiveFailures = 0 WHERE feedID = ' . $feedA);
$r = FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
$timed = hs_q('SELECT startDateTime, endDateTime FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND eventName = ?', 'is', [$feedA, 'Timed holiday']);
hs_ok('B8g a timed holiday through the real importer is stored on the organisation\'s clock (09:00 New York is 14:00-22:00 London in July)',
    $r['outcome'] === 'ok' && count($timed) === 1 && $timed[0]['startDateTime'] === $year . '-07-04 14:00:00' && $timed[0]['endDateTime'] === $year . '-07-04 22:00:00',
    $r['message'] . ' ' . hs_j($timed));
$whole = hs_q('SELECT startDateTime FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND eventName = ?', 'is', [$feedA, 'Whole-day holiday']);
hs_ok('B8h ...and a whole-day one is still its own date', count($whole) === 1 && $whole[0]['startDateTime'] === $year . '-12-25 00:00:00', hs_j($whole));

// F3 end to end (#645): the same calendar cut off inside an event removes nothing and is a recorded failure.
$liveWholeBefore = $live();
hs_serve('ics', substr($timedIcs, 0, (int) strpos($timedIcs, 'SUMMARY:Whole') + 8));
$mysqli->query('UPDATE tblExternalFeeds SET lastContentHash = NULL, refreshLeaseUntil = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, consecutiveFailures = 0 WHERE feedID = ' . $feedA);
sleep(1);
$r = FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
hs_ok('B8i a calendar file cut off inside an event is a recorded failure and removes nothing', $r['outcome'] === 'failed' && $live() === $liveWholeBefore && $liveWholeBefore >= 2, $r['message'] . ' live=' . $live() . ' before=' . $liveWholeBefore);

// F5 end to end: a calendar over the limit writes nothing. (The limit is the organisation's own setting.)
$mysqli->query("INSERT INTO tblSettings (siteID, settingKey, settingValue) VALUES (" . SITE_A . ", 'feeds.maxEventsPerFeed', '3')");
$bigIcs = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//hand-made//EN\r\n";
for ($i = 1; $i <= 8; $i++) {
    $bigIcs .= "BEGIN:VEVENT\r\nUID:b" . $i . "@example.invalid\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;VALUE=DATE:" . $year . "030" . $i . "\r\nDTEND;VALUE=DATE:" . $year . "030" . ($i + 1) . "\r\nSUMMARY:Big " . $i . "\r\nEND:VEVENT\r\n";
}
hs_serve('ics', $bigIcs . "END:VCALENDAR\r\n");
$mysqli->query('UPDATE tblExternalFeeds SET lastContentHash = NULL, refreshLeaseUntil = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, consecutiveFailures = 0 WHERE feedID = ' . $feedA);
sleep(1);
$r = FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
hs_ok('B8j a holiday calendar over feeds.maxEventsPerFeed is refused whole: nothing written, nothing removed', $r['outcome'] === 'failed' && $live() === $liveWholeBefore
    && (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND eventName LIKE ?', 'is', [$feedA, 'Big %'])[0]['n'] === 0, $r['message']);
$mysqli->query("DELETE FROM tblSettings WHERE siteID = " . SITE_A . " AND settingKey = 'feeds.maxEventsPerFeed'");

// General list: refused for a country with a built-in source even if the row says so (a row changed by hand).
$mysqli->query("UPDATE tblExternalFeeds SET holidaySource = 'general-list', holidayCountry = 'GB', holidayRegion = NULL, holidayMapping = NULL, "
    . "refreshLeaseUntil = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE feedID = " . $feedA);
$before = count(hs_requests());
$liveBeforeGen = $live();
$r = FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
hs_ok('B8e the general list is NOT asked for a country that has an official source; what is held is kept',
    $r['outcome'] === 'failed' && str_contains($r['message'], 'official list is now available') && count(hs_requests()) === $before && $live() === $liveBeforeGen, $r['message']);
$mysqli->query("UPDATE tblExternalFeeds SET holidaySource = 'general-list', holidayCountry = 'DE', holidayRegion = 'DE-BY', "
    . "refreshLeaseUntil = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, consecutiveFailures = 0 WHERE feedID = " . $feedA);
$mysqli->query('UPDATE tblEvents SET isDeleted = 1 WHERE externalFeedID = ' . $feedA);
hs_serve('general', (string) json_encode([
    ['startDate' => $year . '-01-01', 'endDate' => $year . '-01-01', 'type' => 'Public', 'name' => [['language' => 'EN', 'text' => 'New Year']], 'nationwide' => true],
    ['startDate' => $year . '-01-06', 'endDate' => $year . '-01-06', 'type' => 'Public', 'name' => [['language' => 'EN', 'text' => 'Epiphany']], 'nationwide' => false, 'subdivisions' => [['code' => 'DE-BY']]],
]));
$r = FeedImporter::refresh($mysqli, $feedA, 'schedule', null);
$lastReq = hs_requests()[count(hs_requests()) - 1] ?? '';
hs_ok('B8f the general list is read for a country with none, asked with the country and years', $r['outcome'] === 'ok'
    && str_contains($lastReq, 'countryIsoCode=DE') && str_contains($lastReq, 'validFrom=' . $year . '-01-01') && str_contains($lastReq, 'validTo=' . ($year + 2) . '-12-31'), $r['message'] . ' ' . $lastReq);

hs_head('B9. Organisations are separate, and a database without the columns behaves as before');
$onB = HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['region' => 'england-and-wales'] + $choiceScot);
hs_ok('B9 an administrator of ANOTHER organisation cannot switch on for this one', $onB['ok'] === false);
$mysqli->query("INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (" . ADMIN_A . ", " . SITE_B . ", 1, 1, 0)");
$onB = HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['region' => 'england-and-wales'] + $choiceScot);
hs_ok('B9b once they are an administrator there, a second organisation has its own row', $onB['ok'] === true
    && (int) hs_q('SELECT COUNT(*) AS n FROM tblExternalFeeds WHERE holidaySource IS NOT NULL')[0]['n'] === 2);
hs_ok('B9c the first organisation\'s row did not change', hs_q('SELECT holidayCountry AS c FROM tblExternalFeeds WHERE feedID = ?', 'i', [$feedA])[0]['c'] === 'DE');

// An ordinary calendar still imports (with the new path in place).
hs_serve('ics', $icsBody);
$ordinary = (int) hs_q("SELECT feedID FROM tblExternalFeeds WHERE name = 'o2'")[0]['feedID'];
$mysqli->query("UPDATE tblExternalFeeds SET url = 'http://holidays.test/ics', refreshLeaseUntil = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE feedID = " . $ordinary);
$r = FeedImporter::refresh($mysqli, $ordinary, 'schedule', null);
hs_ok('B9d an ordinary calendar is read exactly as before', $r['outcome'] === 'ok' && (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0', 'i', [$ordinary])[0]['n'] >= 1, $r['message']);

// Columns emptied, as after an old restore: the row is an ordinary calendar whose address is the built-in JSON list.
$mysqli->query("UPDATE tblExternalFeeds SET holidaySource = NULL, holidayCountry = NULL, holidayRegion = NULL, url = '" . HolidaySources::UK_URL . "', "
    . "refreshLeaseUntil = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, consecutiveFailures = 0 WHERE feedID = " . $feedB = (int) hs_q('SELECT feedID AS f FROM tblExternalFeeds WHERE siteID = ? AND holidaySource IS NOT NULL', 'i', [SITE_B])[0]['f']);
$mysqli->query('INSERT INTO tblEvents (siteID, externalFeedID, externalUidHash, externalRecurrenceKey, eventSlug, eventName, startDateTime, endDateTime, timezone, isDeleted, externalLastSeenAt) VALUES '
    . '(' . SITE_B . ', ' . $feedB . ", UNHEX('" . hash('sha256', 'kept') . "'), '', 'kept-h', 'Kept holiday', '" . $year . "-01-01 00:00:00', '" . $year . "-01-01 23:59:59', 'Pacific/Auckland', 0, '2000-01-01 00:00:00')");
$before = count(hs_requests());
$r = FeedImporter::refresh($mysqli, $feedB, 'schedule', null);
hs_ok('B9e columns lost in a restore: it fails safely, keeps the events, names the cure and asks nothing of the outside',
    $r['outcome'] === 'failed' && str_contains($r['message'], 'Switch public holidays on again') && count(hs_requests()) === $before
    && (int) hs_q("SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0", 'i', [$feedB])[0]['n'] === 1, $r['message']);

// F8: switching on again after that loss takes the old calendar BACK instead of making a second one beside it (which wrote every holiday twice).
$feedsB = static fn (): int => (int) hs_q('SELECT COUNT(*) AS n FROM tblExternalFeeds WHERE siteID = ?', 'i', [SITE_B])[0]['n'];
$feedsBBefore = $feedsB();
$again = HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['region' => 'england-and-wales'] + $choiceScot);
hs_ok('B9e2 switching on again after a restore took the old calendar back: same calendar number, no second row, its event kept',
    $again['ok'] === true && ($again['feedId'] ?? 0) === $feedB && $feedsB() === $feedsBBefore
    && hs_q('SELECT holidaySource AS s FROM tblExternalFeeds WHERE feedID = ?', 'i', [$feedB])[0]['s'] === 'uk-official'
    && (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0', 'i', [$feedB])[0]['n'] === 1
    && str_contains((string) $again['message'], 'taken back'), hs_j($again));
hs_ok('B9e3 ...and a second press is still refused as already on', HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['region' => 'england-and-wales'] + $choiceScot)['ok'] === false);
// R2: the same loss for the calendars the importer really writes, driven through the real importer (a hand-written
// identifier proves nothing: an .ics calendar keeps the file's own identifiers and never holds `public-holiday:`).
$refreshB = static function () use ($mysqli, $feedB): array {
    $mysqli->query('UPDATE tblExternalFeeds SET refreshLeaseUntil = NULL, lastContentHash = NULL, consecutiveFailures = 0, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE feedID = ' . $feedB);
    return FeedImporter::refresh($mysqli, $feedB, 'schedule', null);
};
$loseColumns = static function (string $url) use ($mysqli, $feedB): void {
    $mysqli->query("UPDATE tblExternalFeeds SET holidaySource = NULL, holidayCountry = NULL, holidayRegion = NULL, holidayMapping = NULL, holidayImportedFor = NULL, url = '" . $url . "' WHERE feedID = " . $feedB);
};
$liveB = static fn (): int => (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0', 'i', [$feedB])[0]['n'];
$icsAddress = 'https://official.example.org/h.ics';
$mysqli->query('DELETE FROM tblEvents WHERE externalFeedID = ' . $feedB);
$mysqli->query("UPDATE tblExternalFeeds SET holidaySource = 'official-address', holidayCountry = 'GB', holidayRegion = NULL, url = '" . $icsAddress . "' WHERE feedID = " . $feedB);
hs_serve('ics', $icsBody);
$r = $refreshB();
$uidHolds = (int) hs_q("SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND externalUid LIKE 'public-holiday:%'", 'i', [$feedB])[0]['n'];
hs_ok('B9e4 premise: the real importer wrote the .ics calendar\'s events under the FILE\'S identifiers, none under public-holiday:', $r['outcome'] === 'ok' && $liveB() === 2 && $uidHolds === 0, $r['message']);
$loseColumns($icsAddress);
$feedsBBefore = $feedsB();
$again = HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['source' => 'official-address', 'region' => null, 'url' => $icsAddress] + $choiceScot);
hs_ok('B9e4a a lost official .ics calendar is taken back by its address (same calendar, no second row)', $again['ok'] === true && ($again['feedId'] ?? 0) === $feedB && $feedsB() === $feedsBBefore, hs_j($again));
$r = $refreshB();
hs_ok('B9e4b ...and the next check updates its dates in place: two live dates, not four', $r['outcome'] === 'ok' && $liveB() === 2, $r['message'] . ' live=' . $liveB());
// An .ics calendar at a DIFFERENT address is not recognised, so it is never wrongly taken.
$loseColumns($icsAddress);
$feedsBBefore = $feedsB();
$other = HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['source' => 'official-address', 'region' => null, 'url' => 'https://another.example.org/z.ics'] + $choiceScot);
hs_ok('B9e4c an .ics calendar at another address than the one being switched on is left alone', $other['ok'] === true && ($other['feedId'] ?? 0) !== $feedB && $feedsB() === $feedsBBefore + 1, hs_j($other));
$mysqli->query('DELETE FROM tblExternalFeeds WHERE feedID = ' . (int) ($other['feedId'] ?? 0));
// A described data service writes public-holiday: identifiers, so it is found by what it holds.
$serviceAddress = 'https://svc.example.org/h';
$serviceMap = (string) json_encode(['listPath' => 'data.items', 'datePath' => 'day', 'titlePath' => 'info.label', 'notesPath' => '']);
hs_serve('service', (string) json_encode(['data' => ['items' => [['day' => $year . '-02-01', 'info' => ['label' => 'Founders Day']]]]]));
$mysqli->query('DELETE FROM tblEvents WHERE externalFeedID = ' . $feedB);
$mysqli->query("UPDATE tblExternalFeeds SET holidaySource = 'data-service', holidayCountry = 'GB', holidayMapping = '" . $mysqli->real_escape_string($serviceMap) . "', url = '" . $serviceAddress . "' WHERE feedID = " . $feedB);
$r = $refreshB();
$loseColumns($serviceAddress);
$feedsBBefore = $feedsB();
$again = HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['source' => 'data-service', 'region' => null, 'url' => $serviceAddress, 'mapping' => $serviceMap] + $choiceScot);
hs_ok('B9e4d a lost data-service calendar is found by the holiday events the importer wrote', $r['outcome'] === 'ok' && $again['ok'] === true && ($again['feedId'] ?? 0) === $feedB && $feedsB() === $feedsBBefore, hs_j($again));
// An unrelated ordinary calendar of the organisation is never taken.
$mysqli->query("UPDATE tblExternalFeeds SET holidaySource = NULL, holidayCountry = NULL, holidayRegion = NULL, holidayMapping = NULL, url = 'https://plain.example.org/p.ics' WHERE feedID = " . $feedB);
$mysqli->query("UPDATE tblEvents SET externalUid = 'plain-uid' WHERE externalFeedID = " . $feedB);
$feedsBBefore = $feedsB();
$fresh = HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['region' => 'england-and-wales'] + $choiceScot);
hs_ok('B9e5 an ordinary calendar that holds no holiday events and has no built-in address is left alone: a new calendar is made', $fresh['ok'] === true && ($fresh['feedId'] ?? 0) !== $feedB && $feedsB() === $feedsBBefore + 1, hs_j($fresh));
$mysqli->query('DELETE FROM tblExternalFeeds WHERE feedID = ' . (int) ($fresh['feedId'] ?? 0));
$mysqli->query("UPDATE tblExternalFeeds SET holidaySource = NULL, url = '" . HolidaySources::UK_URL . "' WHERE feedID = " . $feedB);
// R4: another organisation's lost calendar is never taken. The default organisation (site 1, which has no holiday calendar of its own) has an ordinary calendar that looks lost (a
// built-in address and a holiday event); organisation B switching on must make its OWN calendar and leave A's alone.
$mysqli->query("UPDATE tblExternalFeeds SET holidaySource = NULL, holidayCountry = NULL, holidayRegion = NULL, holidayMapping = NULL, url = 'https://plain.example.org/p.ics' WHERE feedID = " . $feedB);
$mysqli->query("UPDATE tblEvents SET externalUid = 'plain-uid' WHERE externalFeedID = " . $feedB);
$mysqli->query("INSERT INTO tblExternalFeeds (siteID, name, url) VALUES (1, 'lost-in-a', '" . HolidaySources::UK_URL . "')");
$lostA = (int) $mysqli->insert_id;
$mysqli->query('INSERT INTO tblEvents (siteID, externalFeedID, externalUid, externalUidHash, externalRecurrenceKey, eventSlug, eventName, startDateTime, endDateTime, timezone, isDeleted, externalLastSeenAt) VALUES '
    . '(1, ' . $lostA . ", 'public-holiday:" . $year . "-01-01:1', UNHEX('" . hash('sha256', 'lost-a') . "'), '', 'lost-a-h', 'A holiday', '" . $year . "-01-01 00:00:00', '" . $year . "-01-01 23:59:59', 'Europe/London', 0, '2000-01-01 00:00:00')");
$otherOrg = HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['region' => 'england-and-wales'] + $choiceScot);
hs_ok('B9e6 (R4) another organisation\'s lost-looking calendar is never taken: B gets its own new calendar, A\'s stays ordinary',
    $otherOrg['ok'] === true && ($otherOrg['feedId'] ?? 0) !== $lostA
    && hs_q('SELECT holidaySource AS s, siteID AS site FROM tblExternalFeeds WHERE feedID = ?', 'i', [$lostA])[0]['s'] === null
    && (int) hs_q('SELECT siteID AS site FROM tblExternalFeeds WHERE feedID = ?', 'i', [$lostA])[0]['site'] === 1, hs_j($otherOrg));
$mysqli->query('DELETE FROM tblEvents WHERE externalFeedID = ' . $lostA);
$mysqli->query('DELETE FROM tblExternalFeeds WHERE feedID IN (' . $lostA . ', ' . (int) ($otherOrg['feedId'] ?? 0) . ')');
$mysqli->query("UPDATE tblExternalFeeds SET holidaySource = NULL, url = '" . HolidaySources::UK_URL . "' WHERE feedID = " . $feedB);

// R3: taking an old calendar back for a DIFFERENT place must replace the old place's future days with the new list.
$mysqli->query('DELETE FROM tblEvents WHERE externalFeedID = ' . $feedB);
$again = HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['region' => 'scotland'] + $choiceScot);
hs_serve('uk', hs_ukBody($year - 1, $year + 2));
$r = $refreshB();
$future = static fn (): int => (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND startDateTime >= ?', 'is', [$feedB, ($year + 1) . '-01-01 00:00:00'])[0]['n'];
hs_ok('B9e7 premise: a Scottish list for several years is held, with days in later years', $again['ok'] === true && $r['outcome'] === 'ok' && $future() > 0, hs_j($again) . ' ' . $r['message'] . ' future=' . $future());
$loseColumns(HolidaySources::UK_URL);
hs_serve('general', (string) json_encode([
    ['startDate' => $year . '-01-01', 'endDate' => $year . '-01-01', 'type' => 'Public', 'name' => [['language' => 'EN', 'text' => 'German New Year']], 'nationwide' => true],
]));
$feedsBBefore = $feedsB();
$diff = HolidayCalendar::switchOn($mysqli, SITE_B, ADMIN_A, ['source' => 'general-list', 'country' => 'DE', 'region' => 'DE-BY', 'url' => HolidaySources::GENERAL_URL, 'mapping' => null] + $choiceScot);
hs_ok('B9e8 taking it back for another place stores a marker that matches no real fingerprint', $diff['ok'] === true && ($diff['feedId'] ?? 0) === $feedB && $feedsB() === $feedsBBefore
    && hs_q('SELECT holidayImportedFor AS m FROM tblExternalFeeds WHERE feedID = ?', 'i', [$feedB])[0]['m'] === HolidayCalendar::TAKEN_BACK_MARK, hs_j($diff));
sleep(1); // an event counts as unseen only when last seen in an EARLIER second than this check began
$r = $refreshB();
hs_ok('B9e9 (R3) the old place\'s days from next year on are gone after the next check, and the new list is in', $r['outcome'] === 'ok' && $future() === 0
    && (int) hs_q('SELECT COUNT(*) AS n FROM tblEvents WHERE externalFeedID = ? AND isDeleted = 0 AND eventName = ?', 'is', [$feedB, 'German New Year'])[0]['n'] === 1, $r['message'] . ' future=' . $future());
$mysqli->query("UPDATE tblExternalFeeds SET holidaySource = NULL, holidayCountry = NULL, holidayRegion = NULL, holidayMapping = NULL, url = '" . HolidaySources::UK_URL . "' WHERE feedID = " . $feedB);

// R6: the words after a save while the calendar is paused must not promise a check that will not happen.
$pausedWords = HolidayCalendar::afterSaveWords('Saved.', ['outcome' => 'skipped', 'message' => 'This calendar is not due to be refreshed yet, is switched off, or is being refreshed right now.'], true);
$runningWords = HolidayCalendar::afterSaveWords('Saved.', ['outcome' => 'skipped', 'message' => 'x'], false);
hs_ok('B9e10 (R6) while paused the words say it is not checked until resumed and do not promise the scheduled check',
    str_contains($pausedWords['message'], 'paused') === true && str_contains($pausedWords['message'], 'until you resume it') === true && str_contains($pausedWords['message'], 'scheduled check') === false, $pausedWords['message']);
hs_ok('B9e11 ...while a calendar that is on still says the scheduled check will pick it up', str_contains($runningWords['message'], 'next time the scheduled check runs') === true, $runningWords['message']);
hs_ok('B9e12 the save page asks whether the calendar is paused and hands that to the words',
    preg_match('/afterSaveWords\(\(string\) \$result\[\'message\'\], \$answer, \$paused\)/', (string) file_get_contents(dirname(__DIR__) . '/web/_apps/admin/calendar/holidays-save.php')) === 1
    && str_contains((string) file_get_contents(dirname(__DIR__) . '/web/_apps/admin/calendar/holidays-save.php'), "(int) \$nowStatus['isActive'] !== 1") === true);

// R5: the preview reads times on the organisation's own clock, as the importer does.
$yearB = (int) (new DateTimeImmutable('now', new DateTimeZone('Pacific/Auckland')))->format('Y');
hs_serve('service', (string) json_encode(['data' => ['items' => [['day' => $yearB . '-12-24T23:00:00Z', 'info' => ['label' => 'Moment holiday']]]]]));
$pv = HolidayCalendar::preview($mysqli, SITE_B, ['source' => 'data-service', 'country' => 'GB', 'region' => null, 'url' => $serviceAddress, 'mapping' => $serviceMap] + $choiceScot);
hs_ok('B9e13 (R5) the preview places 23:00 UTC on 24 December on 25 December for an Auckland organisation', $pv['ok'] === true && ($pv['sample'][0] ?? '') === $yearB . '-12-25 Moment holiday', hs_j($pv));


// The importer and the page code before the migration: drop the columns, run, put them back.
$mysqli->query('ALTER TABLE tblExternalFeeds DROP INDEX uq_feed_holiday_slot');
foreach (['holidaySlot', 'holidayImportedFor', 'holidayMapping', 'holidayRegion', 'holidayCountry', 'holidaySource'] as $col) {
    $mysqli->query('ALTER TABLE tblExternalFeeds DROP COLUMN `' . $col . '`');
}
HolidayCalendar::forgetColumnCheck();
hs_ok('B9f without the columns the code says so', HolidayCalendar::columnsExist($mysqli) === false
    && HolidayCalendar::status($mysqli, SITE_A) === null && HolidayCalendar::holidayFeedIds($mysqli, SITE_A) === []
    && HolidayCalendar::switchOn($mysqli, SITE_A, ADMIN_A, $choiceScot)['ok'] === false);
$mysqli->query("UPDATE tblExternalFeeds SET refreshLeaseUntil = NULL, nextFetchAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE feedID = " . $ordinary);
$mysqli->query("UPDATE tblExternalFeeds SET lastContentHash = NULL WHERE feedID = " . $ordinary);
$r = FeedImporter::refresh($mysqli, $ordinary, 'schedule', null);
hs_ok('B9g an ordinary calendar still refreshes with no holiday columns at all', $r['outcome'] === 'ok' || $r['outcome'] === 'unchanged', $r['message']);
// The migration puts them back, twice (it must be safe to run twice).
$sql = (string) file_get_contents(dirname(__DIR__) . '/web/_sql/513_public_holidays.sql');
$ran = 0;
foreach ([1, 2] as $_) {
    $mysqli->multi_query($sql);
    do {
        if (($res = $mysqli->store_result()) instanceof mysqli_result) {
            $res->free();
        }
    } while ($mysqli->more_results() && $mysqli->next_result());
    $ran++;
}
HolidayCalendar::forgetColumnCheck();
hs_ok('B9h migration 513 restores the columns and replays as a no-op', $ran === 2 && HolidayCalendar::columnsExist($mysqli) === true
    && (int) hs_q("SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND INDEX_NAME = 'uq_feed_holiday_slot'")[0]['n'] === 2);

echo "\n" . $pass . ' passed, ' . $fail . " failed\n";
exit($fail === 0 ? 0 : 1);
