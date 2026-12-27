<?php
// Path: tools/liturgical-calendar-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The Catholic liturgical calendar: pages, job, events ✝️ (D-299)
 * -----------------------------------------------------------------------------
 * DRIVES the real admin page, its save handler, the calendar-import job, the
 * event page and the answer handler over real HTTP, on a fresh database with two
 * organisations, against `tools/https-source-stub.php` standing in for the
 * service. The answers served are the REAL 2027 answers saved on 26 December
 * 2026; "this year" is made by moving their dates to the current year, so those
 * dates of this year are NOT real feast dates. NOTHING here asks the real
 * service (a `selftest_` database cannot).
 *
 * The reader and the request limits are also driven alone by
 * `tools/liturgical-source-selftest.php`.
 *
 * WHAT IT CANNOT PROVE: the certificate check and https rule, Apache, two runs
 * at the very same moment, twelve organisations at once, invitation links, or
 * that the real service still answers this shape.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_… SELFTEST_DB_PORT=… SELFTEST_DB_PASS=… \
 *             php tools/liturgical-calendar-selftest.php
 *         (SELFTEST_WEB_PORT default 9454; the database must hold full_schema.sql.)
 * Exit:   0 only when every check ran and passed.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

require __DIR__ . '/holiday-harness.php';

const LC_FROM  = 953001;
const LC_TO    = 953099;
const LC_SITE  = 'selftest-lit-two';
const LC_PAGE  = '/admin/calendar/liturgical';
const LC_SAVE  = '/admin/calendar/liturgical/save';
const LC_TOKEN = 'selftest-lit-job-token';

function lcRemoveWorld(): void
{
    $feeds = 'SELECT `feedID` FROM (SELECT `feedID` FROM `tblExternalFeeds` WHERE `litcalNation` IS NOT NULL OR `name` = \'Catholic liturgical calendar\') AS f';
    q('DELETE FROM `tblEvents` WHERE `externalFeedID` IN (' . $feeds . ')');
    q('DELETE FROM `tblExternalFeeds` WHERE `feedID` IN (' . $feeds . ')');
    q('DELETE FROM `tblEventCategories` WHERE `categorySlug` = \'liturgical-calendar\'');
    q('DELETE FROM `tblLiturgicalAnswer`');
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'litcal.catholic.withheld' AND `siteID` IS NULL");
    q("DELETE FROM `tblSettings` WHERE `settingKey` IN ('portal.industry', 'org.address.countryCode') AND `siteID` IS NOT NULL");
    q("DELETE FROM `tblActivityLogs` WHERE `activityType` LIKE 'Liturgical%'");
    hh_removePeople(LC_FROM, LC_TO);
    q('DELETE FROM `tblSites` WHERE `siteKey` = ?', 's', [LC_SITE]);
}

hh_boot(['tag' => 'lit', 'port' => 9454, 'removeWorld' => 'lcRemoveWorld',
    'settings' => ['multisite.enabled' => 'true', 'portal.maintenance.active' => '0', 'feeds.cron_token' => LC_TOKEN, 'portal.industry' => 'church']]);

echo "Catholic liturgical calendar — self-test (D-299)\n";

q('INSERT INTO `tblSites` (`siteKey`, `siteName`, `timezone`, `isActive`) VALUES (?, \'Selftest Lit Two\', \'UTC\', 1)', 's', [LC_SITE]);
$siteTwo    = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
$nameMember = hh_person('lit', 'member', 953001, 1, false, false);
$nameAdmin1 = hh_person('lit', 'admin1', 953002, 1, true, false);
$nameAdmin2 = hh_person('lit', 'admin2', 953003, $siteTwo, true, false);
$nameRoot   = hh_person('lit', 'root', 953004, 1, false, true);
// Organisation one is set up as a United States one, organisation two as a UK one.
foreach ([[1, 'US'], [$siteTwo, 'GB']] as [$id, $code]) {
    q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, \'org.address.countryCode\', ?, \'\', 0)', 'is', [$id, $code]);
}
$thisYear = (int) gmdate('Y');

// ── 🎭 the stand-in ──────────────────────────────────────────────────────────
$stubDir = $HH['child'] . $HH['sep'] . 'stub';
mkdir($stubDir, 0700);
$stubPort = 0;
for ($try = 0; $try < 40 && $stubPort === 0; $try++) {
    $candidate = random_int(20000, 60000);
    $sock      = @stream_socket_server('tcp://127.0.0.1:' . $candidate);
    if ($sock !== false) {
        fclose($sock);
        $stubPort = $candidate;
    }
}
$stubEnv = getenv();
$stubEnv['UKGOV_STUB_DIR'] = $stubDir;
$stubProc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $stubPort, __DIR__ . DIRECTORY_SEPARATOR . 'https-source-stub.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stubDir . '/server.out', 'w'], 2 => ['file', $stubDir . '/server.err', 'w']], $stubPipes, null, $stubEnv);
for ($i = 0; $i < 40 && hh_portAnswers($stubPort) === false; $i++) {
    usleep(250000);
}
if (hh_portAnswers($stubPort) === false) {
    refuse('the stand-in did not start');
}
register_shutdown_function(static function () use (&$stubProc): void {
    if (is_resource($stubProc) === true) {
        proc_terminate($stubProc);
        proc_close($stubProc);
    }
});
$HH['config']['prepend'] = "<?php\n// Test only.\nrequire_once '__WEB__/_core/SafeFetch.php';\nrequire_once '__WEB__/_core/UkGovFetcher.php';\n"
    . '\\Portal\\Core\\SafeFetch::$testResolverOverride = ' . var_export(['ukgov.test' => ['ips' => ['127.0.0.1'], 'port' => $stubPort]], true) . ";\n"
    . '\\Portal\\Core\\UkGovFetcher::$selfTestBases = ' . var_export(['litcal.johnromanodorazio.com' => 'http://ukgov.test'], true) . ";\n";
hh_start();

/** One nation's real 2027 answer, its dates moved to `$year`, optionally edited. */
function lcAnswer(string $nation, int $year, ?callable $edit = null): string
{
    $raw  = (string) file_get_contents(__DIR__ . '/fixtures/litcal/REAL-civil-' . $nation . '-2027.json');
    $data = (array) json_decode(str_replace('"2027-', '"' . $year . '-', $raw), true);
    $data['settings']['year'] = $year;
    // The real answers are for 2027. A leap year needs 29 February too, or the
    // reader rightly refuses the answer and this test fails for a whole year.
    if (checkdate(2, 29, $year) === true) {
        $data['litcal'][] = ['event_key' => 'LeapDay', 'date' => $year . '-02-29T00:00:00+00:00', 'grade' => 0, 'name' => 'Weekday'];
    }
    if ($edit !== null) {
        $data = $edit($data);
    }

    return (string) json_encode($data);
}

function lcServe(string $nation, int $year, string $body, int $status = 200): void
{
    global $stubDir;
    $name = 'api_v5_calendar_nation_' . $nation . '_' . $year;
    file_put_contents($stubDir . '/body.' . $name, $body);
    file_put_contents($stubDir . '/status.' . $name, (string) $status);
}

/** Both years for the nations the test uses. */
function lcServeAll(): void
{
    global $thisYear;
    foreach (['US', 'CA', 'VA'] as $nation) {
        foreach ([$thisYear, $thisYear + 1] as $year) {
            lcServe($nation, $year, lcAnswer($nation, $year));
        }
    }
}

function lcAsked(): int
{
    global $stubDir;

    return count(array_filter(explode("\n", (string) @file_get_contents($stubDir . '/requests.log'))));
}

function lcPost(array $who, string $action, array $extra = []): array
{
    $page = req($who['jar'], 'GET', LC_PAGE);

    return req($who['jar'], 'POST', LC_SAVE, ['csrf_token' => hh_token($page['body']), 'action' => $action] + $extra);
}

function lcFeed(int $siteId): ?array
{
    return q('SELECT * FROM `tblExternalFeeds` WHERE `siteID` = ? AND `litcalNation` IS NOT NULL', 'i', [$siteId])[0] ?? null;
}

/** @return list<array<string,mixed>> the days listed for a calendar */
function lcDays(int $siteId): array
{
    $feed = lcFeed($siteId);

    return $feed === null ? [] : q('SELECT `eventID`, `externalUid`, `eventName`, `startDateTime`, `eventSlug` FROM `tblEvents` WHERE `externalFeedID` = ? AND `isDeleted` = 0 ORDER BY `startDateTime`, `externalUid`', 'i', [(int) $feed['feedID']]);
}

function lcRunJob(): array
{
    // A removal keeps rows stamped in the same second as the run that removes
    // (see FeedImporter::removeMissing()), and real runs are never that close.
    sleep(2);
    q('UPDATE `tblExternalFeeds` SET `nextFetchAt` = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, `refreshLeaseUntil` = NULL WHERE `litcalNation` IS NOT NULL');

    return req('', 'GET', '/cron/import-feeds?key=' . LC_TOKEN);
}

/** As if the stored answers are old enough to be asked for again. */
function lcAgeAnswers(): void
{
    q('UPDATE `tblLiturgicalAnswer` SET `lastAttemptUtc` = UTC_TIMESTAMP() - INTERVAL 2 DAY, `lastSuccessUtc` = `lastSuccessUtc` - INTERVAL 40 DAY');
}

$us = ['nation' => 'US', 'locale' => '', 'audience' => 'members'];

$who = [];
foreach (['member' => $nameMember, 'admin1' => $nameAdmin1, 'admin2' => $nameAdmin2, 'root' => $nameRoot] as $label => $name) {
    $who[$label] = hh_signIn($name);
    ok('S ' . $label . ' signs in', $who[$label]['in'] === true, said($who[$label]['answer']));
}
if (array_filter($who, static fn (array $w): bool => $w['in'] !== true) !== []) {
    hh_finish();
}
$choose = req($who['root']['jar'], 'GET', '/site/choose');
req($who['root']['jar'], 'POST', '/site/switch', ['csrf_token' => hh_token($choose['body']), 'site_id' => '1']);
lcServeAll();

// =============================================================================
head('1  off on a fresh install');
// =============================================================================
$p = req($who['admin1']['jar'], 'GET', LC_PAGE);
ok('1 the page opens, says what is not covered, and offers Switch on', $p['status'] === 200 && str_contains($p['body'], 'There is none for the United Kingdom or Ireland') && str_contains($p['body'], 'no terms of use') && str_contains($p['body'], 'value="switch-on"'), said($p));
lcRunJob();
ok('1 the job asks nobody', lcAsked() === 0);

// =============================================================================
head('13, 15  refusals ask nobody');
// =============================================================================
lcPost($who['admin2'], 'switch-on', $us);
ok('13 a UK organisation without the tick is refused', lcFeed($siteTwo) === null);
lcPost($who['admin1'], 'switch-on', ['nation' => 'GB'] + $us);
ok('13 nation=GB is refused', lcFeed(1) === null);
lcPost($who['admin1'], 'switch-on', ['nation' => 'IT', 'locale' => 'fr_CA', 'otherCountry' => '1'] + $us);
ok('13 French for Italy is refused', lcFeed(1) === null);
ok('15 a member cannot open the page', req($who['member']['jar'], 'GET', LC_PAGE)['status'] === 403);
$tok = hh_token(req($who['member']['jar'], 'GET', '/')['body']);
ok('15 a member cannot press it', req($who['member']['jar'], 'POST', LC_SAVE, ['csrf_token' => $tok, 'action' => 'switch-on'] + $us)['status'] === 403 && lcFeed(1) === null);
req($who['admin1']['jar'], 'POST', LC_SAVE, ['action' => 'switch-on'] + $us);
ok('15 no form token: nothing happens', lcFeed(1) === null);
$p = lcPost($who['admin1'], 'withhold');
ok('15 an organisation administrator cannot withhold', $p['status'] === 403 && q("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'litcal.catholic.withheld' AND `siteID` IS NULL")[0]['settingValue'] === '0', said($p));
ok('13 nobody was asked by any of those', lcAsked() === 0);

// =============================================================================
head('4  preview, then switch on');
// =============================================================================
lcPost($who['admin1'], 'preview', $us);
ok('4 preview asks each year once and makes no calendar', lcAsked() === 2 && lcFeed(1) === null, (string) lcAsked());
$p = req($who['admin1']['jar'], 'GET', LC_PAGE);
ok('4 the preview shows the days per year', str_contains($p['body'], 'What that calendar holds'));
lcPost($who['admin1'], 'switch-on', $us);
$days = lcDays(1);
ok('4 switched on; no second request (stored answers)', lcFeed(1) !== null && lcAsked() === 2, (string) lcAsked());
$next = array_filter($days, static fn (array $d): bool => str_starts_with((string) $d['startDateTime'], (string) ($thisYear + 1)));
$onDate = static function (array $rows, string $key): string {
    foreach ($rows as $r) {
        if (str_ends_with((string) $r['externalUid'], ':' . $key)) {
            return substr((string) $r['startDateTime'], 0, 10);
        }
    }

    return '';
};
if ($thisYear + 1 === 2027) {
    ok('4 Easter 28 March 2027 and Ascension Sunday 9 May', $onDate($next, 'Easter') === '2027-03-28' && $onDate($next, 'Ascension') === '2027-05-09');
}
ok('4 both years listed, 79 main days each', count($days) === 158 && count($next) === 79, count($days) . ' / ' . count($next));
ok('4 the last day of the year before has no vigil entry', array_filter($days, static fn (array $d): bool => str_contains((string) $d['externalUid'], 'vigil')) === []);

// =============================================================================
head('5-6, 10  the same days again; feasts; no extra requests');
// =============================================================================
$ids = array_column($days, 'eventID');
lcRunJob();
ok('5 a run changes nothing', array_column(lcDays(1), 'eventID') === $ids);
for ($i = 0; $i < 5; $i++) {
    lcPost($who['admin1'], 'check-now');
    lcPost($who['admin1'], 'preview', $us);
}
ok('10 five Check now and previews: no new request within a day', lcAsked() === 2, (string) lcAsked());
// A change made within a minute of the last check is saved and then applied by the job.
lcPost($who['admin1'], 'change', ['feasts' => '1'] + $us);
lcRunJob();
$more = lcDays(1);
ok('6 the tick adds feasts and memorials', count($more) > 250 && count($more) < 350, (string) count($more));
lcPost($who['admin1'], 'change', $us);
lcRunJob();
ok('6 unticking takes the same ones away, main days untouched', array_column(lcDays(1), 'eventID') === $ids, (string) count(lcDays(1)));

// =============================================================================
head('7-8  a failed or odd answer removes nothing');
// =============================================================================
foreach (['HTTP 500' => ['x', 500], 'HTTP 429' => ['x', 429], 'HTML' => ['<html></html>', 200], 'an empty list' => [lcAnswer('US', $thisYear, static function (array $d): array {
    $d['litcal'] = [];

    return $d;
}), 200]] as $label => [$body, $status]) {
    lcServe('US', $thisYear, $body, $status);
    lcServe('US', $thisYear + 1, $body, $status);
    lcAgeAnswers();
    lcRunJob();
    ok('7 ' . $label . ': every day kept', array_column(lcDays(1), 'eventID') === $ids, (string) count(lcDays(1)));
}
lcServeAll();
q('DELETE FROM `tblLiturgicalAnswer` WHERE `yearNo` = ?', 'i', [$thisYear + 1]);
lcServe('US', $thisYear + 1, 'x', 500);
$job = lcRunJob();
ok('8 next year fails: this year shown, next year\'s earlier days stay', array_column(lcDays(1), 'eventID') === $ids, $job['body']);
$before = lcAsked();
lcRunJob();
ok('8 and it is not asked again the same day', lcAsked() === $before);
lcServeAll();

// =============================================================================
head('16, 18  the day, its badge, answers, and names shown as text');
// =============================================================================
$day  = lcDays(1)[10];
$page = req($who['member']['jar'], 'GET', '/calendar/event?slug=' . rawurlencode((string) $day['eventSlug']));
ok('16 "Liturgical calendar" badge and its own words', $page['status'] === 200 && str_contains($page['body'], 'data-liturgical-day') && str_contains($page['body'], 'This day comes from the liturgical calendar') && str_contains($page['body'], 'data-public-holiday') === false, said($page));
$tok  = hh_token(req($who['member']['jar'], 'GET', '/')['body']);
req($who['member']['jar'], 'POST', '/calendar/rsvp', ['csrf_token' => $tok, 'eventID' => (string) $day['eventID'], 'response' => 'going', 'slug' => (string) $day['eventSlug']]);
ok('16 an answer is refused', q('SELECT COUNT(*) AS n FROM `tblEventRSVPs` WHERE `eventID` = ?', 'i', [(int) $day['eventID']])[0]['n'] === 0);

lcServe('US', $thisYear, lcAnswer('US', $thisYear, static function (array $d): array {
    foreach ($d['litcal'] as $k => $e) {
        if ($e['event_key'] === 'Easter') {
            $d['litcal'][$k]['name']     = '<b>x</b> Easter';
            $d['litcal'][$k]['readings'] = ['first_reading' => 'selftest-reading'];
        }
    }

    return $d;
}));
lcAgeAnswers();
lcRunJob();
$easter = array_values(array_filter(lcDays(1), static fn (array $d): bool => str_ends_with((string) $d['externalUid'], $thisYear . ':Easter')))[0] ?? null;
$page   = $easter === null ? ['body' => ''] : req($who['member']['jar'], 'GET', '/calendar/event?slug=' . rawurlencode((string) $easter['eventSlug']));
ok('18 a name with tags is never a live tag', $easter !== null && str_contains($page['body'], '<b>x</b>') === false, (string) ($easter['eventName'] ?? 'no Easter'));
$held = (string) json_encode([q('SELECT `entriesJson` FROM `tblLiturgicalAnswer`'), q('SELECT `description` FROM `tblEvents` WHERE `externalFeedID` = ?', 'i', [(int) lcFeed(1)['feedID']])]);
ok('18 no reading is stored anywhere', str_contains($held, 'selftest-reading') === false);

// =============================================================================
head('12, 21  another country; the same dates in any time zone');
// =============================================================================
q('UPDATE `tblSites` SET `timezone` = \'Pacific/Auckland\' WHERE `siteID` = 1');
q('UPDATE `tblSites` SET `timezone` = \'America/Los_Angeles\' WHERE `siteID` = ?', 'i', [$siteTwo]);
lcPost($who['admin1'], 'change', ['nation' => 'CA', 'otherCountry' => '1'] + $us);
lcRunJob();
$feed = lcFeed(1);
ok('12 changed to Canada', ($feed['litcalNation'] ?? '') === 'CA');
ok('12 Canada\'s days replace the US ones', array_filter(lcDays(1), static fn (array $d): bool => str_contains((string) $d['externalUid'], ':US:')) === [] && lcDays(1) !== []);
lcPost($who['admin2'], 'switch-on', ['nation' => 'CA', 'locale' => '', 'audience' => 'members', 'otherCountry' => '1']);
$strip = static fn (array $rows): array => array_map(static fn (array $r): string => $r['externalUid'] . ' ' . $r['startDateTime'], $rows);
ok('21 Auckland and Los Angeles hold the same dates', lcFeed($siteTwo) !== null && $strip(lcDays(1)) === $strip(lcDays($siteTwo)), count(lcDays(1)) . ' / ' . count(lcDays($siteTwo)));
ok('9 two organisations share one request for each country and year', q("SELECT COUNT(*) AS n FROM `tblLiturgicalAnswer` WHERE `nation` = 'CA'")[0]['n'] === 2);

// =============================================================================
head('14  withheld, and no longer a church: a pause');
// =============================================================================
$kept = $strip(lcDays(1));
lcPost($who['root'], 'withhold');
lcAgeAnswers();
$before = lcAsked();
lcRunJob();
$p = req($who['admin1']['jar'], 'GET', LC_PAGE);
ok('14 withheld: nobody asked, days stay, no failure counted', lcAsked() === $before && $strip(lcDays(1)) === $kept && (int) lcFeed(1)['consecutiveFailures'] === 0);
ok('14 withheld: the page says why, and offers no Switch or Check', str_contains($p['body'], 'has withheld the Catholic calendar') && str_contains($p['body'], 'value="change"') === false && str_contains($p['body'], 'value="check-now"') === false);
lcPost($who['root'], 'release');
// The other organisation is still a church and would ask, so it waits this one out.
q('UPDATE `tblExternalFeeds` SET `isActive` = 0 WHERE `siteID` = ?', 'i', [$siteTwo]);
q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (1, \'portal.industry\', \'school\', \'\', 0)');
lcRunJob();
ok('14 not a church: nobody asked, days stay', lcAsked() === $before && $strip(lcDays(1)) === $kept, (lcAsked() - $before) . ' asked, ' . count(lcDays(1)) . ' of ' . count($kept) . ' days, ' . (lcFeed(1)['lastFetchStatus'] ?? ''));
q("DELETE FROM `tblSettings` WHERE `siteID` = 1 AND `settingKey` = 'portal.industry'");
q('UPDATE `tblExternalFeeds` SET `isActive` = 1 WHERE `siteID` = ?', 'i', [$siteTwo]);

// =============================================================================
head('20  the columns lost by a restore: switching on again takes the calendar back');
// =============================================================================
$oldFeed = (int) lcFeed(1)['feedID'];
$count   = count(lcDays(1));
q('UPDATE `tblExternalFeeds` SET `litcalNation` = NULL, `litcalLocale` = NULL, `litcalDetail` = NULL, `litcalImportedFor` = NULL WHERE `feedID` = ?', 'i', [$oldFeed]);
$job = req('', 'GET', '/cron/import-feeds?key=' . LC_TOKEN);
lcPost($who['admin1'], 'switch-on', ['nation' => 'CA', 'otherCountry' => '1'] + $us);
ok('20 one calendar, the same one, no day twice', (int) (lcFeed(1)['feedID'] ?? 0) === $oldFeed && count(lcDays(1)) === $count, $count . ' then ' . count(lcDays(1)));

// =============================================================================
head('P  planted faults');
// =============================================================================
/** @param callable():bool $holds true when the portal behaves */
function lcPlant(string $label, string $file, string $find, string $replace, callable $holds): void
{
    $original = hh_plant($file, $find, $replace);
    $held     = $holds();
    $back     = hh_unplant($file, $original);
    ok('P ' . $label . ' is noticed', $held === false && $back === true);
}

lcPlant('trusting the page\'s tick (13)', '_core/LiturgicalCalendar.php', "&& \$text('otherCountry') !== '1'", '&& false', static function () use ($who, $siteTwo): bool {
    $feed = lcFeed($siteTwo);
    q('DELETE FROM `tblEvents` WHERE `externalFeedID` = ?', 'i', [(int) $feed['feedID']]);
    q('DELETE FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [(int) $feed['feedID']]);
    lcPost($who['admin2'], 'switch-on', ['nation' => 'CA', 'locale' => '', 'audience' => 'members']);

    return lcFeed($siteTwo) === null;
});

lcPlant('using the holiday facts for these days (16)', '_core/HolidayEventFacts.php', "if (\$liturgical !== null) {", 'if (false) {', static function () use ($who): bool {
    $day  = lcDays(1)[10];
    $page = req($who['member']['jar'], 'GET', '/calendar/event?slug=' . rawurlencode((string) $day['eventSlug']));

    return str_contains($page['body'], 'data-liturgical-day');
});

lcPlant('ignoring "withheld" at refresh (14)', '_core/LiturgicalCalendar.php', "self::FAMILY, self::SERVICE) === false ? null : 'withheld';", "self::FAMILY, self::SERVICE) === null ? null : null;", static function () use ($who): bool {
    lcPost($who['root'], 'withhold');
    lcAgeAnswers();
    $before = lcAsked();
    lcRunJob();
    $held = lcAsked() === $before;
    lcPost($who['root'], 'release');

    return $held;
});

// =============================================================================
head('19  518 not run');
// =============================================================================
q('DELETE FROM `tblEvents` WHERE `externalFeedID` IN (SELECT `feedID` FROM `tblExternalFeeds` WHERE `litcalNation` IS NOT NULL)');
q('DELETE FROM `tblExternalFeeds` WHERE `litcalNation` IS NOT NULL');
q('ALTER TABLE `tblExternalFeeds` DROP INDEX `uq_feed_litcal_slot`');
q('ALTER TABLE `tblExternalFeeds` DROP COLUMN `litcalSlot`, DROP COLUMN `litcalNation`, DROP COLUMN `litcalLocale`, DROP COLUMN `litcalDetail`, DROP COLUMN `litcalImportedFor`');
$job = req('', 'GET', '/cron/import-feeds?key=' . LC_TOKEN);
$p   = req($who['admin1']['jar'], 'GET', LC_PAGE);
$f   = req($who['admin1']['jar'], 'GET', '/admin/calendar/feeds');
$h   = req($who['admin1']['jar'], 'GET', '/admin/calendar/holidays');
ok('19 the job, the calendars list and public holidays still work', str_contains($job['body'], 'done: due=') && $f['status'] === 200 && $h['status'] === 200, said($f) . said($h));
ok('19 the page says the upgrade is needed', $p['status'] === 200 && str_contains($p['body'], 'database upgrade first'), said($p));
// Put the columns back for the clean-up, by running the upgrade itself.
foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(dirname(__DIR__) . '/web/_sql/518_liturgical_calendar.sql'))) ?: [])) as $statement) {
    q_plain($statement);
}
ok('19 running the upgrade brings the columns back', q("SHOW COLUMNS FROM `tblExternalFeeds` LIKE 'litcalSlot'") !== []);

/** For the upgrade file's statements (PREPARE and SET cannot be prepared again). */
function q_plain(string $sql): void
{
    global $db;
    $result = $db->query($sql);
    if ($result instanceof mysqli_result) {
        $result->free();
    }
}

hh_finish();
