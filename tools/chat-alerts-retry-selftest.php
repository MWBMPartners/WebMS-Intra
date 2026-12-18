<?php
// Path: tools/chat-alerts-retry-selftest.php
/**
 * Self-test for the chat alerts retry queue (ChatAlerts::retryDue and the notice kept for another try).
 * Needs a MySQL or MariaDB database holding web/_sql/full_schema.sql (SELFTEST_DB_NAME, and
 * SELFTEST_DB_HOST / _USER / _PASS / _PORT as for the other database self-tests). No network: the
 * chat service is stood in for by a function (ChatAlerts::useTransportForTests).
 *
 * What it proves: a notice is kept with a fixed kind word only; nothing is retried before its time;
 * a failed retry waits longer (about 120 s after the second try); an immediate second sweep does not
 * send it twice (the claim); a delivery clears it and records "sent"; it is dropped after the last
 * try, when the channel no longer chooses it, when it is over a day old and when the failure is a
 * rejection; removing a channel removes its waiting notices.
 *
 * What it CANNOT prove: two sweeps running at the same moment (one worker here), or a real Teams,
 * Slack or Google Chat channel.
 *
 * Run: SELFTEST_DB_NAME=... php tools/chat-alerts-retry-selftest.php   (exit 0 = all passed)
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
$scratch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'chat-retry-' . bin2hex(random_bytes(4));
mkdir($scratch . '/_auth_keys', 0700, true);
file_put_contents($scratch . '/_auth_keys/enc.key', bin2hex(random_bytes(32)));
register_shutdown_function(static function () use ($scratch): void {
    @unlink($scratch . '/_auth_keys/enc.key');
    @rmdir($scratch . '/_auth_keys');
    @rmdir($scratch);
});
define('PORTAL_ROOT', $scratch);
define('PORTAL_CORE', dirname(__DIR__) . '/web/_core');
spl_autoload_register(static function (string $c): void { if (str_starts_with($c, 'Portal\\Core\\')) { $f = PORTAL_CORE . '/' . substr($c, 12) . '.php'; if (is_file($f)) require_once $f; } });
function encrypt_setting(string $plain): string { $k = sodium_hex2bin(hash('sha256', (string) file_get_contents(PORTAL_ROOT . '/_auth_keys/enc.key'))); $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); return base64_encode($n . sodium_crypto_secretbox($plain, $n, $k)); }
function decrypt_setting(string $enc): string { $k = sodium_hex2bin(hash('sha256', (string) file_get_contents(PORTAL_ROOT . '/_auth_keys/enc.key'))); $r = base64_decode($enc, true); if ($r === false) return ''; $p = sodium_crypto_secretbox_open(substr($r, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($r, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $k); return $p === false ? '' : $p; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1', getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root', getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '', $dbName, getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306);
$GLOBALS['mysqli'] = $db;
use Portal\Core\ChatAlerts; use Portal\Core\SecretSettings;
$ok = 0; $bad = 0;
function t(string $w, bool $c): void { global $ok, $bad; $c ? $ok++ : $bad++; echo ($c ? '  ok  ' : '  FAIL ') . $w . "\n"; }
$db->query("INSERT IGNORE INTO tblSites (siteID, siteName) VALUES (1,'T')");
$sealed = SecretSettings::seal('https://hooks.slack.com/services/T000/B000/XXXX');
t('seal works with the test key', $sealed !== null);
$st = $db->prepare("INSERT INTO tblChatAlertChannel (siteID, channelLabel, service, webhookSealed, eventKeys) VALUES (1,'c','slack',?,'rota.changed,urgent.text')");
$st->bind_param('s', $sealed); $st->execute(); $cid = $db->insert_id;
// App switch: make isEnabledForSite true
$db->query("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL,'chatAlerts.enabled','1','0',0) ON DUPLICATE KEY UPDATE settingValue='1'");
// direct keep + sweep with a failing transport
$calls = 0; $mode = 'down';
ChatAlerts::useTransportForTests(function ($u, $b, $h) use (&$calls, &$mode) { $calls++; return $mode === 'down' ? ['ok' => false, 'reason' => 'unreachable'] : ['ok' => true]; });
$m = new ReflectionMethod(ChatAlerts::class, 'keepForRetry');
$m->invoke(null, $db, $cid, 'rota.changed', ['kind' => 'swapped', 'name' => 'Alice']);
$row = $db->query("SELECT * FROM tblChatAlertRetry")->fetch_assoc();
t('a retry row is kept with the fixed kind only', $row !== null && $row['kindWord'] === 'swapped' && $row['attemptCount'] == 1);
t('a stray key (name) is not stored anywhere', strpos(json_encode($row), 'Alice') === false);
t('not due yet: sweep checks nothing', ChatAlerts::retryDue($db)['checked'] === 0);
$db->query("UPDATE tblChatAlertRetry SET nextRetryAt = UTC_TIMESTAMP() - INTERVAL 1 SECOND");
$r = ChatAlerts::retryDue($db);
t('due + service down: retried later', $r['checked'] === 1 && $r['retryLater'] === 1 && $calls === 1);
$row = $db->query("SELECT *, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), nextRetryAt) AS w FROM tblChatAlertRetry")->fetch_assoc();
t('attempt 2 and about 120 s wait', (int) $row['attemptCount'] === 2 && (int) $row['w'] > 100 && (int) $row['w'] <= 120);
t('claimed/pushed out: an immediate second sweep does nothing', ChatAlerts::retryDue($db)['checked'] === 0);
$db->query("UPDATE tblChatAlertRetry SET nextRetryAt = UTC_TIMESTAMP() - INTERVAL 1 SECOND");
$mode = 'up'; $r = ChatAlerts::retryDue($db);
t('service back: delivered and the row is gone', $r['delivered'] === 1 && (int) $db->query("SELECT COUNT(*) c FROM tblChatAlertRetry")->fetch_assoc()['c'] === 0);
t('result word recorded as sent', $db->query("SELECT lastResult FROM tblChatAlertChannel WHERE channelID=$cid")->fetch_assoc()['lastResult'] === 'sent');
// give up after MAX_ATTEMPTS
$mode = 'down';
$db->query("INSERT INTO tblChatAlertRetry (channelID,eventKey,attemptCount,nextRetryAt) VALUES ($cid,'urgent.text'," . ChatAlerts::MAX_ATTEMPTS . ",UTC_TIMESTAMP() - INTERVAL 1 SECOND)");
$r = ChatAlerts::retryDue($db);
t('past the last try: dropped', $r['dropped'] === 1 && (int) $db->query("SELECT COUNT(*) c FROM tblChatAlertRetry")->fetch_assoc()['c'] === 0);
// channel no longer wants it
$db->query("INSERT INTO tblChatAlertRetry (channelID,eventKey,nextRetryAt) VALUES ($cid,'expense.waiting',UTC_TIMESTAMP() - INTERVAL 1 SECOND)");
$calls = 0; $r = ChatAlerts::retryDue($db);
t('a notice the channel no longer chooses is dropped unsent', $r['dropped'] === 1 && $calls === 0);
// old rows
$db->query("INSERT INTO tblChatAlertRetry (channelID,eventKey,nextRetryAt,createdAt) VALUES ($cid,'rota.changed',UTC_TIMESTAMP() + INTERVAL 1 HOUR, UTC_TIMESTAMP() - INTERVAL 2 DAY)");
$r = ChatAlerts::retryDue($db);
t('a notice over a day old is dropped', $r['dropped'] === 1);
// non-retryable
$db->query("INSERT INTO tblChatAlertRetry (channelID,eventKey,nextRetryAt) VALUES ($cid,'rota.changed',UTC_TIMESTAMP() - INTERVAL 1 SECOND)");
ChatAlerts::useTransportForTests(fn () => ['ok' => false, 'reason' => 'http-status']);
$r = ChatAlerts::retryDue($db);
t('a rejection is not retried', $r['dropped'] === 1 && $r['retryLater'] === 0);
// cascade on channel delete
$db->query("INSERT INTO tblChatAlertRetry (channelID,eventKey,nextRetryAt) VALUES ($cid,'rota.changed',UTC_TIMESTAMP())");
$db->query("DELETE FROM tblChatAlertChannel WHERE channelID=$cid");
t('removing a channel removes its waiting notices', (int) $db->query("SELECT COUNT(*) c FROM tblChatAlertRetry")->fetch_assoc()['c'] === 0);
echo "\n$ok passed, $bad failed\n";
exit($bad === 0 ? 0 : 1);
