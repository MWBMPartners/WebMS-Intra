<?php
// Path: tools/nation-button-selftest.php
/**
 * -----------------------------------------------------------------------------
 * "Suggest my nation" on the Public holidays page, over real HTTP 🇬🇧 (D-291, D-292)
 * -----------------------------------------------------------------------------
 * DRIVES the real Public holidays page and its save handler against
 * `tools/https-source-stub.php` standing in for Ordnance Survey. It proves:
 *
 *   A  who may press it: a visitor, an ordinary member, a wrong or missing form
 *      token, another organisation's administrator. Nobody outside is asked.
 *   B  when it is unavailable the page says why in one sentence and offers no
 *      button, and a hand-made post is refused with the same words and asks
 *      nobody: switched off, withheld by the installation, on with no key, a
 *      key that cannot be opened (never replaced by the installation's), and
 *      today's twenty Places look-ups used.
 *   C  each of the four nations is suggested, as a SUGGESTION: nothing is chosen
 *      or saved (no setting, no calendar, no event, no box selected for anybody).
 *   D  the postcode is nowhere afterwards: not on the page, not in the activity
 *      record, not in an error record, not in a session file, a log or the
 *      database; the activity line is the fixed sentence.
 *   E  what is sent: only the typed postcode and the key; a postcode that is not
 *      a full UK postcode, an empty one and a very long one send nothing.
 *   F  the button is only for the UK government's list; what was typed in the
 *      form is kept; a service's answer that cannot be read is said plainly.
 *   G  PLANTS: each fault goes into the SCRATCH copy, the named checks must go red,
 *      and the file is put back byte for byte.
 *
 * WHAT IT CANNOT PROVE. The stand-in speaks plain HTTP and every answer is hand-made:
 * nothing here says what the REAL Ordnance Survey answers, or that a key works.
 * Two presses at the same moment are not driven (one worker).
 *
 * Usage:  SELFTEST_DB_NAME=selftest_nationbtn [SELFTEST_DB_PORT=...] [SELFTEST_DB_PASS=...] \
 *             php tools/nation-button-selftest.php
 *         (SELFTEST_WEB_PORT default 9453; the database must hold full_schema.sql.)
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

const NB_FROM = 953001;
const NB_TO   = 953099;
const NB_SITE = 'selftest-nb-two';
const NB_PAGE = '/admin/calendar/holidays';
const NB_PC   = 'CF10 1AA';   // the distinctive postcode that must be found NOWHERE afterwards

function nbRemoveWorld(): void
{
    q("DELETE FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NOT NULL");
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey'");
    foreach (['bankHolidays', 'govUkSearch', 'govUkContent', 'osNames', 'osPlaces'] as $service) {
        foreach (['withheld', 'enabled'] as $kind) {
            q("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`) VALUES (?, '0', 0, NULL) ON DUPLICATE KEY UPDATE `settingValue` = '0'", 's', ['ukgov.' . $service . '.' . $kind]);
        }
    }
    q("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`) VALUES ('ukgov.osPlaces.shareWithOrganisations', '0', 0, NULL) ON DUPLICATE KEY UPDATE `settingValue` = '0'");
    q("DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE 'ukgov:%'");
    q("DELETE FROM `tblActivityLogs` WHERE `activityType` LIKE 'UkService%' OR `activityType` LIKE 'OsKey%' OR `activityType` = 'NationSuggestionAsked'");
    hh_removePeople(NB_FROM, NB_TO);
    q('DELETE FROM `tblSites` WHERE `siteKey` = ?', 's', [NB_SITE]);
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'org.nbplant'");
}

hh_boot(['tag' => 'nbtn', 'port' => 9453, 'removeWorld' => 'nbRemoveWorld', 'settings' => ['multisite.enabled' => 'true', 'portal.maintenance.active' => '0']]);

echo "Suggest my nation — self-test (D-291, D-292)\n";

if (q("SELECT COUNT(*) AS n FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%.withheld' AND `siteID` IS NULL")[0]['n'] < 5) {
    refuse('the UK services settings are not in this database (the 514 upgrade has not been applied)');
}
if (q("SHOW COLUMNS FROM `tblExternalFeeds` LIKE 'holidaySource'") === []) {
    refuse('the holiday column tblExternalFeeds.holidaySource is not in this database');
}

q('INSERT INTO `tblSites` (`siteKey`, `siteName`, `timezone`, `isActive`) VALUES (?, \'Selftest NB Two\', \'UTC\', 1)', 's', [NB_SITE]);
$siteTwo = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
$nameMember = hh_person('nbtn', 'member', 953001, 1, false, false);
$nameAdmin1 = hh_person('nbtn', 'admin1', 953002, 1, true, false);
$nameAdmin2 = hh_person('nbtn', 'admin2', 953003, $siteTwo, true, false);
$nameRoot   = hh_person('nbtn', 'root', 953004, 1, false, true);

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
$HH['config']['prepend'] = "<?php\n// Test only. Written by tools/nation-button-selftest.php for one run.\n"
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

/** A hand-made Ordnance Survey Names answer naming one country for a postcode. */
function namesAnswer(string $postcode, string $country): string
{
    return (string) json_encode(['header' => ['query' => $postcode, 'format' => 'JSON', 'totalresults' => 1], 'results' => [['GAZETTEER_ENTRY' => [
        'ID' => 'X1', 'NAME1' => $postcode, 'TYPE' => 'other', 'LOCAL_TYPE' => 'Postcode', 'COUNTRY' => $country]]]]);
}

function fixture(string $name): string
{
    return (string) file_get_contents(dirname(__DIR__) . '/tools/fixtures/ukgov/HANDMADE-' . $name . '.json');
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
req($who['root']['jar'], 'POST', '/site/switch', ['csrf_token' => hh_token($choose['body']), 'site_id' => '1']);

$KEY1 = 'Nb1' . bin2hex(random_bytes(12)) . 'Zq';
$KEY2 = 'Nb2' . bin2hex(random_bytes(12)) . 'Zq';

/** Switch a service on, withheld, off ... through the real UK services page. */
function nbPress(string $label, string $service, string $action): void
{
    global $who;
    $page = req($who[$label]['jar'], 'GET', '/admin/integrations/uk-services');
    req($who[$label]['jar'], 'POST', '/admin/integrations/uk-services/save', ['csrf_token' => hh_token($page['body']), 'service' => $service, 'action' => $action]);
}

function nbKey(string $label, string $level, string $action, string $typed = ''): void
{
    global $who;
    $page = req($who[$label]['jar'], 'GET', '/admin/integrations/geocoding');
    req($who[$label]['jar'], 'POST', '/admin/integrations/geocoding/save', ['csrf_token' => hh_token($page['body']), 'osLevel' => $level, 'osAction' => $action, 'osKey' => $typed]);
}

function nbReset(): void
{
    nbRemoveWorld2();
    svReset();
}

function nbRemoveWorld2(): void
{
    q("DELETE FROM `tblSettings` WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NOT NULL");
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey'");
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` LIKE 'ukgov.%' AND `siteID` IS NULL");
    q("DELETE FROM `tblApiRateLimits` WHERE `bucket` LIKE 'ukgov:%'");
    q("DELETE FROM `tblActivityLogs` WHERE `activityType` = 'NationSuggestionAsked'");
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'org.nbplant'");
}

/** The page's words, tags removed, as one line. */
function nbWords(string $html): string
{
    return html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($html))), ENT_QUOTES, 'UTF-8');
}

/** Press "Suggest my nation" as one of the people (token from the real page); returns the page seen AFTER the redirect. */
function nbSuggest(string $label, string $postcode, array $extra = [], ?string $token = null): array
{
    global $who;
    $page = req($who[$label]['jar'], 'GET', NB_PAGE);
    $post = array_merge(['csrf_token' => $token ?? hh_token($page['body']), 'action' => 'suggest-nation', 'nationPostcode' => $postcode, 'kind' => 'official'], $extra);
    $answer = req($who[$label]['jar'], 'POST', NB_PAGE . '/save', $post);
    $after  = req($who[$label]['jar'], 'GET', NB_PAGE);

    return ['post' => $answer, 'page' => $after];
}

/** A snapshot of everything the lookup must NOT change. */
function nbCounts(): string
{
    return json_encode([
        q('SELECT COUNT(*) AS n FROM `tblSettings`')[0]['n'],
        q('SELECT COUNT(*) AS n FROM `tblExternalFeeds`')[0]['n'],
        q('SELECT COUNT(*) AS n FROM `tblEvents`')[0]['n'],
        q('SELECT COUNT(*) AS n FROM `tblEventCategories`')[0]['n'],
    ]);
}

/** Every check, label => [passed, detail]. */
function nbChecks(bool $full = true): array
{
    global $who, $siteTwo, $KEY1, $KEY2, $HH, $creds;
    nbReset();
    $r  = [];
    $on = static function (string $label, bool $passed, string $detail = '') use (&$r): void {
        $r[$label] = [$passed, $detail];
    };

    // ---- A. who may press it ----
    nbPress('admin1', 'osNames', 'enable');
    nbKey('admin1', 'own', 'save', $KEY1);
    svServe('search_names_v1_find', namesAnswer(NB_PC, 'Wales'));
    $before = nbCounts();
    $page   = req($who['admin1']['jar'], 'GET', NB_PAGE);
    $on('A01 the page opens for an administrator with the control, an empty postcode box and nothing asked',
        $page['status'] === 200 && str_contains($page['body'], 'data-nation-suggest="1"') === true && str_contains($page['body'], 'name="nationPostcode"') === true
        && preg_match('#name="nationPostcode"[^>]*value=""#', $page['body']) === 1 && svLog() === [], said($page));
    $v = req('', 'POST', NB_PAGE . '/save', ['action' => 'suggest-nation', 'nationPostcode' => NB_PC, 'csrf_token' => 'x']);
    $on('A02 a visitor is sent to sign in and nothing is asked', $v['status'] === 302 && str_contains($v['location'], 'login') === true && svLog() === [], said($v));
    $m = req($who['member']['jar'], 'POST', NB_PAGE . '/save', ['action' => 'suggest-nation', 'nationPostcode' => NB_PC, 'csrf_token' => hh_token($page['body'])]);
    $mg = req($who['member']['jar'], 'GET', NB_PAGE);
    $on('A03 an ordinary member is refused (403) on the page and on the post, and nothing is asked', $m['status'] === 403 && $mg['status'] === 403 && svLog() === [], said($m));
    $bad = nbSuggest('admin1', NB_PC, [], 'nope');
    $on('A04 a wrong form token is refused, nothing is asked and no suggestion is shown',
        svLog() === [] && str_contains($bad['page']['body'], 'data-nation-answer=') === false && str_contains(nbWords($bad['page']['body']), 'Invalid or expired form token') === true, said($bad['post']));
    $none = req($who['admin1']['jar'], 'POST', NB_PAGE . '/save', ['action' => 'suggest-nation', 'nationPostcode' => NB_PC]);
    $on('A05 a post with no form token at all is refused and nothing is asked', svLog() === [] && $none['status'] === 302, said($none));
    // Another organisation's administrator uses ITS OWN switches and key, never this organisation's.
    $two = nbSuggest('admin2', NB_PC);
    $twoWords = nbWords($two['page']['body']);
    $on('A06 another organisation\'s administrator cannot use this organisation\'s switch or key: told it is off, nothing asked, no suggestion, no button',
        svLog() === [] && str_contains($twoWords, 'switched off for this organisation') === true && str_contains($two['page']['body'], 'data-nation-answer="found"') === false
        && str_contains($two['page']['body'], 'value="suggest-nation"') === false, substr($twoWords, (int) strpos($twoWords, 'No suggestion'), 200));
    $on('A07 none of that changed any setting, calendar or event', nbCounts() === $before);

    // ---- B. unavailable: the reason, no button, a direct post refused ----
    $reasons = [];
    $unavailable = static function (string $label, string $needle) use (&$reasons, $who): bool {
        $get = req($who[$label]['jar'], 'GET', NB_PAGE);
        $words = nbWords($get['body']);
        $reasons[] = substr($words, (int) strpos($words, 'Suggest my nation is not available'), 160);

        return $get['status'] === 200 && str_contains($get['body'], 'data-nation-unavailable="1"') === true && str_contains($words, $needle) === true
            && str_contains($get['body'], 'value="suggest-nation"') === false;
    };
    nbReset();
    nbPress('admin1', 'osNames', 'enable');
    nbKey('admin1', 'own', 'remove');
    $bNoKey = $unavailable('admin1', 'there is no key it may use');
    nbReset();
    $bOff = $unavailable('admin1', 'switched off for this organisation');
    nbPress('admin1', 'osNames', 'enable');
    nbKey('admin1', 'own', 'save', $KEY1);
    nbPress('root', 'osNames', 'withhold');
    nbPress('root', 'osPlaces', 'withhold');
    $bWith = $unavailable('admin1', 'has withheld the Ordnance Survey services');
    $bWithPost = nbSuggest('admin1', NB_PC);
    $on('B01 off, on with no key, and withheld each say why in one sentence and offer no button',
        $bNoKey === true && $bOff === true && $bWith === true, implode(' | ', $reasons));
    $on('B02 a hand-made post while withheld is refused with the same words, nothing is asked and no postcode is echoed',
        svLog() === [] && str_contains(nbWords($bWithPost['page']['body']), 'has withheld the Ordnance Survey services') === true && str_contains($bWithPost['page']['body'], NB_PC) === false);
    nbReset();
    nbPress('admin1', 'osNames', 'enable');
    nbKey('admin1', 'own', 'save', $KEY1);
    q("UPDATE `tblSettings` SET `settingValue` = 'not-a-sealed-value' WHERE `settingKey` = 'ukgov.os.apiKey' AND `siteID` = 1");
    nbKey('root', 'installation', 'save', $KEY2);
    $bad = nbSuggest('admin1', NB_PC);
    $on('B03 an own key that cannot be opened is never replaced by the installation\'s: nothing asked, and the page says there is no key it may use',
        svLog() === [] && str_contains(nbWords($bad['page']['body']), 'there is no key it may use') === true, nbWords($bad['page']['body']));
    // Today's twenty used, only Places on.
    nbReset();
    nbPress('admin1', 'osPlaces', 'enable');
    nbKey('admin1', 'own', 'save', $KEY1);
    for ($i = 0; $i < 20; $i++) {
        q('INSERT INTO `tblApiRateLimits` (`bucket`, `hitAt`) VALUES (?, UTC_TIMESTAMP())', 's', ['ukgov:osplaces:1']);
    }
    svServe('search_places_v1_postcode', fixture('os-places-england'));
    $lim = nbSuggest('admin1', NB_PC);
    $limWords = nbWords($lim['page']['body']);
    $on('B04 with today\'s twenty Places look-ups used the page says so, offers no button, and a post asks nobody',
        svLog() === [] && str_contains($limWords, '20 Ordnance Survey Places look-ups for today') === true && str_contains($lim['page']['body'], 'value="suggest-nation"') === false, $limWords);

    // ---- C. the four nations, as suggestions only ----
    nbReset();
    nbPress('admin1', 'osNames', 'enable');
    nbKey('admin1', 'own', 'save', $KEY1);
    $cases = ['Northern Ireland' => ['BT1 1AA', 'Northern Ireland'], 'England' => ['SW1A 2AA', 'England'], 'Scotland' => ['EH1 1YZ', 'Scotland'], 'Wales' => [NB_PC, 'Wales']];
    $okAll = [];
    foreach ($cases as $nation => [$postcode, $country]) {
        svReset();
        svServe('search_names_v1_find', namesAnswer($postcode, $country));
        $before = nbCounts();
        $s = nbSuggest('admin1', $postcode);
        $okAll[$nation] = preg_match('#data-nation-answer="found".*?Suggestion: <strong>' . preg_quote($nation, '#') . '</strong>#s', $s['page']['body']) === 1
            && count(svLog('search_names_v1_find')) === ($nation === 'Northern Ireland' ? 0 : 1) && nbCounts() === $before
            && preg_match('#<option value="[^"]+" selected#', (string) preg_replace('#<select[^>]*id="hol-country".*?</select>#s', '', $s['page']['body'])) === 0
            && str_contains($s['page']['body'], 'nothing has been chosen or saved') === true;
    }
    $on('C01 each of the four nations is shown as a suggestion, with one request each (none for Northern Ireland, known from the letters BT), and nothing is chosen or saved (no setting, calendar, event or selected box)',
        in_array(false, $okAll, true) === false && count($okAll) === 4, json_encode($okAll));
    $on('C02 a second look at the page does not show the suggestion again (it is shown once)', str_contains(req($who['admin1']['jar'], 'GET', NB_PAGE)['body'], 'data-nation-answer=') === false);
    $on('C03 the request carried only the postcode and the key, and no cookie or sign-in header',
        ($q = (string) (svLog('search_names_v1_find')[0]['query'] ?? '')) !== '' && (parse_str($q, $qq) || true) && array_keys($qq) === ['query', 'maxresults', 'key'] && ($qq['key'] ?? '') === $KEY1
        && (svLog('search_names_v1_find')[0]['sent'] ?? ['x']) === [], $q);
    svReset();
    svServe('search_names_v1_find', fixture('os-names-none'));
    $unk = nbSuggest('admin1', 'AB1 9ZZ');
    $on('C04 a postcode Ordnance Survey does not know gives a plain sentence and no nation', str_contains($unk['page']['body'], 'data-nation-answer="none"') === true && str_contains(nbWords($unk['page']['body']), 'did not give a nation for that postcode, so no suggestion was made') === true && str_contains($unk['page']['body'], 'data-nation-answer="found"') === false, nbWords($unk['page']['body']));
    svReset();
    svServe('search_names_v1_find', '{"nope": 1}');
    $unr = nbSuggest('admin1', 'SW1A 2AA');
    $on('C05 an answer that cannot be read is said plainly, never half used', str_contains(nbWords($unr['page']['body']), 'No suggestion was made') === true && str_contains($unr['page']['body'], 'data-nation-answer="found"') === false);
    // Every address the paid service lists carries the letter J ("no country"): the postcode IS known, so the words must not say otherwise.
    nbPress('admin1', 'osPlaces', 'enable');
    svReset();
    svServe('search_names_v1_find', fixture('os-names-none'));
    svServe('search_places_v1_postcode', str_replace('"COUNTRY_CODE": "E"', '"COUNTRY_CODE": "J"', fixture('os-places-england')));
    $allJ = nbSuggest('admin1', 'SW1A 2AA');
    $on('C07 addresses that all have no country (letter J) give the same plain sentence and no nation',
        count(svLog('search_places_v1_postcode')) === 1 && str_contains($allJ['page']['body'], 'data-nation-answer="none"') === true
        && str_contains(nbWords($allJ['page']['body']), 'did not give a nation for that postcode') === true && str_contains($allJ['page']['body'], 'data-nation-answer="found"') === false, nbWords($allJ['page']['body']));
    svReset();
    svServe('search_names_v1_find', '', 401);
    $refused = nbSuggest('admin1', 'SW1A 2AA');
    $on('C06 Ordnance Survey refusing the key is said plainly', str_contains(nbWords($refused['page']['body']), 'refused the key') === true);

    // ---- D. the postcode is nowhere afterwards ----
    nbReset();
    nbPress('admin1', 'osNames', 'enable');
    nbKey('admin1', 'own', 'save', $KEY1);
    svServe('search_names_v1_find', namesAnswer(NB_PC, 'Wales'));
    $d = nbSuggest('admin1', NB_PC);
    $d2 = req($who['admin1']['jar'], 'GET', NB_PAGE);
    svReset();
    svServe('search_names_v1_find', fixture('os-names-none'));
    $d3 = nbSuggest('admin1', NB_PC);   // a second press, for a postcode Ordnance Survey does not know: its sentence must not echo it either
    $found = [];
    foreach (['page' => $d['page']['body'], 'next page' => $d2['body'], 'not-found page' => $d3['page']['body'], 'redirect' => (string) $d['post']['location']] as $name => $text) {
        if (str_contains($text, NB_PC) === true || str_contains($text, 'CF10') === true || str_contains($text, 'CF101') === true) {
            $found[] = $name;
        }
    }
    foreach (q('SELECT `activityDescription` AS `t` FROM `tblActivityLogs`') as $row) {
        if (str_contains((string) $row['t'], 'CF10') === true) {
            $found[] = 'activity';
        }
    }
    foreach (q('SELECT CONCAT_WS(\' \', `errorTitle`, `errorDetail`, `requestURL`) AS `t` FROM `tblErrors`') as $row) {
        if (str_contains((string) $row['t'], 'CF10') === true) {
            $found[] = 'error';
        }
    }
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($HH['child'], FilesystemIterator::SKIP_DOTS));
    foreach ($walk as $file) {
        $name = $file->getPathname();
        if (str_contains($name, $HH['sep'] . 'stub' . $HH['sep']) === true || $file->isFile() !== true || $file->getSize() > 5000000) {
            continue;
        }
        if (str_contains((string) file_get_contents($name), 'CF10') === true) {
            $found[] = 'file:' . basename($name);
        }
    }
    $dump = (string) shell_exec('mysqldump --skip-extended-insert -h' . escapeshellarg((string) $creds['db_host']) . ' -P' . (int) $creds['db_port'] . ' -u' . escapeshellarg((string) $creds['db_user'])
        . ((string) $creds['db_pass'] !== '' ? ' -p' . escapeshellarg((string) $creds['db_pass']) : '') . ' ' . escapeshellarg((string) $creds['db_name']) . ' 2>/dev/null');
    if (str_contains($dump, 'CF10') === true) {
        $found[] = 'database';
    }
    $on('D01 the postcode is found nowhere afterwards: not on either page, the redirect, any activity or error record, any session or log file, or the database (the dump was read: ' . strlen($dump) . ' bytes)',
        $found === [] && strlen($dump) > 100000, implode(' ', $found));
    $acts = q("SELECT `activityDescription` AS `t` FROM `tblActivityLogs` WHERE `activityType` = 'NationSuggestionAsked'");
    $on('D02 one activity record per press (two presses), holding only the fixed sentence', count($acts) === 2 && (string) $acts[0]['t'] === 'A nation suggestion was asked for' && (string) $acts[1]['t'] === 'A nation suggestion was asked for', json_encode($acts));
    $secret = (str_contains($d['page']['body'], $KEY1) || str_contains($d2['body'], $KEY1) || str_contains($dump, $KEY1));
    $on('D03 the key is in no page and nowhere in the database in the clear', $secret === false);

    // ---- E. what is sent ----
    svReset();
    svServe('search_names_v1_find', namesAnswer('SW1A 2AA', 'England'));
    $odd = [];
    foreach (['not a postcode', 'SW1A 2AA&key=x', '', str_repeat('A', 300), "SW1A\n2AA\r\nX"] as $typed) {
        $odd[] = nbWords(nbSuggest('admin1', $typed)['page']['body']);
    }
    $on('E01 a postcode that is not a full UK postcode, an empty one and a very long one send nothing', svLog() === []);
    $on('E02 the empty one says so, the others say it is not a full postcode',
        str_contains($odd[2], 'Type a postcode first') === true && str_contains($odd[0], 'not a full UK postcode') === true && str_contains($odd[3], 'Type a postcode first') === true, implode(' || ', array_map(static fn (string $s): string => substr($s, 0, 60), $odd)));

    // ---- F. only for the UK list; what was typed is kept ----
    svReset();
    $other = nbSuggest('admin1', 'SW1A 2AA', ['kind' => 'address']);
    $on('F01 with another kind of source chosen, a post is refused with a sentence and nothing is asked', svLog() === [] && str_contains(nbWords($other['page']['body']), 'only for the UK government') === true);
    $kept = nbSuggest('admin1', 'SW1A 2AA', ['country' => 'GB', 'region' => 'scotland', 'audience' => 'public', 'url' => 'https://example.test/x.ics']);
    $b = $kept['page']['body'];
    $on('F02 what was typed in the form is kept after the suggestion (country, nation, who sees them), and the postcode box starts empty again',
        preg_match('#<option value="GB" selected#', $b) === 1 && preg_match('#<option value="scotland" selected#', $b) === 1 && preg_match('#value="public" id="hol-aud-public" checked#', $b) === 1
        && preg_match('#name="nationPostcode"[^>]*value=""#', $b) === 1);
    $pageHtml = req($who['admin1']['jar'], 'GET', NB_PAGE)['body'];
    $on('F03 the main form still has no box ticked for anybody (the confirm tick is never filled in)', preg_match('#name="confirmPlace"[^>]*checked#', $pageHtml) === 0);
    $on('F04 the control says only the postcode is sent, that it may be a home, that a small charge can apply, and that it is a suggestion',
        str_contains(nbWords($pageHtml), 'Only the postcode is sent, to Ordnance Survey') === true && str_contains($pageHtml, 'postcode of that home') === true
        && str_contains(nbWords($pageHtml), 'small charge from Ordnance Survey') === true && str_contains(nbWords($pageHtml), 'you still choose and confirm the nation') === true);

    // ---- H. check round 2 (F1, F2, F3, F5, F6) ----
    // F1: a BT postcode is Northern Ireland from its letters: nobody is asked, nothing counted, even with BOTH services on.
    nbReset();
    nbPress('admin1', 'osNames', 'enable');
    nbPress('admin1', 'osPlaces', 'enable');
    nbKey('admin1', 'own', 'save', $KEY1);
    svServe('search_names_v1_find', namesAnswer('BT1 5GS', 'Northern Ireland'));
    svServe('search_places_v1_postcode', fixture('os-places-england'));
    $bt = nbSuggest('admin1', 'BT1 5GS');
    $on('H01 a Northern Ireland (BT) postcode is answered from its letters: nobody is asked and no Places look-up is counted',
        svLog() === [] && preg_match('#data-nation-answer="found".*?Suggestion: <strong>Northern Ireland</strong>#s', $bt['page']['body']) === 1
        && (int) q("SELECT COUNT(*) AS n FROM `tblApiRateLimits` WHERE `bucket` LIKE 'ukgov:osplaces:%'")[0]['n'] === 0, nbWords($bt['page']['body']));

    $on('H01b the Northern Ireland (BT) answer says it came from the letters and that nobody was asked, and does not say Ordnance Survey suggested it',
        str_contains(nbWords($bt['page']['body']), 'from the BT letters of the postcode; nobody was asked') === true
        && str_contains(nbWords($bt['page']['body']), 'suggestion from Ordnance Survey') === false);
    // The BT rule must not be too wide: BTX is not a postcode, and B1 1TT / TB1 1AA are not BT, so each is refused or ASKED about, never answered Northern Ireland from letters.
    foreach (['BTX' => false, 'B1 1TT' => true, 'TB1 1AA' => true] as $pc => $asks) {
        $before = count(svLog());
        $one    = nbSuggest('admin1', $pc);
        $asked  = count(svLog()) > $before;
        $words  = nbWords($one['page']['body']);
        $on('H01c ' . $pc . ' is not answered Northern Ireland from the BT letters' . ($asks === true ? ' (the free service is asked instead)' : ' (refused, nobody asked)'),
            $asked === $asks && str_contains($words, 'BT letters of the postcode') === false
            && ($asks === true || preg_match('#data-nation-answer="found"#', $one['page']['body']) === 0), $words);
    }

    // F2: both on, today's twenty used, Names found nothing: the page says the limit is reached, not "did not give a nation".
    nbReset();
    nbPress('admin1', 'osNames', 'enable');
    nbPress('admin1', 'osPlaces', 'enable');
    nbKey('admin1', 'own', 'save', $KEY1);
    for ($i = 0; $i < 20; $i++) {
        q('INSERT INTO `tblApiRateLimits` (`bucket`, `hitAt`) VALUES (?, UTC_TIMESTAMP())', 's', ['ukgov:osplaces:1']);
    }
    svServe('search_names_v1_find', fixture('os-names-none'));
    svServe('search_places_v1_postcode', fixture('os-places-england'));
    $lm = nbSuggest('admin1', NB_PC);
    $lmWords = nbWords($lm['page']['body']);
    $on('H02 with both services on, Names finding nothing and today\'s twenty Places look-ups used, the page says the limit is reached (not "did not give a nation") and Places is not asked',
        str_contains($lmWords, '20 Ordnance Survey Places look-ups for today') === true && str_contains($lmWords, 'did not give a nation for that postcode') === false
        && svLog('search_places_v1_postcode') === [], substr($lmWords, (int) strpos($lmWords, 'No suggestion'), 200));

    // F3: the paid service is asked only when the free one found nothing (or is not on), never when the free one FAILED.
    nbReset();
    nbPress('admin1', 'osNames', 'enable');
    nbPress('admin1', 'osPlaces', 'enable');
    nbKey('admin1', 'own', 'save', $KEY1);
    svServe('search_names_v1_find', '', 401);
    svServe('search_places_v1_postcode', fixture('os-places-england'));
    $fail = nbSuggest('admin1', 'SW1A 2AA');
    $failedCount = (int) q("SELECT COUNT(*) AS n FROM `tblApiRateLimits` WHERE `bucket` = 'ukgov:osplaces:1'")[0]['n'];
    $on('H03 when the free service FAILS (key refused) the paid one is not asked in its place and no look-up is counted',
        svLog('search_places_v1_postcode') === [] && $failedCount === 0 && str_contains(nbWords($fail['page']['body']), 'refused the key') === true, nbWords($fail['page']['body']));
    svReset();
    svServe('search_names_v1_find', fixture('os-names-none'));
    svServe('search_places_v1_postcode', fixture('os-places-england'));
    nbSuggest('admin1', 'SW1A 2AA');
    $on('H04 when the free service answers but finds nothing, the paid one IS asked, once, and is counted', count(svLog('search_places_v1_postcode')) === 1
        && (int) q("SELECT COUNT(*) AS n FROM `tblApiRateLimits` WHERE `bucket` = 'ukgov:osplaces:1'")[0]['n'] === 1);

    // F5: Enter in a text box presses the FIRST submit button of the form, which must stay "Show me the dates".
    $formHtml = (string) (preg_match('#<form[^>]*id="holidays-form".*?</form>#s', $pageHtml, $fm) === 1 ? $fm[0] : '');
    $firstSubmit = preg_match('#<button[^>]*type="submit"[^>]*>#', $formHtml, $fb) === 1 ? $fb[0] : '';
    $on('H05 the first submit button in the form (the one the Enter key presses) is "Show me the dates", not "Suggest my nation"',
        $formHtml !== '' && str_contains($firstSubmit, 'value="preview"') === true && str_contains($firstSubmit, 'suggest-nation') === false, $firstSubmit);

    // F6a: a COMPLETE, valid form posted WITH this button saves nothing at all, holidays off.
    nbReset();
    nbPress('admin1', 'osNames', 'enable');
    nbKey('admin1', 'own', 'save', $KEY1);
    svServe('search_names_v1_find', namesAnswer('SW1A 2AA', 'England'));
    $everything = static fn (): string => md5(json_encode([
        q('SELECT * FROM `tblSettings` ORDER BY `settingKey`, `siteID`'), q('SELECT * FROM `tblExternalFeeds` ORDER BY 1'),
        q('SELECT * FROM `tblEvents` ORDER BY 1'), q('SELECT * FROM `tblEventCategories` ORDER BY 1'),
    ]));
    $rowsBefore = $everything();
    nbSuggest('admin1', 'SW1A 2AA', ['country' => 'GB', 'confirmPlace' => '1', 'region' => 'scotland', 'audience' => 'public', 'website' => '1']);
    $on('H06 a complete, valid form (country, confirm tick, Scotland, everyone, website) posted with the suggest button changes no setting, calendar or event', $everything() === $rowsBefore);

    // F6b: the same, with holidays already ON.
    q('DELETE FROM `tblExternalFeeds` WHERE `name` = \'Selftest NB Holidays\'');
    q('INSERT INTO `tblExternalFeeds` (`siteID`, `name`, `url`, `audienceLevel`, `isActive`, `holidaySource`, `holidayCountry`, `holidayRegion`, `fetchEveryMins`, `nextFetchAt`) VALUES (1, \'Selftest NB Holidays\', \'https://www.gov.uk/bank-holidays.json\', \'members\', 1, \'uk-official\', \'GB\', \'england\', 1440, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY))');
    $isOn = (int) q('SELECT COUNT(*) AS n FROM `tblExternalFeeds` WHERE `holidaySource` IS NOT NULL')[0]['n'];
    $rowsOn = $everything();
    nbSuggest('admin1', 'SW1A 2AA', ['country' => 'GB', 'confirmPlace' => '1', 'region' => 'scotland', 'audience' => 'public', 'website' => '1']);
    $on('H07 the same with holidays switched ON (premise: they are on) leaves every row identical', $isOn >= 1 && $everything() === $rowsOn, 'on=' . $isOn);
    q('DELETE FROM `tblExternalFeeds` WHERE `name` = \'Selftest NB Holidays\'');

    return $r;
}

head('A-F. The real page');
$base = nbChecks();
foreach ($base as $label => [$passed, $detail]) {
    ok($label, $passed, $detail);
}

// =============================================================================
// G. planted faults
// =============================================================================
head('G. Planted faults (scratch copy only)');
/** @param list<string> $mustBeRed */
function nbPlant(string $name, string $relative, string $find, string $replace, array $mustBeRed): void
{
    $original = hh_plant($relative, $find, $replace);
    $got      = nbChecks(false);
    $red      = array_keys(array_filter($got, static fn (array $v): bool => $v[0] === false));
    $back     = hh_unplant($relative, $original);
    $redOk    = true;
    foreach ($mustBeRed as $prefix) {
        $redOk = $redOk && array_filter($red, static fn (string $l): bool => str_starts_with($l, $prefix)) !== [];
    }
    ok('G ' . $name . ': named checks red (' . implode(', ', $mustBeRed) . '); red: ' . implode(' ', array_map(static fn (string $l): string => substr($l, 0, 3), $red)), $redOk);
    ok('G ' . $name . ': the file was put back byte for byte', $back === true);
}

nbPlant('P1 the postcode goes into the activity record', '_apps/admin/calendar/holidays-save.php',
    "Logger::activity('NationSuggestionAsked', 'A nation suggestion was asked for', \$userId);",
    "Logger::activity('NationSuggestionAsked', 'A nation suggestion was asked for ' . \$_POST['nationPostcode'], \$userId);", ['D01', 'D02']);
nbPlant('P2 the suggestion chooses the nation for the administrator', '_apps/admin/calendar/holidays-save.php',
    "\$_SESSION['holiday_nation'] = [",
    "\$_SESSION['holiday_form']['region'] = 'scotland'; \$_SESSION['holiday_nation'] = [", ['C01']);
nbPlant('P3 the suggestion saves something (a setting row is written)', '_apps/admin/calendar/holidays-save.php',
    "\$_SESSION['holiday_nation'] = [",
    "\$mysqli->query(\"INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`) VALUES ('org.nbplant', '1', 0, 1)\"); \$_SESSION['holiday_nation'] = [", ['C01']);
nbPlant('P4 the page offers the button whatever the switches say', '_core/UkGovServices.php',
    "        \$states = [\n            'osNames'  => self::state(\$db, \$siteId, 'osNames'),",
    "        return null;\n        \$states = [\n            'osNames'  => self::state(\$db, \$siteId, 'osNames'),", ['A06', 'B01', 'B04']);
nbPlant('P5 the postcode is echoed in the not-found sentence', '_core/UkGovServices.php',
    "default            => 'Ordnance Survey did not give a nation for that postcode, so no suggestion was made.',",
    "default            => 'Ordnance Survey did not give a nation for that postcode ' . \$postcode . ', so no suggestion was made.',", ['D01']);
nbPlant('P6 a post is accepted whatever source is chosen', '_apps/admin/calendar/holidays-save.php',
    "if (in_array(\$post['kind'], ['', 'official'], true) === false) {",
    "if (false) {", ['F01']);
nbPlant('P7 an empty postcode is sent anyway', '_apps/admin/calendar/holidays-save.php',
    "if (\$typedPostcode === '') {",
    "if (false) {", ['E02']);
nbPlant('P8 the administrator gate is dropped on the handler', '_apps/admin/calendar/holidays-save.php',
    "if (EventVisibility::isAdminOfSite(\$mysqli, \$userId, \$siteId) === false) {\n    Router::renderError(403);\n    return;\n}",
    "if (false) {\n    Router::renderError(403);\n    return;\n}", ['A03']);
nbPlant('P9 the form token is not checked', '_apps/admin/calendar/holidays-save.php',
    "if (Auth::verifyCsrf(is_string(\$_POST['csrf_token'] ?? null) === true ? (string) \$_POST['csrf_token'] : '') === false) {",
    "if (false) {", ['A04']);
nbPlant('P10 the suggest button also saves a complete form', '_apps/admin/calendar/holidays-save.php',
    "if (\$action === 'suggest-nation') {",
    "if (\$action === 'suggest-nation' && (\$_POST['confirmPlace'] ?? '') !== '1') {", ['H06']);
nbPlant('P11 a failed free service is answered by the paid one', '_core/UkGovServices.php',
    "if (\$namesAnswered === true && (\$result === null || \$result->ok !== true)) {",
    "if (false) {", ['H03']);
nbPlant('P12 a Northern Ireland postcode is asked about', '_core/UkGovServices.php',
    "if (Postcode::area(\$postcode) === 'BT') {",
    "if (false) {", ['H01', 'C01']);
nbPlant('P13 the limit sentence is lost when Names found nothing', '_core/UkGovServices.php',
    "return Outcome::failed(Outcome::TOO_MANY);\n            }\n\n            return (new OsPlaces",
    "return \$result ?? Outcome::failed(Outcome::TOO_MANY);\n            }\n\n            return (new OsPlaces", ['H02']);
nbPlant('P14 the hidden default button is gone (Enter would suggest a nation)', '_apps/admin/calendar/holidays.php',
    '<button type="submit" name="action" value="preview" class="visually-hidden"',
    '<button type="button" name="action" value="preview" class="visually-hidden"', ['H05']);

nbPlant('P15 any text starting BT (BTX) answers Northern Ireland from letters, before the postcode is judged', '_core/UkGovServices.php',
    "        if (Postcode::normalise(\$postcode) === null) {\n            return Outcome::failed(Outcome::NOT_VALID);\n        }\n",
    "        if (str_starts_with(strtoupper(trim(\$postcode)), 'BT')) {\n            return Outcome::success(['nation' => Nation::NORTHERN_IRELAND]);\n        }\n        if (Postcode::normalise(\$postcode) === null) {\n            return Outcome::failed(Outcome::NOT_VALID);\n        }\n", ['H01c']);
nbPlant('P16 any area starting B answers Northern Ireland from letters', '_core/UkGovServices.php',
    "if (Postcode::area(\$postcode) === 'BT') {",
    "if (str_starts_with(Postcode::area(\$postcode) ?? '', 'B')) {", ['H01c']);

hh_finish();
