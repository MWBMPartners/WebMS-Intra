<?php
// Path: tools/integrations-os-key-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The Ordnance Survey key on the Geocoding page 🗝️ (D-290, package P3)
 * -----------------------------------------------------------------------------
 * An organisation may bring its own Ordnance Survey key, falling back to one key
 * for the whole installation. This test DRIVES the real Geocoding page, its save
 * handler and the Integrations list over real HTTP, on a fresh database with two
 * organisations, to prove:
 *
 *   A  who may see and use each form (a visitor is sent to sign in, a member is
 *      refused, an organisation's administrator gets only its own key's form, a
 *      global administrator gets both);
 *   B  the key is stored SEALED (never as typed), opens again with the portal's
 *      key file, is never printed or put in a box, and an empty box keeps it;
 *   C  refusals: too long, a space or hidden character, signs that do not belong
 *      in a key, a missing or wrong form token, a member, an unknown request;
 *   D  the installation's key is a global administrator's alone, and an
 *      organisation without its own uses it;
 *   E  two organisations never cross: each saves, shows and removes only its own;
 *   F  an own key that cannot be opened is a PROBLEM, never quietly replaced by
 *      the installation's key (that would spend somebody else's allowance);
 *   G  the key is in no activity record, no error record and no server log;
 *   H  PLANTS: each fault goes into the SCRATCH copy, the named checks must go
 *      red, and the file is put back byte for byte.
 *
 * WHAT IT CANNOT PROVE. Nothing here asks Ordnance Survey anything (there is no
 * network and the portal has no "Check" button), so it cannot say a real key
 * works. It cannot show how the page looks. Apache is imitated, not run.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_… SELFTEST_DB_PORT=… SELFTEST_DB_PASS=… \
 *             php tools/integrations-os-key-selftest.php
 *         (SELFTEST_WEB_PORT default 9431; the database must hold full_schema.sql.)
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

const OK_FROM = 943001;
const OK_TO   = 943099;
const OK_SITE = 'selftest-osk-two';

function okRemoveWorld(): void
{
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey'");
    hh_removePeople(OK_FROM, OK_TO);
    q('DELETE FROM `tblSites` WHERE `siteKey` = ?', 's', [OK_SITE]);
}

hh_boot(['tag' => 'osk', 'port' => 9431, 'removeWorld' => 'okRemoveWorld', 'settings' => ['multisite.enabled' => 'true', 'portal.maintenance.active' => '0']]);

echo "The Ordnance Survey key — self-test (D-290, package P3)\n";

// =============================================================================
// 🏗️ The world: two organisations and five people
// =============================================================================
q('INSERT INTO `tblSites` (`siteKey`, `siteName`, `timezone`, `isActive`) VALUES (?, \'Selftest OSK Two\', \'UTC\', 1)', 's', [OK_SITE]);
$siteTwo = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];

$nameMember = hh_person('osk', 'member', 943001, 1, false, false);
$nameAdmin1 = hh_person('osk', 'admin1', 943002, 1, true, false);
$nameAdmin2 = hh_person('osk', 'admin2', 943003, $siteTwo, true, false);
$nameRoot   = hh_person('osk', 'root', 943004, 1, false, true);
hh_start();

$KEY1 = 'Os1' . bin2hex(random_bytes(14)) . 'Zq';   // an organisation's own key (31 characters)
$KEY2 = 'Os2' . bin2hex(random_bytes(14)) . 'Zq';
$KEYI = 'OsI' . bin2hex(random_bytes(14)) . 'Zq';   // the installation's

$who = [];
foreach (['member' => $nameMember, 'admin1' => $nameAdmin1, 'admin2' => $nameAdmin2, 'root' => $nameRoot] as $label => $name) {
    $who[$label] = hh_signIn($name);
    ok('S ' . $label . ' signs in through the real sign-in page', $who[$label]['in'] === true, said($who[$label]['answer']));
}
if (array_filter($who, static fn (array $w): bool => $w['in'] !== true) !== []) {
    hh_finish();
}
// A global administrator belongs to every organisation, so the portal asks which one to work in; choose organisation 1.
$choose = req($who['root']['jar'], 'GET', '/site/choose');
$switch = req($who['root']['jar'], 'POST', '/site/switch', ['csrf_token' => hh_token($choose['body']), 'site_id' => '1']);
ok('S root chooses to work in organisation 1', $switch['status'] === 302 && str_contains($switch['location'], 'choose') === false, said($switch));

const PAGE = '/admin/integrations/geocoding';
const SAVE = '/admin/integrations/geocoding/save';

/** Press a button on the key form as one of the people. Gets the form token from the real page first. */
function press(string $label, string $level, string $action, string $typed, ?string $token = null): array
{
    global $who;
    $page = req($who[$label]['jar'], 'GET', PAGE);
    $tok  = $token ?? hh_token($page['body']);

    return req($who[$label]['jar'], 'POST', SAVE, ['csrf_token' => $tok, 'osLevel' => $level, 'osAction' => $action, 'osKey' => $typed]);
}

/** @return list<array<string,mixed>> the key rows */
function rows(): array
{
    return q("SELECT `settingID`, `siteID`, `settingValue`, `isSensitive` FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey' ORDER BY `siteID`");
}

/** The row of one level, or null. */
function rowOf(?int $site): ?array
{
    foreach (rows() as $r) {
        if (($r['siteID'] === null ? null : (int) $r['siteID']) === $site) {
            return $r;
        }
    }

    return null;
}

/** Run a small PHP program against the SCRATCH copy (its key file, the portal's own classes). Returns what it printed. */
function cli(string $body): string
{
    global $HH, $creds;
    $sep  = $HH['sep'];
    $file = $HH['child'] . $sep . 'cli-' . bin2hex(random_bytes(3)) . '.php';
    file_put_contents($file, "<?php\ndeclare(strict_types=1);\ndefine('PORTAL_ROOT', " . var_export($HH['child'] . $sep . 'web', true) . ");\n"
        . "require PORTAL_ROOT . '/_core/SecretSettings.php';\nrequire PORTAL_ROOT . '/_core/OsKey.php';\n"
        . "mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);\n"
        . '$db = new mysqli(' . var_export($creds['db_host'], true) . ', ' . var_export($creds['db_user'], true) . ', ' . var_export($creds['db_pass'], true) . ', ' . var_export($creds['db_name'], true) . ', ' . (int) $creds['db_port'] . ");\n"
        . $body . "\n");
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg($file) . ' 2>&1');
    @unlink($file);

    return trim($out);
}

/** Every check, label => [passed, detail]. */
function okChecks(): array
{
    global $who, $siteTwo, $KEY1, $KEY2, $KEYI, $HH;
    okRemoveWorld2();
    $r  = [];
    $on = static function (string $label, bool $passed, string $detail = '') use (&$r): void {
        $r[$label] = [$passed, $detail];
    };
    $flash = static function (array $jar): string {
        $p = req($jar['jar'], 'GET', PAGE);

        return strip_tags($p['body']);
    };

    // ---- A. who sees what ----
    $v = req('', 'GET', PAGE);
    $on('A01 a visitor is sent to sign in', $v['status'] === 302 && str_contains($v['location'], 'login') === true, said($v));
    $m = req($who['member']['jar'], 'GET', PAGE);
    $on('A02 an ordinary member is refused (403), and sees no key form', $m['status'] === 403 && str_contains($m['body'], 'osKey') === false, said($m));
    $a1 = req($who['admin1']['jar'], 'GET', PAGE);
    $on('A03 an organisation\'s administrator sees its own key\'s form, says no key is set, and gets no installation form', $a1['status'] === 200 && str_contains($a1['body'], 'value="own"') === true && str_contains($a1['body'], 'value="installation"') === false && str_contains($a1['body'], 'data-os-key-state="none"') === true, said($a1));
    $rt = req($who['root']['jar'], 'GET', PAGE);
    $on('A04 a global administrator gets both forms', $rt['status'] === 200 && str_contains($rt['body'], 'value="own"') === true && str_contains($rt['body'], 'value="installation"') === true, said($rt));

    // ---- A5+. the page says plainly WHEN the key is used (changed in package U2, D-291) ----
    // Until U2 nothing asked for the stored key and this page said so. Since U2 the two Ordnance Survey services on the UK
    // government services page do, and ONLY when an administrator has switched one on there; the page now says exactly that.
    $on('A05 the Geocoding page says nothing is sent to Ordnance Survey unless a service is switched on on the UK government services page, and then only the postcode',
        str_contains($a1['body'], 'Nothing is sent to Ordnance Survey unless an') === true && str_contains($a1['body'], 'UK government services') === true && str_contains($a1['body'], 'only the postcode') === true, said($a1));
    $on('A06 it does not claim a stored key "is the one used" or that it "would be used", and no longer says nothing uses it',
        str_contains($a1['body'], 'is the one used') === false && str_contains($a1['body'], 'would be used') === false && str_contains($a1['body'], 'Nothing in the portal uses a stored key yet') === false);
    $on('A07 the page offers no button that claims to check the key with Ordnance Survey (the only buttons are save and remove)',
        preg_match('/<button[^>]*>[^<]*(Check|Test)[^<]*(key|Ordnance)/i', $a1['body']) !== 1);
    $callers = [];
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(hh_scratchFile(''), FilesystemIterator::SKIP_DOTS));
    foreach ($walk as $file) {
        $name = $file->getPathname();
        if (substr($name, -4) === '.php' && substr($name, -10) !== 'OsKey.php' && str_contains((string) file_get_contents($name), 'OsKey::keyFor(') === true) {
            $callers[] = basename($name);
        }
    }
    $on('A08 exactly ONE file under web/ asks for the stored key: UkGovServices.php (package U2). A second caller would be a second place deciding whose key is used and when, and the sentences above would stop being true: this check goes red so they are changed in the same piece of work',
        $callers === ['UkGovServices.php'], implode(', ', $callers));
    $ixPage = req($who['admin1']['jar'], 'GET', '/admin/integrations');
    $on('A09 the Integrations card says no key is set, and does not say a stored key is "not used yet"', str_contains($ixPage['body'], 'data-os-key-card="none"') === true && str_contains($ixPage['body'], 'Ordnance Survey key: not set') === true && str_contains($ixPage['body'], 'not used yet') === false, said($ixPage));

    // ---- B. saving, sealing, never shown ----
    $s = press('admin1', 'own', 'save', $KEY1);
    $row = rowOf(1);
    $on('B01 an administrator saves their own organisation\'s key (one row, for organisation 1, marked secret)', $s['status'] === 302 && $row !== null && (int) $row['isSensitive'] === 1 && count(rows()) === 1, said($s));
    $stored = $row === null ? '' : (string) $row['settingValue'];
    $on('B02 the stored value is not the typed key and holds no part of it', $stored !== '' && str_contains($stored, $KEY1) === false && str_contains($stored, substr($KEY1, 3, 12)) === false);
    $opened = $stored === '' ? '' : cli('echo json_encode(Portal\Core\SecretSettings::open(' . var_export($stored, true) . '));');
    $on('B03 the stored value opens again, with this installation\'s key file, to exactly the typed key', $opened === json_encode($KEY1), 'opened to ' . substr($opened, 0, 6) . '…');
    $a1 = req($who['admin1']['jar'], 'GET', PAGE);
    $body = $a1['body'];
    $on('B04 the page afterwards says only "a key is stored", and the key is nowhere in it', str_contains($body, 'a key is stored') === true && str_contains($body, 'data-os-key-state="own"') === true && str_contains($body, $KEY1) === false && str_contains($body, $stored) === false);
    $on('B04b with a key stored, the page says it is used only by the Ordnance Survey services when one is switched on, and does not call it "the one used"', str_contains($body, 'It is used only by the Ordnance Survey services, and only when one is switched on') === true && str_contains($body, 'is the one used') === false);
    $on('B05 no key box is filled in (no value attribute on any key box)', preg_match('/<input[^>]*name="osKey"[^>]*\svalue=/i', $body) !== 1);
    $ix = req($who['admin1']['jar'], 'GET', '/admin/integrations');
    $on('B06b ...and no longer says it is not used yet', str_contains($ix['body'], 'not used yet') === false);
    $on('B06 the Integrations card says "stored (this organisation\'s own)" and shows no key', str_contains($ix['body'], 'data-os-key-card="own"') === true && str_contains($ix['body'], 'this organisation&#039;s own') === true && str_contains($ix['body'], $KEY1) === false, said($ix));
    $before = $stored;
    $e = press('admin1', 'own', 'save', '   ');
    $on('B07 an empty (or blank) box keeps the stored key exactly, and says nothing was typed', (rowOf(1)['settingValue'] ?? '') === $before && count(rows()) === 1 && str_contains($flash($who['admin1']), 'Nothing was typed') === true, said($e));
    press('admin1', 'own', 'save', $KEY2 . 'x');
    $on('B08 a different key replaces it in the same row, sealed again', rowOf(1) !== null && count(rows()) === 1 && (string) rowOf(1)['settingValue'] !== $before && str_contains((string) rowOf(1)['settingValue'], $KEY2) === false);
    press('admin1', 'own', 'save', $KEY1);
    $rm = press('admin1', 'own', 'remove', '');
    $on('B09 "Remove" deletes the row (so the fall-back works again), not an empty text', $rm['status'] === 302 && rows() === []);

    // ---- C. refusals ----
    $bad = [
        'C01 too long'                 => str_repeat('a', 101),
        'C02 a space inside'           => 'abc def',
        'C03 a line break inside'      => "abc\ndef",
        'C04 a hidden control character' => "abc\x01def",
        'C05 a quote'                  => 'abc"def',
        'C06 a sign that would add to the address (&)' => 'abc&x=1',
        'C07 a slash'                  => 'abc/def',
        'C12 a full stop (the library would never send it, so it must not be stored under "the service refused the key")' => 'abcdefgh.ijklmnop',
        'C13 under eight characters (the library never sends one)' => 'abc1234',
    ];
    foreach ($bad as $label => $typed) {
        $p = press('admin1', 'own', 'save', $typed);
        $on($label . ' is refused and nothing is stored', $p['status'] === 302 && rows() === [], said($p));
    }
    $text = $flash($who['admin1']);
    $on('C08 the refusal is a plain sentence that never repeats what was typed', str_contains($text, 'Nothing was saved.') === true && str_contains($text, 'abc&x=1') === false);
    $page = req($who['admin1']['jar'], 'GET', PAGE);
    $nt   = req($who['admin1']['jar'], 'POST', SAVE, ['osLevel' => 'own', 'osAction' => 'save', 'osKey' => $KEY1]);
    $wt   = req($who['admin1']['jar'], 'POST', SAVE, ['csrf_token' => str_repeat('0', 64), 'osLevel' => 'own', 'osAction' => 'save', 'osKey' => $KEY1]);
    $on('C09 no form token, or a wrong one, is refused (400) and stores nothing', $nt['status'] === 400 && $wt['status'] === 400 && rows() === []);
    $mp = req($who['member']['jar'], 'POST', SAVE, ['csrf_token' => hh_token(req($who['member']['jar'], 'GET', '/calendar')['body']), 'osLevel' => 'own', 'osAction' => 'save', 'osKey' => $KEY1]);
    $on('C10 an ordinary member who posts anyway is refused and stores nothing', $mp['status'] !== 302 && rows() === [], said($mp));
    press('admin1', 'sideways', 'save', $KEY1);
    press('admin1', 'own', 'explode', $KEY1);
    $on('C11 an unknown level or action changes nothing', rows() === []);

    // ---- D. the installation's key ----
    $d1 = press('admin1', 'installation', 'save', $KEYI);
    $logged = q("SELECT COUNT(*) AS c FROM `tblActivityLogs` WHERE `activityType` = 'OsKeyRefused'")[0]['c'];
    $on('D01 an organisation\'s administrator cannot set the installation\'s key (nothing stored, the refusal is recorded)', rowOf(null) === null && (int) $logged >= 1, said($d1));
    $d2 = press('root', 'installation', 'save', $KEYI);
    $ri = rowOf(null);
    $on('D02 a global administrator sets it: one row, no organisation, marked secret, sealed', $d2['status'] === 302 && $ri !== null && (int) $ri['isSensitive'] === 1 && str_contains((string) $ri['settingValue'], $KEYI) === false);
    $a1 = req($who['admin1']['jar'], 'GET', PAGE);
    $on('D03 an organisation with no key of its own is told the installation\'s key would be used, and it is not shown', str_contains($a1['body'], 'data-os-key-state="installation"') === true && str_contains($a1['body'], $KEYI) === false);
    $used = cli('echo json_encode(Portal\Core\OsKey::keyFor($db, 1));');
    $on('D04 the key the portal would send for that organisation is the installation\'s', $used === json_encode($KEYI));

    // ---- E. two organisations never cross ----
    $a2page = req($who['admin2']['jar'], 'GET', PAGE);
    $on('E01 the second organisation\'s administrator sees the installation\'s key as the one in force, not organisation 1\'s', str_contains($a2page['body'], 'data-os-key-state="installation"') === true);
    press('admin1', 'own', 'save', $KEY1);
    $a2page = req($who['admin2']['jar'], 'GET', PAGE);
    $on('E02 organisation 1 saving its own key does not change what organisation 2 sees', str_contains($a2page['body'], 'data-os-key-state="installation"') === true && rowOf($siteTwo) === null);
    press('admin2', 'own', 'save', $KEY2);
    $r1 = rowOf(1);
    $r2 = rowOf($siteTwo);
    $on('E03 organisation 2 saves its own key into ITS OWN row; organisation 1\'s row is untouched', $r2 !== null && $r1 !== null && (string) $r1['settingValue'] !== (string) $r2['settingValue'] && count(rows()) === 3);
    $k1 = cli('echo json_encode(Portal\Core\OsKey::keyFor($db, 1));');
    $k2 = cli('echo json_encode(Portal\Core\OsKey::keyFor($db, ' . $siteTwo . '));');
    $on('E04 each organisation\'s key opens to its own key and not the other\'s', $k1 === json_encode($KEY1) && $k2 === json_encode($KEY2));
    press('admin1', 'own', 'remove', '');
    $on('E05 organisation 1 removing its key leaves organisation 2\'s and the installation\'s alone', rowOf(1) === null && rowOf($siteTwo) !== null && rowOf(null) !== null);
    $a1 = req($who['admin1']['jar'], 'GET', PAGE);
    $on('E06 …and organisation 1\'s page falls back to saying the installation\'s key is the one in force', str_contains($a1['body'], 'data-os-key-state="installation"') === true);

    // ---- F. an own key that cannot be opened ----
    q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = \'ukgov.os.apiKey\' AND `siteID` = ?', 'si', [base64_encode(random_bytes(72)), $siteTwo]);
    $pb = req($who['admin2']['jar'], 'GET', PAGE);
    $on('F01 an own key the portal cannot read is reported as a problem on the page', str_contains($pb['body'], 'data-os-key-state="own-unreadable"') === true && str_contains($pb['body'], 'cannot be read') === true);
    $kp = cli('echo json_encode(Portal\Core\OsKey::keyFor($db, ' . $siteTwo . '));');
    $on('F02 …and is NEVER replaced by the installation\'s key when the portal asks for the key to send', $kp === 'null', 'keyFor said ' . substr($kp, 0, 8));
    $rec = req($who['admin2']['jar'], 'GET', '/admin/integrations');
    $on('F03 the Integrations card says the same', str_contains($rec['body'], 'data-os-key-card="own-unreadable"') === true);

    // ---- F4. what is stored is always what the library would send (check round 1, F5) ----
    $agree = cli('require PORTAL_ROOT . "/_core/ukgov/autoload.php"; $bad = []; '
        . 'foreach (["abc1234", "abcd1234", "ab.cd1234", "abcdefgh.", "A_b-c_d-e_f-g", str_repeat("k", 100), str_repeat("k", 101), "abcdefg\u{e9}h", "abcdefgh ", "ab-cd_ef12", "1234567", "12345678"] as $k) { '
        . '$mine = Portal\\Core\\OsKey::whyRefused($k) === null; $theirs = MWBM\\UkServices\\OsKeyText::check($k) === null; if ($mine === true && $theirs === false) { $bad[] = $k; } } '
        . 'echo json_encode($bad);');
    $on('F04 every key the portal accepts to store is one the library will send (none stored and then never sent)', $agree === '[]', $agree);

    // ---- F5. a failed read of the organisation's own key never falls back to the installation's (check round 1, F6) ----
    press('root', 'installation', 'save', $KEYI);
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey' AND `siteID` IS NOT NULL");
    $flaky = cli('$flaky = new class(' . var_export($GLOBALS['creds']['db_host'], true) . ', ' . var_export($GLOBALS['creds']['db_user'], true) . ', ' . var_export($GLOBALS['creds']['db_pass'], true) . ', ' . var_export($GLOBALS['creds']['db_name'], true) . ', ' . (int) $GLOBALS['creds']['db_port'] . ') extends mysqli { '
        . 'public int $calls = 0; public function prepare(string $query): \\mysqli_stmt|false { $this->calls++; if ($this->calls === 1) { throw new mysqli_sql_exception("simulated"); } return parent::prepare($query); } }; '
        . '$st = Portal\\Core\\OsKey::status($flaky, 1); echo json_encode([$st["whose"], Portal\\Core\\OsKey::keyFor($db, 1) === ' . var_export($KEYI, true) . ']);');
    $on('F05 the portal cannot read ONE organisation\'s own key row (the first read fails, the next works): it says "problem", and the installation\'s key is not put in its place',
        $flaky === '["own-unreadable",true]', $flaky);
    $flaky2 = cli('$flaky = new class(' . var_export($GLOBALS['creds']['db_host'], true) . ', ' . var_export($GLOBALS['creds']['db_user'], true) . ', ' . var_export($GLOBALS['creds']['db_pass'], true) . ', ' . var_export($GLOBALS['creds']['db_name'], true) . ', ' . (int) $GLOBALS['creds']['db_port'] . ') extends mysqli { '
        . 'public int $calls = 0; public function prepare(string $query): \\mysqli_stmt|false { $this->calls++; if ($this->calls === 1) { throw new mysqli_sql_exception("simulated"); } return parent::prepare($query); } }; '
        . 'echo json_encode(Portal\\Core\\OsKey::keyFor($flaky, 1));');
    $on('F06 and the key to send is nothing at all in that moment (never the installation\'s)', $flaky2 === 'null', $flaky2);

    // ---- G. nowhere it should not be ----
    $everything = json_encode([q('SELECT * FROM `tblActivityLogs`'), q('SELECT * FROM `tblErrors`')]) ?: '';
    $logs = '';
    foreach (['php-errors.log', 'server-output.log'] as $logFile) {
        $logs .= (string) @file_get_contents($HH['child'] . $HH['sep'] . $logFile);
    }
    $leak = false;
    foreach ([$KEY1, $KEY2, $KEYI, substr($KEY1, 3, 14), substr($KEYI, 3, 14)] as $needle) {
        $leak = $leak || str_contains($everything, $needle) || str_contains($logs, $needle);
    }
    $on('G01 no key (or part of one) is in any activity record, error record or server log', $leak === false);
    $acts = q("SELECT `activityDescription` FROM `tblActivityLogs` WHERE `activityType` LIKE 'OsKey%'");
    $on('G02 changes are recorded, in words and numbers only', count($acts) >= 4 && array_filter($acts, static fn (array $a): bool => preg_match('/^Ordnance Survey key (stored|removed) for (organisation \d+|the installation)$|^Refused: /', (string) $a['activityDescription']) !== 1) === []);

    return $r;
}

/** Start each run level: no key rows. */
function okRemoveWorld2(): void
{
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'ukgov.os.apiKey'");
    q("DELETE FROM `tblActivityLogs` WHERE `activityType` LIKE 'OsKey%'");
}

head('A-G. The real pages');
$base = okChecks();
foreach ($base as $label => [$passed, $detail]) {
    ok($label, $passed, $detail);
}

// =============================================================================
// H. planted faults
// =============================================================================
head('H. Planted faults (scratch copy only)');
/** @param list<string> $mustBeRed @param list<string> $mustStayGreen */
function okPlant(string $name, string $relative, string $find, string $replace, array $mustBeRed, array $mustStayGreen): void
{
    $original = hh_plant($relative, $find, $replace);
    $got      = okChecks();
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
    ok('H ' . $name . ': named checks red (' . implode(', ', $mustBeRed) . '), ' . implode(', ', $mustStayGreen) . ' green; red: ' . implode(' ', array_map(static fn (string $l): string => substr($l, 0, 3), $red)), $redOk && $greenOk);
    ok('H ' . $name . ': the file was put back byte for byte', $back === true);
}

okPlant('P1 the key is stored as typed', '_core/OsKey.php', '$sealed = SecretSettings::seal($typed);', '$sealed = $typed;', ['B02'], ['A0', 'C0']);
okPlant('P2 the installation gate is dropped', '_apps/admin/integrations/geocoding/save.php', "if (\$osLevel === 'installation' && App::isRootAdmin() === false) {", 'if (false) {', ['D01'], ['A0', 'B0']);
okPlant(
    'P3 the page fills the key into its box',
    '_apps/admin/integrations/geocoding/index.php',
    '<input type="password" id="osKeyOwn" name="osKey" class="form-control"',
    '<input type="password" id="osKeyOwn" name="osKey" value="<?php echo htmlspecialchars((string) OsKey::keyFor(App::db(), Site::id()), ENT_QUOTES, \'UTF-8\'); ?>" class="form-control"',
    ['B04', 'B05', 'A08'],
    ['C0']
);
okPlant('P4 an organisation writes to organisation 1 whatever it is', '_apps/admin/integrations/geocoding/save.php', "\$osSite  = \$osLevel === 'own' ? Site::id() : null;", "\$osSite  = \$osLevel === 'own' ? 1 : null;", ['E03'], ['A0', 'B0']);
okPlant('P5 the typed key is no longer judged', '_core/OsKey.php', "if (mb_strlen(\$typed, 'UTF-8') > self::MAX_LENGTH) {", "if (true) {\n            return null;\n        }\n        if (mb_strlen(\$typed, 'UTF-8') > self::MAX_LENGTH) {", ['C01', 'C02'], ['A0', 'B0']);
okPlant('P6 an unreadable own key is replaced by the installation\'s', '_core/OsKey.php', '$whose = self::WHOSE_PROBLEM;', '$whose = $inst === self::STORED ? self::WHOSE_INSTALLATION : self::WHOSE_PROBLEM;', ['F01', 'F02'], ['A0', 'B0']);
okPlant('P8 the page goes back to claiming the stored key is the one used', '_apps/admin/integrations/geocoding/index.php', 'This organisation&rsquo;s own key is stored. It is used only by the Ordnance Survey services, and only when one is switched on for this organisation.', 'This organisation&rsquo;s own key is stored and is the one used.', ['B04b'], ['A0', 'C0']);
okPlant('P9 the intro goes back to promising a postcode look-up', '_apps/admin/integrations/geocoding/index.php', 'Nothing is sent to Ordnance Survey unless an', 'Only the postcode is sent when an administrator presses a button for it, and, unless an', ['A05'], ['B0', 'C0']);
okPlant('P7 the key is written into the activity record', '_apps/admin/integrations/geocoding/save.php', "Logger::activity('OsKeySaved', 'Ordnance Survey key stored for ' . \$osWhose);", "Logger::activity('OsKeySaved', 'Ordnance Survey key stored for ' . \$osWhose . ' ' . \$osTyped);", ['G01', 'G02'], ['A0', 'B0']);

okPlant('P10 a failed read of the own key reads as "no key" (the installation\'s key then takes over)', '_core/OsKey.php', 'return self::UNREADABLE; // the read itself failed', 'return self::NOT_SET; // the read itself failed', ['F05', 'F06'], ['A0', 'B0']);
okPlant('P11 the shortest key is no longer checked', '_core/OsKey.php', "if (mb_strlen(\$typed, 'UTF-8') < self::MIN_LENGTH) {", 'if (false) {', ['C13', 'F04'], ['A0', 'B0']);
okPlant('P12 a full stop is allowed in a key again', '_core/OsKey.php', "'/^[A-Za-z0-9_\\-]+\$/D'", "'/^[A-Za-z0-9_.\\-]+\$/D'", ['C12', 'F04'], ['A0', 'B0']);

hh_finish();
