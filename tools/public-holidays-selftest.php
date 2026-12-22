<?php
// Path: tools/public-holidays-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Public holidays, driven over real HTTP 🎉 (D-288, D-290, package P5)
 * -----------------------------------------------------------------------------
 * `tools/holiday-sources-selftest.php` proves the readers, the postcode rules and
 * the importer's holiday path by calling the classes. THIS file drives the real
 * administrator pages and the real scheduled job, as people and the scheduler
 * would, on a fresh database, against a small stand-in for the published lists
 * (`tools/holiday-source-stub.php`):
 *
 *   A  who may do what: a visitor, an ordinary member, another organisation's
 *      administrator, a missing or wrong form token. Nothing is written and no
 *      request reaches the stand-in.
 *   B  the page as first opened: it suggests a place and gives its reason,
 *      chooses nothing for anybody, and asks nobody outside.
 *   C  "Show me the dates": reads the list and writes nothing.
 *   D  Switch on, then who sees the dates (members only, then everyone).
 *   E  an official source wins: the general list is refused for a country with
 *      a built-in official list, however it is posted.
 *   F  change the place, Check now, a renamed and a withdrawn date, a bad,
 *      empty, cut or failed answer that must remove nothing, and an answer
 *      holding a single year.
 *   G  the scheduled job (`cron/import-feeds`) picks the calendar up, with its
 *      own key, and an other organisation's calendar stays its own.
 *   H  nothing hand-made and no other calendar is ever touched.
 *   I  the Ordnance Survey key box is never filled in, and the key and the
 *      postcode are found nowhere they should not be.
 *   J  the page and the privacy words claim only what was tested.
 *   K  a calendar that lost its holiday columns (as after an old restore) keeps
 *      its events and is not an error.
 *   L  PLANTS: each fault is put into the SCRATCH copy, the named check must go
 *      red, and the file is put back byte for byte.
 *
 * WHAT THIS DOES AND DOES NOT DRIVE (said plainly; the real services were never
 * called from the machine this was written on):
 *   DRIVEN: the real pages, the real importer, the real `SafeFetch::get()` path
 *   with its size, time and redirect limits, and the real job page.
 *   NOT DRIVEN: the real GOV.UK and OpenHolidays answers (every body here is
 *   hand-made from their published descriptions); the certificate check and the
 *   https-only rule (the stand-in is plain http reached through the two
 *   test-only hooks `HolidaySources::$selfTestUrls` and
 *   `SafeFetch::$testResolverOverride`; `safefetch-selftest.php` covers those
 *   rules alone); the 20-second slow-answer path (a delay that long is not
 *   waited for); an Ordnance Survey look-up (driven in
 *   `nation-button-selftest.php` against a stand-in, not here); a second administrator racing the first (the importer's
 *   own race is driven in `holiday-sources-selftest.php`, part B7).
 *
 * Usage:  SELFTEST_DB_NAME=selftest_… [SELFTEST_DB_PORT=…] [SELFTEST_DB_PASS=…] \
 *             php tools/public-holidays-selftest.php
 *         (SELFTEST_WEB_PORT default 9441; the database must hold full_schema.sql.)
 * Exit:   0 only when every check ran and passed.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

require __DIR__ . '/holiday-harness.php';

const HP_FROM   = 943101;
const HP_TO     = 943199;
const HP_NAME   = 'Selftest HP';
const HP_SITE2  = 'selftest-hp-two';
const HP_PCODE  = 'EH1 1YZ';   // organisation one's postcode (Scotland)
const HP_PCODE2 = 'BT1 1AA';   // organisation two's postcode (Northern Ireland)

$hpStubProc = null;

function hpRemoveWorld(): void
{
    global $hpStubProc;
    if (is_resource($hpStubProc) === true) {
        proc_terminate($hpStubProc);
        proc_close($hpStubProc);
        $hpStubProc = null;
    }
    $two = q('SELECT `siteID` FROM `tblSites` WHERE `siteKey` = ?', 's', [HP_SITE2]);
    $sites = [1];
    if ($two !== []) {
        $sites[] = (int) $two[0]['siteID'];
    }
    foreach ($sites as $site) {
        q('DELETE FROM `tblEvents` WHERE `siteID` = ? AND (`eventName` LIKE \'Selftest HP %\' OR `externalFeedID` IN (SELECT `feedID` FROM `tblExternalFeeds` WHERE `siteID` = ? AND (`holidaySource` IS NOT NULL OR `name` LIKE \'Selftest HP %\')))', 'ii', [$site, $site]);
        q('DELETE FROM `tblExternalFeeds` WHERE `siteID` = ? AND (`holidaySource` IS NOT NULL OR `name` LIKE \'Selftest HP %\')', 'i', [$site]);
        q('DELETE FROM `tblEventCategories` WHERE `siteID` = ? AND `categorySlug` = \'public-holidays\'', 'i', [$site]);
        q('DELETE FROM `tblSettings` WHERE `siteID` = ? AND `settingKey` IN (\'org.address.countryCode\', \'org.address.postcode\', \'org.address.region\', \'ukgov.os.apiKey\', \'ukgov.bankHolidays.enabled\')', 'i', [$site]);
    }
    q('DELETE FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` = \'ukgov.os.apiKey\'');
    q('UPDATE `tblSettings` SET `settingValue` = \'0\' WHERE `siteID` IS NULL AND `settingKey` = \'ukgov.bankHolidays.withheld\'');
    q('DELETE FROM `tblActivityLogs` WHERE `activityDescription` LIKE \'%' . 'EH1 1YZ%\'');
    hh_removePeople(HP_FROM, HP_TO);
    if ($two !== []) {
        q('DELETE FROM `tblUserSites` WHERE `siteID` = ?', 'i', [(int) $two[0]['siteID']]);
        q('DELETE FROM `tblSites` WHERE `siteID` = ?', 'i', [(int) $two[0]['siteID']]);
    }
    // The job's key: put back the way the schema ships it (sealed, empty).
    q("UPDATE `tblSettings` SET `isSensitive` = 1 WHERE `settingKey` = 'feeds.cron_token' AND `siteID` IS NULL");
}

hh_boot(['tag' => 'hpub', 'port' => 9441, 'removeWorld' => 'hpRemoveWorld',
    'settings' => ['multisite.enabled' => 'false', 'portal.maintenance.active' => '0', 'feeds.cron_token' => 'hp-selftest-job-key']]);
q("UPDATE `tblSettings` SET `isSensitive` = 0 WHERE `settingKey` = 'feeds.cron_token' AND `siteID` IS NULL");

echo "Public holidays over real HTTP — self-test (D-288, D-290, package P5)\n";

if (q("SHOW COLUMNS FROM `tblExternalFeeds` LIKE 'holidaySource'") === []) {
    refuse('the holiday column tblExternalFeeds.holidaySource is not in this database (the holidays upgrade has not been applied)');
}

// =============================================================================
// 🎭 The stand-in for the published lists, and the two test-only hooks
// =============================================================================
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
$stubEnv['HOLIDAY_STUB_DIR'] = $stubDir;
$hpStubProc = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $stubPort, __DIR__ . DIRECTORY_SEPARATOR . 'holiday-source-stub.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stubDir . '/server.out', 'w'], 2 => ['file', $stubDir . '/server.err', 'w']],
    $stubPipes,
    null,
    $stubEnv
);
for ($i = 0; $i < 40 && hh_portAnswers($stubPort) === false; $i++) {
    usleep(250000);
}
if (hh_portAnswers($stubPort) === false) {
    refuse('the stand-in for the holiday lists did not start');
}
$HH['config']['prepend'] = "<?php\n// Test only. Written by tools/public-holidays-selftest.php for one run.\n"
    . "require_once '__WEB__/_core/SafeFetch.php';\nrequire_once '__WEB__/_core/HolidaySources.php';\n"
    . '\\Portal\\Core\\SafeFetch::$testResolverOverride = ' . var_export(['holidays.test' => ['ips' => ['127.0.0.1'], 'port' => $stubPort]], true) . ";\n"
    . '\\Portal\\Core\\HolidaySources::$selfTestUrls = ' . var_export([
        'uk-official' => 'http://holidays.test/uk', 'general-list' => 'http://holidays.test/general',
        'official-address' => 'http://holidays.test/ics', 'data-service' => 'http://holidays.test/service',
    ], true) . ";\n";

/** Serve this body, status and delay for a path from now on. */
function hpServe(string $path, string $body, int $status = 200, int $delay = 0): void
{
    global $stubDir;
    file_put_contents($stubDir . '/body.' . $path, $body);
    file_put_contents($stubDir . '/status.' . $path, (string) $status);
    file_put_contents($stubDir . '/delay.' . $path, (string) $delay);
}

/** @return list<array<string,mixed>> every request the stand-in has seen so far */
function hpLog(): array
{
    global $stubDir;
    $out = [];
    foreach (explode("\n", (string) @file_get_contents($stubDir . '/requests.log')) as $line) {
        if (trim($line) !== '') {
            $out[] = (array) json_decode($line, true);
        }
    }

    return $out;
}

/** The paths asked since the log had $mark entries. @return list<string> */
function hpAsked(int $mark): array
{
    return array_values(array_map(static fn (array $e): string => (string) $e['path'], array_slice(hpLog(), $mark)));
}

/**
 * A hand-made copy of the UK list's shape: the three lists at the top level, no wrapper
 * (see DEV_NOTES, "Public holidays"). Scotland has a 2nd January; Northern Ireland a St Patrick's Day.
 */
function hpUkBody(int $y0, int $y1, array $rename = [], array $drop = []): string
{
    $events = static function (string $nation) use ($y0, $y1, $rename, $drop): array {
        $out = [];
        for ($y = $y0; $y <= $y1; $y++) {
            $days = [[$y . '-01-01', 'New Year\'s Day'], [$y . '-12-25', 'Christmas Day']];
            if ($nation === 'scotland') {
                $days[] = [$y . '-01-02', '2nd January'];
            }
            if ($nation === 'northern-ireland') {
                $days[] = [$y . '-03-17', 'St Patrick\'s Day'];
            }
            foreach ($days as [$date, $title]) {
                if (in_array($date, $drop, true) === true) {
                    continue;
                }
                $out[] = ['title' => $rename[$date] ?? $title, 'date' => $date, 'notes' => '', 'bunting' => true];
            }
        }

        return $out;
    };

    return (string) json_encode([
        'england-and-wales' => ['division' => 'england-and-wales', 'events' => $events('england-and-wales')],
        'scotland'          => ['division' => 'scotland', 'events' => $events('scotland')],
        'northern-ireland'  => ['division' => 'northern-ireland', 'events' => $events('northern-ireland')],
    ]);
}

// =============================================================================
// 🏗️ The world: two organisations, four people, two hand-made events
// =============================================================================
q('INSERT INTO `tblSites` (`siteKey`, `siteName`, `timezone`, `isActive`) VALUES (?, \'Selftest HP Two\', \'Europe/London\', 1)', 's', [HP_SITE2]);
$siteTwo = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
foreach ([[1, 'org.address.countryCode', 'GB'], [1, 'org.address.postcode', HP_PCODE], [$siteTwo, 'org.address.countryCode', 'GB'], [$siteTwo, 'org.address.postcode', HP_PCODE2]] as [$sid, $key, $value]) {
    q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, \'\', 0)', 'iss', [$sid, $key, $value]);
}
$nameMember = hh_person('hpub', 'member', 943101, 1, false, false);
$nameAdmin  = hh_person('hpub', 'admin', 943102, 1, true, false);
$nameAdmin2 = hh_person('hpub', 'admintwo', 943103, $siteTwo, true, false);
hh_start();

$who = [];
foreach (['member' => $nameMember, 'admin' => $nameAdmin, 'admin2' => $nameAdmin2] as $label => $name) {
    $who[$label] = hh_signIn($name);
    ok('S ' . $label . ' signs in through the real sign-in page', $who[$label]['in'] === true, said($who[$label]['answer']));
}
if (array_filter($who, static fn (array $w): bool => $w['in'] !== true) !== []) {
    hh_finish();
}

$year = (int) gmdate('Y');
const PAGE = '/admin/calendar/holidays';
const SAVE = '/admin/calendar/holidays/save';

/** One hand-made event for organisation $site, on a given day. */
function hpHandMade(int $site, string $title, string $day): int
{
    $slug = 'selftest-hp-' . bin2hex(random_bytes(4));
    q('INSERT INTO `tblEvents` (`siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `timezone`, `isAllDay`, `status`, `isPublic`) VALUES (?, ?, ?, ?, ?, \'Europe/London\', 1, \'published\', 1)',
        'issss', [$site, HP_NAME . ' ' . $title, $slug, $day . ' 00:00:00', $day . ' 23:59:59']);

    return (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
}

$handXmas = hpHandMade(1, 'Our own Christmas Day', $year . '-12-25');
// An ordinary calendar of organisation one with its own 25 December.
q('INSERT INTO `tblExternalFeeds` (`siteID`, `name`, `url`, `audienceLevel`, `isActive`) VALUES (1, \'Selftest HP Ordinary\', \'https://example.invalid/o.ics\', \'members\', 1)');
$ordFeed = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
q('INSERT INTO `tblEvents` (`siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `timezone`, `isAllDay`, `status`, `isPublic`, `externalFeedID`, `externalUid`, `importLevel`, `importDetail`, `importApiOptOut`, `importSource`, `externalPrivate`) '
    . 'VALUES (1, \'Selftest HP Their Christmas\', \'selftest-hp-ordinary-xmas\', ?, ?, \'Europe/London\', 1, \'published\', 0, ?, \'selftest-ord-xmas@hp.invalid\', \'members\', \'full\', 0, \'calendar\', 0)',
    'ssi', [$year . '-12-25 00:00:00', $year . '-12-25 23:59:59', $ordFeed]);
$ordXmas = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
// Organisation two: its own holiday calendar (Northern Ireland), already holding two days, not yet due.
q('INSERT INTO `tblExternalFeeds` (`siteID`, `name`, `url`, `audienceLevel`, `isActive`, `holidaySource`, `holidayCountry`, `holidayRegion`, `fetchEveryMins`, `nextFetchAt`) VALUES (?, \'Selftest HP Two Holidays\', ?, \'members\', 1, \'uk-official\', \'GB\', \'northern-ireland\', 1440, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY))', 'is', [$siteTwo, 'https://www.gov.uk/bank-holidays.json']);
$twoFeed = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
hpService($siteTwo, 'ukgov.bankHolidays.enabled', '1');
$twoEvents = [];
foreach ([[$year . '-12-25', 'Christmas Day'], [$year . '-03-17', 'St Patrick\'s Day']] as [$d, $t]) {
    $slug = 'selftest-hp-two-' . bin2hex(random_bytes(4));
    q('INSERT INTO `tblEvents` (`siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `timezone`, `isAllDay`, `status`, `isPublic`, `externalFeedID`, `externalUid`, `importLevel`, `importDetail`, `importApiOptOut`, `importSource`, `externalPrivate`) '
        . 'VALUES (?, ?, ?, ?, ?, \'Europe/London\', 1, \'published\', 0, ?, ?, \'members\', \'full\', 0, \'calendar\', 0)',
        'issssis', [$siteTwo, HP_NAME . ' Two ' . $t, $slug, $d . ' 00:00:00', $d . ' 23:59:59', $twoFeed, 'public-holiday:' . $d . ':1']);
    $twoEvents[] = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
}

/** @return array<string,mixed> the facts that say "nothing of organisation two's, or of anybody's hand, changed" */
function hpUntouched(): array
{
    global $handXmas, $ordXmas, $twoEvents, $twoFeed, $ordFeed;

    return [
        'hand'    => q('SELECT `eventName`, `startDateTime`, `isDeleted` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$handXmas]),
        'ordinary' => q('SELECT `eventName`, `startDateTime`, `isDeleted` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$ordXmas]),
        'two'     => q('SELECT `eventID`, `eventName`, `startDateTime`, `isDeleted` FROM `tblEvents` WHERE `externalFeedID` = ? ORDER BY `eventID`', 'i', [$twoFeed]),
        'twofeed' => q('SELECT `holidaySource`, `holidayRegion`, `audienceLevel`, `isActive` FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$twoFeed]),
        'ordfeed' => q('SELECT `url`, `audienceLevel`, `isActive`, `holidaySource` FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$ordFeed]),
    ];
}
$untouchedAtStart = hpUntouched();

/** The holiday calendar of organisation one, or null. */
function hpFeed(): ?array
{
    $rows = q('SELECT * FROM `tblExternalFeeds` WHERE `siteID` = 1 AND `holidaySource` IS NOT NULL');

    return $rows[0] ?? null;
}

/** Live (not removed) dates of the holiday calendar, date => [eventID, name]. @return array<string,array{0:int,1:string,2:int}> */
function hpDates(bool $withRemoved = false): array
{
    $feed = hpFeed();
    if ($feed === null) {
        return [];
    }
    $out = [];
    foreach (q('SELECT `eventID`, `eventName`, `startDateTime`, `isDeleted` FROM `tblEvents` WHERE `externalFeedID` = ?' . ($withRemoved ? '' : ' AND `isDeleted` = 0') . ' ORDER BY `startDateTime`, `eventID`', 'i', [(int) $feed['feedID']]) as $r) {
        $out[substr((string) $r['startDateTime'], 0, 10)] = [(int) $r['eventID'], (string) $r['eventName'], (int) $r['isDeleted']];
    }

    return $out;
}

/** Press a button on the holidays page as one of the people; the form token comes from the real page first. */
function hpPress(string $label, array $fields, ?string $token = null, bool $aged = true): array
{
    global $who;
    if (($fields['action'] ?? '') === 'change') {
        sleep(1); // see hpDue(): a removal is for what an EARLIER second saw
    }
    if ($aged === true) {
        // A manual check is refused within a minute of the last one (FeedImporter::MANUAL_MIN_SECONDS), so a
        // test that presses several buttons in a row first makes the earlier runs look old. F23 tests the refusal itself.
        q('UPDATE `tblExternalFeedRuns` SET `startedAt` = `startedAt` - INTERVAL 10 MINUTE WHERE `startedAt` > UTC_TIMESTAMP() - INTERVAL 5 MINUTE');
    }
    $page = req($who[$label]['jar'], 'GET', PAGE);
    $tok  = $token ?? hh_token($page['body']);

    return req($who[$label]['jar'], 'POST', SAVE, ['csrf_token' => $tok] + $fields);
}

/** Switch the Bank Holidays service on or off for one organisation, or withhold it for the installation (D-291). */
function hpService(?int $site, string $key, string $value): void
{
    if ($site === null) {
        q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `siteID` IS NULL AND `settingKey` = ?', 'ss', [$value, $key]);

        return;
    }
    q('INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`, `updatedAt`) VALUES (?, ?, 0, ?, NOW()) ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)', 'ssi', [$key, $value, $site]);
}

/** The words on the page the admin sees next (the flash message and the cards), tags removed. */
function hpWords(string $label = 'admin'): string
{
    global $who;

    return hpText(req($who[$label]['jar'], 'GET', PAGE)['body']);
}

/** The words of a page: scripts and styles removed, tags removed, spaces folded. */
function hpText(string $html): string
{
    $html = (string) preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $html);

    return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
}

/** The fields for "the built-in UK list, this nation, for these people". */
function hpScot(string $region = 'scotland', string $audience = 'members'): array
{
    return ['country' => 'GB', 'confirmPlace' => '1', 'kind' => 'official', 'region' => $region, 'audience' => $audience];
}

/** Make the holiday calendar due and forget its content fingerprint, so the next check really reads the list. */
function hpDue(): void
{
    // A run's "last seen" moments have one-second resolution, and a removal is for what an EARLIER moment saw.
    sleep(1);
    q('UPDATE `tblExternalFeeds` SET `lastContentHash` = NULL, `nextFetchAt` = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, `refreshLeaseUntil` = NULL WHERE `siteID` = 1 AND `holidaySource` IS NOT NULL');
}

// The stand-in starts by serving the whole of last year, this year and next year.
hpServe('uk', hpUkBody($year - 1, $year + 1));

// =============================================================================
head('A. Who may do what — and nothing reaches the lists');
// =============================================================================
$mark = count(hpLog());
$v = req('', 'GET', PAGE);
ok('A01 a visitor is sent to sign in', $v['status'] === 302 && str_contains($v['location'], 'login') === true, said($v));
$m = req($who['member']['jar'], 'GET', PAGE);
ok('A02 an ordinary member is refused (403) and sees no form', $m['status'] === 403 && str_contains($m['body'], 'holidays-form') === false, said($m));
$x = req($who['admin2']['jar'], 'GET', PAGE);
ok('A03 the administrator of ANOTHER organisation does not get the page', $x['status'] !== 200 || str_contains($x['body'], 'holidays-form') === false, said($x));

// A member's form token: the hand-made event page carries one.
$evPage = req($who['member']['jar'], 'GET', '/calendar/event?slug=' . rawurlencode((string) q('SELECT `eventSlug` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$handXmas])[0]['eventSlug']));
$memberToken = hh_token($evPage['body']);
ok('A04 the made-up member has a real form token to post with', $memberToken !== '', said($evPage));

$memberPost  = static fn (): array => req($who['member']['jar'], 'POST', SAVE, ['csrf_token' => $memberToken] + hpScot('scotland'));
$refusedWith = static fn (array $a): bool => $a['status'] === 403 && hpFeed() === null;
$post = $memberPost();
ok('A05 a member posting a real switch-on is refused (403) and nothing is made', $refusedWith($post), said($post));
$post = req($who['admin2']['jar'], 'POST', SAVE, ['csrf_token' => hh_token(req($who['admin2']['jar'], 'GET', '/dashboard')['body'])] + hpScot('scotland'));
ok('A06 the other organisation\'s administrator posting here changes nothing of organisation one', hpFeed() === null && $post['status'] !== 200, said($post));
$post = req($who['admin']['jar'], 'POST', SAVE, ['csrf_token' => 'not-a-token'] + hpScot('scotland'));
ok('A07 a wrong form token writes nothing and says so', hpFeed() === null && str_contains(hpWords(), 'Invalid or expired form token') === true, said($post));
$post = req($who['admin']['jar'], 'POST', SAVE, hpScot('scotland'));
ok('A08 a missing form token writes nothing', hpFeed() === null, said($post));
$get = req($who['admin']['jar'], 'GET', SAVE);
ok('A09 opening the save address by hand just goes back to the page', $get['status'] === 302 && str_contains($get['location'], 'admin/calendar/holidays') === true, said($get));
ok('A10 none of that sent a request to the lists', hpAsked($mark) === [], json_encode(hpAsked($mark)));

// =============================================================================
head('B. The page as first opened');
// =============================================================================
$mark = count(hpLog());
$open = req($who['admin']['jar'], 'GET', PAGE);
$words = hpText($open['body']);
ok('B01 an administrator gets the page', $open['status'] === 200 && str_contains($open['body'], 'id="holidays-form"') === true, said($open));
ok('B02 it suggests Scotland and says why (the postcode area)', str_contains($words, 'We think: United Kingdom — Scotland') === true && str_contains($words, 'because the postcode begins EH') === true, substr($words, 0, 300));
ok('B03 it never names organisation two\'s nation or postcode', str_contains($words, 'Northern Ireland') === false || str_contains($words, 'We think: United Kingdom — Northern') === false);
$pre = static function (string $body): bool {
    // Nothing is chosen for anybody: no country selected, no source ticked, no nation selected, the confirm box empty.
    return preg_match('/<option[^>]*selected/i', substr($body, (int) strpos($body, 'id="holidays-form"'))) !== 1
        && preg_match('/name="kind"[^>]*checked/i', $body) !== 1
        && preg_match('/name="confirmPlace"[^>]*checked/i', $body) !== 1
        && preg_match('/id="hol-[a-z]+"[^>]*\schecked/i', $body) !== 1;
};
ok('B04 nothing is pre-chosen: the suggestion is only words', $pre($open['body']) === true);
ok('B05 organisation two\'s calendar is not shown as organisation one\'s', str_contains($open['body'], 'id="holidays-status"') === false);
ok('B06 opening the page made no request to the lists', hpAsked($mark) === [], json_encode(hpAsked($mark)));

// =============================================================================
head('C. "Show me the dates" reads and writes nothing');
// =============================================================================
$mark = count(hpLog());
$before = hpUntouched();
$noConfirm = hpPress('admin', ['action' => 'preview'] + array_diff_key(hpScot(), ['confirmPlace' => 1]));
ok('C01 a preview without the confirm tick is refused and asks nobody', count(hpAsked($mark)) === 0 && str_contains(hpWords(), 'confirm the place') === true, said($noConfirm));
$general = hpPress('admin', ['action' => 'preview', 'country' => 'GB', 'confirmPlace' => '1', 'kind' => 'general', 'noOfficial' => '1']);
ok('C02 a preview of the general list for the United Kingdom is refused before any request', hpAsked($mark) === [] && str_contains(hpWords(), 'general list is not used there') === true, said($general));
// 🇬🇧 The UK list is the Bank Holidays service (D-291): off for this organisation, or withheld, nothing is asked.
$mark2 = count(hpLog());
hpPress('admin', ['action' => 'preview'] + hpScot());
$wOff = hpWords(); // the flash shows once: read it once
ok('C02a a preview of the UK list while the Bank Holidays service is switched off asks nobody and says why', hpAsked($mark2) === [] && str_contains($wOff, 'Bank Holidays service is switched off') === true && str_contains($wOff, 'Admin, Integrations, UK government services') === true, substr($wOff, 0, 300));
hpService(1, 'ukgov.bankHolidays.enabled', '1');
hpService(null, 'ukgov.bankHolidays.withheld', '1');
hpPress('admin', ['action' => 'preview'] + hpScot());
$wHeld = hpWords();
ok('C02b withheld by the installation beats an organisation that switched it on: nobody is asked and the words say withheld', hpAsked($mark2) === [] && str_contains($wHeld, 'withheld by whoever runs this installation') === true, substr($wHeld, 0, 300));
hpService(null, 'ukgov.bankHolidays.withheld', '0');
$prev = hpPress('admin', ['action' => 'preview'] + hpScot());
$words = hpWords();
ok('C03 a good preview goes back to the page', $prev['status'] === 302, said($prev));
$prevPage = req($who['admin']['jar'], 'GET', PAGE);
hpPress('admin', ['action' => 'preview'] + hpScot()); // the preview waits in the session for ONE page view: draw it
$shown = req($who['admin']['jar'], 'GET', PAGE);
ok('C04 the page says what the list holds, per year, and that nothing is saved', str_contains($shown['body'], 'What that list holds') === true && str_contains($shown['body'], ($year + 1) . ': 3') === true && str_contains($shown['body'], 'Nothing has been saved') === true, substr(hpText($shown['body']), 0, 300));
ok('C05 it asked the UK list and nothing else, sending no cookie, sign-in or referer', (static function () use ($mark): bool {
    $log = array_slice(hpLog(), $mark);
    foreach ($log as $e) {
        if ($e['path'] !== 'uk' || $e['sent'] !== [] || $e['query'] !== '') {
            return false;
        }
    }

    return $log !== [];
})() === true, json_encode(array_slice(hpLog(), $mark)));
ok('C06 a preview wrote no calendar and no event', hpFeed() === null && hpUntouched() === $before);

// =============================================================================
head('D. Switch on, and who sees the dates');
// =============================================================================
$mark = count(hpLog());
// One press, not two (plan 3.4): the service is OFF for organisation one here, and Switch on turns it on and says so.
q('DELETE FROM `tblSettings` WHERE `siteID` = 1 AND `settingKey` = \'ukgov.bankHolidays.enabled\'');
$on = hpPress('admin', ['action' => 'switch-on'] + hpScot('scotland', 'members'));
$onWords = hpWords();
ok('D00 Switch on also switched the Bank Holidays service on for this organisation, and said so', (string) (q('SELECT `settingValue` AS v FROM `tblSettings` WHERE `siteID` = 1 AND `settingKey` = \'ukgov.bankHolidays.enabled\'')[0]['v'] ?? '') === '1' && str_contains($onWords, 'Bank Holidays service was switched on for this organisation too') === true, substr($onWords, 0, 300));
$feed = hpFeed();
ok('D01 switching on makes ONE holiday calendar for organisation one', $feed !== null && $on['status'] === 302, said($on));
if ($feed === null) {
    hh_finish();
}
$feedId = (int) $feed['feedID'];
ok('D02 it is the built-in UK list, for Scotland, once a day, for members only', $feed['holidaySource'] === 'uk-official' && $feed['holidayRegion'] === 'scotland' && (int) $feed['fetchEveryMins'] === 1440 && $feed['audienceLevel'] === 'members');
$cat = q('SELECT `categoryID`, `displayStyle` FROM `tblEventCategories` WHERE `siteID` = 1 AND `categorySlug` = \'public-holidays\'');
ok('D03 the organisation got a "Public holidays" category, set on the calendar', count($cat) === 1 && (int) $feed['categoryID'] === (int) $cat[0]['categoryID'] && $cat[0]['displayStyle'] === 'text');
$dates = hpDates();
ok('D04 the first check ran at once: three years of Scotland\'s three days', count($dates) === 9 && isset($dates[$year . '-01-02']), 'got ' . count($dates));
$row = q('SELECT `isAllDay`, `startDateTime`, `endDateTime`, `timezone` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$dates[$year . '-12-25'][0]])[0];
ok('D05 each is a whole day stored as the published day, in the organisation\'s zone', (int) $row['isAllDay'] === 1 && $row['startDateTime'] === $year . '-12-25 00:00:00' && $row['endDateTime'] === $year . '-12-25 23:59:59' && $row['timezone'] === (string) q('SELECT `timezone` AS z FROM `tblSites` WHERE `siteID` = 1')[0]['z'], json_encode($row));
ok('D06 only the UK list was asked, once', hpAsked($mark) === ['uk'], json_encode(hpAsked($mark)));
$words = hpWords();
ok('D07 the page now shows the source, the place, the last check and the years held', str_contains($words, 'Switched on') === true && str_contains($words, 'United Kingdom — Scotland') === true && str_contains($words, 'Last check') === true && str_contains($words, ($year + 1) . ': 3') === true && str_contains($words, 'The list reaches ' . ($year + 1)) === true, substr($words, 0, 500));
$slugOf = static fn (int $id): string => (string) q('SELECT `eventSlug` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$id])[0]['eventSlug'];
$xmasSlug = $slugOf($dates[$year . '-12-25'][0]);
$asMember = req($who['member']['jar'], 'GET', '/calendar/event?slug=' . rawurlencode($xmasSlug));
$asVisitor = req('', 'GET', '/calendar/event?slug=' . rawurlencode($xmasSlug));
ok('D08 members only: a member sees the holiday (with its badge) and a signed-out visitor does not', $asMember['status'] === 200 && str_contains($asMember['body'], 'data-public-holiday') === true && str_contains($asVisitor['body'], 'Christmas Day') === false, said($asVisitor));
$year1 = req($who['member']['jar'], 'GET', '/calendar?view=year&date=' . $year . '-01-01');
ok('D09 the year view lists the holiday for a member', str_contains($year1['body'], 'Christmas Day') === true, said($year1));
$all = hpPress('admin', ['action' => 'change'] + hpScot('scotland', 'public'));
$asVisitor = req('', 'GET', '/calendar/event?slug=' . rawurlencode($xmasSlug));
ok('D10 everyone: the same dates are now shown to a signed-out visitor, as for any copied calendar', (string) hpFeed()['audienceLevel'] === 'public' && $asVisitor['status'] === 200 && str_contains($asVisitor['body'], 'Christmas Day') === true, said($asVisitor));
// D10b/D10c (check round 2): the form must show what is STORED. `$val` used to be built before the saved choice was
// put in `$typed`, so a saved "everyone" drew as "Members only", and a plain Save could change who sees the dates.
$hpShown = static function (): array {
    global $who;
    $b = req($who['admin']['jar'], 'GET', '/admin/calendar/holidays')['body'];

    return [
        'public'   => preg_match('#value="public" id="hol-aud-public" checked#', $b) === 1,
        'members'  => preg_match('#value="members"[^>]*id="hol-aud-members" checked|id="hol-aud-members"[^>]*checked#', $b) === 1,
        'scotland' => preg_match('#<option value="scotland" selected#', $b) === 1,
        'country'  => preg_match('#<option value="GB" selected#', $b) === 1,
        'official' => preg_match('#id="hol-kind-official" checked|id="hol-kind-official"[^>]*checked#', $b) === 1,
    ];
};
$shown = $hpShown();
ok('D10b on first load the form shows the STORED choice: everyone, Scotland, Great Britain, the UK list (not "Members only")',
    $shown['public'] === true && $shown['members'] === false && $shown['scotland'] === true && $shown['country'] === true && $shown['official'] === true, json_encode($shown));
$sameBefore = (string) hpFeed()['audienceLevel'] . '/' . (string) hpFeed()['holidayRegion'];
hpPress('admin', ['action' => 'change', 'country' => 'GB', 'confirmPlace' => '1', 'kind' => 'official'
    , 'region' => $shown['scotland'] === true ? 'scotland' : '', 'audience' => $shown['public'] === true ? 'public' : 'members']);
ok('D10c a Save that touches nothing (the page\'s own values posted back) leaves who sees the dates unchanged', (string) hpFeed()['audienceLevel'] . '/' . (string) hpFeed()['holidayRegion'] === $sameBefore, $sameBefore);
hpPress('admin', ['action' => 'change'] + hpScot('scotland', 'members'));
$asVisitor = req('', 'GET', '/calendar/event?slug=' . rawurlencode($xmasSlug));
ok('D11 and back to members only hides them from the visitor again', (string) hpFeed()['audienceLevel'] === 'members' && str_contains($asVisitor['body'], 'Christmas Day') === false);
$again = hpPress('admin', ['action' => 'switch-on'] + hpScot('scotland', 'members'));
ok('D12 pressing "switch on" a second time makes no second calendar', (int) q('SELECT COUNT(*) AS n FROM `tblExternalFeeds` WHERE `siteID` = 1 AND `holidaySource` IS NOT NULL')[0]['n'] === 1, said($again));
$idsAfterOn = array_map(static fn (array $d): int => $d[0], hpDates());
ok('D13 organisation one\'s hand-made and other calendars, and all of organisation two, are as they were', hpUntouched() === $untouchedAtStart);

// =============================================================================
head('E. An official source wins over the general list');
// =============================================================================
$snapshot = q('SELECT `holidaySource`, `holidayCountry`, `holidayRegion`, `holidayImportedFor`, `url`, `audienceLevel` FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0];
$mark = count(hpLog());
$gen = static fn (): array => hpPress('admin', ['action' => 'change', 'country' => 'GB', 'confirmPlace' => '1', 'kind' => 'general', 'noOfficial' => '1', 'regionGeneral' => '', 'audience' => 'members']);
$g1 = $gen();
$wordsE = hpWords();
$sameRow = static fn (): bool => q('SELECT `holidaySource`, `holidayCountry`, `holidayRegion`, `holidayImportedFor`, `url`, `audienceLevel` FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0] === $snapshot;
ok('E01 the general list posted for the United Kingdom, with the "I know of none" tick, is refused with the reason', str_contains($wordsE, 'An official list is known for that country') === true && $sameRow() === true, said($g1));
$g2 = hpPress('admin', ['action' => 'change', 'country' => 'GB', 'confirmPlace' => '1', 'kind' => 'general', 'audience' => 'members']);
ok('E02 and without the tick', $sameRow() === true && str_contains(hpWords(), 'general list') === true, said($g2));
$g3 = hpPress('admin', ['action' => 'switch-on', 'country' => 'GB', 'confirmPlace' => '1', 'kind' => 'general', 'noOfficial' => '1', 'audience' => 'members']);
ok('E03 posted as a "switch on" too', $sameRow() === true && (int) q('SELECT COUNT(*) AS n FROM `tblExternalFeeds` WHERE `siteID` = 1 AND `holidaySource` IS NOT NULL')[0]['n'] === 1, said($g3));
ok('E04 the general list was never asked, and nothing was asked at all', hpAsked($mark) === [], json_encode(hpAsked($mark)));
$de = hpPress('admin', ['action' => 'preview', 'country' => 'DE', 'confirmPlace' => '1', 'kind' => 'general', 'noOfficial' => '1', 'regionGeneral' => 'DE-BY']);
hpServe('general', (string) file_get_contents(__DIR__ . '/fixtures/holidays/openholidays-de.json'));
$de = hpPress('admin', ['action' => 'preview', 'country' => 'DE', 'confirmPlace' => '1', 'kind' => 'general', 'noOfficial' => '1', 'regionGeneral' => 'DE-BY']);
$deLog = array_slice(hpLog(), $mark);
$general = array_values(array_filter($deLog, static fn (array $e): bool => $e['path'] === 'general'));
ok('E05 where NO official source is built in (Germany), the general list may be previewed with the tick, and the request names only the country and years', $general !== [] && str_contains((string) $general[0]['query'], 'countryIsoCode=DE') === true && str_contains((string) $general[0]['query'], 'validFrom=') === true && $general[0]['sent'] === [], json_encode($deLog));
ok('E06 …and that preview wrote nothing to organisation one\'s calendar', hpDates() !== [] && count(hpDates()) === count($idsAfterOn));

// =============================================================================
head('F. Change the place, check again, and bad answers remove nothing');
// =============================================================================
hpServe('uk', hpUkBody($year, $year + 1)); // this list has not published last year
$mark   = count(hpLog());
$before = hpDates(true);
$chg    = hpPress('admin', ['action' => 'change'] + hpScot('england-and-wales'));
$after  = hpDates(true);
ok('F01 changing Scotland to England and Wales kept the shared days under the same event numbers', $after[$year . '-12-25'][0] === $before[$year . '-12-25'][0] && $after[$year . '-01-01'][0] === $before[$year . '-01-01'][0] && (int) $after[$year . '-12-25'][2] === 0, said($chg));
ok('F02 Scotland\'s own days from this year on are gone', (int) $after[$year . '-01-02'][2] === 1 && (int) $after[($year + 1) . '-01-02'][2] === 1);
ok('F03 …but a year the new list does not hold keeps what it had (the planner keeps its past)', (int) $after[($year - 1) . '-01-02'][2] === 0 && (int) $after[($year - 1) . '-12-25'][2] === 0);
ok('F04 the change asked the UK list once', hpAsked($mark) === ['uk'], json_encode(hpAsked($mark)));
ok('F05 the choice is stored with the place and a fingerprint', (string) hpFeed()['holidayRegion'] === 'england-and-wales' && strlen((string) hpFeed()['holidayImportedFor']) === 64);

// A renamed date, a withdrawn date, and a new year arriving.
hpServe('uk', hpUkBody($year - 1, $year + 2, [$year . '-12-25' => 'Christmas Day (renamed)'], [($year + 1) . '-01-01']));
hpDue();
$xmasId = hpDates()[$year . '-12-25'][0];
$mark = count(hpLog());
$chk  = hpPress('admin', ['action' => 'check-now']);
$d    = hpDates(true);
ok('F06 Check now: a renamed holiday keeps its event number and gets the new name', $d[$year . '-12-25'][0] === $xmasId && $d[$year . '-12-25'][1] === 'Christmas Day (renamed)', said($chk));
ok('F07 a date the list withdrew is removed', (int) $d[($year + 1) . '-01-01'][2] === 1);
ok('F08 a year the list has now published is added (the top-up)', isset($d[($year + 2) . '-12-25']) === true && (int) $d[($year + 2) . '-12-25'][2] === 0);
ok('F09 the page says in words when it last worked', str_contains(hpWords(), 'Last check') === true && hpAsked($mark) === ['uk']);

$live = static fn (): array => array_map(static fn (array $r): array => [$r[0], $r[1]], hpDates());
$goodLive = $live();
$badAnswers = [
    'a server error (500)'                       => [hpUkBody($year - 1, $year + 2), 500],
    'a page of HTML instead of the list'         => ['<html><body>Sorry, down for maintenance</body></html>', 200],
    'a list cut off part way'                    => [substr(hpUkBody($year - 1, $year + 2), 0, 400), 200],
    'an empty answer'                            => ['', 200],
    'the right shape but no list for the nation' => [(string) json_encode(['scotland' => ['division' => 'scotland', 'events' => []]]), 200],
    'a nation whose list is empty'               => [(string) json_encode(['england-and-wales' => ['division' => 'england-and-wales', 'events' => []]]), 200],
    'one bad date among good ones'               => [str_replace($year . '-12-25', $year . '-02-31', hpUkBody($year - 1, $year + 2)), 200],
];
$n = 0;
foreach ($badAnswers as $name => [$body, $status]) {
    $n++;
    hpServe('uk', $body, $status);
    hpDue();
    hpPress('admin', ['action' => 'check-now']);
    ok('F1' . $n . ' ' . $name . ': nothing is removed or changed', $live() === $goodLive, json_encode(array_diff_key($live(), $goodLive)));
}
ok('F20 …and the page says the last check did not work, in words, without any address', (static function (): bool {
    $w = hpWords();
    $at = (int) strpos($w, 'Last check');
    $line = substr($w, $at, 160);

    return $at > 0 && str_contains($line, 'Refreshed') === false && str_contains($line, 'http') === false && str_contains($line, 'gov.uk') === false;
})() === true, '');

// The one-minute pause between presses is real and says so.
hpServe('uk', hpUkBody($year - 1, $year + 1));
hpDue();
hpPress('admin', ['action' => 'check-now']);
$mark = count(hpLog());
hpPress('admin', ['action' => 'check-now'], null, false);
ok('F23 a second "Check now" within a minute is refused with words and asks nobody', hpAsked($mark) === [] && str_contains(hpWords(), 'Please wait a minute') === true, substr(hpWords(), 0, 200));

// A VALID answer that holds only one year must not remove the others.
hpServe('uk', hpUkBody($year + 1, $year + 1));
hpDue();
hpPress('admin', ['action' => 'check-now']);
$d = hpDates();
ok('F21 an answer holding only next year leaves last year, this year and the year after untouched', isset($d[($year - 1) . '-12-25']) === true && isset($d[$year . '-12-25']) === true && isset($d[($year + 2) . '-12-25']) === true);
ok('F22 organisation one\'s hand-made and other calendars, and all of organisation two, are as they were', hpUntouched() === $untouchedAtStart);

// =============================================================================
head('G. The scheduled job, and an organisation that is not ours');
// =============================================================================
hpServe('uk', hpUkBody($year - 1, $year + 1, [$year . '-12-25' => 'Christmas Day']));
hpDue();
q('UPDATE `tblExternalFeeds` SET `nextFetchAt` = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, `lastContentHash` = NULL WHERE `feedID` = ?', 'i', [$twoFeed]);
$mark = count(hpLog());
$wrong = req('', 'GET', '/cron/import-feeds?key=nope');
ok('G01 the job refuses a wrong key and asks nobody', $wrong['status'] === 403 && hpAsked($mark) === [], said($wrong));
$job = req('', 'GET', '/cron/import-feeds?key=hp-selftest-job-key');
ok('G02 with its key the job runs', $job['status'] === 200, said($job));
ok('G03 it picked up both organisations\' holiday calendars, by number, with no name or address printed', str_contains($job['body'], (string) $feedId) === true && str_contains($job['body'], 'bank-holidays') === false && str_contains($job['body'], 'Selftest HP') === false, substr($job['body'], 0, 300));
ok('G04 it asked the UK list for each of the two calendars, and for nothing else', hpAsked($mark) === ['uk', 'uk'], json_encode(hpAsked($mark)));
$d = hpDates();
ok('G05 organisation one got its own nation back (the earlier rename was undone by the list)', $d[$year . '-12-25'][1] === 'Christmas Day' && isset($d[$year . '-01-02']) === false);
$two = q('SELECT `eventName`, `startDateTime` FROM `tblEvents` WHERE `externalFeedID` = ? AND `isDeleted` = 0 ORDER BY `startDateTime`', 'i', [$twoFeed]);
$twoNames = array_column($two, 'eventName');
ok('G06 organisation two got Northern Ireland\'s days into ITS calendar and none of Scotland\'s or England\'s', in_array('St Patrick\'s Day', $twoNames, true) === true && in_array('2nd January', $twoNames, true) === false);
ok('G07 and not one of organisation two\'s days was written into organisation one', (int) q('SELECT COUNT(*) AS n FROM `tblEvents` WHERE `siteID` = 1 AND `eventName` = \'St Patrick\\\'s Day\'')[0]['n'] === 0);
$onTwo = (int) q('SELECT COUNT(*) AS n FROM `tblEvents` WHERE `siteID` = ? AND `externalFeedID` IS NOT NULL', 'i', [$siteTwo])[0]['n'];
$two1 = hpPress('admin2', ['action' => 'check-now']);
ok('G08 organisation one\'s administrator\'s Check now never reaches organisation two\'s calendar (it ran only for one)', (int) q('SELECT COUNT(*) AS n FROM `tblEvents` WHERE `siteID` = ? AND `externalFeedID` IS NOT NULL', 'i', [$siteTwo])[0]['n'] === $onTwo, said($two1));

// =============================================================================
head('G2. The Bank Holidays service governs the UK list (D-291, check round 1 F1)');
// =============================================================================
$datesBefore = count(hpDates());
$failuresBefore = (int) hpFeed()['consecutiveFailures'];
hpService(1, 'ukgov.bankHolidays.enabled', '0');
q('UPDATE `tblExternalFeeds` SET `nextFetchAt` = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE `feedID` = ?', 'i', [$feedId]);
$mark = count(hpLog());
$off = hpPress('admin', ['action' => 'check-now']);
ok('G10 Check now with the service switched off asks nobody, keeps every date and counts no failure', hpAsked($mark) === [] && count(hpDates()) === $datesBefore && (int) hpFeed()['consecutiveFailures'] === $failuresBefore, said($off));
$offPage = req($who['admin']['jar'], 'GET', PAGE)['body'];
ok('G11 the page says the list is paused and why, and that the dates stay', str_contains($offPage, 'data-uk-service-off') === true && str_contains(hpText($offPage), 'Bank Holidays service is switched off') === true && str_contains(hpText($offPage), 'stay as they are') === true);
q('UPDATE `tblExternalFeeds` SET `nextFetchAt` = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE `feedID` IN (?, ?)', 'ii', [$feedId, $twoFeed]);
$mark = count(hpLog());
$jobOff = req('', 'GET', '/cron/import-feeds?key=hp-selftest-job-key');
ok('G12 the job asks the UK list only for the organisation that has the service on', $jobOff['status'] === 200 && hpAsked($mark) === ['uk'], json_encode(hpAsked($mark)));
hpService(1, 'ukgov.bankHolidays.enabled', '1');
hpService(null, 'ukgov.bankHolidays.withheld', '1');
q('UPDATE `tblExternalFeeds` SET `nextFetchAt` = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE `feedID` IN (?, ?)', 'ii', [$feedId, $twoFeed]);
$mark = count(hpLog());
req('', 'GET', '/cron/import-feeds?key=hp-selftest-job-key');
$wPress = hpPress('admin', ['action' => 'check-now']);
ok('G13 withheld by the installation: the job and Check now ask nobody for either organisation, and the page says withheld', hpAsked($mark) === [] && str_contains(hpWords(), 'withheld by whoever runs this installation') === true, said($wPress));
hpService(null, 'ukgov.bankHolidays.withheld', '0');
q('UPDATE `tblExternalFeeds` SET `nextFetchAt` = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE `feedID` = ?', 'i', [$feedId]);
$mark = count(hpLog());
hpPress('admin', ['action' => 'check-now']);
ok('G14 released and switched on again, the list is asked once more', hpAsked($mark) === ['uk'], json_encode(hpAsked($mark)));

// =============================================================================
head('H. Hand-made events and other calendars are never touched');
// =============================================================================
$now = hpUntouched();
ok('H01 the hand-made 25 December is unchanged', $now['hand'] === $untouchedAtStart['hand']);
ok('H02 another calendar\'s own 25 December is unchanged', $now['ordinary'] === $untouchedAtStart['ordinary'] && $now['ordfeed'] === $untouchedAtStart['ordfeed']);
$remove = (static function () use ($who, $feedId): array {
    $page = req($who['admin']['jar'], 'GET', PAGE);

    return req($who['admin']['jar'], 'POST', '/admin/calendar/feeds/save', ['csrf_token' => hh_token($page['body']), 'feedID' => (string) $feedId, 'action' => 'pause', 'back' => 'list']);
})();
$paused = (int) q('SELECT `isActive` AS a FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0]['a'];
$asMember = req($who['member']['jar'], 'GET', '/calendar/event?slug=' . rawurlencode($xmasSlug));
ok('H03 Pause hides the dates but keeps them', $paused === 0 && (int) q('SELECT COUNT(*) AS n FROM `tblEvents` WHERE `externalFeedID` = ?', 'i', [$feedId])[0]['n'] >= 9, said($remove));
$resume = req($who['admin']['jar'], 'POST', '/admin/calendar/feeds/save', ['csrf_token' => hh_token(req($who['admin']['jar'], 'GET', PAGE)['body']), 'feedID' => (string) $feedId, 'action' => 'resume', 'back' => 'list']);
ok('H04 Resume brings the calendar back', (int) q('SELECT `isActive` AS a FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0]['a'] === 1, said($resume));
ok('H05 organisation two is as it was except for the days its own check brought in', hpUntouched()['twofeed'] === $untouchedAtStart['twofeed'] && hpUntouched()['hand'] === $untouchedAtStart['hand']);

/** Post the ordinary "edit a calendar" form for the holiday calendar, trying to give it an address of the person's choosing. */
$ordinaryEdit = static function () use ($who, $feedId): array {
    $page = req($who['admin']['jar'], 'GET', '/admin/calendar/feeds/edit?id=' . $feedId);

    return req($who['admin']['jar'], 'POST', '/admin/calendar/feeds/edit?id=' . $feedId, [
        'csrf_token' => hh_token($page['body']), 'action' => 'save', 'name' => 'Selftest HP renamed by the ordinary form', 'url' => (string) q('SELECT `url` AS u FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0]['u'],
        'fetchEveryMins' => '15', 'timezone' => '', 'categoryID' => '', 'audienceLevel' => 'members',
    ]);
};
$urlBefore = (string) q('SELECT `url` AS u FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0]['u'];
$edit = $ordinaryEdit();
$rowNow = q('SELECT `url`, `name`, `fetchEveryMins`, `holidaySource` FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0];
ok('H06 the ordinary "edit a calendar" form cannot change the holiday calendar\'s name, kind or timing, and says where to go instead', $rowNow['url'] === $urlBefore && $rowNow['name'] !== 'Selftest HP renamed by the ordinary form' && (int) $rowNow['fetchEveryMins'] === 1440 && $rowNow['holidaySource'] === 'uk-official' && str_contains(hpText($edit['body']), 'Change it on the Public holidays page') === true, said($edit));

// =============================================================================
head('I. The Ordnance Survey key box, and the key and postcode found nowhere they should not be');
// =============================================================================
$KEY = 'HpKey' . bin2hex(random_bytes(12)) . 'Zq';
$geo = req($who['admin']['jar'], 'GET', '/admin/integrations/geocoding');
$putKey = req($who['admin']['jar'], 'POST', '/admin/integrations/geocoding/save', ['csrf_token' => hh_token($geo['body']), 'osLevel' => 'own', 'osAction' => 'save', 'osKey' => $KEY]);
$geoAfter = req($who['admin']['jar'], 'GET', '/admin/integrations/geocoding');
ok('I01 a key can be saved by the organisation\'s administrator', $putKey['status'] === 302 && (int) q("SELECT COUNT(*) AS n FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey' AND `siteID` = 1")[0]['n'] === 1, said($putKey));
ok('I02 the page never fills the key box in, and does not contain the key', str_contains($geoAfter['body'], $KEY) === false && preg_match('/name="osKey"[^>]*value="[^"]+"/i', $geoAfter['body']) !== 1 && str_contains($geoAfter['body'], 'name="osKey"') === true);
$stored = (string) q("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey' AND `siteID` = 1")[0]['settingValue'];
ok('I03 it is stored sealed, not as typed', $stored !== '' && str_contains($stored, $KEY) === false && (int) q("SELECT `isSensitive` AS s FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey' AND `siteID` = 1")[0]['s'] === 1);
ok('I04 holding a key makes no request anywhere (the holiday pages never call Ordnance Survey)', array_filter(hpLog(), static fn (array $e): bool => str_contains((string) $e['host'], 'os.uk') === true) === []);

/**
 * Find a text in any text column of any table (except the settings table, where the postcode and the sealed key
 * legitimately live), so a leak anywhere is seen. @return list<string> the "table.column" places it was found
 */
function hpFind(string $needle): array
{
    global $creds;
    $found = [];
    $cols = q("SELECT `TABLE_NAME` AS t, `COLUMN_NAME` AS c FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` <> 'tblSettings' AND `DATA_TYPE` IN ('char','varchar','tinytext','text','mediumtext','longtext','json')", 's', [$creds['db_name']]);
    foreach ($cols as $col) {
        $n = q('SELECT COUNT(*) AS n FROM `' . $col['t'] . '` WHERE `' . $col['c'] . '` LIKE ?', 's', ['%' . $needle . '%']);
        if ((int) $n[0]['n'] > 0) {
            $found[] = $col['t'] . '.' . $col['c'];
        }
    }

    return $found;
}
$leaks = static function () use ($KEY): array {
    $out = [];
    foreach ([$KEY => 'key', HP_PCODE => 'postcode', 'EH11YZ' => 'postcode-without-space'] as $needle => $name) {
        foreach (hpFind((string) $needle) as $place) {
            $out[] = $name . ' in ' . $place;
        }
    }

    return $out;
};
$leak0 = $leaks();
ok('I05 the key and the postcode are in NO other table: not the logs, the error table, the run history or the calendar rows', $leak0 === [], implode('; ', $leak0));
$pageWords = hpWords();
ok('I06 the holiday page shows neither', str_contains($pageWords, $KEY) === false && str_contains($pageWords, HP_PCODE) === false);
ok('I07 the lists were never sent the postcode, a person or a key', array_filter(hpLog(), static fn (array $e): bool => str_contains(json_encode($e), 'EH1') === true || str_contains(json_encode($e), 'HpKey') === true || $e['sent'] !== []) === []);

// =============================================================================
head('J. The words claim only what was tested');
// =============================================================================
$page = strtolower(hpWords());
$bad = [];
foreach (['worldwide', 'every country in the world', 'all countries', 'guaranteed', 'tested against', 'verified against'] as $phrase) {
    if (str_contains($page, $phrase) === true) {
        $bad[] = $phrase;
    }
}
ok('J01 the holidays page claims nothing about worldwide cover, guarantees or testing', $bad === [], implode(', ', $bad));
// Ordnance Survey is named only by the "Suggest my nation" control (built since D-291/D-292), which says what is sent;
// outside that control the page still says nothing about it. The control's own behaviour is driven by tools/nation-button-selftest.php.
$rawPage = (string) (req($who['admin']['jar'], 'GET', '/admin/calendar/holidays')['body'] ?? '');
$outsideControl = (string) preg_replace('#<div class="ms-4 mb-2" id="nation-suggest".*?</div>\s*</div>\s*(?=<div class="form-check">)#s', '', $rawPage);
$outsideControl = strtolower(html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($outsideControl))), ENT_QUOTES, 'UTF-8'));
ok('J01b Ordnance Survey is named on the page only inside the Suggest my nation control (and the one sentence beside the form saying what it sends)',
    substr_count($outsideControl, 'ordnance survey') === 1 && str_contains($outsideControl, 'sends only the postcode you type, to ordnance survey') === true, (string) substr_count($outsideControl, 'ordnance survey'));
ok('J02 it says only what the general list covers: "about 36 countries, not every country"', str_contains($page, 'about 36 countries, not every country') === true);
foreach (['calendar-imports', 'calendar'] as $slug) {
    $help = req($who['admin']['jar'], 'GET', '/help/' . $slug);
    $h = strtolower(hpText($help['body']));
    ok('J1' . ($slug === 'calendar' ? '0' : '1') . ' the help page "' . $slug . '" answers and does not say worldwide, nor that the real lists were tested', $help['status'] === 200 && str_contains($h, 'worldwide') === false && str_contains($h, 'tested against the real') === false, said($help));
}
$priv = req($who['admin']['jar'], 'GET', '/privacy');
ok('J12 the privacy page names the two hosts a holiday check can contact', $priv['status'] === 200 && str_contains($priv['body'], 'www.gov.uk') === true && str_contains($priv['body'], 'openholidaysapi.org') === true, said($priv));
ok('J13 …and does not name Ordnance Survey\'s address service as contacted (nothing here calls it)', str_contains($priv['body'], 'api.os.uk') === false);

// =============================================================================
head('K. Columns missing, or emptied as after an old restore');
// =============================================================================
$eventsBefore = (int) q('SELECT COUNT(*) AS n FROM `tblEvents` WHERE `externalFeedID` = ? AND `isDeleted` = 0', 'i', [$feedId])[0]['n'];
$cols = q('SELECT `holidaySource`, `holidayCountry`, `holidayRegion`, `holidayImportedFor`, `holidayMapping` FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0];
q('UPDATE `tblExternalFeeds` SET `holidaySource` = NULL, `holidayCountry` = NULL, `holidayRegion` = NULL, `holidayImportedFor` = NULL, `holidayMapping` = NULL WHERE `feedID` = ?', 'i', [$feedId]);
$p = req($who['admin']['jar'], 'GET', PAGE);
ok('K01 a calendar that lost its holiday columns is not an error page; the page says public holidays are not on', $p['status'] === 200 && str_contains($p['body'], 'id="holidays-status"') === false);
$chkOld = hpPress('admin', ['action' => 'check-now']);
ok('K02 "Check now" says they are not switched on, and nothing is removed', str_contains(hpWords(), 'not switched on yet') === true && (int) q('SELECT COUNT(*) AS n FROM `tblEvents` WHERE `externalFeedID` = ? AND `isDeleted` = 0', 'i', [$feedId])[0]['n'] === $eventsBefore, said($chkOld));
q('UPDATE `tblExternalFeeds` SET `nextFetchAt` = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE `feedID` = ?', 'i', [$feedId]);
$jobOld = req('', 'GET', '/cron/import-feeds?key=hp-selftest-job-key');
ok('K03 the job meets that row as an ordinary calendar: no error page, the events are kept', $jobOld['status'] === 200 && (int) q('SELECT COUNT(*) AS n FROM `tblEvents` WHERE `externalFeedID` = ? AND `isDeleted` = 0', 'i', [$feedId])[0]['n'] === $eventsBefore, substr($jobOld['body'], 0, 200));
q('UPDATE `tblExternalFeeds` SET `holidaySource` = ?, `holidayCountry` = ?, `holidayRegion` = ?, `holidayImportedFor` = ?, `holidayMapping` = ? WHERE `feedID` = ?', 'sssssi', [$cols['holidaySource'], $cols['holidayCountry'], $cols['holidayRegion'], $cols['holidayImportedFor'], $cols['holidayMapping'], $feedId]);
ok('K04 putting the columns back restores the calendar', hpFeed() !== null);

// =============================================================================
head('L. Planted faults: each must turn its check red, and the file go back byte for byte');
// =============================================================================
/**
 * Plant $find -> $replace in the scratch copy of $file; $behaves() answers "did the portal behave correctly?".
 * Required: true before, false with the plant, true after. $cleanup undoes any change the planted run made.
 */
function hpPlant(string $name, string $file, string $find, string $replace, callable $behaves, ?callable $cleanup = null): void
{
    $cleanup ??= static function (): void {};
    $first = $behaves();
    $cleanup();
    $original = hh_plant($file, $find, $replace);
    $planted  = $behaves();
    $cleanup();
    $restored = hh_unplant($file, $original);
    $last     = $behaves();
    $cleanup();
    ok('L ' . $name . ': behaves before the plant', $first === true);
    ok('L ' . $name . ': the plant turns it red', $planted === false);
    ok('L ' . $name . ': the file was put back byte for byte, and it behaves again', $restored === true && $last === true);
}

/** Put the holiday calendar's choice columns and audience back, whatever a planted run did. */
$restoreChoice = static function () use ($feedId, $snapshot): void {
    q('UPDATE `tblExternalFeeds` SET `holidaySource` = ?, `holidayCountry` = ?, `holidayRegion` = ?, `holidayImportedFor` = ?, `url` = ?, `audienceLevel` = ? WHERE `feedID` = ?', 'ssssssi',
        [$snapshot['holidaySource'], $snapshot['holidayCountry'], $snapshot['holidayRegion'], $snapshot['holidayImportedFor'], $snapshot['url'], $snapshot['audienceLevel'], $feedId]);
    q('UPDATE `tblExternalFeeds` SET `holidayRegion` = \'england-and-wales\' WHERE `feedID` = ?', 'i', [$feedId]);
};
// What "the place is unchanged" means from here: England and Wales, as left by section F.
$snapshot = q('SELECT `holidaySource`, `holidayCountry`, `holidayRegion`, `holidayImportedFor`, `url`, `audienceLevel` FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0];
$regionNow = static fn (): string => (string) q('SELECT `holidayRegion` AS r FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0]['r'];
$restoreChoice = static function () use ($feedId, $snapshot): void {
    q('UPDATE `tblExternalFeeds` SET `holidaySource` = ?, `holidayCountry` = ?, `holidayRegion` = ?, `holidayImportedFor` = ?, `url` = ?, `audienceLevel` = ? WHERE `feedID` = ?', 'ssssssi',
        [$snapshot['holidaySource'], $snapshot['holidayCountry'], $snapshot['holidayRegion'], $snapshot['holidayImportedFor'], $snapshot['url'], $snapshot['audienceLevel'], $feedId]);
};
hpServe('uk', hpUkBody($year - 1, $year + 1));

hpPlant('the administrator test on the save handler is removed (a member presses Check now)', '_apps/admin/calendar/holidays-save.php',
    'if (EventVisibility::isAdminOfSite($mysqli, $userId, $siteId) === false) {', 'if (EventVisibility::isAdminOfSite($mysqli, $userId, $siteId) === false && false) {',
    static function () use ($memberToken): bool {
        // Check now has no second test inside the class (a change and a switch-on do), so this is the press the one test in the page guards.
        hpDue();
        q('UPDATE `tblExternalFeedRuns` SET `startedAt` = `startedAt` - INTERVAL 10 MINUTE WHERE `startedAt` > UTC_TIMESTAMP() - INTERVAL 5 MINUTE');
        $mark = count(hpLog());
        req($GLOBALS['who']['member']['jar'], 'POST', SAVE, ['csrf_token' => $memberToken, 'action' => 'check-now']);

        return hpAsked($mark) === [];
    });

hpPlant('the form-token test on the save handler is removed', '_apps/admin/calendar/holidays-save.php',
    'if (Auth::verifyCsrf(is_string($_POST[\'csrf_token\'] ?? null) === true ? (string) $_POST[\'csrf_token\'] : \'\') === false) {',
    'if (false && Auth::verifyCsrf(is_string($_POST[\'csrf_token\'] ?? null) === true ? (string) $_POST[\'csrf_token\'] : \'\') === false) {',
    static function () use ($who, $regionNow): bool {
        req($who['admin']['jar'], 'POST', SAVE, ['csrf_token' => 'forged', 'action' => 'change'] + hpScot('scotland'));

        return $regionNow() === 'england-and-wales';
    }, $restoreChoice);

hpPlant('the general list is allowed for a country that has an official list', '_core/HolidaySources.php',
    'return self::builtInFor($country) === null && preg_match(', 'return preg_match(',
    static function () use ($who, $feedId): bool {
        hpPress('admin', ['action' => 'change', 'country' => 'GB', 'confirmPlace' => '1', 'kind' => 'general', 'noOfficial' => '1', 'audience' => 'members']);

        return (string) q('SELECT `holidaySource` AS s FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0]['s'] === 'uk-official';
    }, $restoreChoice);

hpPlant('the suggestion is pre-selected for the administrator', '_apps/admin/calendar/holidays.php',
    '<?php echo $val(\'country\') === $code ? \' selected\' : \'\'; ?>>',
    '<?php echo ($val(\'country\') === $code || ($typed === [] && $suggest[\'country\'] === $code)) ? \' selected\' : \'\'; ?>>',
    static function () use ($who, $feedId): bool {
        // Page-open facts from section B need a calendar that is not switched on: look at the form's own country list.
        q('UPDATE `tblExternalFeeds` SET `holidaySource` = NULL WHERE `feedID` = ?', 'i', [$feedId]);
        req($who['admin']['jar'], 'GET', PAGE); // a refused press just before leaves what was typed for the NEXT view: draw it once and throw it away
        $body = req($who['admin']['jar'], 'GET', PAGE)['body'];
        q('UPDATE `tblExternalFeeds` SET `holidaySource` = \'uk-official\' WHERE `feedID` = ?', 'i', [$feedId]);

        return preg_match('/<option[^>]*selected/i', substr($body, (int) strpos($body, 'id="holidays-form"'))) !== 1;
    }, $restoreChoice);

hpPlant('the Bank Holidays service is no longer asked before the UK list is fetched', '_core/HolidaySources.php',
    '$refused = UkGovServices::bankHolidaysRefusal($db, $siteId);', '$refused = null;',
    static function (): bool {
        hpService(1, 'ukgov.bankHolidays.enabled', '0');
        hpPress('admin', ['action' => 'preview'] + hpScot());
        $mark = count(hpLog());
        hpPress('admin', ['action' => 'preview'] + hpScot());
        $asked = hpAsked($mark) === [];
        hpService(1, 'ukgov.bankHolidays.enabled', '1');

        return $asked;
    });

hpPlant('the importer no longer pauses the UK list while the service is off', '_core/FeedImporter.php',
    '$paused = UkGovServices::bankHolidaysRefusal($db, $siteId);', '$paused = null;',
    static function () use ($feedId): bool {
        hpService(1, 'ukgov.bankHolidays.enabled', '0');
        // The fetch gate would also refuse, but it would COUNT a failure: only the pause keeps the count at nothing.
        $before = (int) hpFeed()['consecutiveFailures'];
        q('UPDATE `tblExternalFeeds` SET `nextFetchAt` = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE `feedID` = ?', 'i', [$feedId]);
        hpPress('admin', ['action' => 'check-now']);
        $same = (int) hpFeed()['consecutiveFailures'] === $before;
        hpService(1, 'ukgov.bankHolidays.enabled', '1');

        return $same;
    });

hpPlant('the form is built before the saved choice is known (a saved "everyone" draws as members only)', '_apps/admin/calendar/holidays.php',
    "\$typed  = [\n        'country'  => (string) \$status['holidayCountry'],", "\$typedNot  = [\n        'country'  => (string) \$status['holidayCountry'],",
    static function () use ($feedId): bool {
        q('UPDATE `tblExternalFeeds` SET `audienceLevel` = \'public\', `holidayRegion` = \'scotland\' WHERE `feedID` = ?', 'i', [$feedId]);
        $b = req($GLOBALS['who']['admin']['jar'], 'GET', '/admin/calendar/holidays')['body'];

        return preg_match('#value="public" id="hol-aud-public" checked#', $b) === 1;
    }, static function () use ($restoreChoice): void {
        $restoreChoice();
    });

hpPlant('the postcode is written into the activity log', '_apps/admin/calendar/holidays-save.php',
    '\'Calendar #\' . $ids[0], $userId);', '\'Calendar #\' . $ids[0] . \' ' . HP_PCODE . '\', $userId);',
    static function (): bool {
        hpDue();
        hpPress('admin', ['action' => 'check-now']);

        return hpFind(HP_PCODE) === [];
    }, static function (): void {
        q('DELETE FROM `tblActivityLogs` WHERE `activityDescription` LIKE \'%EH1 1YZ%\'');
    });

hpPlant('the ordinary edit form is allowed to change a holiday calendar', '_core/FeedAdmin.php',
    'if (HolidayCalendar::isHolidayFeed($db, $feedId) === true) {', 'if (HolidayCalendar::isHolidayFeed($db, $feedId) === true && false) {',
    static function () use ($ordinaryEdit, $feedId): bool {
        $ordinaryEdit();

        return (string) q('SELECT `name` AS n FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedId])[0]['n'] !== 'Selftest HP renamed by the ordinary form';
    }, static function () use ($feedId, $urlBefore): void {
        q('UPDATE `tblExternalFeeds` SET `url` = ?, `name` = \'Selftest HP Holidays\', `fetchEveryMins` = 1440, `holidaySource` = \'uk-official\' WHERE `feedID` = ?', 'si', [$urlBefore, $feedId]);
    });

ok('L99 after every plant organisation one\'s hand-made and other calendars, and all of organisation two, are as they were', hpUntouched()['hand'] === $untouchedAtStart['hand'] && hpUntouched()['ordinary'] === $untouchedAtStart['ordinary'] && hpUntouched()['ordfeed'] === $untouchedAtStart['ordfeed']);

hh_finish();
