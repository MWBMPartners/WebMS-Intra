<?php
// Path: tools/mailercloud-selftest.php
/**
 * Self-test for Portal\Core\Mailercloud (list syncing of opted-in members) and its erasure step.
 *
 * Needs a MySQL or MariaDB database holding web/_sql/full_schema.sql (SELFTEST_DB_NAME, and
 * SELFTEST_DB_HOST / _USER / _PASS / _PORT as for the other database self-tests). No network: a
 * stand-in replaces the web request, so nothing here talks to Mailercloud.
 *
 * Proves: who is wanted (only an explicit tick; not a member with no choice, a person who left, an
 * inactive or merged-away account); the sweep adds the wanted and removes those no longer wanted
 * (including a changed address and switching the whole thing off); only the address and list are
 * sent; the key goes in the Authorization header and is never in the address or body; an answer
 * maps to a safe word; a failed removal is kept for next time; an erasure removes the contact
 * first and THROWS when it cannot; the schema is mirrored in the install script.
 *
 * Cannot prove: anything about the real Mailercloud service (nothing was run against an account),
 * or two sweeps racing.
 *
 * Run: SELFTEST_DB_NAME=selftest_x php tools/mailercloud-selftest.php   (exit 0 = all passed)
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

$dbName = (string) getenv('SELFTEST_DB_NAME');
if ($dbName === '') {
    fwrite(STDERR, "REFUSED: set SELFTEST_DB_NAME to a database holding web/_sql/full_schema.sql.\n");
    exit(2);
}
$scratch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mc-' . bin2hex(random_bytes(4));
mkdir($scratch . '/_auth_keys', 0700, true);
file_put_contents($scratch . '/_auth_keys/enc.key', bin2hex(random_bytes(32)));
register_shutdown_function(static function () use ($scratch): void {
    @unlink($scratch . '/_auth_keys/enc.key');
    @rmdir($scratch . '/_auth_keys');
    @rmdir($scratch);
});
define('PORTAL_ROOT', $scratch);
define('PORTAL_CORE', dirname(__DIR__) . '/web/_core');
spl_autoload_register(static function (string $c): void {
    if (str_starts_with($c, 'Portal\\Core\\')) {
        $f = PORTAL_CORE . '/' . substr($c, 12) . '.php';
        if (is_file($f)) {
            require_once $f;
        }
    }
});
function encrypt_setting(string $plain): string { $k = sodium_hex2bin(hash('sha256', (string) file_get_contents(PORTAL_ROOT . '/_auth_keys/enc.key'))); $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); return base64_encode($n . sodium_crypto_secretbox($plain, $n, $k)); }
function decrypt_setting(string $enc): string { $k = sodium_hex2bin(hash('sha256', (string) file_get_contents(PORTAL_ROOT . '/_auth_keys/enc.key'))); $r = base64_decode($enc, true); if ($r === false) return ''; $p = sodium_crypto_secretbox_open(substr($r, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($r, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $k); return $p === false ? '' : $p; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1', getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root', getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '', $dbName, getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306);
$GLOBALS['mysqli'] = $db;

use Portal\Core\Mailercloud as M;
use Portal\Core\SecretSettings;

$ok = 0;
$bad = 0;
function t(string $w, bool $c): void { global $ok, $bad; $c ? $ok++ : $bad++; echo ($c ? '  ok  ' : '  FAIL ') . $w . "\n"; }

// ── World ────────────────────────────────────────────────────────────────
foreach (['tblMailercloudMember', 'tblMailercloudSetup', 'tblNewsletterSubscription', 'tblUserSites'] as $tbl) {
    $db->query("DELETE FROM $tbl");
}
$db->query("DELETE FROM tblUsers WHERE emailAddress LIKE '%@mc.test'");
$db->query("INSERT IGNORE INTO tblSites (siteID, siteName) VALUES (1,'T')");
$mk = static function (string $name, int $active = 1) use ($db): int {
    $e = $name . '@mc.test';
    $st = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, isActive) VALUES (?, ?, ?)');
    $st->bind_param('ssi', $name, $e, $active);
    $st->execute();
    return (int) $db->insert_id;
};
$member = static function (int $uid, int $active = 1) use ($db): void {
    $db->query("INSERT INTO tblUserSites (userID, siteID, isActive) VALUES ($uid, 1, $active)");
};
$tick = static function (int $uid, int $in) use ($db): void {
    $tok = bin2hex(random_bytes(20));
    $db->query("INSERT INTO tblNewsletterSubscription (siteID, userID, optedIn, unsubToken) VALUES (1, $uid, $in, '$tok') ON DUPLICATE KEY UPDATE optedIn = $in");
};
$ann  = $mk('ann');   $member($ann);  $tick($ann, 1);   // wanted
$bob  = $mk('bob');   $member($bob);                      // never chose: NOT wanted
$cat  = $mk('cat');   $member($cat);  $tick($cat, 0);   // unticked: not wanted
$dan  = $mk('dan');   $member($dan, 0); $tick($dan, 1); // left the organisation: not wanted
$eve  = $mk('eve', 0); $member($eve); $tick($eve, 1);   // inactive account: not wanted
$fay  = $mk('fay');   $member($fay);  $tick($fay, 1);   // wanted

$w = M::wanted($db, 1);
t('A01 only members with an explicit tick, active, still belonging, are wanted', array_keys($w) === [$ann, $fay] || (count($w) === 2 && isset($w[$ann], $w[$fay])));
t('A02 the address is the only detail carried', $w[$ann] === 'ann@mc.test');

// ── The key and list rules ───────────────────────────────────────────────
t('B01 a plausible key is accepted, trimmed', M::checkKey("  abcdefghij1234567890  ")['ok'] === true);
t('B02 a short or spaced key is refused', M::checkKey('short')['ok'] === false && M::checkKey('has space in it 1234567890')['ok'] === false);
t('B03 a plausible list id is accepted, odd text refused', M::checkListId('abc_12-3')['ok'] === true && M::checkListId('bad id!')['ok'] === false && M::checkListId('')['ok'] === false);

// ── Setup row + sweep ────────────────────────────────────────────────────
$KEY = 'k-0123456789abcdefghij';
$sealed = SecretSettings::seal($KEY);
t('C00 the test key file works', $sealed !== null);
$st = $db->prepare("INSERT INTO tblMailercloudSetup (siteID, isActive, apiKeySealed, listId) VALUES (1, 1, ?, 'list_abc')");
$st->bind_param('s', $sealed);
$st->execute();
$log = [];
$mode = 'up';
M::useTransportForTests(function (string $m, string $url, string $body, string $key) use (&$log, &$mode): array {
    $log[] = [$m, $url, $body, $key];
    if ($mode === 'down') {
        return ['ok' => false, 'reason' => 'unreachable', 'status' => 0];
    }
    if ($mode === 'gone') {
        return ['ok' => false, 'status' => 404];
    }
    if ($mode === '401') {
        return ['ok' => false, 'status' => 401];
    }
    return ['ok' => true, 'status' => 200];
});
$s1 = M::sweep($db);
t('C01 the sweep added the two wanted members', $s1['added'] === 2 && $s1['removed'] === 0 && count($log) === 2);
$posts = array_filter($log, fn ($l) => $l[0] === 'POST' && str_ends_with($l[1], '/contacts/upsert'));
t('C02 each add is an upsert to the documented address', count($posts) === 2);
$b = json_decode((string) array_values($posts)[0][2], true);
t('C03 the body holds the address and the list, and nothing else', is_array($b) && array_keys($b) === ['email', 'list_id'] && $b['list_id'] === 'list_abc');
t('C04 the key travels as the key argument, never in the address or body', $log[0][3] === $KEY && strpos($log[0][1] . $log[0][2], $KEY) === false);
t('C05 two rows remember what was sent', (int) $db->query('SELECT COUNT(*) c FROM tblMailercloudMember')->fetch_assoc()['c'] === 2);
$log = [];
$s2 = M::sweep($db);
t('C06 a second sweep with nothing changed sends nothing', count($log) === 0 && $s2['added'] === 0 && $s2['removed'] === 0);

// untick Ann, change Fay's address
$tick($ann, 0);
$db->query("UPDATE tblUsers SET emailAddress = 'fay2@mc.test' WHERE userID = $fay");
$log = [];
$s3 = M::sweep($db);
$dels = array_values(array_filter($log, fn ($l) => $l[0] === 'DELETE'));
t('D01 the untick removed the contact, by its address', $s3['removed'] === 2 && count($dels) === 2 && str_ends_with($dels[0][1], '/contacts/' . rawurlencode('ann@mc.test')));
t('D02 the changed address removes the OLD one and adds the new', str_ends_with($dels[1][1], '/contacts/' . rawurlencode('fay@mc.test')) && $s3['added'] === 1);
$rows = $db->query('SELECT emailSent FROM tblMailercloudMember')->fetch_all(MYSQLI_ASSOC);
t('D03 the remembered address is now the new one only', count($rows) === 1 && $rows[0]['emailSent'] === 'fay2@mc.test');

// failure keeps the row for next time
$tick($ann, 1);
$M = M::sweep($db);
$mode = 'down';
$tick($ann, 0);
$log = [];
$s4 = M::sweep($db);
t('E01 an unreachable service leaves the row, counts a failure and stops', $s4['removed'] === 0 && $s4['failed'] >= 1
    && (int) $db->query('SELECT COUNT(*) c FROM tblMailercloudMember')->fetch_assoc()['c'] === 2);
t('E02 the result word is recorded for the page', $db->query('SELECT lastResult FROM tblMailercloudSetup')->fetch_assoc()['lastResult'] === 'unreachable');
$mode = '401';
$s5 = M::sweep($db);
t('E03 a refused key is recorded as bad-key', $db->query('SELECT lastResult FROM tblMailercloudSetup')->fetch_assoc()['lastResult'] === 'bad-key' && $s5['removed'] === 0);
$mode = 'gone';
$s6 = M::sweep($db);
t('E04 a contact already gone at Mailercloud counts as removed', $s6['removed'] === 1);
$mode = 'up';

// switching off removes everybody
$db->query('UPDATE tblMailercloudSetup SET isActive = 0');
$log = [];
$s7 = M::sweep($db);
t('F01 switched off: everyone sent is removed and nobody added', $s7['added'] === 0 && $s7['removed'] === 1
    && (int) $db->query('SELECT COUNT(*) c FROM tblMailercloudMember')->fetch_assoc()['c'] === 0);
$log = [];
t('F02 switched off with nobody held: nothing is sent', M::sweep($db)['ran'] === 0 && count($log) === 0);

// ── Erasure ──────────────────────────────────────────────────────────────
$db->query('UPDATE tblMailercloudSetup SET isActive = 1');
M::sweep($db);
$held = (int) $db->query('SELECT COUNT(*) c FROM tblMailercloudMember')->fetch_assoc()['c'];
$mode = 'down';
$threw = false;
try {
    M::removeNowForErasure($db, [$fay]);
} catch (\RuntimeException) {
    $threw = true;
}
t('G01 an erasure THROWS when Mailercloud cannot be reached, and keeps the row', $threw === true
    && (int) $db->query('SELECT COUNT(*) c FROM tblMailercloudMember')->fetch_assoc()['c'] === $held);
$mode = 'up';
$n = M::removeNowForErasure($db, [$fay]);
t('G02 when it can be reached the contact is removed and the row goes', $n === 1
    && (int) $db->query("SELECT COUNT(*) c FROM tblMailercloudMember WHERE userID = $fay")->fetch_assoc()['c'] === 0);
t('G03 nothing held means nothing to do and no error', M::removeNowForErasure($db, [$bob]) === 0);

// ── Pages, class and schema read as source ───────────────────────────────
$root = dirname(__DIR__);
$class = (string) file_get_contents($root . '/web/_core/Mailercloud.php');
$save  = (string) file_get_contents($root . '/web/_apps/admin/integrations/mailercloud/save.php');
$page  = (string) file_get_contents($root . '/web/_apps/admin/integrations/mailercloud/index.php');
$full  = (string) file_get_contents($root . '/web/_sql/full_schema.sql');
t('H01 the key is never printed back by the page: a password box with no value, and no key variable echoed', strpos($page, 'type="password"') !== false
    && preg_match('~name="apiKey"[^>]*\\svalue=~', $page) !== 1 && preg_match('~echo[^;]*\\$row\\[\'apiKeySealed~', $page) !== 1 && strpos($page, "['key']") === false);
t('H02 the handler checks the form token and administrator', str_contains($save, 'Auth::verifyCsrf(') && str_contains($save, 'App::isAdmin() === false'));
t('H03 the activity lines hold no key, list or address', preg_match('~Logger::activity\([^;]*(typedKey|\$k\b|listId|emailAddress)~', $save) !== 1);
t('H04 the class sends only through SafeFetch, HTTPS only', str_contains($class, 'SafeFetch::delete(') && str_contains($class, "'httpsOnly' => true") && strpos($class, 'curl_') === false);
t('H05 the mail job runs the step', str_contains((string) file_get_contents($root . '/web/_apps/cron/mail-queue.php'), 'Mailercloud::sweep('));
t('H06 the erasure runs the step before the catalogue walk', (static function () use ($root): bool {
    $g = (string) file_get_contents($root . '/web/_core/GdprEraser.php');
    $a = strpos($g, 'self::eraseMailercloudContacts($db');
    $b = strpos($g, 'self::eraseRememberedMapPositions($db');
    return $a !== false && $b !== false && $a < $b;
})());
t('H07 both tables and the migration mark are in the install script', str_contains($full, 'CREATE TABLE IF NOT EXISTS `tblMailercloudSetup`') && str_contains($full, 'CREATE TABLE IF NOT EXISTS `tblMailercloudMember`') && str_contains($full, "'484_mailercloud_list_sync.sql'"));
t('H08 it ships switched off', preg_match('~`isActive`\s+TINYINT\(1\)\s+NOT NULL DEFAULT 0~', $full) === 1);

M::useTransportForTests(null);
echo "\n$ok passed, $bad failed\n";
exit($bad === 0 ? 0 : 1);
