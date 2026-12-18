<?php
/**
 * tools/settings-pickers-selftest.php
 *
 * The auto-suggest boxes on the Settings pages and the tabs on the Advanced
 * view (settings-pickers package).
 *
 *   A. No database needed: which settings are pickers, how a stored list is
 *      split, how groups are gathered into tabs, and what the endpoint, the
 *      control, the two scripts and the settings pages contain (read as
 *      text, with comments stripped by PHP's tokeniser where code is judged).
 *   B. Against a database loaded from web/_sql/full_schema.sql: lookups return
 *      only this organisation's records and only a person's name and number;
 *      a value that points at nothing is refused, in plain words, for every
 *      kind; an empty value and a venue of 0 are allowed.
 *
 *   SELFTEST_DB_NAME=selftest_settingspickers SELFTEST_DB_PORT=... php tools/settings-pickers-selftest.php
 *
 * What it cannot do: drive the combobox in a browser, or the endpoint over
 * HTTP (that needs the web-server harness, which needs MySQL and PHP 8.4);
 * the endpoint's gates are therefore pinned as text, and its answer is the
 * class's answer, which part B drives.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$core = $root . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core';
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $core . DIRECTORY_SEPARATOR . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require $file;
        }
    }
});

use Portal\Core\SettingPickers as P;

$pass = 0;
$fail = 0;
$ok = static function (string $label, bool $passed, string $detail = '') use (&$pass, &$fail): void {
    if ($passed === true) {
        $pass++;
        echo 'PASS — ' . $label . "\n";
        return;
    }
    $fail++;
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . mb_substr($detail, 0, 1500)) . "\n";
};
$read = static fn (string $rel): string => (string) file_get_contents($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel));
/** Code only: comments dropped by the tokeniser (a comment may quote what is judged). */
$code = static function (string $source): string {
    $out = '';
    foreach (token_get_all($source) as $t) {
        if (is_array($t) === true) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                continue;
            }
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
};

echo "A. No database\n";

// --- which settings are pickers -------------------------------------------------
$ok('the digest recipients are a list of roles', P::forKey('milestones.digest_recipients') === ['kind' => 'role', 'multi' => true]);
$ok('key names are matched ignoring capitals', P::forKey('Milestones.Digest_Recipients') !== null);
$ok('the default venue is one venue', P::forKey('venues.calendar_default_venue') === ['kind' => 'venue', 'multi' => false]);
$ok('an ordinary setting is not a picker', P::forKey('site.name') === null);
$ok('the portal-wide channel roles are deliberately not pickers', P::forKey('portal.betaAccessRoles') === null);
foreach (P::KEYS as $key => $spec) {
    $ok('every picker key is a declared setting: ' . $key, \Portal\Core\SettingSchema::isDeclared($key) === true);
    $ok('every picker key uses a known kind: ' . $key, P::isKind($spec['kind']));
}
$ok('an unknown kind is refused', P::isKind('address') === false && P::isKind('') === false);

// --- splitting ------------------------------------------------------------------
$ok('a list is split on commas and trimmed', P::parts(' treasurer ,care_team,, ', true) === ['treasurer', 'care_team']);
$ok('an empty value has no parts', P::parts('  ', true) === [] && P::parts('', false) === []);
$ok('a single value is one part, commas and all', P::parts('a,b', false) === ['a,b']);

// --- tabs -----------------------------------------------------------------------
$names = ['auth', 'milestones', 'giving', 'rota', 'zoom', 'zzz_unknown', 'portal'];
$tabs  = P::advancedTabs($names);
$all   = [];
foreach ($tabs as $tab) {
    foreach ($tab['groups'] as $g) {
        $all[] = $g;
    }
}
sort($all);
$expect = $names;
sort($expect);
$ok('every group lands in exactly one tab', $all === $expect, implode(',', $all));
$ok('an unlisted group goes to "Everything else"', isset($tabs['other']) === true && $tabs['other']['groups'] === ['zzz_unknown']);
$ok('a tab with no groups is left out', isset(P::advancedTabs(['auth'])['money']) === false);
$ok('sign-in settings are in the portal tab', in_array('auth', $tabs['portal']['groups'] ?? [], true));
$ok('no groups gives no tabs', P::advancedTabs([]) === []);

// --- the endpoint ---------------------------------------------------------------
$ep = $code($read('web/_apps/users/api/suggest.php'));
$ok('the endpoint accepts GET only', str_contains($ep, "requireMethod('GET')"));
$ok('the endpoint refuses an API key', preg_match('/isBearer\(\)\s*===\s*true\)\s*\{\s*ApiResponse::error\(/', $ep) === 1);
$ok('the endpoint requires an administrator', str_contains($ep, 'ApiResponse::requireAdmin()'));
$ok('the endpoint checks the kind before looking anything up', strpos($ep, 'isKind(') !== false && strpos($ep, 'isKind(') < strpos($ep, 'SettingPickers::suggest('));
$ok('the endpoint scopes to the open organisation', str_contains($ep, 'Site::id()'));
$ok('the endpoint answers only value and label (never a person\'s contact details)', preg_match('/e-?mail|phone|emailAddress/i', $ep) === 0);
$cls = $code($read('web/_core/SettingPickers.php'));
$ok('the lookup never selects an e-mail address or telephone number', preg_match('/emailAddress|phoneNumber/', $cls) === 0);
$ok('a person lookup needs two typed letters', str_contains($cls, "mb_strlen(\$typed) >= 2"));
$ok('the number of suggestions is capped', str_contains($cls, 'LIMIT ?') && P::MAX_RESULTS <= 20);
$ok('the switch is seeded in the install script', str_contains($read('web/_sql/full_schema.sql'), "'api.users.suggest.enabled'"));
$ok('the switch is in its migration', is_file($root . '/web/_sql/370_settings_suggest.sql') === true && str_contains($read('web/_sql/370_settings_suggest.sql'), "'api.users.suggest.enabled'"));
$spec = json_decode($read('web/_core/api-spec.json'), true);
$ok('the API description documents the endpoint', isset($spec['paths']['/api/users/suggest']['get']) === true);

// --- the server asks again whenever one of these is saved -------------------------
foreach (['web/_apps/settings/topic-save.php', 'web/_apps/settings/save.php', 'web/_core/SettingSchema.php'] as $file) {
    $ok($file . ' asks SettingPickers::whyRefused before storing', str_contains($code($read($file)), 'SettingPickers::whyRefused('));
}
$ok('the topic page draws the box for a picker setting', str_contains($code($read('web/_apps/settings/_topics.php')), 'SettingPickers::forKey($key)'));

// --- an installation-wide row is judged for SHAPE only (no database needed: it asks nothing) ---
$noDb = (new ReflectionClass(mysqli::class))->newInstanceWithoutConstructor();
$ok('installation-wide: a well-formed role key passes whatever organisation is open', P::whyRefused($noDb, 'invites.default_role', 'treasurer', null) === '');
$ok('installation-wide: a malformed role key is refused', P::whyRefused($noDb, 'invites.default_role', 'no spaces/allowed', null) !== '');
$ok('installation-wide: a venue must be a whole number', P::whyRefused($noDb, 'venues.calendar_default_venue', '12', null) === '' && P::whyRefused($noDb, 'venues.calendar_default_venue', 'Main Hall', null) !== '');
$ok('installation-wide: the saves pass null for a portal-wide row',
    str_contains($code($read('web/_core/SettingSchema.php')), "\$row['siteID'] === null) ? null : Site::id()")
    && str_contains($code($read('web/_apps/settings/topic-save.php')), '? null : $siteId'));

// --- the control and the scripts -------------------------------------------------
$tpl = $read('web/_core/templates/suggest-control.php');
$ok('the control keeps a plain text box (works without JavaScript)', str_contains($tpl, 'type="text"') && str_contains($tpl, 'data-suggest-store'));
$ok('the control builds its address with Site::url()', str_contains($tpl, "Site::url('api/users/suggest')"));
$ok('the control\'s style carries the nonce', preg_match('/<style nonce=/', $tpl) === 1);
$ok('the control has no inline handler', preg_match('/\son[a-z]+\s*=/i', $tpl) === 0);
foreach (['web/public_html/assets/js/portal-suggest.js', 'web/public_html/assets/js/portal-settings-tabs.js'] as $file) {
    $js = $read($file);
    $ok($file . ' never writes HTML', preg_match('/innerHTML|outerHTML|insertAdjacentHTML|document\.write|eval\(/', $js) === 0);
}
$js = $read('web/public_html/assets/js/portal-suggest.js');
foreach (['role', 'combobox', 'listbox', 'option', 'aria-expanded', 'aria-activedescendant', 'aria-controls', 'aria-live', 'ArrowDown', 'ArrowUp', 'Enter', 'Escape', 'Backspace'] as $needle) {
    $ok('the suggest script handles ' . $needle, str_contains($js, $needle));
}
$ok('Enter with typed text and nothing highlighted never sends the form', preg_match("/Enter.*?else if \(typing\.value\.trim\(\) !== ''\) \{.*?preventDefault/s", $js) === 1);
$ok('unpicked typing is thrown away on leaving the box', preg_match("/'blur'.*?typing\.value = ''/s", $js) === 1);
$ok('the stored value is not rewritten at start-up', preg_match('/\n\s*writeStore\(\);\n\s*drawChips\(\);\n\s*\}\n\n\s*function start/', $js) === 0);
$idx = $read('web/_apps/settings/index.php');
$ok('every Advanced group is still written into the page (no-JS fallback)', str_contains($idx, 'data-tab="') && str_contains($idx, 'hidden>'));
$ok('the tab row is written hidden and shown by the script', preg_match('/id="settingsTabs"[^>]*\bhidden>/', $idx) === 1 && str_contains($read('web/public_html/assets/js/portal-settings-tabs.js'), 'nav.hidden = false'));
$ok('the tab links carry ?tab= so a tab can be linked', str_contains($idx, 'settings?topic=advanced&tab='));
$ok('searching shows every tab', str_contains($read('web/public_html/assets/js/portal-settings-tabs.js'), "classList.toggle('portal-settings-tabs-on', !searching())"));

// ======================================================================================
$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_/', $dbName) !== 1) {
    echo "\nB. NOT RUN — set SELFTEST_DB_NAME to a database whose name starts with selftest_ (loaded from full_schema.sql). Part A: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 2 : 1);
}
echo "\nB. Against the database\n";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$db->set_charset('utf8mb4');
const A = 970001;
const B = 970002;
$clean = static function () use ($db): void {
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    $db->query('DELETE FROM `tblVenues` WHERE `siteID` IN (970001, 970002)');
    $db->query('DELETE FROM `tblRoles` WHERE `siteID` IN (970001, 970002)');
    $db->query('DELETE FROM `tblUserSites` WHERE `siteID` IN (970001, 970002) OR `userID` BETWEEN 970100 AND 970199');
    $db->query('DELETE FROM `tblUsers` WHERE `userID` BETWEEN 970100 AND 970199');
    $db->query('DELETE FROM `tblSites` WHERE `siteID` IN (970001, 970002)');
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
};
register_shutdown_function($clean);
$clean();
foreach ([A => 'selftest-pk-a', B => 'selftest-pk-b'] as $id => $key) {
    $db->query("INSERT INTO `tblSites` (`siteID`, `siteKey`, `siteName`, `isActive`, `timezone`) VALUES ({$id}, '{$key}', 'Pickers {$id}', 1, 'Europe/London')");
}
$db->query("INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`) VALUES (970001, 'treasurer', 'Treasurer'), (970001, 'care_team', 'Care team'), (970002, 'only_b', 'Only in B')");
$db->query("INSERT INTO `tblVenues` (`siteID`, `venueName`, `countryCode`, `timezone`, `isActive`) VALUES (970001, 'Main Hall', 'GB', 'Europe/London', 1), (970001, 'Old Hall', 'GB', 'Europe/London', 0), (970002, 'B Hall', 'GB', 'Europe/London', 1)");
$venueA = (int) $db->query("SELECT `venueID` FROM `tblVenues` WHERE `siteID` = 970001 AND `venueName` = 'Main Hall'")->fetch_row()[0];
$venueB = (int) $db->query("SELECT `venueID` FROM `tblVenues` WHERE `siteID` = 970002")->fetch_row()[0];
$people = [970101 => ['Alice Anderson', A, 1, 1], 970102 => ['Alan Archer', B, 1, 1], 970103 => ['Alma Gone', A, 0, 1], 970104 => ['Alba Left', A, 1, 0]];
foreach ($people as $uid => [$name, $site, $active, $member]) {
    $db->query("INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`) VALUES ({$uid}, '{$name}', 'u{$uid}@selftest.invalid', {$active}, 0)");
    $db->query("INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`) VALUES ({$uid}, {$site}, {$member})");
}

$values = static fn (array $rows): array => array_map(static fn (array $r): string => $r['value'], $rows);
$ok('roles: only this organisation\'s, by name', $values(P::suggest($db, 'role', A, 'tre')) === ['treasurer']);
$ok('roles: another organisation\'s role is never offered', P::suggest($db, 'role', A, 'only_b') === []);
$ok('roles: empty typing lists the first few', count(P::suggest($db, 'role', A, '')) === 2);
$ok('roles: a percent sign is a letter, not a wildcard', P::suggest($db, 'role', A, '%') === []);
$ok('roles: matching is on the role\'s name too', $values(P::suggest($db, 'role', A, 'Care')) === ['care_team']);
$ok('venues: only active venues of this organisation', $values(P::suggest($db, 'venue', A, 'Hall')) === [(string) $venueA]);
$ok('people: only members of this organisation, switched on', $values(P::suggest($db, 'person', A, 'Al')) === ['970101']);
$ok('people: needs two letters', P::suggest($db, 'person', A, 'A') === []);
$one = P::suggest($db, 'person', A, 'Alice')[0] ?? [];
$ok('people: only a value and a name come back (no e-mail, no telephone)', array_keys($one) === ['value', 'label'] && $one['label'] === 'Alice Anderson');
$ok('a result list is never longer than the cap', count(P::suggest($db, 'role', A, '')) <= P::MAX_RESULTS);
$ok('an unknown kind gives nothing', P::suggest($db, 'address', A, 'x') === []);

// --- validation -----------------------------------------------------------------
$why = static fn (string $key, string $value, int $site = A): string => P::whyRefused($db, $key, $value, $site);
$ok('real roles are accepted', $why('milestones.digest_recipients', 'treasurer, Care_Team') === '');
$ok('an empty list is accepted (nobody)', $why('milestones.digest_recipients', '') === '');
$ok('a role that does not exist is refused, and named', str_contains($why('milestones.digest_recipients', 'treasurer, treasuerer'), 'treasuerer'));
$ok('another organisation\'s role is refused', $why('venues.reminder_roles', 'only_b') !== '');
$ok('a single role setting refuses an unknown role', $why('invites.default_role', 'nope') !== '');
$ok('a single role setting accepts a real one', $why('invites.default_role', 'treasurer') === '');
$ok('a real venue is accepted', $why('venues.calendar_default_venue', (string) $venueA) === '');
$ok('venue 0 means none and is accepted', $why('venues.calendar_default_venue', '0') === '');
$ok('another organisation\'s venue is refused', $why('venues.calendar_default_venue', (string) $venueB) !== '');
$ok('a venue that is not a number is refused', $why('venues.calendar_default_venue', 'Main Hall') !== '');
$ok('a setting that is not a picker is never refused here', $why('site.name', 'anything at all') === '');
$ok('the refusal is plain words, ending in what to do', str_contains($why('invites.default_role', 'nope'), 'choose from the suggestions'));
$described = P::describe($db, 'role', A, ['treasurer', 'ghost']);
$ok('a stored value that points at nothing is shown as not found', $described[0]['known'] === true && $described[0]['label'] === 'Treasurer' && $described[1]['known'] === false);
$ok('a person who has left the organisation still shows by name only inside it', P::describe($db, 'person', B, ['970101'])[0]['known'] === false);

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
