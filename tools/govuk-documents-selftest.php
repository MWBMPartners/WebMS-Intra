<?php
// Path: tools/govuk-documents-selftest.php
/**
 * -----------------------------------------------------------------------------
 * A GOV.UK page in Documents 🇬🇧 (D-291, D-292; plan package U3)
 * -----------------------------------------------------------------------------
 * DRIVES the real pages (`documents/govuk`, `/save`, `/recheck`, the library, the
 * pasted-link form and the documents API) over real HTTP on a fresh database
 * with two organisations, against `tools/https-source-stub.php` standing in for
 * GOV.UK. It proves:
 *
 *   A  fresh install: the screens are off, offer nothing, and contact nobody;
 *   B  who may press what (visitor, member, other organisation, no token);
 *   C  search: only the typed words leave, nothing identifying goes with them,
 *      a hostile title is shown as text and a hostile link is dropped;
 *   D  adding: title, description and date come from GOV.UK's own answer and not
 *      from the form, the date is stored in UTC, a duplicate, a withdrawn, a
 *      moved or an unreadable page and every unsafe path are refused;
 *   E  checking again: unchanged, changed, withdrawn, moved, no longer there, a
 *      failed check keeps the old facts, and nobody else's page is touched;
 *   F  switched off or withheld by the installation: refused everywhere;
 *   G  a pasted link: look-alike hosts are refused (host matched whole);
 *   H  the documents API shows the new fields;
 *   I  nothing typed or fetched is in any log, record or error;
 *   J  the migration runs twice and puts the columns back in the same place;
 *   K  PLANTS: each fault goes into the SCRATCH copy of `web/`, the named checks
 *      must go red, and the file is put back byte for byte.
 *
 * WHAT IT CANNOT PROVE. The stand-in speaks plain HTTP, so the certificate check
 * and the https-only rule are not exercised here. Every GOV.UK answer here is
 * hand-made (the moved one is shaped like the real one: no title); no real
 * service is contacted. The library's own tests read the saved real answers.
 * Apache is imitated, not run.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_… SELFTEST_DB_PORT=… SELFTEST_DB_PASS=… \
 *             php tools/govuk-documents-selftest.php
 *         (SELFTEST_WEB_PORT default 9452; the database must hold full_schema.sql.)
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
require_once dirname(__DIR__) . '/web/_core/DocumentLinks.php';

use Portal\Core\DocumentLinks;

const GD_SITE  = 'selftest-gdoc-two';
const GD_PAGE  = '/documents/govuk';
const GD_UK    = '/admin/integrations/uk-services';
const GD_PATH  = '/donating-to-charity/gift-aid';
const GD_WORDS = 'zq9uniqueword';

function gdRemoveWorld(): void
{
    global $siteTwo;
    q("DELETE FROM `tblDocuments` WHERE `title` LIKE 'Selftest GDoc%' OR `linkService` = 'govuk'");
    q("DELETE FROM `tblDocCategories` WHERE `categoryName` LIKE 'Selftest GDoc%'");
    q("DELETE FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NOT NULL");
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NULL");
    q("DELETE FROM `tblActivityLogs` WHERE `activityType` LIKE 'UkService%' OR `activityType` LIKE 'GovUk%' OR `activityType` LIKE 'DocumentLink%'");
    q("DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE 'ukgov:%'");
    hh_removePeople(952001, 952099);
    q('DELETE FROM `tblSites` WHERE `siteKey` = ?', 's', [GD_SITE]);
}

hh_boot(['tag' => 'gdoc', 'port' => 9452, 'removeWorld' => 'gdRemoveWorld', 'settings' => ['multisite.enabled' => 'true', 'portal.maintenance.active' => '0']]);

echo "A GOV.UK page in Documents — self-test (D-291, D-292, package U3)\n";

if (q("SELECT COUNT(*) AS n FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%.withheld' AND `siteID` IS NULL")[0]['n'] < 5
    || q("SELECT COUNT(*) AS n FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDocuments' AND `COLUMN_NAME` = 'sourceState'")[0]['n'] < 1) {
    refuse('the UK services settings or the three GOV.UK columns are not in this database (the 514 and 515 upgrades have not been applied)');
}

// =============================================================================
// 🏗️ The world: two organisations, four people, and the stand-in
// =============================================================================
q('INSERT INTO `tblSites` (`siteKey`, `siteName`, `timezone`, `isActive`) VALUES (?, \'Selftest GDoc Two\', \'UTC\', 1)', 's', [GD_SITE]);
$siteTwo    = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
$nameMember = hh_person('gdoc', 'member', 952001, 1, false, false);
$nameAdmin1 = hh_person('gdoc', 'admin1', 952002, 1, true, false);
$nameAdmin2 = hh_person('gdoc', 'admin2', 952003, $siteTwo, true, false);
$nameRoot   = hh_person('gdoc', 'root', 952004, 1, false, true);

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
$stubProc = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $stubPort, __DIR__ . DIRECTORY_SEPARATOR . 'https-source-stub.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stubDir . '/server.out', 'w'], 2 => ['file', $stubDir . '/server.err', 'w']],
    $stubPipes,
    null,
    $stubEnv
);
for ($i = 0; $i < 40 && hh_portAnswers($stubPort) === false; $i++) {
    usleep(250000);
}
if (hh_portAnswers($stubPort) === false) {
    refuse('the stand-in for GOV.UK did not start');
}
register_shutdown_function(static function () use (&$stubProc): void {
    if (is_resource($stubProc) === true) {
        $status = proc_get_status($stubProc);
        if ($status['running'] === true) {
            proc_terminate($stubProc);
        }
        proc_close($stubProc);
    }
});
$HH['config']['prepend'] = "<?php\n// Test only. Written by tools/govuk-documents-selftest.php for one run.\n"
    . "require_once '__WEB__/_core/SafeFetch.php';\nrequire_once '__WEB__/_core/UkGovFetcher.php';\n"
    . '\\Portal\\Core\\SafeFetch::$testResolverOverride = ' . var_export(['ukgov.test' => ['ips' => ['127.0.0.1'], 'port' => $stubPort]], true) . ";\n"
    . '\\Portal\\Core\\UkGovFetcher::$selfTestBases = ' . var_export(['www.gov.uk' => 'http://ukgov.test', 'api.os.uk' => 'http://ukgov.test'], true) . ";\n";
hh_start();

function svServe(string $name, string $body, int $status = 200): void
{
    global $stubDir;
    file_put_contents($stubDir . '/body.' . $name, $body);
    file_put_contents($stubDir . '/status.' . $name, (string) $status);
    file_put_contents($stubDir . '/delay.' . $name, '0');
    file_put_contents($stubDir . '/location.' . $name, '');
}

/** @return list<array<string,mixed>> every request the stand-in has seen */
function svLog(): array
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

function svReset(): void
{
    global $stubDir;
    foreach (glob($stubDir . '/*') ?: [] as $file) {
        if (preg_match('#/(body|status|delay|location)\.|requests\.log$#', $file) === 1) {
            @unlink($file);
        }
    }
}

/** The stand-in's name for a content request on a path. */
function contentName(string $path): string
{
    return 'api_content_' . trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $path), '_');
}

/** A hand-made content answer for a path. */
function contentBody(string $path, string $title = 'Donating to charity: Gift Aid', string $updated = '2025-06-03T10:15:00.000+01:00', array $extra = []): string
{
    return (string) json_encode($extra + [
        'base_path' => $path, 'title' => $title, 'description' => 'Hand-made description.', 'schema_name' => 'guide',
        'public_updated_at' => $updated, 'details' => ['body' => '<p>never read</p>'],
    ]);
}

/** The hand-made search answer, plus one hit whose title is hostile text but whose link is a good GOV.UK path. */
function searchBody(): string
{
    $data = (array) json_decode((string) file_get_contents(dirname(__DIR__) . '/tools/fixtures/ukgov/HANDMADE-search.json'), true);
    $data['results'][] = ['title' => "<script>alert('x')</script> Hostile title", 'link' => '/guidance/hostile-title', 'description' => '<b>bold</b>', 'public_timestamp' => '2025-01-01T00:00:00.000+00:00'];

    return (string) json_encode($data);
}

$who = [];
foreach (['member' => $nameMember, 'admin1' => $nameAdmin1, 'admin2' => $nameAdmin2, 'root' => $nameRoot] as $label => $name) {
    $who[$label] = hh_signIn($name);
    ok('S ' . $label . ' signs in through the real sign-in page', $who[$label]['in'] === true, said($who[$label]['answer']));
}
if (array_filter($who, static fn (array $w): bool => $w['in'] !== true) !== []) {
    hh_finish();
}
$choose = req($who['root']['jar'], 'GET', '/site/choose');
$switch = req($who['root']['jar'], 'POST', '/site/switch', ['csrf_token' => hh_token($choose['body']), 'site_id' => '1']);
ok('S root chooses to work in organisation 1', $switch['status'] === 302 && str_contains($switch['location'], 'choose') === false, said($switch));

/** A form token, taken from a page every administrator can open (it contacts nobody). */
function tokenFor(string $label): string
{
    global $who;

    return hh_token(req($who[$label]['jar'], 'GET', GD_UK)['body']);
}

/** Post to one of the screens with a fresh real token (or the one given). */
function post(string $label, string $path, array $data, ?string $token = null): array
{
    global $who;

    return req($who[$label]['jar'], 'POST', $path, ['csrf_token' => $token ?? tokenFor($label)] + $data);
}

/** Press a button on the UK services page as one of the people. */
function press(string $label, string $service, string $action): array
{
    return post('' . $label, GD_UK . '/save', ['service' => $service, 'action' => $action]);
}

/** Follow a redirect once, as the same person, and return the page's text. */
function followed(string $label, array $answer): string
{
    global $who;
    $to = $answer['location'] === '' ? '/documents' : (string) parse_url($answer['location'], PHP_URL_PATH);

    return html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags(req($who[$label]['jar'], 'GET', $to)['body']))), ENT_QUOTES, 'UTF-8');
}

/** @return list<array<string,mixed>> */
function govukRows(): array
{
    return q("SELECT * FROM `tblDocuments` WHERE `linkService` = 'govuk' ORDER BY `documentID`");
}

function switchOn(): void
{
    press('admin1', 'govUkSearch', 'enable');
    press('admin1', 'govUkContent', 'enable');
}

function gdReset(): void
{
    global $siteTwo;
    q('DELETE FROM `tblDocuments` WHERE `siteID` IN (1, ?)', 'i', [$siteTwo]);
    q("DELETE FROM `tblDocCategories` WHERE `categoryName` LIKE 'Selftest GDoc%'");
    q("DELETE FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NOT NULL");
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NULL");
    q("DELETE FROM `tblActivityLogs` WHERE `activityType` LIKE 'UkService%' OR `activityType` LIKE 'GovUk%' OR `activityType` LIKE 'DocumentLink%'");
    q("DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE 'ukgov:%'");
    svReset();
}

/** The request log without anything that is not about the screens' own asks. */
function noAsk(): bool
{
    return svLog() === [];
}

/** Every check, label => [passed, detail]. Starts from a fresh state each time it runs. */
function gdChecks(): array
{
    global $who, $siteTwo, $HH, $stubDir;
    gdReset();
    $r  = [];
    $on = static function (string $label, bool $passed, string $detail = '') use (&$r): void {
        $r[$label] = [$passed, $detail];
    };

    // ---- A. fresh install ----
    $lib = req($who['admin1']['jar'], 'GET', '/documents');
    $on('A01 the library offers no "Add a GOV.UK page" while the services are off', $lib['status'] === 200 && str_contains($lib['body'], 'documents/govuk') === false, said($lib));
    $pg = req($who['admin1']['jar'], 'GET', GD_PAGE);
    $on('A02 the screen opens, says the service is switched off and offers no search box',
        $pg['status'] === 200 && str_contains($pg['body'], 'data-govuk-unavailable') === true && str_contains($pg['body'], 'switched off') === true && str_contains($pg['body'], 'name="q"') === false, said($pg));
    $off = post('admin1', GD_PAGE, ['q' => 'gift aid']);
    $on('A03 a search posted while it is off is not made, and the stand-in saw nothing', $off['status'] === 200 && str_contains($off['body'], 'data-govuk-results') === false && noAsk(), said($off));
    $on('A04 and the screens\' own sentence says where to switch it on', str_contains($pg['body'], 'UK government services') === true);

    // ---- B. who may press what ----
    $v = [req('', 'GET', GD_PAGE), req('', 'POST', GD_PAGE . '/save', ['path' => GD_PATH]), req('', 'POST', GD_PAGE . '/recheck', ['documentID' => '1'])];
    $on('B01 a visitor is sent to sign in on all three', array_reduce($v, static fn (bool $c, array $x): bool => $c && $x['status'] === 302 && str_contains($x['location'], 'login') === true, true) === true, said($v[0]));
    switchOn();
    svServe(contentName(GD_PATH), contentBody(GD_PATH));
    svServe('api_search_json', searchBody());
    $tok = tokenFor('admin1');
    $m = [req($who['member']['jar'], 'GET', GD_PAGE), req($who['member']['jar'], 'POST', GD_PAGE . '/save', ['csrf_token' => $tok, 'path' => GD_PATH]), req($who['member']['jar'], 'POST', GD_PAGE . '/recheck', ['csrf_token' => $tok, 'documentID' => '1'])];
    $on('B02 an ordinary member is refused (403) on all three, nothing is added and nothing is asked',
        array_reduce($m, static fn (bool $c, array $x): bool => $c && $x['status'] === 403, true) === true && govukRows() === [] && noAsk(), said($m[1]));
    $n = [post('admin1', GD_PAGE . '/save', ['path' => GD_PATH], 'nope'), post('admin1', GD_PAGE . '/recheck', ['documentID' => '1'], 'nope'), post('admin1', GD_PAGE, ['q' => 'tax'], 'nope'), req($who['admin1']['jar'], 'GET', GD_PAGE . '/save'), req($who['admin1']['jar'], 'GET', GD_PAGE . '/recheck')];
    $on('B03 a wrong form token, or a GET, is refused (400) on every screen; nothing is added or asked',
        array_reduce($n, static fn (bool $c, array $x): bool => $c && $x['status'] === 400, true) === true && govukRows() === [] && noAsk(), implode(' ', array_map(static fn (array $x): string => (string) $x['status'], $n)));

    // ---- C. search ----
    $open = req($who['admin1']['jar'], 'GET', GD_PAGE);
    $on('C01 with both services on, the screen shows the search box, the warning about names, and the library offers the button',
        $open['status'] === 200 && str_contains($open['body'], 'name="q"') === true && str_contains($open['body'], 'Do not type anybody') === true
        && str_contains(req($who['admin1']['jar'], 'GET', '/documents')['body'], 'documents/govuk') === true, said($open));
    $on('C02 opening the screens contacted nobody', noAsk());
    $s = post('admin1', GD_PAGE, ['q' => GD_WORDS . ' gift aid']);
    $log = svLog();
    parse_str((string) ($log[0]['query'] ?? ''), $query);
    $on('C03 a search asks GOV.UK once, sending only the typed words and a count, and no cookie or sign-in header',
        count($log) === 1 && ($log[0]['path'] ?? '') === '/api/search.json' && array_keys($query) === ['q', 'count'] && ($query['q'] ?? '') === GD_WORDS . ' gift aid' && ($log[0]['sent'] ?? ['x']) === [], json_encode($log));
    $on('C04 the results show the real titles and a credit line', $s['status'] === 200 && str_contains($s['body'], 'Donating to charity: Gift Aid') === true && str_contains($s['body'], 'Open Government Licence') === true, said($s));
    $on('C05 a hostile title is shown as text, never as a tag', str_contains($s['body'], '&lt;script&gt;') === true && str_contains($s['body'], '<script>alert') === false);
    $on('C06 hits whose link leaves GOV.UK or holds .. or ? are dropped: only the three with safe GOV.UK paths can be added',
        substr_count($s['body'], 'name="path"') === 3 && str_contains($s['body'], 'evil.example') === false && str_contains($s['body'], 'etc?x') === false, (string) substr_count($s['body'], 'name="path"'));
    $on('C07 the real GOV.UK address of a hit is a link that opens in a new tab with noopener',
        str_contains($s['body'], 'href="https://www.gov.uk/donating-to-charity/gift-aid" target="_blank" rel="noopener noreferrer"') === true);
    $evilWords = '"><img src=x onerror=alert(1)>';
    $s2 = post('admin1', GD_PAGE, ['q' => $evilWords]);
    $on('C08 typed words are echoed escaped', $s2['status'] === 200 && str_contains($s2['body'], '"><img src=x') === false && str_contains($s2['body'], '&quot;&gt;&lt;img src=x') === true, said($s2));
    svReset();
    svServe('api_search_json', searchBody());
    $blank = post('admin1', GD_PAGE, ['q' => '   ']);
    $long  = post('admin1', GD_PAGE, ['q' => str_repeat('a', 101)]);
    $ctl   = post('admin1', GD_PAGE, ['q' => "tax\x01"]);
    $on('C09 empty, over-long and control-character words are refused before anything is sent', noAsk() && $blank['status'] === 200 && $long['status'] === 200 && $ctl['status'] === 200
        && str_contains($blank['body'], 'data-govuk-failed') === true);
    svServe('api_search_json', '', 500);
    $bad = post('admin1', GD_PAGE, ['q' => 'tax']);
    $on('C10 a failing search says so in the library\'s own words and shows no results', str_contains($bad['body'], 'data-govuk-failed') === true && str_contains($bad['body'], 'data-govuk-results') === false, said($bad));
    svServe('api_search_json', searchBody());

    // ---- D. adding ----
    svReset();
    svServe(contentName(GD_PATH), contentBody(GD_PATH));
    q("INSERT INTO `tblDocCategories` (`siteID`, `categoryName`, `sortOrder`) VALUES (?, 'Selftest GDoc other org', 1)", 'i', [$siteTwo]);
    $otherCat = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
    $a = post('admin1', GD_PAGE . '/save', ['path' => GD_PATH, 'title' => 'FORGED', 'linkUrl' => 'https://evil.example/x', 'linkService' => 'sharepoint', 'description' => 'FORGED', 'categoryID' => (string) $otherCat]);
    $rows = govukRows();
    $row  = $rows[0] ?? [];
    $on('D01 adding stores a GOV.UK link row whose title, description and date come from GOV.UK, not from the form',
        $a['status'] === 302 && count($rows) === 1 && ($row['kind'] ?? '') === 'link' && ($row['linkUrl'] ?? '') === 'https://www.gov.uk' . GD_PATH
        && ($row['title'] ?? '') === 'Donating to charity: Gift Aid' && ($row['description'] ?? '') === 'Hand-made description.' && (int) ($row['siteID'] ?? 0) === 1,
        json_encode($row));
    $on('D02 the date is kept as a UTC moment (10:15 at +01:00 is 09:15), the check time is now, the state is live',
        ($row['sourceChangedAtUtc'] ?? '') === '2025-06-03 09:15:00' && ($row['sourceState'] ?? '') === 'live'
        && abs(strtotime((string) ($row['sourceCheckedAtUtc'] ?? '0') . ' UTC') - time()) < 120, json_encode($row));
    $on('D03 another organisation\'s category number is not stored', array_key_exists('categoryID', $row) === true && $row['categoryID'] === null, json_encode($row['categoryID'] ?? 'missing'));
    $log = svLog();
    $on('D04 GOV.UK was asked once, about that one page, with no cookie or sign-in header', count($log) === 1 && ($log[0]['path'] ?? '') === '/api/content' . GD_PATH && ($log[0]['sent'] ?? ['x']) === [], json_encode($log));
    $libA = req($who['admin1']['jar'], 'GET', '/documents')['body'];
    $libM = req($who['member']['jar'], 'GET', '/documents')['body'];
    $on('D05 the library shows the title, the GOV.UK link and the changed date to an administrator, with the state and a "Check for changes" button',
        str_contains($libA, 'Donating to charity: Gift Aid') === true && str_contains($libA, 'href="https://www.gov.uk/donating-to-charity/gift-aid"') === true
        && str_contains($libA, 'data-govuk-changed') === true && str_contains($libA, 'data-govuk-state="live"') === true && str_contains($libA, 'documents/govuk/recheck') === true && str_contains($libA, 'GOV.UK website') === true);
    $on('D06 a member sees the title, the link and the date, but no state, no check time and no check button',
        str_contains($libM, 'Donating to charity: Gift Aid') === true && str_contains($libM, 'href="https://www.gov.uk/donating-to-charity/gift-aid"') === true
        && str_contains($libM, 'data-govuk-changed') === true && str_contains($libM, 'data-govuk-state') === false && str_contains($libM, 'documents/govuk/recheck') === false);
    $on('D07 the note for a GOV.UK page says it is public, and the "you also need access there" note is not printed for it',
        str_contains($libM, 'Anybody can read it') === true && str_contains($libM, 'You also need access there') === false);
    svReset();
    $dup = post('admin1', GD_PAGE . '/save', ['path' => GD_PATH]);
    $on('D08 adding the same page again is refused, with no second row and no request', count(govukRows()) === 1 && noAsk() && str_contains(followed('admin1', $dup), 'already in the library') === true, said($dup));
    $unsafe = ['/a/../b', '//evil.example/x', 'https://evil.example/x', '/a?b=1', '/a%2e%2e/b', '/a\\b', '', '/', '/a b', 'evil', '/a#b', "/a\n/b"];
    foreach ($unsafe as $path) {
        post('admin1', GD_PAGE . '/save', ['path' => $path]);
    }
    $on('D09 every unsafe path (other host, .., //, ?, #, %, backslash, space, newline, empty) is refused: no row, no request', count(govukRows()) === 1 && noAsk());
    foreach ([
        ['/guidance/withdrawn', contentBody('/guidance/withdrawn', 'W', '2025-01-01T00:00:00+00:00', ['withdrawn_notice' => ['explanation' => 'x']]), 200, 'withdrawn'],
        ['/guidance/moved', contentBody('/guidance/moved', 'M', '2025-01-01T00:00:00+00:00', ['title' => null, 'schema_name' => 'redirect']), 200, 'moved'],
        ['/guidance/missing', '', 404, 'did not have'],
        ['/guidance/other', contentBody('/guidance/somewhere-else'), 200, 'not in a form'],
        ['/guidance/broken', '', 500, 'Nothing was added'],
    ] as [$p, $body, $status, $words]) {
        svServe(contentName($p), $body, $status);
        $x = post('admin1', GD_PAGE . '/save', ['path' => $p]);
        $said = followed('admin1', $x);
        $on('D10 ' . $p . ' (' . $words . ') is refused with its own words and nothing is added', count(govukRows()) === 1 && str_contains($said, $words) === true, substr($said, 0, 200));
    }
    q("INSERT INTO `tblDocCategories` (`siteID`, `categoryName`, `sortOrder`) VALUES (1, 'Selftest GDoc own', 1)");
    $ownCat = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
    svServe(contentName('/guidance/dbs'), contentBody('/guidance/dbs', 'DBS checks'));
    post('admin1', GD_PAGE . '/save', ['path' => '/guidance/dbs', 'categoryID' => (string) $ownCat]);
    $dbs = q("SELECT `categoryID`, `uploadedByID` FROM `tblDocuments` WHERE `linkUrl` = 'https://www.gov.uk/guidance/dbs'");
    $on('D11 an own-organisation category is kept, and the adding administrator is recorded', count($dbs) === 1 && (int) $dbs[0]['categoryID'] === $ownCat && (int) $dbs[0]['uploadedByID'] === 952002, json_encode($dbs));
    $act = q("SELECT `activityDescription` FROM `tblActivityLogs` WHERE `activityType` = 'DocumentLinked'");
    $on('D12 the activity record says a page was added, without its address or title', $act !== [] && str_contains(json_encode($act), 'gift') === false && str_contains(json_encode($act), 'Gift') === false && str_contains(json_encode($act), 'gov.uk/') === false, json_encode($act));

    // ---- E. checking again ----
    $docId = (int) q("SELECT `documentID` FROM `tblDocuments` WHERE `linkUrl` = 'https://www.gov.uk" . GD_PATH . "'")[0]['documentID'];
    $facts = static fn (): array => q('SELECT `title`, `sourceChangedAtUtc`, `sourceCheckedAtUtc`, `sourceState` FROM `tblDocuments` WHERE `documentID` = ?', 'i', [$docId])[0];
    q("UPDATE `tblDocuments` SET `sourceCheckedAtUtc` = '2020-01-01 00:00:00' WHERE `documentID` = ?", 'i', [$docId]);
    svReset();
    svServe(contentName(GD_PATH), contentBody(GD_PATH));
    $e1 = post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $f  = $facts();
    $on('E01 unchanged: the state stays live, the check time moves on, and exactly one request was made',
        $e1['status'] === 302 && $f['sourceState'] === 'live' && $f['sourceCheckedAtUtc'] > '2020-01-02 00:00:00' && count(svLog()) === 1 && str_contains(followed('admin1', $e1), 'Unchanged since we last looked') === true, json_encode($f));
    svServe(contentName(GD_PATH), contentBody(GD_PATH, 'A different title now', '2025-09-01T12:00:00+00:00'));
    $e2 = post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $f  = $facts();
    $on('E02 changed: the state reads changed, the new date is kept, and the title the library shows is NOT overwritten',
        $f['sourceState'] === 'changed' && $f['sourceChangedAtUtc'] === '2025-09-01 12:00:00' && $f['title'] === 'Donating to charity: Gift Aid'
        && str_contains(req($who['admin1']['jar'], 'GET', '/documents')['body'], 'GOV.UK has changed this page') === true, json_encode($f));
    $e3 = post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $on('E03 the same date again reads live (a change is reported once per check)', $facts()['sourceState'] === 'live');
    svServe(contentName(GD_PATH), contentBody(GD_PATH, 'T', '2025-09-01T12:00:00+00:00', ['withdrawn_notice' => ['explanation' => 'x']]));
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $on('E04 withdrawn by GOV.UK reads withdrawn', $facts()['sourceState'] === 'withdrawn');
    svServe(contentName(GD_PATH), contentBody(GD_PATH, 'T', '2025-09-01T12:00:00+00:00', ['title' => null, 'schema_name' => 'redirect']));
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $on('E05 moved reads moved', $facts()['sourceState'] === 'moved');
    svServe(contentName(GD_PATH), '', 404);
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $f = $facts();
    $on('E06 no longer there reads gone, and keeps the last known date', $f['sourceState'] === 'gone' && $f['sourceChangedAtUtc'] === '2025-09-01 12:00:00', json_encode($f));
    $before = $facts();
    svServe(contentName(GD_PATH), '', 500);
    $e7 = post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $on('E07 a failed check changes nothing and says the old details were kept', $facts() === $before && str_contains(followed('admin1', $e7), 'old details were kept') === true, json_encode($facts()));
    svServe(contentName(GD_PATH), contentBody(GD_PATH, 'T', '2025-12-01T12:00:00+00:00'));
    svReset();
    svServe(contentName(GD_PATH), contentBody(GD_PATH, 'T', '2025-12-01T12:00:00+00:00'));
    $before = $facts();
    press('admin2', 'govUkContent', 'enable');
    post('member', GD_PAGE . '/recheck', ['documentID' => (string) $docId], tokenFor('admin1'));
    post('admin2', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $on('E08 a member, and another organisation\'s administrator, cannot check this organisation\'s page: nothing asked, nothing changed', noAsk() && $facts() === $before);
    q("INSERT INTO `tblDocuments` (`siteID`, `title`, `fileName`, `filePath`) VALUES (1, 'Selftest GDoc plain file', 'a.txt', 'a.txt')");
    $plain = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $plain]);
    post('admin1', GD_PAGE . '/recheck', ['documentID' => '999999']);
    post('admin1', GD_PAGE . '/recheck', ['documentID' => '-1']);
    $dbsId = (int) q("SELECT `documentID` FROM `tblDocuments` WHERE `linkUrl` = 'https://www.gov.uk/guidance/dbs'")[0]['documentID'];
    q('UPDATE `tblDocuments` SET `isDeleted` = 1 WHERE `documentID` = ?', 'i', [$dbsId]);
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $dbsId]);
    $on('E09 a plain file, a missing number, a negative number and a deleted page are refused with no request', noAsk());
    q("UPDATE `tblDocuments` SET `linkUrl` = 'https://evil.example/x' WHERE `documentID` = ?", 'i', [$docId]);
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $libEvil = req($who['admin1']['jar'], 'GET', '/documents')['body'];
    $on('E10 a row whose address was changed by hand to another host is not checked and is not shown as a link', noAsk() && str_contains($libEvil, 'evil.example') === false);
    q("UPDATE `tblDocuments` SET `linkUrl` = ? WHERE `documentID` = ?", 'si', ['https://www.gov.uk' . GD_PATH, $docId]);

    // ---- E11-E13. a day's allowance of checks for each organisation (package 2 of the nation-button work) ----
    $bucket = 'ukgov:govukrecheck:1';
    $rows   = static fn (string $b): int => (int) q('SELECT COUNT(*) AS n FROM `tblApiRateLimits` WHERE `bucket` = ?', 's', [$b])[0]['n'];
    q('DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE \'ukgov:govukrecheck:%\'');
    svReset();
    svServe(contentName(GD_PATH), '', 500);
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $on('E11 a check that GOV.UK fails to answer still uses one of the day\'s checks (one row, for this organisation only)', $rows($bucket) === 1 && count(svLog()) === 1 && $rows('ukgov:govukrecheck:' . $siteTwo) === 0, (string) $rows($bucket));
    for ($i = $rows($bucket); $i < 199; $i++) {
        q('INSERT INTO `tblApiRateLimits` (`bucket`, `hitAt`) VALUES (?, UTC_TIMESTAMP())', 's', [$bucket]);
    }
    svReset();
    svServe(contentName(GD_PATH), contentBody(GD_PATH));
    $lastOne = post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $reqsAfterLast = count(svLog());
    $over = post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $beforeOver = $facts();
    $overWords = followed('admin1', $over);
    $on('E12 the 200th check of the day goes through (one request) and the 201st is refused with the reason, no request made and nothing changed',
        $reqsAfterLast === 1 && count(svLog()) === 1 && $rows($bucket) === 200 && str_contains($overWords, '200 GOV.UK page checks for today') === true && $facts() === $beforeOver, $overWords);
    q('UPDATE `tblApiRateLimits` SET `hitAt` = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE `bucket` = ?', 's', [$bucket]);
    svReset();
    svServe(contentName(GD_PATH), contentBody(GD_PATH));
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $on('E13 the limit is this organisation\'s own and a rolling day: another organisation\'s count is untouched, and rows over a day old do not count (a check goes through again)',
        $rows('ukgov:govukrecheck:' . $siteTwo) === 0 && count(svLog()) === 1);
    // E14 (check round 2, F6): the OTHER organisation presses, as itself, while organisation 1's day is used up.
    //     Its check must go through and be counted under ITS OWN number; organisation 1's count must not move.
    q('DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE \'ukgov:govukrecheck:%\'');
    svReset();
    svServe(contentName(GD_PATH), contentBody(GD_PATH));
    post('admin2', GD_PAGE . '/save', ['path' => GD_PATH]);
    $twoDoc = q("SELECT `documentID` FROM `tblDocuments` WHERE `siteID` = ? AND `linkService` = 'govuk' AND `isDeleted` = 0", 'i', [$siteTwo]);
    for ($i = 0; $i < 200; $i++) {
        q('INSERT INTO `tblApiRateLimits` (`bucket`, `hitAt`) VALUES (?, UTC_TIMESTAMP())', 's', [$bucket]);
    }
    svReset();
    svServe(contentName(GD_PATH), contentBody(GD_PATH));
    if ($twoDoc !== []) {
        post('admin2', GD_PAGE . '/recheck', ['documentID' => (string) $twoDoc[0]['documentID']]);
    }
    $on('E14 another organisation\'s check, while organisation 1\'s day is used up, goes through (premise: it has its own page) and is counted under its OWN number; organisation 1\'s count does not move',
        $twoDoc !== [] && count(svLog()) === 1 && $rows('ukgov:govukrecheck:' . $siteTwo) === 1 && $rows($bucket) === 200, 'docs=' . count($twoDoc) . ' requests=' . count(svLog()) . ' own=' . $rows('ukgov:govukrecheck:' . $siteTwo));
    q('DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE \'ukgov:govukrecheck:%\'');
    svReset();

    // ---- F. switched off, then withheld ----
    press('admin1', 'govUkContent', 'disable');
    svReset();
    $before = $facts();
    $fAdd = post('admin1', GD_PAGE . '/save', ['path' => '/guidance/dbs']);
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $pgOff = req($who['admin1']['jar'], 'GET', GD_PAGE);
    $on('F01 with page details switched off: adding and checking are refused in words, the screen offers no box, the library has no button, nothing was asked, the row is unchanged',
        noAsk() && $facts() === $before && str_contains($pgOff['body'], 'data-govuk-unavailable') === true && str_contains(followed('admin1', $fAdd), 'switched off') === true
        && str_contains(req($who['admin1']['jar'], 'GET', '/documents')['body'], 'documents/govuk"') === false);
    $on('F02 the existing page is still listed, with its link, for a member', str_contains(req($who['member']['jar'], 'GET', '/documents')['body'], 'href="https://www.gov.uk/donating-to-charity/gift-aid"') === true);
    press('admin1', 'govUkContent', 'enable');
    press('root', 'govUkSearch', 'withhold');
    $pgW = req($who['admin1']['jar'], 'GET', GD_PAGE);
    $sW  = post('admin1', GD_PAGE, ['q' => 'tax']);
    $on('F03 withheld by the installation: the screen says so, the search is not made, the library offers no button even though the organisation says on',
        noAsk() && str_contains($pgW['body'], 'withheld') === true && str_contains($sW['body'], 'data-govuk-results') === false && str_contains(req($who['admin1']['jar'], 'GET', '/documents')['body'], 'documents/govuk"') === false);
    press('root', 'govUkSearch', 'release');
    press('root', 'govUkContent', 'withhold');
    post('admin1', GD_PAGE . '/save', ['path' => '/guidance/dbs']);
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $on('F04 page details withheld: adding and checking refused, nothing asked, the row is unchanged', noAsk() && $facts() === $before);
    press('root', 'govUkContent', 'release');
    q("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`) VALUES ('ukgov.govUkContent.enabled', '1', 0, NULL) ON DUPLICATE KEY UPDATE `settingValue` = '1'");
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'ukgov.govUkContent.enabled' AND `siteID` = 1");
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $docId]);
    $on('F05 an installation-wide "on" row made by SQL does not switch it on for an organisation', noAsk() && $facts() === $before);
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'ukgov.govUkContent.enabled' AND `siteID` IS NULL");
    press('admin1', 'govUkContent', 'enable');

    // ---- G. a pasted link ----
    svReset();
    $count0 = (int) q('SELECT COUNT(*) AS n FROM `tblDocuments`')[0]['n'];
    $lookalikes = ['https://evilgov.uk/x', 'https://www.gov.uk.evil.com/x', 'https://evil-www.gov.uk/x', 'https://www.gov.uk@evil.com/x', 'https://gov.uk/x', 'http://www.gov.uk/x', 'https://www.gov.uk/', 'https://sub.www.gov.uk/x', 'https://www.gov.uk:8443/x', 'https://www.gov.uk\\@evil.com/x'];
    foreach ($lookalikes as $addr) {
        post('admin1', '/documents/upload', ['mode' => 'link', 'linkUrl' => $addr, 'title' => 'Selftest GDoc pasted']);
    }
    $on('G01 look-alike, plain-http, front-page and odd-port addresses pasted into the link form are refused: no row, no request',
        (int) q('SELECT COUNT(*) AS n FROM `tblDocuments`')[0]['n'] === $count0 && noAsk());
    post('admin1', '/documents/upload', ['mode' => 'link', 'linkUrl' => 'https://WWW.GOV.UK/guidance/pasted-page', 'title' => 'Selftest GDoc pasted']);
    $pasted = q("SELECT `linkUrl`, `linkService`, `sourceState` FROM `tblDocuments` WHERE `title` = 'Selftest GDoc pasted'");
    $on('G02 a genuine pasted GOV.UK address is accepted, tidied to lower case, and stored as a govuk link with no check yet', count($pasted) === 1 && $pasted[0]['linkService'] === 'govuk' && $pasted[0]['linkUrl'] === 'https://www.gov.uk/guidance/pasted-page' && $pasted[0]['sourceState'] === null, json_encode($pasted));
    $pid = (int) q("SELECT `documentID` FROM `tblDocuments` WHERE `title` = 'Selftest GDoc pasted'")[0]['documentID'];
    svServe(contentName('/guidance/pasted-page'), contentBody('/guidance/pasted-page', 'Pasted'));
    post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $pid]);
    $on('G03 a pasted GOV.UK page can be checked, and then has its facts', q('SELECT `sourceState` FROM `tblDocuments` WHERE `documentID` = ?', 'i', [$pid])[0]['sourceState'] === 'live');
    $hosts = ['www.gov.uk' => 'govuk', 'evilgov.uk' => null, 'www.gov.uk.evil.com' => null, 'evil-www.gov.uk' => null, 'sub.www.gov.uk' => null, 'gov.uk' => null];
    $bad = [];
    foreach ($hosts as $h => $want) {
        if (DocumentLinks::serviceForHost($h) !== $want) {
            $bad[] = $h;
        }
    }
    $on('G04 the host is matched whole: the class itself says govuk for www.gov.uk and nothing for any look-alike', $bad === [], implode(' ', $bad));

    // ---- G2. hostile words in a stored GOV.UK page are shown as text; an address with a query part cannot be checked ----
    q("DELETE FROM `tblDocuments` WHERE `title` LIKE 'Selftest GDoc hostile%' OR `title` = 'Selftest GDoc query'");
    $hostileTitle = "Selftest GDoc hostile <script>alert(1)</script><img src=x onerror=alert(2)>\u{200F}";
    $hostileDesc  = "Words <script>alert(3)</script><img src=y onerror=alert(4)>\u{200F}";
    q("INSERT INTO `tblDocuments` (`siteID`, `kind`, `linkUrl`, `linkService`, `sourceState`, `title`, `description`, `fileName`, `filePath`, `fileSize`) VALUES (1, 'link', 'https://www.gov.uk/guidance/hostile', 'govuk', 'live', ?, ?, '', '', 0)", 'ss', [$hostileTitle, $hostileDesc]);
    q("INSERT INTO `tblDocuments` (`siteID`, `kind`, `linkUrl`, `linkService`, `title`, `description`, `fileName`, `filePath`, `fileSize`) VALUES (1, 'link', 'https://www.gov.uk/guidance/with-query?x=1', 'govuk', 'Selftest GDoc query', '', '', '', 0)");
    $queryId = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
    $badShown = [];
    foreach (['admin1', 'member'] as $viewer) {
        $page = req($who[$viewer]['jar'], 'GET', '/documents')['body'];
        $raw  = str_contains($page, '<script>alert(1)</script>') || str_contains($page, '<script>alert(3)</script>') || str_contains($page, '<img src=x') || str_contains($page, '<img src=y');
        $esc  = str_contains($page, '&lt;script&gt;alert(1)&lt;/script&gt;') && str_contains($page, '&lt;img src=x onerror=alert(2)&gt;') && str_contains($page, '&lt;script&gt;alert(3)&lt;/script&gt;');
        if ($raw === true || $esc !== true) {
            $badShown[] = $viewer;
        }
    }
    $on('G05 a GOV.UK title and description holding <script>, <img onerror> and a right-to-left mark are shown on the library page as escaped text, to an administrator and to a member', $badShown === [], implode(' ', $badShown));
    $adminPage = req($who['admin1']['jar'], 'GET', '/documents')['body'];
    preg_match_all('~<form[^>]*documents/govuk/recheck[^>]*>(.*?)</form>~s', $adminPage, $forms);
    $buttonIds = [];
    foreach ($forms[1] as $inner) {
        if (preg_match('~name="documentID" value="(\d+)"~', $inner, $m) === 1) {
            $buttonIds[] = (int) $m[1];
        }
    }
    $on('G06 a GOV.UK address with a query part (after ?) gets no "Check for changes" button, while the other GOV.UK pages still do', in_array($queryId, $buttonIds, true) === false && count($buttonIds) >= 1, json_encode($buttonIds));
    svReset();
    $gq = post('admin1', GD_PAGE . '/recheck', ['documentID' => (string) $queryId]);
    $on('G07 pressing check on it by a hand-made post says truthfully that the address has a query part, asks GOV.UK nothing and changes nothing',
        noAsk() && str_contains(followed('admin1', $gq), 'query part') === true && q('SELECT `sourceCheckedAtUtc` AS c FROM `tblDocuments` WHERE `documentID` = ?', 'i', [$queryId])[0]['c'] === null);
    q("DELETE FROM `tblDocuments` WHERE `title` LIKE 'Selftest GDoc hostile%' OR `title` = 'Selftest GDoc query'");

    // ---- H. the API ----
    svReset();
    $api = req($who['admin1']['jar'], 'GET', '/api/documents/list?limit=50');
    $json = (array) json_decode($api['body'], true);
    $items = (array) ($json['data']['items'] ?? $json['items'] ?? []);
    $gov = array_values(array_filter($items, static fn ($i): bool => is_array($i) === true && ($i['linkService'] ?? '') === 'govuk'));
    $on('H01 the documents API lists a GOV.UK page with its service word and the three source fields',
        $api['status'] === 200 && count($gov) >= 1 && array_key_exists('sourceChangedAtUtc', $gov[0]) === true && array_key_exists('sourceCheckedAtUtc', $gov[0]) === true && array_key_exists('sourceState', $gov[0]) === true, said($api));

    // ---- I. nothing typed or fetched is in a record ----
    $leak = [];
    $hay = json_encode(q("SELECT `activityType`, `activityDescription` FROM `tblActivityLogs` WHERE `activityType` LIKE 'GovUk%' OR `activityType` LIKE 'DocumentLink%'"))
        . json_encode(q('SELECT * FROM `tblErrors`')) . (string) @file_get_contents($HH['child'] . $HH['sep'] . 'php-errors.log') . (string) @file_get_contents($HH['child'] . $HH['sep'] . 'server-output.log');
    foreach ([GD_WORDS, 'Gift Aid', 'gift-aid', 'FORGED', 'evil.example', '<script>', 'Hand-made description'] as $needle) {
        if (stripos($hay, $needle) !== false) {
            $leak[] = $needle;
        }
    }
    $on('I01 no typed word, title, address or forged value is in the activity records, the error table or the server logs', $leak === [], implode(', ', $leak));
    $types = q("SELECT DISTINCT `activityType` FROM `tblActivityLogs` WHERE `activityType` LIKE 'GovUk%'");
    $on('I02 searches and checks are recorded (a word each), so the trail exists', array_column($types, 'activityType') !== [] && in_array('GovUkSearched', array_column($types, 'activityType'), true) === true && in_array('GovUkPageChecked', array_column($types, 'activityType'), true) === true, json_encode($types));

    return $r;
}

head('A-I. The real pages');
$base = gdChecks();
foreach ($base as $label => [$passed, $detail]) {
    ok($label, $passed, $detail);
}

// =============================================================================
// J. The migration, twice, and with the columns missing
// =============================================================================
head('J. The migration');
$migration = dirname(__DIR__) . '/web/_sql/515_govuk_documents.sql';
$runSql = static function () use ($migration, $creds): int {
    $cmd = 'mysql -h' . escapeshellarg((string) $creds['db_host']) . ' -P' . (int) $creds['db_port'] . ' -u' . escapeshellarg((string) $creds['db_user'])
        . ((string) $creds['db_pass'] !== '' ? ' -p' . escapeshellarg((string) $creds['db_pass']) : '') . ' ' . escapeshellarg((string) $creds['db_name']) . ' < ' . escapeshellarg($migration) . ' 2>&1';
    exec($cmd, $out, $code);

    return $code;
};
$positions = static fn (): array => array_column(q("SELECT `COLUMN_NAME` AS c, `ORDINAL_POSITION` AS p FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDocuments' ORDER BY `ORDINAL_POSITION`"), 'c');
$ordered = static fn (): string => implode(',', array_column(q("SELECT `COLUMN_NAME` AS c FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDocuments' ORDER BY `ORDINAL_POSITION`"), 'c'));
$fresh = $ordered();
$first = $runSql();
ok('J01 on a database that already has the columns the migration runs cleanly and changes nothing', $first === 0 && $ordered() === $fresh, "code {$first}");
q('ALTER TABLE `tblDocuments` DROP COLUMN `sourceState`, DROP COLUMN `sourceCheckedAtUtc`, DROP COLUMN `sourceChangedAtUtc`');
q("DELETE FROM `tblRoutes` WHERE `routeKey` LIKE 'documents/govuk%'");
q("DELETE FROM `tblMigrations` WHERE `filename` = '515_govuk_documents.sql'");
$second = $runSql();
$third  = $runSql();
ok('J02 on an older database it adds the three columns in the same place as a fresh install, and runs again cleanly', $second === 0 && $third === 0 && $ordered() === $fresh, "codes {$second}/{$third}");
ok('J03 and leaves exactly three protected routes and one mark',
    q("SELECT COUNT(*) AS n FROM `tblRoutes` WHERE `routeKey` LIKE 'documents/govuk%' AND `isProtected` = 1")[0]['n'] === 3
    && q("SELECT COUNT(*) AS n FROM `tblMigrations` WHERE `filename` = '515_govuk_documents.sql'")[0]['n'] === 1);
$defs = q("SELECT `IS_NULLABLE` AS n, `COLUMN_DEFAULT` AS d FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDocuments' AND `COLUMN_NAME` IN ('sourceChangedAtUtc', 'sourceCheckedAtUtc', 'sourceState')");
ok('J04 all three columns can be empty and default to nothing', count($defs) === 3 && array_unique(array_column($defs, 'n')) === ['YES'], json_encode($defs));

// =============================================================================
// K. planted faults
// =============================================================================
head('K. Planted faults (scratch copy only)');
/** @param list<string> $mustBeRed */
function gdPlant(string $name, string $relative, string $find, string $replace, array $mustBeRed): void
{
    $original = hh_plant($relative, $find, $replace);
    $got      = gdChecks();
    $red      = array_keys(array_filter($got, static fn (array $v): bool => $v[0] === false));
    $back     = hh_unplant($relative, $original);
    $redOk    = true;
    foreach ($mustBeRed as $prefix) {
        $redOk = $redOk && array_filter($red, static fn (string $l): bool => str_starts_with($l, $prefix)) !== [];
    }
    ok('K ' . $name . ': named checks red (' . implode(', ', $mustBeRed) . '); red: ' . implode(' ', array_map(static fn (string $l): string => substr($l, 0, 3), $red)), $redOk);
    ok('K ' . $name . ': the file was put back byte for byte', $back === true);
}

gdPlant('P1 a host that merely ENDS in gov.uk is taken for GOV.UK', '_core/DocumentLinks.php',
    "        \$suffix = self::SHAREPOINT_SUFFIX;\n", "        if (str_ends_with(\$host, 'gov.uk') === true) {\n            return 'govuk';\n        }\n        \$suffix = self::SHAREPOINT_SUFFIX;\n", ['G01']);
gdPlant('P2 a result title is printed without escaping', '_apps/documents/govuk/index.php',
    '<strong><?php echo $esc((string) ($hit[\'title\'] ?? \'\')); ?></strong>', '<strong><?php echo (string) ($hit[\'title\'] ?? \'\'); ?></strong>', ['C05']);
gdPlant('P3 the title is taken from the form', '_core/GovUkDocuments.php',
    "\$title = mb_substr((string) (\$data['title'] ?? ''), 0, 255);", "\$title = mb_substr((string) (\$_POST['title'] ?? (\$data['title'] ?? '')), 0, 255);", ['D01']);
gdPlant('P4 the on/off rule is not asked', '_core/GovUkDocuments.php',
    '$why = UkGovServices::whyNotAllowed($db, $siteId, $service);', '$why = null;', ['A02', 'F01', 'F03']);
gdPlant('P5 a member may add', '_apps/documents/govuk/save.php',
    'if (App::isAdmin() !== true) {', 'if (false) {', ['B02']);
gdPlant('P6 a check is not limited to this organisation\'s page', '_core/GovUkDocuments.php',
    "WHERE `documentID` = ? AND `siteID` = ? AND `isDeleted` = 0 AND `kind` = 'link' AND `linkService` = 'govuk' LIMIT 1", "WHERE `documentID` = ? AND `siteID` >= -? AND `isDeleted` = 0 AND `kind` = 'link' AND `linkService` = 'govuk' LIMIT 1", ['E08']);
gdPlant('P7 a failed check is recorded as "gone"', '_core/GovUkDocuments.php',
    'if ($outcome->word !== Outcome::NOT_FOUND) {', 'if (false) {', ['E07']);
gdPlant('P8 a withdrawn or moved page may be added', '_core/GovUkDocuments.php',
    "if ((\$data['state'] ?? '') !== 'live') {", 'if (false) {', ['D10']);
gdPlant('P9 the date is stored without being turned into UTC', '_core/GovUkDocuments.php',
    '$utc = $moment->setTimezone(new \DateTimeZone(\'UTC\'));', '$utc = $moment;', ['D02']);
gdPlant('P10 the form token is not checked on a check', '_apps/documents/govuk/recheck.php',
    "|| Auth::verifyCsrf(\$_POST['csrf_token'] ?? '') === false) {", '|| false) {', ['B03']);
gdPlant('P11 a search hit that leaves GOV.UK is shown', '_core/ukgov/src/GovUkSearch.php',
    "if (GovUkPath::isSafe(\$hit['link'] ?? null) !== true || \$title === '') {", "if (\$title === '') {", ['C06']);
gdPlant('P12 the same page can be added twice', '_core/GovUkDocuments.php',
    'if (self::existing($db, $siteId, $address) !== null) {', 'if (false) {', ['D08']);
gdPlant('P14 the library prints a GOV.UK title without escaping', '_apps/documents/index.php',
    '<strong><?php echo htmlspecialchars($doc[\'title\'], ENT_QUOTES, \'UTF-8\'); ?></strong>', '<strong><?php echo $doc[\'title\']; ?></strong>', ['G05']);
gdPlant('P15 the library prints a GOV.UK description without escaping', '_apps/documents/index.php',
    '<small class="text-muted"><?php echo htmlspecialchars($doc[\'description\'], ENT_QUOTES, \'UTF-8\'); ?></small>', '<small class="text-muted"><?php echo $doc[\'description\']; ?></small>', ['G05']);
gdPlant('P16 an address with a query part is offered the check button', '_apps/documents/index.php',
    '$govUkCheckable = $isGovUk === true && DocumentLinks::govUkPathOf($doc[\'linkUrl\'] ?? null) !== null;', '$govUkCheckable = $isGovUk === true;', ['G06']);
gdPlant('P17 the query-part answer is the untrue old one', '_core/GovUkDocuments.php',
    "str_contains((string) \$row['linkUrl'], '?') === true) {", 'false) {', ['G07']);
gdPlant('P18 the day\'s limit on checks is not asked', '_core/GovUkDocuments.php',
    'if (UkGovServices::takeGovUkRecheck($db, $siteId) !== true) {', 'if (false) {', ['E12']);
gdPlant('P19 every organisation shares one count', '_core/UkGovServices.php',
    "'ukgov:govukrecheck:' . \$siteId,", "'ukgov:govukrecheck:0',", ['E11']);
gdPlant('P21 every organisation shares organisation 1\'s count', '_core/UkGovServices.php',
    "'ukgov:govukrecheck:' . \$siteId,", "'ukgov:govukrecheck:1',", ['E14']);
gdPlant('P20 the count is taken but the limit is never reached', '_core/UkGovServices.php',
    'self::GOVUK_RECHECKS_PER_DAY);', '99999999);', ['E12']);
gdPlant('P13 the typed words go into the activity record', '_apps/documents/govuk/index.php',
    "'Searched GOV.UK for a page to add: ' . (\$outcome === null ? 'not-allowed' : \$outcome->word)", "'Searched GOV.UK for ' . \$words . ': ' . (\$outcome === null ? 'not-allowed' : \$outcome->word)", ['I01']);

hh_finish();
