<?php
// Path: tools/liturgical-source-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The Liturgical Calendar source: reading and asking 🧪 (D-299)
 * -----------------------------------------------------------------------------
 * Proves `Portal\Core\LiturgicalSource` against the SAVED REAL ANSWERS of 26
 * December 2026 and a pretend `Fetcher` (nothing ever reaches the service), and
 * against a real database for the limits.
 *
 *   SELFTEST_DB_HOST/PORT/USER/PASS as usual, SELFTEST_DB_NAME=selftest_something
 *   php tools/liturgical-source-selftest.php
 *
 * The database named is DROPPED and made again, so its name must start
 * `selftest_`. Without a database the database checks are refused, not skipped.
 *
 * @package   WebMS\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$root = dirname(__DIR__);
require $root . '/web/_core/LiturgicalSource.php';

use MWBM\Connections\Answer;
use MWBM\Connections\Fetcher;
use Portal\Core\LiturgicalSource;

$fails = 0;
$count = 0;
$ok = static function (string $label, bool $good) use (&$fails, &$count): void {
    $count++;
    if ($good !== true) {
        $fails++;
        echo '  FAIL ' . $label . PHP_EOL;
    }
};

$fix = static fn (string $name): string => (string) file_get_contents($root . '/tools/fixtures/litcal/REAL-civil-' . $name . '-2027.json');

// 1️⃣ The six real answers, with the numbers the plan measured.
$want = ['US' => ['', 79], 'CA' => ['', 79], 'CA-fr' => ['fr_CA', 79], 'IT' => ['', 80], 'NL' => ['', 83], 'VA' => ['', 82]];
$read = [];
foreach ($want as $name => [$locale, $main]) {
    $r = LiturgicalSource::parse($fix($name), substr($name, 0, 2), $locale, 2027);
    $read[$name] = $r;
    $ok($name . ': accepted', $r['ok'] === true);
    $mains = array_filter($r['entries'], static fn (array $e): bool => $e['grade'] >= 5 || $e['holy'] === true);
    $ok($name . ': ' . $main . ' main days (got ' . count($mains) . ')', count($mains) === $main);
    $names = implode("\n", array_column($r['entries'], 'name'));
    $ok($name . ': no national marker left', preg_match('/\[\s*US/', $names) !== 1);
    $ok($name . ': no vigil left', count(array_filter($r['entries'], static fn (array $e): bool => str_contains($e['key'], '_vigil'))) === 0);
}
$find = static function (array $r, string $key): ?string {
    foreach ($r['entries'] as $e) {
        if ($e['key'] === $key) {
            return $e['date'];
        }
    }
    return null;
};
$ok('US: Easter is 28 March 2027', $find($read['US'], 'Easter') === '2027-03-28');
$ok('US: Ascension on Sunday 9 May', $find($read['US'], 'Ascension') === '2027-05-09');
$ok('VA: Ascension on Thursday 6 May', $find($read['VA'], 'Ascension') === '2027-05-06');
$ok('US: 31 December 2026 holds no Mary, Mother of God', $find($read['US'], 'MaryMotherOfGod') === '2027-01-01');

// 2️⃣ Answers that must be refused.
$data = json_decode($fix('US'), true);
$with = static function (callable $edit) use ($data): string {
    $copy = $data;
    $edit($copy);
    return (string) json_encode($copy);
};
$refuse = [
    'a default (Advent) year'  => $with(static function (array &$d): void { $d['settings']['year_type'] = 'LITURGICAL'; }),
    'the wrong country'        => $with(static function (array &$d): void { $d['settings']['national_calendar'] = 'CA'; }),
    'the wrong year'           => $with(static function (array &$d): void { $d['settings']['year'] = 2028; }),
    'an empty list'            => $with(static function (array &$d): void { $d['litcal'] = []; }),
    'a key twice'              => $with(static function (array &$d): void { $d['litcal'][] = $d['litcal'][count($d['litcal']) - 1]; }),
    'one day missing'          => $with(static function (array &$d): void {
        $d['litcal'] = array_values(array_filter($d['litcal'], static fn (array $e): bool => substr((string) $e['date'], 0, 10) !== '2027-07-13'));
    }),
    'a date that is not a day' => $with(static function (array &$d): void { $d['litcal'][5]['date'] = '2027-02-30T00:00:00+00:00'; }),
    'a moment, not midnight'   => $with(static function (array &$d): void { $d['litcal'][5]['date'] = '2027-01-02T10:00:00+00:00'; }),
    'a grade out of range'     => $with(static function (array &$d): void { $d['litcal'][5]['grade'] = 9; }),
    'no name'                  => $with(static function (array &$d): void { unset($d['litcal'][5]['name']); }),
    'a page, not JSON'         => '<html>busy</html>',
    'cut at half'              => substr($fix('US'), 0, (int) (strlen($fix('US')) / 2)),
];
foreach ($refuse as $label => $json) {
    $ok('refused: ' . $label, LiturgicalSource::parse($json, 'US', '', 2027)['ok'] === false);
}
$ok('refused: French asked, English given', LiturgicalSource::parse($fix('CA'), 'CA', 'fr_CA', 2027)['ok'] === false);
$ok('only Canada has a language choice', LiturgicalSource::localeAllowed('IT', 'fr_CA') === false && LiturgicalSource::localeAllowed('CA', 'fr_CA') === true);
$ok('there is no UK calendar', LiturgicalSource::localeAllowed('GB', '') === false);

// Every stored entry has exactly the schema's keys.
$schema = json_decode((string) file_get_contents($root . '/web/_core/data/liturgical-answer.schema.json'), true);
$ok('stored keys match the schema', array_keys($read['US']['entries'][0] ?? []) === $schema['items']['required']);

// 3️⃣ Asking, against a database.
$name = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($name, 'selftest_') !== true) {
    echo 'FAIL: set SELFTEST_DB_NAME=selftest_... for the database checks' . PHP_EOL;
    exit(1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(getenv('SELFTEST_DB_HOST') ?: '127.0.0.1', getenv('SELFTEST_DB_USER') ?: 'root', (string) getenv('SELFTEST_DB_PASS'), '', (int) (getenv('SELFTEST_DB_PORT') ?: 3306));
$db->query('DROP DATABASE IF EXISTS `' . $name . '`');
$db->query('CREATE DATABASE `' . $name . '`');
$db->select_db($name);
$sql = (string) file_get_contents($root . '/web/_sql/518_liturgical_calendar.sql');
preg_match('/CREATE TABLE IF NOT EXISTS `tblLiturgicalAnswer`.*?;\n/s', $sql, $m);
$db->query($m[0]);

$fake = new class($fix('US')) implements Fetcher {
    public int $asked = 0;
    public int $status = 200;
    public array $urls = [];

    public function __construct(public string $body)
    {
    }

    public function get(string $address, int $maxBytes, int $seconds, int $redirects): Answer
    {
        $this->asked++;
        $this->urls[] = $address;
        return new Answer($this->status, $this->status === 200 ? $this->body : '', '');
    }
};
$year = 2027;
$a = LiturgicalSource::refresh($db, 'US', '', $year, false, $fake);
$ok('first ask: asked and held', $a['state'] === LiturgicalSource::HELD && $a['asked'] === true && $fake->asked === 1);
$ok('asks the civil year', $fake->urls[0] === LiturgicalSource::BASE . 'US/2027?year_type=CIVIL');
$ok('the answer is stored', LiturgicalSource::stored($db, 'US', '', $year) !== null);
for ($i = 0; $i < 5; $i++) {
    LiturgicalSource::refresh($db, 'US', '', $year, true, $fake);
}
$ok('five presses within a day ask nothing more', $fake->asked === 1);
$db->query("UPDATE tblLiturgicalAnswer SET lastAttemptUtc = UTC_TIMESTAMP() - INTERVAL 2 DAY");
LiturgicalSource::refresh($db, 'US', '', $year, false, $fake);
$ok('a fresh answer is not asked again within 30 days', $fake->asked === 1);
LiturgicalSource::refresh($db, 'US', '', $year, true, $fake);
$ok('Check now asks once the last attempt is over a day old', $fake->asked === 2);

// A failed or odd answer keeps the earlier one.
$kept = LiturgicalSource::stored($db, 'US', '', $year);
foreach ([[500, $fix('US')], [429, $fix('US')], [200, '<html></html>'], [200, $refuse['one day missing']]] as [$status, $body]) {
    $db->query("UPDATE tblLiturgicalAnswer SET lastAttemptUtc = UTC_TIMESTAMP() - INTERVAL 2 DAY, lastSuccessUtc = UTC_TIMESTAMP() - INTERVAL 40 DAY");
    $fake->status = $status;
    $fake->body   = $body;
    $got = LiturgicalSource::refresh($db, 'US', '', $year, false, $fake);
    $now = LiturgicalSource::stored($db, 'US', '', $year);
    $ok('a ' . $status . ' or odd answer keeps the stored one', $got['state'] === LiturgicalSource::HELD && $now !== null && $kept !== null && $now['entries'] === $kept['entries']);
}
$fake->status = 200;
$fake->body   = $fix('US');

// Nothing held and the service fails: a failure, then not asked again for a day.
$fake->status = 500;
$got = LiturgicalSource::refresh($db, 'IT', '', $year, false, $fake);
$ok('nothing held and the service fails: failed', $got['state'] === LiturgicalSource::FAILED);
$before = $fake->asked;
$got = LiturgicalSource::refresh($db, 'IT', '', $year, false, $fake);
$ok('and not asked again the same day', $fake->asked === $before && $got['state'] === LiturgicalSource::FAILED);
$fake->status = 200;

// The hourly limit, across countries and years.
$db->query('DELETE FROM tblLiturgicalAnswer');
$fake->asked = 0;
$states = [];
foreach (['CA', 'IT', 'NL', 'US', 'VA'] as $nation) {
    foreach ([2027, 2028] as $y) {
        $states[] = LiturgicalSource::refresh($db, $nation, '', $y, false, $fake)['state'];
    }
}
$ok('never more than six requests in an hour', $fake->asked === 6);
$ok('the others are told it is our own limit', count(array_keys($states, LiturgicalSource::LIMITED, true)) === 4);
$db->query("UPDATE tblLiturgicalAnswer SET lastAttemptUtc = UTC_TIMESTAMP() - INTERVAL 61 MINUTE WHERE lastAttemptUtc IS NOT NULL");
LiturgicalSource::refresh($db, 'VA', '', 2028, false, $fake);
$ok('an hour later the next one is asked', $fake->asked === 7);

$db->query('DROP DATABASE `' . $name . '`');
echo $count . ' checks, ' . $fails . ' failed' . PHP_EOL;
echo 'the run reached its end' . PHP_EOL;
exit($fails === 0 ? 0 : 1);
