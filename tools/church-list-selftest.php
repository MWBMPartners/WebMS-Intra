<?php
// Path: tools/church-list-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The Adventist church organisation list: pages, job and members' page ⛪ (D-298)
 * -----------------------------------------------------------------------------
 * DRIVES the real admin page, its save handler, the members' page and the
 * calendar-import job over real HTTP, on a fresh database with two
 * organisations, against `tools/https-source-stub.php` standing in for the
 * church's service. The answer served is built from the REAL list saved on
 * 26 December 2026 (tools/fixtures/churchlist, five fields only). The faults it
 * serves are hand-made. NOTHING here ever asks the real service: a `selftest_`
 * database cannot (UkGovFetcher).
 *
 * WHAT IT CANNOT PROVE: the certificate check and https-only rule (plain HTTP
 * stand-in), Apache, two runs at the very same moment, what a browser draws at
 * 320 pixels, or that the real service still answers this shape.
 *
 * PLANTS put a fault into the SCRATCH copy of `web/`; the named check must go
 * red and the file is put back byte for byte.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_… SELFTEST_DB_PORT=… SELFTEST_DB_PASS=… \
 *             php tools/church-list-selftest.php
 *         (SELFTEST_WEB_PORT default 9455; the database must hold full_schema.sql.)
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

const CL_FROM  = 952001;
const CL_TO    = 952099;
const CL_SITE  = 'selftest-chl-two';
const CL_PAGE  = '/admin/integrations/church-list';
const CL_SAVE  = '/admin/integrations/church-list/save';
const CL_TOKEN = 'selftest-chl-job-token';
const CL_NAME  = 'api_orgmast_entity_lookup';

function clRemoveWorld(): void
{
    q("DELETE FROM `tblChurchListEntry`");
    q("DELETE FROM `tblChurchListFetch`");
    q("DELETE FROM `tblChurchListMatch`");
    q("DELETE FROM `tblSettings` WHERE `settingKey` LIKE 'churchlist.%' AND `siteID` IS NOT NULL");
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` LIKE 'churchlist.%' AND `siteID` IS NULL");
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'portal.industry' AND `siteID` IS NOT NULL");
    q("DELETE FROM `tblActivityLogs` WHERE `activityType` = 'ChurchList'");
    hh_removePeople(CL_FROM, CL_TO);
    q('DELETE FROM `tblSites` WHERE `siteKey` = ?', 's', [CL_SITE]);
}

hh_boot(['tag' => 'chl', 'port' => 9455, 'removeWorld' => 'clRemoveWorld',
    'settings' => ['multisite.enabled' => 'true', 'portal.maintenance.active' => '0', 'feeds.cron_token' => CL_TOKEN, 'portal.industry' => 'church']]);

echo "Adventist church organisation list — self-test (D-298)\n";

q('INSERT INTO `tblSites` (`siteKey`, `siteName`, `timezone`, `isActive`) VALUES (?, \'Selftest Church Two\', \'UTC\', 1)', 's', [CL_SITE]);
$siteTwo    = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
$siteOneName = (string) q('SELECT `siteName` FROM `tblSites` WHERE `siteID` = 1')[0]['siteName'];
$nameMember = hh_person('chl', 'member', 952001, 1, false, false);
$nameAdmin1 = hh_person('chl', 'admin1', 952002, 1, true, false);
$nameAdmin2 = hh_person('chl', 'admin2', 952003, $siteTwo, true, false);
$nameRoot   = hh_person('chl', 'root', 952004, 1, false, true);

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
    . '\\Portal\\Core\\UkGovFetcher::$selfTestBases = ' . var_export(['orgmast.adventist.info' => 'http://ukgov.test'], true) . ";\n";
hh_start();

function clServe(string $body, int $status = 200, string $location = ''): void
{
    global $stubDir;
    file_put_contents($stubDir . '/body.' . CL_NAME, $body);
    file_put_contents($stubDir . '/status.' . CL_NAME, (string) $status);
    file_put_contents($stubDir . '/delay.' . CL_NAME, '0');
    file_put_contents($stubDir . '/location.' . CL_NAME, $location);
}

/** @return list<array<string,mixed>> */
function clLog(): array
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

/** The saved real list. */
function clReal(): array
{
    return (array) json_decode((string) file_get_contents(__DIR__ . '/fixtures/churchlist/REAL-entity-lookup-type-a.json'), true);
}

/** The real list with a change made by `$edit` to its items. */
function clBody(?callable $edit = null, int $totalOffset = 0): string
{
    $data = clReal();
    if ($edit !== null) {
        $data['items'] = array_values($edit($data['items']));
    }
    $data['totalCount'] = count($data['items']) + $totalOffset;

    return (string) json_encode($data);
}

/** One press on the church list page. */
function clPost(array $who, string $action, array $extra = []): array
{
    $page = req($who['jar'], 'GET', CL_PAGE);

    return req($who['jar'], 'POST', CL_SAVE, ['csrf_token' => hh_token($page['body']), 'action' => $action] + $extra);
}

/** The flash a press left, read from the next page. */
function clFlash(array $who): string
{
    $page = req($who['jar'], 'GET', CL_PAGE);

    return html_entity_decode(strip_tags($page['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function clRunJob(): array
{
    return req('', 'GET', '/cron/import-feeds?key=' . CL_TOKEN);
}

/** Make the next job run think `$days` have passed since the last check. */
function clAge(int $days): void
{
    q('UPDATE `tblChurchListFetch` SET `nextDueUtc` = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, `lastAttemptUtc` = `lastAttemptUtc` - INTERVAL ' . $days
        . ' DAY, `lastSuccessUtc` = `lastSuccessUtc` - INTERVAL ' . $days . ' DAY, `leaseUntilUtc` = NULL');
}

/** The whole copy, one string, to compare "row for row". */
function clCopy(): string
{
    return (string) json_encode(q('SELECT `entryCode`, `unitID`, `parentUnitID`, `kindCode`, `entryName`, `treePath` FROM `tblChurchListEntry` ORDER BY `entryCode`'));
}

function clMatch(int $siteId): ?array
{
    return q('SELECT * FROM `tblChurchListMatch` WHERE `siteID` = ?', 'i', [$siteId])[0] ?? null;
}

/** The members' page text, '' when it is not found. */
function clMembers(array $who): array
{
    $page = req($who['jar'], 'GET', '/our-place');
    $text = html_entity_decode(strip_tags($page['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return ['status' => $page['status'], 'body' => $page['body'], 'text' => preg_replace('/\s+/', ' ', $text)];
}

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

clServe(clBody());

// =============================================================================
head('1  off on a fresh install: nobody is asked');
// =============================================================================
$p = req($who['admin1']['jar'], 'GET', CL_PAGE);
ok('1 the admin page opens and says Off', $p['status'] === 200 && str_contains($p['body'], 'Switch on for this organisation'), said($p));
ok('1 help page opens', req($who['admin1']['jar'], 'GET', '/help/church-list')['status'] === 200);
ok('1 members page not found', clMembers($who['member'])['status'] === 404);
$job = clRunJob();
ok('1 job runs and skips the list', str_contains($job['body'], 'church list: ran=0 error=0 skipped=1'), said($job) . $job['body']);
ok('1 the stand-in saw nothing', clLog() === []);

// =============================================================================
head('2-3  church organisations only; an installation-wide row never switches it on');
// =============================================================================
q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (1, \'portal.industry\', \'school\', \'\', 0)');
clPost($who['admin1'], 'enable');
ok('2 a school cannot switch it on', q("SELECT COUNT(*) AS n FROM `tblSettings` WHERE `siteID` = 1 AND `settingKey` = 'churchlist.adventist.enabled' AND `settingValue` = '1'")[0]['n'] === 0);
ok('2 and nothing was asked', clLog() === []);
q("DELETE FROM `tblSettings` WHERE `siteID` = 1 AND `settingKey` = 'portal.industry'");

q("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `siteID` IS NULL AND `settingKey` = 'churchlist.adventist.enabled'");
$job = clRunJob();
ok('3 enabled for the whole installation by SQL: still off, nobody asked', str_contains($job['body'], 'skipped=1') && clLog() === [], $job['body']);
q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `siteID` IS NULL AND `settingKey` = 'churchlist.adventist.enabled'");

// =============================================================================
head('5  who may press what');
// =============================================================================
$page = req($who['member']['jar'], 'GET', CL_PAGE);
ok('5 a member cannot open the page', $page['status'] === 403, said($page));
$tok  = hh_token(req($who['member']['jar'], 'GET', '/')['body']);
$post = req($who['member']['jar'], 'POST', CL_SAVE, ['csrf_token' => $tok, 'action' => 'enable']);
ok('5 a member cannot press it', $post['status'] === 403, said($post));
$post = req($who['admin1']['jar'], 'POST', CL_SAVE, ['action' => 'enable']);
ok('5 no form token: refused', $post['status'] === 400, said($post));
clPost($who['admin1'], 'withhold');
ok('5 an organisation administrator cannot withhold', q("SELECT `settingValue` FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` = 'churchlist.adventist.withheld'")[0]['settingValue'] === '0');
ok('5 nothing was asked', clLog() === []);

// =============================================================================
head('6  switch on, search, choose, show members');
// =============================================================================
clPost($who['admin1'], 'enable');
ok('6 switching on with no copy asks once', count(clLog()) === 1, (string) count(clLog()));
ok('6 the whole list is held', q('SELECT COUNT(*) AS n FROM `tblChurchListEntry`')[0]['n'] === count(clReal()['items']));
$found = req($who['admin1']['jar'], 'GET', CL_PAGE . '?q=South%20England');
ok('6 search finds South England Conference', str_contains($found['body'], 'data-church-result="AY4R11"'), said($found));
ok('6 a member still sees nothing', clMembers($who['member'])['status'] === 404);
clPost($who['admin1'], 'accept', ['code' => 'AY4R11', 'kind' => 'belongs']);
$m = clMatch(1);
ok('6 the choice is stored from the copy, four deep', $m !== null && count((array) json_decode((string) $m['acceptedJson'], true)) === 4);
ok('6 members still see nothing until ticked', clMembers($who['member'])['status'] === 404);
clPost($who['admin1'], 'show-members');
$view = clMembers($who['member']);
ok('6 the members page shows the chain, our name last', $view['status'] === 200 && preg_match('/British Union Conference.*South England Conference.*' . preg_quote($siteOneName, '/') . '/s', $view['text']) === 1, $view['text']);
ok('6 no code or unit number is printed to members', str_contains($view['body'], 'AY4R11') === false && str_contains($view['body'], '13037') === false);
$menu = req($who['member']['jar'], 'GET', '/');
ok('6 the menu offers the page', preg_match('#href="[^"]*/our-place"#', $menu['body']) === 1);

// =============================================================================
head('8  a posted code not in the copy, and a posted chain, are not believed');
// =============================================================================
clPost($who['admin1'], 'accept', ['code' => 'ZZZZZZ', 'kind' => 'belongs']);
ok('8 an unknown code changes nothing', clMatch(1)['entryCode'] === 'AY4R11');
clPost($who['admin1'], 'accept', ['code' => 'AY4111', 'kind' => 'self', 'acceptedJson' => '[{"code":"X","unit":1,"name":"<b>Forged</b>","kind":"ALC"}]']);
$m = clMatch(1);
ok('7 "This is us" for a union: the last line is the union', $m['matchKind'] === 'self' && str_contains((string) $m['acceptedJson'], 'British Union Conference'));
ok('8 a posted chain is ignored', str_contains((string) $m['acceptedJson'], 'Forged') === false);
$view = clMembers($who['member']);
ok('7 members: the union is last and our own name is not added', str_contains($view['text'], 'British Union Conference') && str_contains($view['text'], $siteOneName . ' That is us') === false, $view['text']);
clPost($who['admin1'], 'accept', ['code' => 'AY4R11', 'kind' => 'belongs']);
clPost($who['admin1'], 'show-members');

// =============================================================================
head('9-10  a rename is offered, never applied by itself');
// =============================================================================
$rename = static fn (string $to): callable => static fn (array $items): array => array_map(
    static fn (array $i): array => $i['orgMastCode'] === 'AY4R11' ? ['entityName' => $to] + $i : $i, $items);
clServe(clBody($rename('South England Renamed')));
clAge(32);
$job = clRunJob();
ok('9 the job fetched again', str_contains($job['body'], 'church list: ran=1 error=0'), $job['body']);
$view = clMembers($who['member']);
ok('9 members still see the old name', str_contains($view['text'], 'South England Conference') && str_contains($view['text'], 'Renamed') === false, $view['text']);
$p = req($who['admin1']['jar'], 'GET', CL_PAGE);
ok('9 the administrator is offered the change', str_contains($p['body'], 'data-church-changed="changed"') && str_contains($p['body'], 'South England Renamed'));
clPost($who['admin1'], 'accept', ['code' => 'AY4R11', 'kind' => 'belongs']);
ok('9 Accept changes it, and members still see the page', str_contains(clMembers($who['member'])['text'], 'South England Renamed'));
clPost($who['admin1'], 'show-members');
clServe(clBody($rename('South England Twice')));
clAge(32);
clRunJob();
clPost($who['admin1'], 'keep-ours');
ok('10 Keep ours: quiet', str_contains(req($who['admin1']['jar'], 'GET', CL_PAGE)['body'], 'data-church-changed') === false);
clAge(32);
clRunJob();
ok('10 still quiet after the same list again', str_contains(req($who['admin1']['jar'], 'GET', CL_PAGE)['body'], 'data-church-changed') === false);
clServe(clBody($rename('South England Thrice')));
clAge(32);
clRunJob();
ok('10 a second difference is offered again', str_contains(req($who['admin1']['jar'], 'GET', CL_PAGE)['body'], 'South England Thrice'));

// =============================================================================
head('11  gone, and a new code for the same body');
// =============================================================================
clServe(clBody(static fn (array $items): array => array_filter($items, static fn (array $i): bool => $i['orgMastCode'] !== 'AY4R11')));
clAge(32);
clRunJob();
$p = req($who['admin1']['jar'], 'GET', CL_PAGE);
ok('11 "no longer listed", page still works', str_contains($p['body'], 'data-church-changed="gone"') && clMembers($who['member'])['status'] === 200);
clServe(clBody(static fn (array $items): array => array_map(static fn (array $i): array => $i['orgMastCode'] === 'AY4R11' ? ['orgMastCode' => 'QQ1111'] + $i : $i, $items)));
clAge(32);
clRunJob();
ok('11 "number changed"', str_contains(req($who['admin1']['jar'], 'GET', CL_PAGE)['body'], 'data-church-changed="number"'));

// =============================================================================
head('12  a bad or partial answer changes nothing');
// =============================================================================
clServe(clBody());
clAge(32);
clRunJob();
$good = clCopy();
$first = static fn (array $items): array => $items;
$bad = [
    'HTTP 500'        => ['x', 500, ''],
    'HTTP 429'        => ['x', 429, ''],
    'a redirect'      => ['', 302, 'http://ukgov.test/elsewhere'],
    'HTML'            => ['<html>no</html>', 200, ''],
    'cut'             => [substr(clBody(), 0, 5000), 200, ''],
    'no items'        => ['{"totalCount":0,"items":[]}', 200, ''],
    'wrong total'     => [clBody($first, 3), 200, ''],
    'a repeated code' => [clBody(static fn (array $i): array => array_merge($i, [$i[5]])), 200, ''],
    'a missing above' => [clBody(static fn (array $items): array => array_filter($items, static fn (array $i): bool => $i['entityName'] !== 'British Union Conference')), 200, ''],
    'two tops'        => [clBody(static fn (array $i): array => array_merge($i, [['entityName' => 'Other World', 'entityTypeCode' => 'AG', 'orgMastCode' => 'ZZ9999', 'orgUnitId' => 999999, 'orgUnitTreePath' => '|999999|']])), 200, ''],
    'a loop'          => [clBody(static fn (array $items): array => array_map(static fn (array $i): array => $i['orgMastCode'] === 'AY4R11' ? ['orgUnitTreePath' => '|10010||13037||13018||13037|'] + $i : $i, $items)), 200, ''],
    '79% of the last' => [clBody(static function (array $items): array {
        // Keep the list consistent: drop only bodies that nothing sits under.
        $above = [];
        foreach ($items as $i) {
            foreach (array_slice(explode('||', trim($i['orgUnitTreePath'], '|')), 0, -1) as $u) {
                $above[(int) $u] = true;
            }
        }
        $drop = (int) ceil(count($items) * 0.21);
        foreach ($items as $k => $i) {
            if ($drop > 0 && isset($above[$i['orgUnitId']]) === false) {
                unset($items[$k]);
                $drop--;
            }
        }

        return $items;
    }), 200, ''],
];
foreach ($bad as $label => [$body, $status, $loc]) {
    clServe($body, $status, $loc);
    clAge(32);
    $before = count(clLog());
    $job    = clRunJob();
    ok('12 ' . $label . ': the job reports an error and finishes', str_contains($job['body'], 'church list: ran=1 error=1') && str_contains($job['body'], 'done: due='), $job['body']);
    ok('12 ' . $label . ': old copy kept row for row', clCopy() === $good);
    ok('12 ' . $label . ': the problem is said on the page', str_contains(req($who['admin1']['jar'], 'GET', CL_PAGE)['body'], 'The earlier copy is kept.'));
    clRunJob();
    ok('12 ' . $label . ': no second request within a day', count(clLog()) === $before + 1);
    $run = q('SELECT `finishedAtUtc` FROM `tblScheduledJobRun` WHERE `jobKey` = \'cron/import-feeds\'')[0] ?? null;
    ok('12 ' . $label . ': the calendar job is recorded as finished', $run !== null && $run['finishedAtUtc'] !== null);
}

// =============================================================================
head('13  asked no more than it should be');
// =============================================================================
clServe(clBody());
clAge(32);
$before = count(clLog());
for ($i = 0; $i < 20; $i++) {
    clRunJob();
}
ok('13 twenty job runs, one request', count(clLog()) === $before + 1, (string) (count(clLog()) - $before));
q('UPDATE `tblChurchListFetch` SET `lastAttemptUtc` = UTC_TIMESTAMP() - INTERVAL 2 HOUR');
$before = count(clLog());
clPost($who['admin1'], 'check-now');
clPost($who['admin1'], 'check-now');
ok('13 Check now twice: one request', count(clLog()) === $before + 1, (string) (count(clLog()) - $before));
ok('13 the second press is refused politely', str_contains(clFlash($who['admin1']), 'less than an hour ago') === true || str_contains(clFlash($who['admin1']), 'The list') === true);

// =============================================================================
head('14  two organisations never cross');
// =============================================================================
clPost($who['admin2'], 'enable');
clPost($who['admin2'], 'accept', ['code' => 'A7EB11', 'kind' => 'belongs']);
ok('14 each keeps its own', clMatch(1)['entryCode'] === 'AY4R11' && (clMatch($siteTwo)['entryCode'] ?? '') === 'A7EB11');
$two = req($who['admin2']['jar'], 'GET', CL_PAGE);
ok('14 organisation two is not shown organisation one\'s', str_contains($two['body'], 'Aba North Conference') && str_contains($two['body'], 'South England Conference') === false);

// =============================================================================
head('4  withheld, and no longer a church: everything stops, the choice stays');
// =============================================================================
clPost($who['root'], 'withhold');
ok('4 withheld: members page not found', clMembers($who['member'])['status'] === 404);
ok('4 withheld: not offered in the menu', preg_match('#href="[^"]*/our-place"#', req($who['member']['jar'], 'GET', '/')['body']) !== 1);
ok('4 withheld: not offered to an administrator either', preg_match('#href="[^"]*/our-place"#', req($who['admin1']['jar'], 'GET', '/')['body']) !== 1);
clAge(32);
$before = count(clLog());
clRunJob();
clPost($who['admin1'], 'check-now');
ok('4 withheld: nobody is asked', count(clLog()) === $before);
ok('4 withheld: the choice is kept', clMatch(1) !== null);
clPost($who['root'], 'release');
q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (1, \'portal.industry\', \'school\', \'\', 0)');
ok('4 no longer a church: page stops, choice kept', clMembers($who['member'])['status'] === 404 && clMatch(1) !== null);
q("DELETE FROM `tblSettings` WHERE `siteID` = 1 AND `settingKey` = 'portal.industry'");
ok('4 a church again: the page is back', clMembers($who['member'])['status'] === 200);

// =============================================================================
head('15  outside words are shown as text, and only five fields are kept');
// =============================================================================
clServe(clBody(static fn (array $items): array => array_map(
    static fn (array $i): array => $i['orgMastCode'] === 'AY4111' ? ['entityName' => '<script>alert(1)</script> Union', 'contactEmail' => 'leak@selftest.invalid'] + $i : $i, $items)));
clAge(32);
clRunJob();
clPost($who['admin1'], 'accept', ['code' => 'AY4R11', 'kind' => 'belongs']);
clPost($who['admin1'], 'show-members');
$view  = clMembers($who['member']);
$admin = req($who['admin1']['jar'], 'GET', CL_PAGE . '?q=alert');
ok('15 members page: no live tag', str_contains($view['body'], '<script>alert(1)') === false && str_contains($view['body'], '&lt;script&gt;'), $view['text']);
ok('15 admin page: no live tag', str_contains($admin['body'], '<script>alert(1)') === false);
$held = json_encode([q('SELECT * FROM `tblChurchListEntry` WHERE `entryName` LIKE \'%Union\''), q('SELECT * FROM `tblChurchListMatch`'), q('SELECT * FROM `tblActivityLogs` WHERE `activityType` = \'ChurchList\'')]);
ok('15 the extra field is nowhere in database, logs or pages', str_contains((string) $held . $view['body'] . $admin['body'] . (string) @file_get_contents($HH['child'] . '/php-errors.log'), 'leak@selftest') === false);

// =============================================================================
head('17  what was sent');
// =============================================================================
$log = clLog();
ok('17 one fixed address every time', array_unique(array_map(static fn (array $r): string => $r['path'] . '?' . $r['query'], $log)) === ['/api/orgmast/entity-lookup?EntityTypeFilter=A&IncludeAll=true'], (string) json_encode(array_unique(array_column($log, 'query'))));
ok('17 no cookie, sign-in or referer header', array_filter($log, static fn (array $r): bool => $r['sent'] !== []) === []);
ok('17 the User-Agent says what for and names no organisation', array_filter($log, static fn (array $r): bool => str_contains($r['agent'], 'church organisation list') === false || str_contains($r['agent'], 'Selftest') === true) === []);

// =============================================================================
head('18  Welsh labels, names not translated');
// =============================================================================
q("UPDATE `tblUsers` SET `locale` = 'cy' WHERE `userID` = 952001");
$view = clMembers($who['member']);
ok('18 labels in Welsh, names as published', str_contains($view['text'], 'cynhadledd') && str_contains($view['text'], 'South England Conference'), $view['text']);
q("UPDATE `tblUsers` SET `locale` = NULL WHERE `userID` = 952001");
echo "NOT RUN — 18: how the page draws at 320 pixels wide (needs a browser).\n";

// =============================================================================
head('16  517 not run');
// =============================================================================
q('RENAME TABLE `tblChurchListFetch` TO `selftest_hidden_fetch`, `tblChurchListEntry` TO `selftest_hidden_entry`, `tblChurchListMatch` TO `selftest_hidden_match`');
$job  = clRunJob();
$p    = req($who['admin1']['jar'], 'GET', CL_PAGE);
$view = clMembers($who['member']);
ok('16 the job finishes', str_contains($job['body'], 'done: due='), $job['body']);
ok('16 the admin page says the upgrade is needed, with no error page', $p['status'] === 200 && str_contains($p['body'], 'database upgrade first'), said($p));
ok('16 the members page is just not found', $view['status'] === 404);
q('RENAME TABLE `selftest_hidden_fetch` TO `tblChurchListFetch`, `selftest_hidden_entry` TO `tblChurchListEntry`, `selftest_hidden_match` TO `tblChurchListMatch`');

// =============================================================================
head('P  planted faults: each must turn its check red');
// =============================================================================
/** @param callable():bool $holds true when the portal behaves */
function clPlant(string $label, string $file, string $find, string $replace, callable $holds): void
{
    $original = hh_plant($file, $find, $replace);
    $held     = $holds();
    $back     = hh_unplant($file, $original);
    ok('P ' . $label . ' is noticed', $held === false && $back === true);
}

clServe(clBody());
clAge(32);
clRunJob();

clPlant('reading the merged "enabled" row (3)', '_core/ConnectionSwitch.php', '`settingKey` = ? AND `siteID` = ? LIMIT 1', '`settingKey` = ? AND (`siteID` = ? OR `siteID` IS NULL) ORDER BY `settingValue` DESC LIMIT 1', static function () use ($who): bool {
    q("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `siteID` IS NULL AND `settingKey` = 'churchlist.adventist.enabled'");
    q("DELETE FROM `tblSettings` WHERE `siteID` = 1 AND `settingKey` = 'churchlist.adventist.enabled'");
    $p = req($who['admin1']['jar'], 'GET', CL_PAGE);

    return str_contains($p['body'], 'Switch on for this organisation');
});
q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `siteID` IS NULL AND `settingKey` = 'churchlist.adventist.enabled'");
clPost($who['admin1'], 'enable');
clPost($who['admin1'], 'show-members');

clPlant('the administrators\' early yes first (menu line)', '_core/AppRegistry.php', "if (\$key === 'our-place') {", "if (\$key === 'our-place' && App::isAdmin() === false) {", static function () use ($who): bool {
    clPost($who['root'], 'withhold');
    $menu = req($who['admin1']['jar'], 'GET', '/')['body'] . req($who['root']['jar'], 'GET', '/')['body'];
    clPost($who['root'], 'release');

    return preg_match('#href="[^"]*/our-place"#', $menu) !== 1;
});

clPlant('showing members the live copy (9)', '_core/ChurchList.php', "'chain' => \$match['chain'], 'self'", "'chain' => self::chainFor(\$db, \$match['code']) ?? \$match['chain'], 'self'", static function () use ($who, $rename): bool {
    clServe(clBody($rename('South England Live')));
    clAge(32);
    clRunJob();

    return str_contains(clMembers($who['member'])['text'], 'South England Live') === false;
});

clPlant('dropping the 80% rule (12)', '_core/ChurchList.php', 'count($entries) * 100 < ', 'false && ', static function (): bool {
    $good = clCopy();
    clServe(clBody(static fn (array $items): array => array_values(array_filter($items, static fn (array $i): bool => count(explode('||', trim($i['orgUnitTreePath'], '|'))) < 4))));
    clAge(32);
    clRunJob();

    return clCopy() === $good;
});
clServe(clBody());
clAge(32);
clRunJob();

clPlant('dropping the 30-day wait (13)', '_core/ChurchList.php', "'(`nextDueUtc` IS NULL OR `nextDueUtc` <= UTC_TIMESTAMP())'", "'1 = 1'", static function (): bool {
    $before = count(clLog());
    clRunJob();
    clRunJob();

    return count(clLog()) === $before;
});

clPlant('dropping siteID from the choice read (14)', '_core/ChurchList.php', 'FROM `tblChurchListMatch` WHERE `siteID` = ? AND', 'FROM `tblChurchListMatch` WHERE (`siteID` = ? OR 1 = 1) AND', static function () use ($who): bool {
    return str_contains(req($who['admin2']['jar'], 'GET', CL_PAGE)['body'], 'South England') === false;
});

clPlant('printing a name without escaping (15)', '_apps/our-place/index.php', "<strong><?php echo \$esc(\$step['name']); ?></strong>", "<strong><?php echo \$step['name']; ?></strong>", static function () use ($who): bool {
    q("UPDATE `tblChurchListMatch` SET `acceptedJson` = REPLACE(`acceptedJson`, 'South England Conference', '<i>x</i>') WHERE `siteID` = 1");

    return str_contains(clMembers($who['member'])['body'], '<i>x</i>') === false;
});

clPlant('asking the list before the finish is recorded (12)', '_apps/cron/import-feeds.php', "ScheduledJobs::finished(App::db(), 'cron/import-feeds');\n", "", static function (): bool {
    q('UPDATE `tblScheduledJobRun` SET `finishedAtUtc` = NULL WHERE `jobKey` = \'cron/import-feeds\'');
    clRunJob();

    return (q('SELECT `finishedAtUtc` FROM `tblScheduledJobRun` WHERE `jobKey` = \'cron/import-feeds\'')[0]['finishedAtUtc'] ?? null) !== null;
});

hh_finish();
