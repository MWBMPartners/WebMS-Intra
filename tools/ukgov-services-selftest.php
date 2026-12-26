<?php
// Path: tools/ukgov-services-selftest.php
/**
 * -----------------------------------------------------------------------------
 * UK government services: the switches, the keys and the page 🇬🇧 (D-291, D-292; plan U2)
 * -----------------------------------------------------------------------------
 * DRIVES the real admin page, its save and test handlers, the Geocoding key form,
 * the general Settings editor and the Integrations list over real HTTP, on a fresh
 * database with two organisations, against `tools/https-source-stub.php` standing
 * in for the services. It proves:
 *
 *   A  fresh install: everything off, and opening the page contacts nobody;
 *   B  who may press what (visitor, member, token, organisation administrator,
 *      global administrator), and a service that is not built cannot be touched;
 *   C  switching on and off per organisation, the installation's "withheld"
 *      beating it (page, Try it and a direct post), an installation-wide "on" row
 *      made by SQL being ignored, and two organisations never crossing;
 *   D  keys: own, installation, removed, damaged (never quietly replaced by the
 *      installation's), two organisations, OS Places paid and own-key-only until
 *      the installation shares, and the 20-a-day limit;
 *   E  what leaves: only a fixed example postcode and the key, no cookie, no
 *      sign-in header; a redirect is not followed with the key;
 *   F  nothing secret or typed is anywhere: pages, flash, activity records, error
 *      records, server logs, the whole database (only the sealed key is there);
 *   G  the general Settings editor refuses every `ukgov.` name;
 *   H  settings rows missing (files landed, upgrade not run): off, no error page,
 *      and the migration can then be run twice;
 *   I  PLANTS: each fault goes into the SCRATCH copy of `web/`, the named checks
 *      must go red, and the file is put back byte for byte.
 *
 * WHAT IT CANNOT PROVE. The stand-in speaks plain HTTP, not HTTPS, so the
 * certificate check and the https-only rule are not exercised here (see the
 * stand-in's header). Every answer is hand-made (tools/fixtures/ukgov): nothing
 * here says what the REAL services answer, or that an Ordnance Survey key works.
 * Apache is imitated, not run. Two presses at the same moment are not driven (one
 * worker), so the daily limit's small race is untested.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_… SELFTEST_DB_PORT=… SELFTEST_DB_PASS=… \
 *             php tools/ukgov-services-selftest.php
 *         (SELFTEST_WEB_PORT default 9451; the database must hold full_schema.sql.)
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
require_once dirname(__DIR__) . '/web/_core/ukgov/autoload.php';

use MWBM\UkServices\Catalogue;

const UK_FROM = 951001;
const UK_TO   = 951099;
const UK_SITE = 'selftest-ukg-two';
const UK_PAGE = '/admin/integrations/uk-services';

/** Every row and record this test makes or changes, put back to the shipped state. */
function ukRemoveWorld(): void
{
    q("DELETE FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NOT NULL");
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey'");
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NULL");
    q("DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE 'ukgov:%'");
    q("DELETE FROM `tblActivityLogs` WHERE `activityType` LIKE 'UkService%' OR `activityType` LIKE 'OsKey%'");
    hh_removePeople(UK_FROM, UK_TO);
    q('DELETE FROM `tblSites` WHERE `siteKey` = ?', 's', [UK_SITE]);
}

hh_boot(['tag' => 'ukg', 'port' => 9451, 'removeWorld' => 'ukRemoveWorld', 'settings' => ['multisite.enabled' => 'true', 'portal.maintenance.active' => '0']]);

echo "UK government services — self-test (D-291, D-292, package U2)\n";

if (q("SELECT COUNT(*) AS n FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%.withheld' AND `siteID` IS NULL")[0]['n'] < 5) {
    refuse('the UK services settings are not in this database (the 514 upgrade has not been applied)');
}

// =============================================================================
// 🏗️ The world: two organisations, four people, and the stand-in
// =============================================================================
q('INSERT INTO `tblSites` (`siteKey`, `siteName`, `timezone`, `isActive`) VALUES (?, \'Selftest UKG Two\', \'UTC\', 1)', 's', [UK_SITE]);
$siteTwo = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
$nameMember = hh_person('ukg', 'member', 951001, 1, false, false);
$nameAdmin1 = hh_person('ukg', 'admin1', 951002, 1, true, false);
$nameAdmin2 = hh_person('ukg', 'admin2', 951003, $siteTwo, true, false);
$nameRoot   = hh_person('ukg', 'root', 951004, 1, false, true);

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
    refuse('the stand-in for the services did not start');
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
$HH['config']['prepend'] = "<?php\n// Test only. Written by tools/ukgov-services-selftest.php for one run.\n"
    . "require_once '__WEB__/_core/SafeFetch.php';\nrequire_once '__WEB__/_core/UkGovFetcher.php';\n"
    . '\\Portal\\Core\\SafeFetch::$testResolverOverride = ' . var_export(['ukgov.test' => ['ips' => ['127.0.0.1'], 'port' => $stubPort]], true) . ";\n"
    . '\\Portal\\Core\\UkGovFetcher::$selfTestBases = ' . var_export(['www.gov.uk' => 'http://ukgov.test', 'api.os.uk' => 'http://ukgov.test'], true) . ";\n";
hh_start();

/** Serve this body, status, delay and redirect for a stand-in name from now on. */
function svServe(string $name, string $body, int $status = 200, int $delay = 0, string $location = ''): void
{
    global $stubDir;
    file_put_contents($stubDir . '/body.' . $name, $body);
    file_put_contents($stubDir . '/status.' . $name, (string) $status);
    file_put_contents($stubDir . '/delay.' . $name, (string) $delay);
    file_put_contents($stubDir . '/location.' . $name, $location);
}

/** @return list<array<string,mixed>> every request the stand-in has seen */
function svLog(string $name = ''): array
{
    global $stubDir;
    $out = [];
    foreach (explode("\n", (string) @file_get_contents($stubDir . '/requests.log')) as $line) {
        if (trim($line) !== '') {
            $row = (array) json_decode($line, true);
            if ($name === '' || ($row['name'] ?? '') === $name) {
                $out[] = $row;
            }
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

function fixture(string $name): string
{
    return (string) file_get_contents(dirname(__DIR__) . '/tools/fixtures/ukgov/HANDMADE-' . $name . '.json');
}

/** Serve the good hand-made answers for all five services. */
function svServeAll(): void
{
    svServe('bank_holidays_json', fixture('bank-holidays'));
    svServe('api_search_json', fixture('search'));
    svServe('api_content_bank_holidays', fixture('content-live'));
    svServe('search_names_v1_find', fixture('os-names-found'));
    svServe('search_places_v1_postcode', fixture('os-places-england'));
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

$KEY1 = 'Uk1' . bin2hex(random_bytes(12)) . 'Zq';
$KEY2 = 'Uk2' . bin2hex(random_bytes(12)) . 'Zq';
$KEYI = 'UkI' . bin2hex(random_bytes(12)) . 'Zq';
$notBuilt = array_values(array_diff(Catalogue::keys(), Catalogue::built()));

/** Press a button on the UK services page as one of the people (the form token is taken from the real page first). */
function press(string $label, string $service, string $action, ?string $token = null): array
{
    global $who;
    $page = req($who[$label]['jar'], 'GET', UK_PAGE);

    return req($who[$label]['jar'], 'POST', UK_PAGE . '/save', ['csrf_token' => $token ?? hh_token($page['body']), 'service' => $service, 'action' => $action]);
}

/** Press "Try it" as one of the people. Returns the words the page then shows (the one-time flash). */
function tryIt(string $label, string $service): string
{
    global $who;
    $page = req($who[$label]['jar'], 'GET', UK_PAGE);
    req($who[$label]['jar'], 'POST', UK_PAGE . '/test', ['csrf_token' => hh_token($page['body']), 'service' => $service]);
    $after = req($who[$label]['jar'], 'GET', UK_PAGE);

    return html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($after['body']))), ENT_QUOTES, 'UTF-8');
}

/** Save or remove a key through the Geocoding page's real form. */
function keyAction(string $label, string $level, string $action, string $typed = ''): array
{
    global $who;
    $page = req($who[$label]['jar'], 'GET', '/admin/integrations/geocoding');

    return req($who[$label]['jar'], 'POST', '/admin/integrations/geocoding/save', ['csrf_token' => hh_token($page['body']), 'osLevel' => $level, 'osAction' => $action, 'osKey' => $typed]);
}

/** The state word the page shows for one service to one person, or '' when the card is missing. */
function stateOf(string $label, string $service): string
{
    global $who;
    $page = req($who[$label]['jar'], 'GET', UK_PAGE);

    return preg_match('#data-connection-state="' . preg_quote($service, '#') . '">([^<]*)<#', $page['body'], $m) === 1 ? trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8')) : '';
}

function rowAt(string $key, ?int $site): ?string
{
    $rows = $site === null
        ? q('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key])
        : q('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?', 'si', [$key, $site]);

    return $rows === [] ? null : (string) $rows[0]['settingValue'];
}

/** A fresh state: shipped rows, no keys, no log, nothing served. */
function ukReset(): void
{
    ukRemoveWorld2();
    svReset();
}

function ukRemoveWorld2(): void
{
    q("DELETE FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NOT NULL");
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey'");
    // The eleven installation rows exactly as shipped. A planted run that lets the general editor delete one
    // (plant P8) must not leave it missing for the next run, so they are put back, not just set to 0 (check round 1, F8).
    foreach (['bankHolidays', 'govUkSearch', 'govUkContent', 'osNames', 'osPlaces'] as $service) {
        foreach (['withheld', 'enabled'] as $kind) {
            q("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`) VALUES (?, '0', 0, NULL) ON DUPLICATE KEY UPDATE `settingValue` = '0'", 's', ['ukgov.' . $service . '.' . $kind]);
        }
    }
    q("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`) VALUES ('ukgov.osPlaces.shareWithOrganisations', '0', 0, NULL) ON DUPLICATE KEY UPDATE `settingValue` = '0'");
    q("DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE 'ukgov:%'");
    q("DELETE FROM `tblActivityLogs` WHERE `activityType` LIKE 'UkService%' OR `activityType` LIKE 'OsKey%'");
}

/**
 * Ask `UkGovServices::nationForPostcode()` for real, in a separate PHP program that uses the scratch copy's key file
 * and points the fetcher at the stand-in. Returns "null", "ok:<nation>" or the outcome word (check round 1, F2).
 */
function ukNation(int $site, string $postcode): string
{
    global $HH, $creds, $stubPort;
    $sep  = $HH['sep'];
    $file = $HH['child'] . $sep . 'nation-' . bin2hex(random_bytes(3)) . '.php';
    file_put_contents($file, "<?php\ndeclare(strict_types=1);\ndefine('PORTAL_ROOT', " . var_export($HH['child'] . $sep . 'web', true) . ");\n"
        // SafeFetch names the portal in its User-Agent through Site::productName(); a program with no page around it has no Site, so a one-line stand-in gives it a name.
        . "eval('namespace Portal\\\\Core; final class Site { public static function productName(): string { return \"WebMS\"; } }');\n"
        . "require PORTAL_ROOT . '/_core/SafeFetch.php';\nrequire PORTAL_ROOT . '/_core/UkGovServices.php';\n"
        . "mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);\n"
        . '\\Portal\\Core\\SafeFetch::$testResolverOverride = ' . var_export(['ukgov.test' => ['ips' => ['127.0.0.1'], 'port' => $stubPort]], true) . ";\n"
        . '\\Portal\\Core\\UkGovFetcher::$selfTestBases = ' . var_export(['www.gov.uk' => 'http://ukgov.test', 'api.os.uk' => 'http://ukgov.test'], true) . ";\n"
        . '$db = new mysqli(' . var_export($creds['db_host'], true) . ', ' . var_export($creds['db_user'], true) . ', ' . var_export($creds['db_pass'], true) . ', ' . var_export($creds['db_name'], true) . ', ' . (int) $creds['db_port'] . ");\n"
        . '$o = \\Portal\\Core\\UkGovServices::nationForPostcode($db, ' . $site . ', ' . var_export($postcode, true) . ");\n"
        . "echo \$o === null ? 'null' : (\$o->ok === true ? 'ok:' . (string) (\$o->data['nation'] ?? '') : \$o->word);\n");
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg($file) . ' 2>&1');
    @unlink($file);

    return trim($out);
}

/** Every check, label => [passed, detail]. Starts from a fresh state each time it runs. */
function ukChecks(bool $full = true): array
{
    global $who, $siteTwo, $KEY1, $KEY2, $KEYI, $notBuilt, $HH, $creds;
    ukReset();
    svServeAll();
    $r  = [];
    $on = static function (string $label, bool $passed, string $detail = '') use (&$r): void {
        $r[$label] = [$passed, $detail];
    };
    $built = Catalogue::built();

    // ---- A. fresh install ----
    $a1 = req($who['admin1']['jar'], 'GET', UK_PAGE);
    $off = true;
    foreach ($built as $service) {
        $off = $off && stateOf('admin1', $service) === 'Off';
    }
    $on('A01 the page opens, with a card for every built service, and every one reads Off', $a1['status'] === 200 && $off === true && count($built) === 5, said($a1));
    $on('A02 opening the page (and every state read above) contacted nobody: the stand-in saw nothing', svLog() === [], (string) count(svLog()));
    $on('A03 OS Places in particular is Off by default, and says it is asked only by a button and at most 20 times a day',
        stateOf('admin1', 'osPlaces') === 'Off' && str_contains($a1['body'], 'at most 20 times a day') === true);
    $on('A04 the page opens by saying it is not the government and none of this is needed',
        str_contains($a1['body'], 'We are not part of the government, and none of this is needed') === true);
    $unbuiltOk = true;
    foreach ($notBuilt as $service) {
        $unbuiltOk = $unbuiltOk && str_contains($a1['body'], 'data-connection="' . $service . '"') === true
            && preg_match('#data-connection="' . preg_quote($service, '#') . '".*?data-connection-state="' . preg_quote($service, '#') . '">Not available<#s', $a1['body']) === 1;
    }
    $on('A05 a service that is not built is listed with its reason, reads "Not available" and has no switch of its own',
        $unbuiltOk === true && $notBuilt !== [] && substr_count($a1['body'], 'value="enable"') === 5, (string) substr_count($a1['body'], 'value="enable"'));
    $on('A06 the page shows no key box and no key (keys are kept on the Geocoding page)', str_contains($a1['body'], 'name="osKey"') === false);
    $ix = req($who['admin1']['jar'], 'GET', '/admin/integrations');
    $on('A07 the Integrations list has a card for it, linking to the page', $ix['status'] === 200 && str_contains($ix['body'], 'admin/integrations/uk-services') === true, said($ix));

    // ---- B. who may press what ----
    $v = req('', 'GET', UK_PAGE);
    $on('B01 a visitor is sent to sign in', $v['status'] === 302 && str_contains($v['location'], 'login') === true, said($v));
    $m = req($who['member']['jar'], 'GET', UK_PAGE);
    $on('B02 an ordinary member is refused (403)', $m['status'] === 403, said($m));
    $mp = req($who['member']['jar'], 'POST', UK_PAGE . '/save', ['csrf_token' => hh_token($a1['body']), 'service' => 'bankHolidays', 'action' => 'enable']);
    $on('B03 a member posting a switch is refused and nothing is written', $mp['status'] !== 302 && rowAt('ukgov.bankHolidays.enabled', 1) === null, said($mp));
    $nt = req($who['admin1']['jar'], 'POST', UK_PAGE . '/save', ['csrf_token' => 'nope', 'service' => 'bankHolidays', 'action' => 'enable']);
    $on('B04 a post with a wrong form token is refused (400) and nothing is written', $nt['status'] === 400 && rowAt('ukgov.bankHolidays.enabled', 1) === null, said($nt));
    $nt2 = req($who['admin1']['jar'], 'POST', UK_PAGE . '/test', ['csrf_token' => 'nope', 'service' => 'bankHolidays']);
    $on('B05 Try it with a wrong form token is refused and nothing is asked', $nt2['status'] === 400 && svLog() === [], said($nt2));
    $w = press('admin1', 'osNames', 'withhold');
    $on('B06 an organisation\'s administrator cannot withhold a service, and nothing is written', $w['status'] === 302 && rowAt('ukgov.osNames.withheld', null) === '0', said($w));
    $sh = press('admin1', 'osPlaces', 'share-on');
    $on('B07 nor share the installation\'s key', rowAt('ukgov.osPlaces.shareWithOrganisations', null) === '0', said($sh));
    $nb = [];
    foreach ($notBuilt as $service) {
        $x = press('admin1', $service, 'enable');
        $nb[] = rowAt('ukgov.' . $service . '.enabled', 1) === null && $x['status'] === 302;
    }
    $odd = press('admin1', 'osNames.withheld', 'enable');
    $on('B08 a service that is not built, and a made-up name, cannot be switched on by a hand-made post: nothing is written',
        $nb !== [] && in_array(false, $nb, true) === false && q("SELECT COUNT(*) AS n FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NOT NULL")[0]['n'] === 0, said($odd));
    $on('B09 an action nobody offers is refused', press('admin1', 'osNames', 'delete-everything')['status'] === 302 && rowAt('ukgov.osNames.enabled', 1) === null);

    // ---- C. switching ----
    $e = press('admin1', 'bankHolidays', 'enable');
    $on('C01 an administrator switches a service on for their own organisation (one row, for organisation 1)',
        $e['status'] === 302 && rowAt('ukgov.bankHolidays.enabled', 1) === '1' && rowAt('ukgov.bankHolidays.enabled', $siteTwo) === null, said($e));
    $on('C02 organisation 1 reads On and organisation 2 still reads Off', stateOf('admin1', 'bankHolidays') === 'On' && stateOf('admin2', 'bankHolidays') === 'Off');
    $try = tryIt('admin1', 'bankHolidays');
    $on('C03 Try it asks the stand-in once, for the published list only, and says it worked',
        count(svLog('bank_holidays_json')) === 1 && str_contains($try, 'The connection worked') === true && count(svLog()) === 1, $try);
    $logged = svLog('bank_holidays_json')[0] ?? [];
    $on('C04 what arrived carried no cookie, sign-in header or referer, and no query', ($logged['sent'] ?? ['x']) === [] && ($logged['query'] ?? 'x') === '' && ($logged['method'] ?? '') === 'GET', json_encode($logged));
    $on('C05 the User-Agent says what it is for and names no web address', str_contains((string) ($logged['agent'] ?? ''), 'government service') === true && preg_match('#https?://|\.[a-z]{2,}/#i', (string) ($logged['agent'] ?? '')) !== 1, (string) ($logged['agent'] ?? ''));
    press('admin1', 'bankHolidays', 'disable');
    $on('C06 switching off writes 0 for that organisation', rowAt('ukgov.bankHolidays.enabled', 1) === '0' && stateOf('admin1', 'bankHolidays') === 'Off');
    $offTry = count(svLog());
    $offSaid = tryIt('admin1', 'bankHolidays');
    $on('C06b Try it is refused while the service is switched off for this organisation, with the reason, and nothing is asked (the Geocoding page promises nothing goes to an outside company unless a service is on)',
        count(svLog()) === $offTry && str_contains($offSaid, 'switched off for this organisation, so nothing was tried') === true, $offSaid);
    press('admin1', 'bankHolidays', 'enable');
    press('root', 'bankHolidays', 'withhold');
    $on('C07 the global administrator withholds it: the installation row is 1, and organisation 1 reads Withheld although its own row still says on',
        rowAt('ukgov.bankHolidays.withheld', null) === '1' && rowAt('ukgov.bankHolidays.enabled', 1) === '1' && str_contains(stateOf('admin1', 'bankHolidays'), 'Withheld') === true, stateOf('admin1', 'bankHolidays'));
    $before = count(svLog());
    $tw = tryIt('admin1', 'bankHolidays');
    $on('C08 Try it is refused while withheld, with the reason, and nothing is asked', str_contains($tw, 'has withheld this service') === true && count(svLog()) === $before, $tw);
    $en2 = press('admin2', 'bankHolidays', 'enable');
    $on('C09 a post to switch it on is refused while withheld, and no row is made', rowAt('ukgov.bankHolidays.enabled', $siteTwo) === null && $en2['status'] === 302);
    $on('C10 the refusal is recorded, naming the service and no more',
        q("SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `activityType` = 'UkServiceRefused' AND `activityDescription` LIKE '%bankHolidays is withheld%'")[0]['n'] >= 1);
    press('root', 'bankHolidays', 'release');
    $on('C11 stopping the withholding gives each organisation its own choice back: organisation 1 is On again (its row survived), organisation 2 is Off',
        stateOf('admin1', 'bankHolidays') === 'On' && stateOf('admin2', 'bankHolidays') === 'Off');
    q("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`) VALUES ('ukgov.govUkSearch.enabled', '1', 0, NULL) ON DUPLICATE KEY UPDATE `settingValue` = '1'");
    $on('C12 an installation-wide "on" made by SQL switches nothing on for anybody',
        stateOf('admin1', 'govUkSearch') === 'Off' && stateOf('admin2', 'govUkSearch') === 'Off' && stateOf('root', 'govUkSearch') === 'Off');
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'ukgov.govUkSearch.enabled' AND `siteID` IS NULL");
    press('admin1', 'govUkSearch', 'enable');
    press('admin1', 'govUkContent', 'enable');
    $s = tryIt('admin1', 'govUkSearch');
    $c = tryIt('admin1', 'govUkContent');
    $on('C13 the GOV.UK search and page services work through the stand-in, each with one request', str_contains($s, 'The connection worked') === true && str_contains($c, 'The connection worked') === true
        && count(svLog('api_search_json')) === 1 && count(svLog('api_content_bank_holidays')) === 1, $s . ' | ' . $c);
    $search = svLog('api_search_json')[0] ?? [];
    parse_str((string) ($search['query'] ?? ''), $sq);
    $on('C14 the search sent only the fixed word "tax" and a count', array_keys($sq) === ['q', 'count'] && ($sq['q'] ?? '') === 'tax', (string) ($search['query'] ?? ''));
    $on('C15 a global administrator sees the withhold and share buttons, an organisation administrator does not',
        str_contains(req($who['root']['jar'], 'GET', UK_PAGE)['body'], 'value="withhold"') === true && str_contains(req($who['admin1']['jar'], 'GET', UK_PAGE)['body'], 'value="withhold"') === false);

    // ---- D. keys ----
    svReset();
    svServeAll();
    press('admin1', 'osNames', 'enable');
    $none = tryIt('admin1', 'osNames');
    $on('D01 OS Names on with no key: reads "On, but there is no key to use"; Try it says so and nothing is asked',
        stateOf('admin1', 'osNames') === 'On, but there is no key to use' && str_contains($none, 'There is no key to use') === true && svLog('search_names_v1_find') === [], $none);
    keyAction('admin1', 'own', 'save', $KEY1);
    $own = tryIt('admin1', 'osNames');
    $nreq = svLog('search_names_v1_find');
    parse_str((string) ($nreq[0]['query'] ?? ''), $nq);
    $on('D02 with its own key, Try it works and the stand-in received exactly the example postcode, a result count and that key',
        count($nreq) === 1 && str_contains($own, 'The connection worked') === true && ($nq['key'] ?? '') === $KEY1 && ($nq['query'] ?? '') === 'SW1A 2AA' && array_keys($nq) === ['query', 'maxresults', 'key'], json_encode($nreq));
    $on('D03 nothing about a person arrived with it: no cookie, no sign-in header, no referer', ($nreq[0]['sent'] ?? ['x']) === []);
    keyAction('root', 'installation', 'save', $KEYI);
    keyAction('admin1', 'own', 'remove');
    svReset();
    svServeAll();
    $inst = tryIt('admin1', 'osNames');
    parse_str((string) (svLog('search_names_v1_find')[0]['query'] ?? ''), $iq);
    $on('D04 own key removed: the installation\'s key is used', ($iq['key'] ?? '') === $KEYI && str_contains($inst, 'The connection worked') === true, $inst);
    keyAction('admin1', 'own', 'save', $KEY1);
    $stored = q("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey' AND `siteID` = 1")[0]['settingValue'] ?? '';
    q("UPDATE `tblSettings` SET `settingValue` = 'not-a-sealed-value' WHERE `settingKey` = 'ukgov.os.apiKey' AND `siteID` = 1");
    svReset();
    svServeAll();
    $bad = tryIt('admin1', 'osNames');
    $on('D05 an own key that cannot be opened is reported, and the installation\'s key is NOT used in its place: the stand-in saw nothing',
        svLog() === [] && str_contains($bad, 'cannot be read') === true && str_contains($bad, 'not replaced by the installation') === true, $bad);
    q("UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = 'ukgov.os.apiKey' AND `siteID` = 1", 's', [(string) $stored]);
    // Two organisations never cross.
    keyAction('admin2', 'own', 'save', $KEY2);
    press('admin2', 'osNames', 'enable');
    svReset();
    svServeAll();
    tryIt('admin2', 'osNames');
    tryIt('admin1', 'osNames');
    $two = svLog('search_names_v1_find');
    parse_str((string) ($two[0]['query'] ?? ''), $q2);
    parse_str((string) ($two[1]['query'] ?? ''), $q1);
    $on('D06 two organisations with two keys: each request carries its own organisation\'s key and never the other\'s', count($two) === 2 && ($q2['key'] ?? '') === $KEY2 && ($q1['key'] ?? '') === $KEY1, json_encode($two));
    // OS Places: paid, own key only, until the installation shares.
    press('admin2', 'osPlaces', 'enable');
    keyAction('admin2', 'own', 'remove');
    svReset();
    svServeAll();
    $pNo = tryIt('admin2', 'osPlaces');
    $on('D07 OS Places with only the installation\'s key and sharing off: refused as "no key", nothing asked, and the card says the paid service uses only its own key',
        svLog() === [] && str_contains($pNo, 'There is no key to use') === true && str_contains($pNo, 'only this organisation\'s own key') === true, $pNo);
    press('root', 'osPlaces', 'share-on');
    $pShare = tryIt('admin2', 'osPlaces');
    parse_str((string) (svLog('search_places_v1_postcode')[0]['query'] ?? ''), $pq);
    $on('D08 once the installation shares its key, OS Places uses it, with the example postcode and dataset only',
        str_contains($pShare, 'The connection worked') === true && ($pq['key'] ?? '') === $KEYI && ($pq['postcode'] ?? '') === 'SW1A 2AA' && array_keys($pq) === ['postcode', 'dataset', 'maxresults', 'key'], (string) json_encode($pq));
    press('root', 'osPlaces', 'share-off');
    svReset();
    svServeAll();
    tryIt('admin2', 'osPlaces');
    $on('D09 sharing switched off again: refused again, nothing asked', svLog() === []);
    // The daily limit.
    press('admin1', 'osPlaces', 'enable');
    q("DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE 'ukgov:%'");
    svReset();
    svServeAll();
    $good = 0;
    for ($i = 0; $i < 20; $i++) {
        if (str_contains(tryIt('admin1', 'osPlaces'), 'The connection worked') === true) {
            $good++;
        }
    }
    $over = tryIt('admin1', 'osPlaces');
    $on('D10 the twenty-first OS Places look-up of the day is refused, with no request made: twenty reached the stand-in, no more',
        $good === 20 && count(svLog('search_places_v1_postcode')) === 20 && str_contains($over, 'look-ups for today') === true, $good . ' / ' . count(svLog('search_places_v1_postcode')) . ' / ' . $over);
    svReset();
    svServeAll();
    keyAction('admin2', 'own', 'save', $KEY2);
    tryIt('admin2', 'osPlaces');
    $on('D11 the limit is for each organisation: organisation 2 can still look up', count(svLog('search_places_v1_postcode')) === 1);

    // ---- E. what leaves, and redirects ----
    svReset();
    svServe('search_names_v1_find', '', 302, 0, 'http://ukgov.test/elsewhere_collect');
    svServe('elsewhere_collect', '{}');
    $red = tryIt('admin1', 'osNames');
    $on('E01 a redirect from Ordnance Survey is NOT followed: the stand-in saw one request, and never the second address (where the key would have gone)',
        count(svLog()) === 1 && svLog('elsewhere_collect') === [] && str_contains($red, 'The connection worked') === false, $red . ' ' . count(svLog()));
    foreach ([[401, 'refused the key'], [429, 'too many requests'], [500, 'could not be reached']] as [$status, $words]) {
        svReset();
        svServe('search_names_v1_find', '{}', $status);
        $t = tryIt('admin1', 'osNames');
        $on('E02 an answer of ' . $status . ' gives the right sentence (' . $words . ')', str_contains($t, $words) === true && str_contains($t, 'Nothing was kept') === true, $t);
    }
    if ($full === true) {
        // Slow (about nine seconds), so the planted runs skip it.
        svReset();
        svServe('search_names_v1_find', fixture('os-names-found'), 200, 10);
        $slow = tryIt('admin1', 'osNames');
        $on('E03 an answer slower than eight seconds gives the "did not answer in time" sentence', str_contains($slow, 'did not answer in time') === true, $slow);
    }
    svReset();
    $down = tryIt('admin1', 'osNames');
    $on('E04 a service that answers nothing known (404) says it has nothing there, not that it worked', str_contains($down, 'The connection worked') === false, $down);

    // ---- F. nothing secret or typed is anywhere ----
    $pages = '';
    foreach (['admin1', 'admin2', 'root'] as $label) {
        $pages .= req($who[$label]['jar'], 'GET', UK_PAGE)['body'] . req($who[$label]['jar'], 'GET', '/admin/integrations/geocoding')['body'] . req($who[$label]['jar'], 'GET', '/admin/integrations')['body'];
    }
    $secretsFound = [];
    foreach (['KEY1' => $KEY1, 'KEY2' => $KEY2, 'KEYI' => $KEYI] as $name => $value) {
        if (str_contains($pages, $value) === true) {
            $secretsFound[] = 'page:' . $name;
        }
        $log = (string) @file_get_contents($HH['child'] . $HH['sep'] . 'php-errors.log') . (string) @file_get_contents($HH['child'] . $HH['sep'] . 'server-output.log');
        if (str_contains($log, $value) === true) {
            $secretsFound[] = 'serverlog:' . $name;
        }
        foreach (q('SELECT `activityDescription` AS `t` FROM `tblActivityLogs`') as $row) {
            if (str_contains((string) $row['t'], $value) === true) {
                $secretsFound[] = 'activity:' . $name;
            }
        }
        foreach (q('SELECT CONCAT_WS(\' \', `errorTitle`, `errorDetail`, `requestURL`) AS `t` FROM `tblErrors`') as $row) {
            if (str_contains((string) $row['t'], $value) === true) {
                $secretsFound[] = 'error:' . $name;
            }
        }
    }
    $on('F01 no key appears on any page, in the server log, in an activity record or in an error record', $secretsFound === [], implode(' ', $secretsFound));
    $dump = (string) shell_exec('mysqldump --skip-extended-insert -h' . escapeshellarg((string) $creds['db_host']) . ' -P' . (int) $creds['db_port'] . ' -u' . escapeshellarg((string) $creds['db_user'])
        . ((string) $creds['db_pass'] !== '' ? ' -p' . escapeshellarg((string) $creds['db_pass']) : '') . ' ' . escapeshellarg((string) $creds['db_name']) . ' 2>/dev/null');
    $inDump = [];
    foreach (['KEY1' => $KEY1, 'KEY2' => $KEY2, 'KEYI' => $KEYI, 'postcode' => 'SW1A', 'search words' => "'tax'"] as $name => $value) {
        if (str_contains($dump, $value) === true) {
            $inDump[] = $name;
        }
    }
    $on('F02 the database dump holds no key in the clear, no postcode and no search words (the keys are there only sealed)', strlen($dump) > 100000 && $inDump === [], 'dump ' . strlen($dump) . ' bytes; found ' . implode(' ', $inDump));
    $acts = q("SELECT `activityType`, `activityDescription` FROM `tblActivityLogs` WHERE `activityType` LIKE 'UkService%'");
    $on('F03 the activity records for this service are written, and hold only service names and words',
        count($acts) >= 10 && array_filter($acts, static fn (array $a): bool => preg_match('/SW1A|tax|key=|https?:/i', (string) $a['activityDescription']) === 1) === []);

    // ---- G. the general Settings editor ----
    $tok = static function () use ($who): string {
        return hh_token(req($who['root']['jar'], 'GET', '/settings?topic=advanced')['body']);
    };
    $locked = [];
    $keys   = [];
    foreach ($built as $service) {
        $keys[] = 'ukgov.' . $service . '.enabled';
        $keys[] = 'ukgov.' . $service . '.withheld';
    }
    $keys[] = 'ukgov.osPlaces.shareWithOrganisations';
    $keys[] = 'ukgov.os.apiKey';
    $keys[] = 'UKGOV.osnames.Enabled';
    foreach ($keys as $key) {
        q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = 1', 's', [$key]);
        $before = q('SELECT COUNT(*) AS n FROM `tblSettings` WHERE `settingKey` = ?', 's', [$key])[0]['n'];
        req($who['root']['jar'], 'POST', '/settings/save', ['csrf_token' => $tok(), 'settingID' => '0', 'settingKey' => $key, 'settingValue' => '1']);
        $locked[$key . ' add'] = q('SELECT COUNT(*) AS n FROM `tblSettings` WHERE `settingKey` = ?', 's', [$key])[0]['n'] === $before;
        req($who['admin1']['jar'], 'POST', '/settings/save', ['csrf_token' => hh_token(req($who['admin1']['jar'], 'GET', '/settings?topic=advanced')['body']), 'settingID' => '0', 'settingKey' => $key, 'settingValue' => '1']);
        $locked[$key . ' add by an organisation'] = q('SELECT COUNT(*) AS n FROM `tblSettings` WHERE `settingKey` = ?', 's', [$key])[0]['n'] === $before;
    }
    $row = q("SELECT `settingID`, `settingValue` FROM `tblSettings` WHERE `settingKey` = 'ukgov.osNames.withheld' AND `siteID` IS NULL")[0];
    req($who['root']['jar'], 'POST', '/settings/save', ['csrf_token' => $tok(), 'settingID' => (string) $row['settingID'], 'settingKey' => 'ukgov.osNames.withheld', 'settingValue' => '1']);
    $locked['change the installation\'s withheld row'] = rowAt('ukgov.osNames.withheld', null) === (string) $row['settingValue'];
    req($who['root']['jar'], 'POST', '/settings', ['csrf_token' => $tok(), 'action' => 'delete', 'settingID' => (string) $row['settingID']]);
    $locked['delete the installation\'s withheld row'] = rowAt('ukgov.osNames.withheld', null) !== null;
    // (The loop above removed organisation 1's own rows to test adding, so make this one again.)
    q("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`) VALUES ('ukgov.osNames.enabled', '1', 0, 1) ON DUPLICATE KEY UPDATE `settingValue` = '1'");
    $own = q("SELECT `settingID` FROM `tblSettings` WHERE `settingKey` = 'ukgov.osNames.enabled' AND `siteID` = 1")[0]['settingID'] ?? 0;
    req($who['root']['jar'], 'POST', '/settings', ['csrf_token' => $tok(), 'action' => 'delete', 'settingID' => (string) $own]);
    $locked['delete an organisation\'s own enabled row'] = rowAt('ukgov.osNames.enabled', 1) !== null;
    $bad = array_keys(array_filter($locked, static fn (bool $v): bool => $v === false));
    $on('G01 the general Settings editor refuses every ukgov. name (add, add by an organisation, change, delete)', $bad === [], implode('; ', $bad));
    $on('G02 the editor\'s own page shows those rows with a link to this page, not an Edit button',
        str_contains(req($who['root']['jar'], 'GET', '/settings?topic=advanced')['body'], 'Changed at Admin, Integrations, UK government services') === true);


    // ---- J. which nation is a postcode in (check round 1, F2: the method had no caller and no test) ----
    $names = static function (string $postcode, string $country): string {
        return (string) json_encode(['header' => ['query' => $postcode, 'format' => 'JSON', 'totalresults' => 1], 'results' => [['GAZETTEER_ENTRY' => [
            'ID' => 'X1', 'NAME1' => $postcode, 'TYPE' => 'other', 'LOCAL_TYPE' => 'Postcode', 'COUNTRY' => $country]]]]);
    };
    $nat = static function (int $site, string $postcode): string {
        return ukNation($site, $postcode);
    };
    $nreset = static function (): void {
        ukRemoveWorld2(); // also puts back any installation row an earlier check's editor deleted (F8)
        svReset();
    };
    $nreset();
    svServe('search_names_v1_find', $names('SW1A 2AA', 'England'));
    svServe('search_places_v1_postcode', fixture('os-places-england'));
    $on('J01 both Ordnance Survey services off: nothing answers (null), and nothing is asked', $nat(1, 'SW1A 2AA') === 'null' && svLog() === [], $nat(1, 'SW1A 2AA'));
    q("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`) VALUES ('ukgov.osNames.enabled', '1', 0, 1), ('ukgov.osPlaces.enabled', '1', 0, 1)");
    q("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingKey` IN ('ukgov.osNames.withheld', 'ukgov.osPlaces.withheld') AND `siteID` IS NULL");
    $on('J02 both switched on but both withheld by the installation: nothing answers (null), nothing asked, and the key is not even needed', $nat(1, 'SW1A 2AA') === 'null' && svLog() === []);
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` IN ('ukgov.osNames.withheld', 'ukgov.osPlaces.withheld') AND `siteID` IS NULL");
    $on('J03 on with no key anywhere: "no-key", nothing asked', $nat(1, 'SW1A 2AA') === 'no-key' && svLog() === [], $nat(1, 'SW1A 2AA'));
    keyAction('admin1', 'own', 'save', $KEY1);
    q("UPDATE `tblSettings` SET `settingValue` = 'not-a-sealed-value' WHERE `settingKey` = 'ukgov.os.apiKey' AND `siteID` = 1");
    keyAction('root', 'installation', 'save', $KEYI);
    $on('J04 the organisation\'s own key is stored but cannot be opened: "no-key", nothing asked, and the installation\'s key is NOT used in its place', $nat(1, 'SW1A 2AA') === 'no-key' && svLog() === [], $nat(1, 'SW1A 2AA'));
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey' AND `siteID` = 1");
    keyAction('admin1', 'own', 'save', $KEY1);
    $on('J05 a postcode that is not a full UK postcode is "not-valid" and nothing is asked', $nat(1, 'not a postcode') === 'not-valid' && $nat(1, "SW1A 2AA&key=x") === 'not-valid' && svLog() === []);
    $on('J06 England through Ordnance Survey Names (free): one request to Names, none to Places, one result', $nat(1, 'SW1A 2AA') === 'ok:england' && count(svLog('search_names_v1_find')) === 1 && svLog('search_places_v1_postcode') === [], $nat(1, 'SW1A 2AA'));
    svReset();
    svServe('search_names_v1_find', fixture('os-names-scotland'));
    $on('J07 Scotland through Names', $nat(1, 'EH1 1YZ') === 'ok:scotland', $nat(1, 'EH1 1YZ'));
    svServe('search_names_v1_find', $names('CF10 1AA', 'Wales'));
    $on('J08 Wales through Names', $nat(1, 'CF10 1AA') === 'ok:wales');
    svServe('search_names_v1_find', $names('BT1 1AA', 'Northern Ireland'));
    $on('J09 Northern Ireland through Names', $nat(1, 'BT1 1AA') === 'ok:northern-ireland');
    svReset();
    svServe('search_names_v1_find', fixture('os-names-none'));
    svServe('search_places_v1_postcode', fixture('os-places-england'));
    $used0 = (int) q("SELECT COUNT(*) AS n FROM `tblApiRateLimits` WHERE `bucket` = 'ukgov:osplaces:1'")[0]['n'];
    $on('J10 Names knows nothing, so Places (paid) is asked once and answers England; the look-up is counted', $nat(1, 'SW1A 2AA') === 'ok:england' && count(svLog('search_places_v1_postcode')) === 1
        && (int) q("SELECT COUNT(*) AS n FROM `tblApiRateLimits` WHERE `bucket` = 'ukgov:osplaces:1'")[0]['n'] === $used0 + 1, $nat(1, 'SW1A 2AA'));
    svReset();
    svServe('search_names_v1_find', '{"nope": 1}');
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'ukgov.osPlaces.enabled' AND `siteID` = 1");
    $on('J11 an answer it cannot read is "not-understood", never half used', $nat(1, 'SW1A 2AA') === 'not-understood');
    svServe('search_names_v1_find', '', 401);
    $on('J12 Ordnance Survey refusing the key gives "key-refused"', $nat(1, 'SW1A 2AA') === 'key-refused');
    // The daily limit, with Names off so nothing else answers.
    svReset();
    svServe('search_places_v1_postcode', fixture('os-places-england'));
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'ukgov.osNames.enabled' AND `siteID` = 1");
    q("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingKey` = 'ukgov.osPlaces.enabled' AND `siteID` = 1");
    q("DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE 'ukgov:%'");
    $got = [];
    for ($i = 0; $i < 21; $i++) {
        $got[] = $nat(1, 'SW1A 2AA');
    }
    $on('J13 the twenty-first Places look-up of the day is refused ("too-many") with no request made: twenty reached the stand-in',
        count(array_filter($got, static fn (string $g): bool => $g === 'ok:england')) === 20 && $got[20] === 'too-many' && count(svLog('search_places_v1_postcode')) === 20, implode(',', array_slice($got, 18)));
    // Places alone, off: Names on, knows nothing → a plain answer, and Places is not asked.
    // (The day's count is cleared first: with twenty used, nothing would reach Places and these two checks could not fail.)
    q("DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE 'ukgov:%'");
    svReset();
    svServe('search_names_v1_find', fixture('os-names-none'));
    svServe('search_places_v1_postcode', fixture('os-places-england'));
    q("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingKey` = 'ukgov.osNames.enabled' AND `siteID` = 1");
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'ukgov.osPlaces.enabled' AND `siteID` = 1");
    $nat(1, 'SW1A 2AA');
    $on('J14 with OS Places switched off, a postcode Names does not know never reaches Places', svLog('search_places_v1_postcode') === [] && count(svLog('search_names_v1_find')) === 1);
    q("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingKey` = 'ukgov.osPlaces.withheld' AND `siteID` IS NULL");
    q("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingKey` = 'ukgov.osPlaces.enabled' AND `siteID` = 1");
    svReset();
    svServe('search_names_v1_find', fixture('os-names-none'));
    svServe('search_places_v1_postcode', fixture('os-places-england'));
    $nat(1, 'SW1A 2AA');
    $on('J15 OS Places withheld by the installation although the organisation switched it on: never asked', svLog('search_places_v1_postcode') === []);
    $nreset();

    // ---- I. the words that changed ----
    $geo = req($who['admin1']['jar'], 'GET', '/admin/integrations/geocoding');
    $on('I01 the Geocoding page no longer says nothing uses a stored key; it says the UK services page does, and that only a postcode is sent when a button is pressed',
        str_contains($geo['body'], 'Nothing in the portal uses a stored key yet') === false && str_contains($geo['body'], 'UK government services') === true && str_contains($geo['body'], 'only the postcode') === true);
    $ixb = req($who['admin1']['jar'], 'GET', '/admin/integrations')['body'];
    $on('I02 the Integrations card no longer says "not used yet"', str_contains($ixb, 'not used yet') === false && str_contains($ixb, 'data-os-key-card=') === true);

    return $r;
}

head('A-I. The real pages');
$base = ukChecks();
foreach ($base as $label => [$passed, $detail]) {
    ok($label, $passed, $detail);
}

// =============================================================================
// H. Rows missing, then the migration twice
// =============================================================================
head('H. The settings rows missing (files landed, upgrade not run)');
ukReset();
svServeAll();
q("DELETE FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%'");
$h1 = req($who['admin1']['jar'], 'GET', UK_PAGE);
$offAll = true;
foreach (Catalogue::built() as $service) {
    $offAll = $offAll && stateOf('admin1', $service) === 'Off';
}
ok('H01 with every row missing the page still opens and every service reads Off (no error page)', $h1['status'] === 200 && $offAll === true && str_contains($h1['body'], '</html>') === true, said($h1));
$hEnable = press('admin1', 'bankHolidays', 'enable');
ok('H02 and an administrator can still switch one on (its own row is made)', rowAt('ukgov.bankHolidays.enabled', 1) === '1' && $hEnable['status'] === 302);
$migration = dirname(__DIR__) . '/web/_sql/514_uk_government_services.sql';
$runSql = static function () use ($migration, $creds): int {
    $cmd = 'mysql -h' . escapeshellarg((string) $creds['db_host']) . ' -P' . (int) $creds['db_port'] . ' -u' . escapeshellarg((string) $creds['db_user'])
        . ((string) $creds['db_pass'] !== '' ? ' -p' . escapeshellarg((string) $creds['db_pass']) : '') . ' ' . escapeshellarg((string) $creds['db_name']) . ' < ' . escapeshellarg($migration) . ' 2>&1';
    exec($cmd, $out, $code);

    return $code;
};
$first  = $runSql();
$second = $runSql();
$count  = q("SELECT COUNT(*) AS n FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NULL")[0]['n'];
ok('H03 the migration runs cleanly, then again, and leaves 11 installation rows, 3 routes and one mark',
    $first === 0 && $second === 0 && $count === 11 && q("SELECT COUNT(*) AS n FROM `tblRoutes` WHERE `routeKey` LIKE 'admin/integrations/uk-services%'")[0]['n'] === 3
    && q("SELECT COUNT(*) AS n FROM `tblMigrations` WHERE `filename` = '514_uk_government_services.sql'")[0]['n'] === 1, "codes {$first}/{$second}, rows {$count}");
ok('H04 running it did not switch anything on, and did not undo an organisation\'s own choice',
    rowAt('ukgov.bankHolidays.enabled', 1) === '1' && rowAt('ukgov.osNames.withheld', null) === '0');

// =============================================================================
// I. planted faults
// =============================================================================
head('I. Planted faults (scratch copy only)');
/** @param list<string> $mustBeRed @param list<string> $mustStayGreen */
function ukPlant(string $name, string $relative, string $find, string $replace, array $mustBeRed, array $mustStayGreen = []): void
{
    $original = hh_plant($relative, $find, $replace);
    $got      = ukChecks(false);
    $red      = array_keys(array_filter($got, static fn (array $v): bool => $v[0] === false));
    $back     = hh_unplant($relative, $original);
    $redOk    = true;
    foreach ($mustBeRed as $prefix) {
        $redOk = $redOk && array_filter($red, static fn (string $l): bool => str_starts_with($l, $prefix)) !== [];
    }
    $greenOk = true;
    foreach ($mustStayGreen as $prefix) {
        $greenOk = $greenOk && array_filter($red, static fn (string $l): bool => str_starts_with($l, $prefix)) === [];
    }
    ok('I ' . $name . ': named checks red (' . implode(', ', $mustBeRed) . '); red: ' . implode(' ', array_map(static fn (string $l): string => substr($l, 0, 3), $red)), $redOk && $greenOk);
    ok('I ' . $name . ': the file was put back byte for byte', $back === true);
}

ukPlant('P1 the enabled row is read from the merged settings (an installation-wide on counts)', '_core/ConnectionSwitch.php',
    "\$row = self::read(\$db, \$key, \$siteId);\n\n        return \$row === false ? null : (\$row === '1');\n    }\n\n    /**\n     * May this organisation",
    "\$row = self::read(\$db, \$key, \$siteId) ?? self::read(\$db, \$key, null);\n\n        return \$row === false ? null : (\$row === '1');\n    }\n\n    /**\n     * May this organisation", ['C12']);
ukPlant('P2 withheld is ignored', '_core/ConnectionSwitch.php',
    "        if (\$withheld === true) {\n            return self::WHY_WITHHELD;\n        }", "        if (false) {\n            return self::WHY_WITHHELD;\n        }", ['C07']);
ukPlant('P3 an own key that cannot be opened falls back to the installation\'s', '_core/OsKey.php',
    '$whose = self::WHOSE_PROBLEM;', '$whose = $inst === self::STORED ? self::WHOSE_INSTALLATION : self::WHOSE_PROBLEM;', ['D05']);
ukPlant('P4 OS Places uses the installation\'s key without being shared', '_core/UkGovServices.php',
    "if (\$service === 'osPlaces' && \$whose === OsKey::WHOSE_INSTALLATION && self::sharesKey(\$db) !== true) {", 'if (false) {', ['D07']);
ukPlant('P5 the daily limit is dropped', '_core/UkGovServices.php',
    'if ($used >= $max) {', 'if (false) {', ['D10', 'J13']);
ukPlant('P6 an organisation administrator may withhold', '_apps/admin/integrations/uk-services/save.php',
    "    if (App::isRootAdmin() === false) {\n        Logger::activity('UkServiceRefused', 'Refused: only a global administrator", "    if (false) {\n        Logger::activity('UkServiceRefused', 'Refused: only a global administrator", ['B06', 'B07']);
ukPlant('P7 a redirect is followed for Ordnance Survey', '_core/UkGovFetcher.php',
    "'maxRedirects'   => \$redirects,", "'maxRedirects'   => 3,", ['E01']);
ukPlant('P8 the general editor lock is switched off', '_core/UkGovServices.php',
    "return strncasecmp(\$key, 'ukgov.', 6) === 0;", 'return false;', ['G01']);
ukPlant('P9 Try it tests with a service that is not built', '_core/UkGovServices.php',
    "return ConnectionSwitch::isSafeName(\$service) === true && Catalogue::isBuilt(\$service) === true;", 'return ConnectionSwitch::isSafeName($service) === true;', ['B08']);
ukPlant('P10 the key goes into the activity record', '_apps/admin/integrations/uk-services/test.php',
    "Logger::activity('UkServiceTried', \$logName . ': ' . \$result['word']);", "Logger::activity('UkServiceTried', \$logName . ': ' . \$result['word'] . ' ' . (string) (\\Portal\\Core\\OsKey::keyFor(\$mysqli, Site::id()) ?? ''));", ['F01']);
ukPlant('P11 Try it works while the service is withheld', '_core/UkGovServices.php',
    "if (\$why !== null) {\n            return ['ok' => false, 'word' => \$why, 'sentence' => match", "if (\$why !== null && \$why !== ConnectionSwitch::WHY_WITHHELD) {\n            return ['ok' => false, 'word' => \$why, 'sentence' => match", ['C08']);
ukPlant('P12 the page prints the key owner\'s key', '_apps/admin/integrations/uk-services/index.php',
    "\$facts[] = ['Key', \$ownerWords[\$owner]];", "\$facts[] = ['Key', \$ownerWords[\$owner] . ' ' . (string) \\Portal\\Core\\OsKey::keyFor(\$db, \$siteId)];", ['F01']);

ukPlant('P13 the daily limit is dropped from nationForPostcode() only', '_core/UkGovServices.php',
    "if (self::takePlacesLook(\$db, \$siteId) !== true) {\n                // Always the limit's own words, even when the free service found nothing (F2).\n                return Outcome::failed(Outcome::TOO_MANY);", "if (false) {\n                return Outcome::failed(Outcome::TOO_MANY);", ['J13'], ['D10']);
ukPlant('P14 nationForPostcode() ignores whether OS Places is on or withheld', '_core/UkGovServices.php',
    "if (self::whyNotAllowed(\$db, \$siteId, 'osPlaces') === null) {", 'if (true) {', ['J14', 'J15']);
ukPlant('P15 Try it works while the service is switched off', '_core/UkGovServices.php',
    "if (\$why !== null) {\n            return ['ok' => false, 'word' => \$why, 'sentence' => match", "if (\$why !== null && \$why !== ConnectionSwitch::WHY_OFF) {\n            return ['ok' => false, 'word' => \$why, 'sentence' => match", ['C06b']);
ukPlant('P16 nationForPostcode() uses the installation\'s key in place of an own key that cannot be opened', '_core/OsKey.php',
    '$whose = self::WHOSE_PROBLEM;', '$whose = $inst === self::STORED ? self::WHOSE_INSTALLATION : self::WHOSE_PROBLEM;', ['J04']);

hh_finish();
