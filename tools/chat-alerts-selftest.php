<?php
// Path: tools/chat-alerts-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Chat alerts: what posts, where, and what never does 💬🧪
 * -----------------------------------------------------------------------------
 * `Portal\Core\ChatAlerts` posts a short note in an organisation's Microsoft
 * Teams, Slack or Google Chat channel. This proves, against a REAL database
 * and a stand-in for the three companies (`tools/https-standin.php --direct`,
 * which answers real TLS with a certificate this run made, so certificate
 * checking stays ON in the portal):
 *
 *   A. WHICH ADDRESSES ARE ACCEPTED. Only https, only the three companies'
 *      host names, standard port, no user name or password; look-alike names
 *      (`hooks.slack.com.evil.example`, `evilhooks.slack.com`), a bare
 *      `logic.azure.com`, an address on this machine and an empty box are
 *      refused, and no refusal quotes what was typed.
 *   B. WHAT IS SENT. Each company's body shape; Slack's markup characters
 *      escaped; control characters and over-long words cleaned.
 *   C. THE ADDRESS IS A SECRET. Stored in the organisation's own row with the
 *      secret mark and encrypted (the stored text is not the address); read
 *      back for that organisation only; the INSTALLATION's row is never read;
 *      one organisation never sees another's; a row the key cannot open, or
 *      holding something that is not a chat address, sends nothing; the
 *      general settings editor is locked for both keys.
 *   D. SENDING AND TRYING AGAIN, through the stand-in: delivered; a failure is
 *      queued with backoff and tried again by `retryDue()`; six failures are
 *      dead; a removed address ends the queue; finished rows are deleted after
 *      30 days and not before; the test button says what happened in words.
 *   E. NOTHING LEAKS. A distinctive part of the address is searched for in
 *      every column of every table this feature writes, in the activity log,
 *      the error log, PHP's error log, every answer the class gives and every
 *      flash message the save page can set. It must be found NOWHERE.
 *   F. WHAT POSTS, AND WHAT NEVER DOES. The three kinds post only when ticked;
 *      an urgent announcement is the urgent kind; a future-scheduled or
 *      unpublished announcement posts nothing; an announcement carries its
 *      title and never its words; a rota note carries the role and the day and
 *      no name; only the kinds `Sms::NEVER_HELD` names count as urgent texts;
 *      every name in `ChatAlerts::NEVER` is refused, none is a kind, and the
 *      source of each matching app never mentions the class.
 *   G. WIRING. The scheduled retry job sweeps the queue; the call sites are
 *      where they must be.
 *
 * WHAT IT CANNOT PROVE: that Microsoft, Slack or Google accept the body (the
 * stand-in says what a test tells it to; the shapes are the documented ones),
 * and nothing here reaches a real outside service.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_chatalerts [SELFTEST_DB_PASS=…] [SELFTEST_DB_PORT=…] \
 *         php tools/chat-alerts-selftest.php
 *         The database must already hold `web/_sql/full_schema.sql`. Needs the
 *         curl, openssl and sodium extensions and `proc_open()`. It REFUSES
 *         (exit 2) rather than skipping, because a skipped test reads exactly
 *         like a passing one.
 *
 * WHAT IT CHANGES, AND PUTS BACK. An organisation numbered 961701, settings
 * rows for it and for organisation 1, the queue rows and the activity rows it
 * writes, and made-up announcements and rota rows, all removed at the end.
 *
 * Exit:   0 only when every check ran and passed; 1 otherwise; 2 when it refused.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const CA_OTHER_SITE = 961701;
/** A made-up part of an address that must be found NOWHERE once saved. */
const CA_TOKEN = 'ZZsecretTokenQ7x2';

$root    = dirname(__DIR__);
$refuse  = static function (string $why): never {
    fwrite(STDERR, "REFUSED: {$why}\n");
    exit(2);
};
$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    $refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}').");
}
foreach (['curl', 'openssl', 'sodium', 'mysqli'] as $ext) {
    if (extension_loaded($ext) === false) {
        $refuse("the {$ext} extension is not loaded.");
    }
}
if (function_exists('proc_open') === false) {
    $refuse('proc_open() is not available.');
}

// 🔁 TWO PROCESSES. PHP reads `openssl.cafile` when it STARTS (ini_set cannot change it), and the
//    portal must trust only this run's stand-in authority. So this script starts the stand-in, then
//    runs ITSELF again with the trust file given on the command line; the second run is the test.
if (getenv('CA_CHILD_SCRATCH') === false) {
    $parentScratch = (sys_get_temp_dir() ?: '.') . DIRECTORY_SEPARATOR . 'chat-alerts-selftest-' . bin2hex(random_bytes(4));
    if (@mkdir($parentScratch, 0700, true) === false) {
        $refuse('a scratch folder could not be made.');
    }
    require_once $root . '/tools/https-standin-client.php';
    $names = ['hooks.slack.com', 'chat.googleapis.com', 'prod-12.westeurope.logic.azure.com'];
    $standin = httpsStandinStart($parentScratch . DIRECTORY_SEPARATOR . 'standin', $names, [], $refuse, true);
    $env = getenv();
    $env['CA_CHILD_SCRATCH'] = $parentScratch;
    $env['CA_STANDIN_PORT']  = (string) $standin['port'];
    $env['CA_STANDIN_NAMES'] = implode(',', $names);
    $args = array_merge([PHP_BINARY], httpsStandinServerArgs($standin), [__FILE__]);
    $proc = proc_open($args, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $env);
    $code = is_resource($proc) === true ? proc_close($proc) : 2;
    httpsStandinStop($standin);
    exec('rm -rf ' . escapeshellarg($parentScratch));
    exit($code);
}

mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = @new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
if ($mysqli->connect_errno !== 0) {
    $refuse("could not reach {$dbName}.");
}
$mysqli->set_charset('utf8mb4');

$pass = 0;
$fail = 0;
$ran  = 0;
function ca_check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail, $ran;
    $ran++;
    if ($ok === true) {
        $pass++;
        echo '  ✓ ' . $what . "\n";

        return;
    }
    $fail++;
    echo '  ✗ ' . $what . ($detail === '' ? '' : '  —  ' . $detail) . "\n";
}
function ca_head(string $text): void
{
    echo "\n" . $text . "\n";
}

// 🔑 The portal's own key file, in a scratch folder: PORTAL_ROOT is read by SecretSettings.
$scratch = (string) getenv('CA_CHILD_SCRATCH');
mkdir($scratch . DIRECTORY_SEPARATOR . '_auth_keys', 0700, true);
$keyText = bin2hex(random_bytes(32));
file_put_contents($scratch . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . 'enc.key', $keyText);
define('PORTAL_ROOT', $scratch);
define('PORTAL_CORE', $root . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core');
define('PORTAL_PRODUCT_NAME_DEFAULT', 'WebMS Intra');

/** Encrypt the way the portal's encrypt_setting() does, with this run's key. */
function encrypt_setting(string $plain): string
{
    global $keyText;
    $key   = sodium_hex2bin(hash('sha256', $keyText));
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

    return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
}

$core = $root . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
foreach (['SecretSettings', 'InstallationSettings', 'App', 'Site', 'Logger', 'SafeFetch', 'Sms', 'PortalAddress', 'ChatAlerts'] as $class) {
    require_once $core . $class . '.php';
}
require_once $root . '/tools/https-standin-client.php';

use Portal\Core\App;
use Portal\Core\ChatAlerts;
use Portal\Core\SafeFetch;

App::init($mysqli, []);

// 🧹 The state this run owns, put back at the end and on the way out.
$errorLog = $scratch . DIRECTORY_SEPARATOR . 'php-errors.log';
ini_set('log_errors', '1');
ini_set('error_log', $errorLog);
$cleanup = static function () use ($mysqli): void {
    $mysqli->query("DELETE FROM tblSettings WHERE settingKey IN ('chatAlerts.address','chatAlerts.events')");
    $mysqli->query('DELETE FROM tblChatAlerts');
    $mysqli->query("DELETE FROM tblAnnouncements WHERE slug LIKE 'ca-selftest-%'");
    $mysqli->query("DELETE FROM tblRotaRoleType WHERE name LIKE 'CA selftest %'");
    $mysqli->query('DELETE FROM tblSites WHERE siteID = ' . CA_OTHER_SITE);
    $mysqli->query("DELETE FROM tblActivityLogs WHERE activityType LIKE 'ChatAlerts%'");
    // The scratch folder and the stand-in belong to the first run, which removes them.
};
register_shutdown_function($cleanup);
$cleanup();
$mysqli->query("INSERT INTO tblSites (siteID, siteName, siteKey) VALUES (" . CA_OTHER_SITE . ", 'Chat alerts test org', 'ca-selftest')");

// 🎭 The three companies, as one stand-in that answers a direct connection.
$names   = explode(',', (string) getenv('CA_STANDIN_NAMES'));
$standin = ['proc' => null, 'pipe' => null, 'dir' => $scratch . DIRECTORY_SEPARATOR . 'standin', 'port' => (int) getenv('CA_STANDIN_PORT'),
            'bundle' => $scratch . DIRECTORY_SEPARATOR . 'standin' . DIRECTORY_SEPARATOR . 'trusted.pem'];
$say     = static function (int $status, string $name = '') use (&$standin, $names): void {
    $answers = [];
    foreach ($names as $n) {
        $answers[$n] = [['path' => '/', 'status' => $status, 'body' => 'ok']];
    }
    httpsStandinAnswers($standin, $answers);
};
$drop = static function () use (&$standin, $names): void {
    $answers = [];
    foreach ($names as $n) {
        $answers[$n] = [['path' => '/', 'drop' => true]];
    }
    httpsStandinAnswers($standin, $answers);
};
// 🧭 The three names mean the stand-in's port; certificate checking stays on.
$point = static function () use ($standin, $names): void {
    $map = [];
    foreach ($names as $n) {
        $map[$n] = ['ips' => ['127.0.0.1'], 'port' => (int) $standin['port']];
    }
    SafeFetch::$testResolverOverride = $map;
};
ca_check('0 the trust file given at start-up is this run\'s own (nothing else is trusted)', ini_get('openssl.cafile') === $standin['bundle'] && ini_get('curl.cainfo') === $standin['bundle']);
$point();
$say(200);

$slackUrl  = 'https://hooks.slack.com/services/T000/B000/' . CA_TOKEN;
$googleUrl = 'https://chat.googleapis.com/v1/spaces/AAAA/messages?key=k&token=' . CA_TOKEN;
$teamsUrl  = 'https://prod-12.westeurope.logic.azure.com:443/workflows/abc/triggers/manual/paths/invoke?sig=' . CA_TOKEN;

/** All of one table's rows as one searchable string. */
$dump = static function (string $sql) use ($mysqli): string {
    $out = '';
    $res = $mysqli->query($sql);
    if ($res === false) {
        // A search that cannot run would find nothing and pass: refuse instead.
        fwrite(STDERR, 'REFUSED: a search could not run (' . $mysqli->error . "): {$sql}\n");
        exit(2);
    }
    while (($row = $res->fetch_assoc()) !== null) {
        $out .= json_encode($row) . "\n";
    }

    return $out;
};
$one = static function (string $sql) use ($mysqli): ?array {
    $res = $mysqli->query($sql);

    return $res === false ? null : ($res->fetch_assoc() ?: null);
};
$alerts = static fn (): int => (int) ($one('SELECT COUNT(*) c FROM tblChatAlerts')['c'] ?? -1);

// ============================================================================
ca_head('A. Which addresses are accepted');
// ============================================================================
foreach ([
    'slack'      => [$slackUrl, ChatAlerts::SLACK],
    'google chat' => [$googleUrl, ChatAlerts::GOOGLECHAT],
    'teams (workflows, port 443 written out)' => [$teamsUrl, ChatAlerts::TEAMS],
    'teams (power platform)' => ['https://abc.12.environment.api.powerplatform.com/powerautomate/automations/direct/workflows/x/triggers/manual/paths/invoke?sig=q', ChatAlerts::TEAMS],
    'teams (older office 365 connector)' => ['https://contoso.webhook.office.com/webhookb2/abc/IncomingWebhook/def/ghi', ChatAlerts::TEAMS],
] as $label => [$url, $want]) {
    ca_check("A1 $label: the company is recognised from the host", ChatAlerts::providerFor($url) === $want, (string) ChatAlerts::providerFor($url));
}
$SF = SafeFetch::class;
$SF::$testResolverOverride = array_merge($SF::$testResolverOverride ?? [], [
    'abc.12.environment.api.powerplatform.com' => ['ips' => ['127.0.0.1']],
    'contoso.webhook.office.com'              => ['ips' => ['127.0.0.1']],
]);
foreach ([$slackUrl, $googleUrl, $teamsUrl] as $url) {
    $r = ChatAlerts::checkAddress($url);
    ca_check('A2 a good address is saved in the standard spelling', $r['error'] === '' && str_starts_with($r['url'], 'https://') && $r['provider'] !== '', $r['error']);
}
ca_check('A2b the written-out :443 is dropped from the saved spelling', str_contains(ChatAlerts::checkAddress($teamsUrl)['url'], ':443') === false);
foreach ([
    'http, not https'                        => 'http://hooks.slack.com/services/a/b/c',
    'a look-alike ending'                    => 'https://hooks.slack.com.evil.example/services/a/b/c',
    'a look-alike beginning'                 => 'https://evilhooks.slack.com/services/a/b/c',
    'a bare azure name with no subdomain'    => 'https://logic.azure.com/workflows/a',
    'another company'                        => 'https://example.org/hook',
    'this machine'                           => 'https://127.0.0.1/services/a/b/c',
    'a user name and password'               => 'https://user:pw@hooks.slack.com/services/a/b/c',
    'an unusual port'                        => 'https://hooks.slack.com:8443/services/a/b/c',
    'a scheme that is not web'               => 'ftp://hooks.slack.com/services/a/b/c',
    'empty'                                  => '',
] as $label => $url) {
    $r = ChatAlerts::checkAddress($url);
    ca_check("A3 refused: $label", $r['error'] !== '' && $r['url'] === '', $r['url']);
    ca_check("A3b the refusal for '$label' quotes nothing that was typed", $url === '' || str_contains($r['error'], 'hooks.slack') === false && str_contains($r['error'], '127.0.0.1') === false && str_contains($r['error'], 'example') === false);
}

// ============================================================================
ca_head('B. What is sent');
// ============================================================================
$slack = ChatAlerts::payloadFor(ChatAlerts::SLACK, 'Fish & <chips>', 'a > b', 'https://portal.example/x');
ca_check('B1 Slack: one text, bold title, markup characters escaped, a link', array_keys($slack) === ['text']
    && str_contains($slack['text'], '*Fish &amp; &lt;chips&gt;*') && str_contains($slack['text'], 'a &gt; b') && str_contains($slack['text'], '<https://portal.example/x|'));
$google = ChatAlerts::payloadFor(ChatAlerts::GOOGLECHAT, 'Title', 'Words', 'https://portal.example/x');
ca_check('B2 Google Chat: one text with title, words and link', array_keys($google) === ['text'] && str_contains($google['text'], "*Title*\nWords\nhttps://portal.example/x"));
$teams = ChatAlerts::payloadFor(ChatAlerts::TEAMS, 'Title', 'Words', 'https://portal.example/x');
$card  = $teams['attachments'][0]['content'] ?? [];
ca_check('B3 Teams: a message holding one adaptive card with the words and an open-link action',
    ($teams['type'] ?? '') === 'message' && ($teams['attachments'][0]['contentType'] ?? '') === 'application/vnd.microsoft.card.adaptive'
    && ($card['type'] ?? '') === 'AdaptiveCard' && ($card['body'][0]['text'] ?? '') === 'Title' && ($card['body'][1]['text'] ?? '') === 'Words'
    && ($card['actions'][0]['url'] ?? '') === 'https://portal.example/x');
ca_check('B4 no link, no action; no words, no second block', ChatAlerts::payloadFor(ChatAlerts::TEAMS, 'T', '', '')['attachments'][0]['content'] === ['type' => 'AdaptiveCard', 'version' => '1.4', 'body' => [['type' => 'TextBlock', 'text' => 'T', 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true]]]);
ca_check('B5 control characters are removed and white space is one space', ChatAlerts::clean("a\x00b\x07 c\r\n\td", 50) === 'ab c d');
ca_check('B6 the length is capped with an ellipsis', mb_strlen(ChatAlerts::clean(str_repeat('é', 500), 200)) === 200 && str_ends_with(ChatAlerts::clean(str_repeat('é', 500), 200), '…'));
ca_check('B7 text that is not valid UTF-8 does not break the JSON body', json_encode(ChatAlerts::payloadFor(ChatAlerts::SLACK, ChatAlerts::clean("bad \xC3\x28 text", 50), '', '')) !== false);

// ============================================================================
ca_head('C. The address is a secret');
// ============================================================================
$saved = ChatAlerts::save($mysqli, 1, $slackUrl, [ChatAlerts::KIND_ANNOUNCEMENTS, 'prayer_requests', 'nonsense'], null);
ca_check('C1 a good address and choices are saved', $saved['saved'] === true, $saved['message']);
$row = $one("SELECT settingValue, isSensitive FROM tblSettings WHERE siteID = 1 AND settingKey = 'chatAlerts.address'");
ca_check('C2 the stored text carries the secret mark', $row !== null && (int) $row['isSensitive'] === 1);
ca_check('C3 the stored text is NOT the address, nor holds any part of it', $row !== null && str_contains((string) $row['settingValue'], CA_TOKEN) === false && str_contains((string) $row['settingValue'], 'slack') === false && Portal\Core\SecretSettings::looksEncrypted((string) $row['settingValue']) === true);
$cfg = ChatAlerts::settingsFor($mysqli, 1);
ca_check('C4 it reads back for that organisation, with its company', $cfg['address'] === ChatAlerts::checkAddress($slackUrl)['url'] && $cfg['provider'] === ChatAlerts::SLACK && $cfg['readable'] === true);
ca_check('C5 only the real kinds were stored; unknown and never-allowed names were dropped', $cfg['events'] === [ChatAlerts::KIND_ANNOUNCEMENTS], implode(',', $cfg['events']));
$other = ChatAlerts::settingsFor($mysqli, CA_OTHER_SITE);
ca_check('C6 another organisation sees nothing of it', $other['isSet'] === false && $other['address'] === '' && $other['events'] === []);
$mysqli->query("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'chatAlerts.address', '" . $mysqli->real_escape_string(encrypt_setting($googleUrl)) . "', '', 1), (NULL, 'chatAlerts.events', 'announcements,urgent_alerts,rota_changes', '', 0)");
$other = ChatAlerts::settingsFor($mysqli, CA_OTHER_SITE);
ca_check('C7 the INSTALLATION-wide row is never read for an organisation', $other['isSet'] === false && $other['address'] === '' && $other['events'] === []);
ca_check('C7b ...and posts nothing for it', ChatAlerts::emit(ChatAlerts::KIND_ANNOUNCEMENTS, 'x', '', '', CA_OTHER_SITE) === false);
$mysqli->query('DELETE FROM tblSettings WHERE siteID IS NULL');
$kept = ChatAlerts::save($mysqli, 1, null, [ChatAlerts::KIND_ANNOUNCEMENTS, ChatAlerts::KIND_ROTA], null);
ca_check('C8 a blank box keeps the address and changes the choices', $kept['saved'] === true && ChatAlerts::settingsFor($mysqli, 1)['address'] === $cfg['address'] && ChatAlerts::settingsFor($mysqli, 1)['events'] === [ChatAlerts::KIND_ANNOUNCEMENTS, ChatAlerts::KIND_ROTA]);
$bad = ChatAlerts::save($mysqli, CA_OTHER_SITE, null, [ChatAlerts::KIND_ROTA], null);
ca_check('C9 choosing things to post with no address saved is refused and stores nothing', $bad['saved'] === false && ChatAlerts::settingsFor($mysqli, CA_OTHER_SITE)['events'] === []);
$bad = ChatAlerts::save($mysqli, CA_OTHER_SITE, 'https://example.org/not-a-chat', [ChatAlerts::KIND_ROTA], null);
ca_check('C10 a bad address is refused and nothing is stored', $bad['saved'] === false && ChatAlerts::settingsFor($mysqli, CA_OTHER_SITE)['isSet'] === false);
// A row the key cannot open, and a row holding something that is not a chat address.
$wrongKey = base64_encode(random_bytes(60));
$mysqli->query("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (" . CA_OTHER_SITE . ", 'chatAlerts.address', '$wrongKey', '', 1), (" . CA_OTHER_SITE . ", 'chatAlerts.events', 'announcements', '', 0)");
$o = ChatAlerts::settingsFor($mysqli, CA_OTHER_SITE);
ca_check('C11 a row this installation\'s key cannot open is "set but cannot be read"', $o['isSet'] === true && $o['readable'] === false && $o['address'] === '');
ca_check('C11b ...it posts nothing', ChatAlerts::emit(ChatAlerts::KIND_ANNOUNCEMENTS, 'x', '', '', CA_OTHER_SITE) === false && $alerts() === 0);
$t = ChatAlerts::sendTest($mysqli, CA_OTHER_SITE, null);
ca_check('C11c ...and the test button says so in words', $t['ok'] === false && str_contains($t['message'], 'cannot be read'));
$mysqli->query("UPDATE tblSettings SET settingValue = '" . $mysqli->real_escape_string(encrypt_setting('https://127.0.0.1/internal')) . "' WHERE siteID = " . CA_OTHER_SITE . " AND settingKey = 'chatAlerts.address'");
$o = ChatAlerts::settingsFor($mysqli, CA_OTHER_SITE);
ca_check('C12 an address written by hand that is not a chat company\'s is not used', $o['address'] === '' && $o['readable'] === false);
ca_check('C12b ...nothing is sent to it', ChatAlerts::emit(ChatAlerts::KIND_ANNOUNCEMENTS, 'x', '', '', CA_OTHER_SITE) === false && count(httpsStandinRequests($standin)) === 0);
$mysqli->query('DELETE FROM tblSettings WHERE siteID = ' . CA_OTHER_SITE);
ca_check('C13 the general settings editor is locked for both keys, in any capitals', ChatAlerts::lockedInGeneralEditor('chatAlerts.address') && ChatAlerts::lockedInGeneralEditor(' CHATALERTS.EVENTS ') && ChatAlerts::lockedInGeneralEditor('chatAlerts.other') === false);

// ============================================================================
ca_head('D. Sending and trying again');
// ============================================================================
$say(200);
httpsStandinRequests($standin);
ca_check('D1 a ticked kind is queued and sent', ChatAlerts::emit(ChatAlerts::KIND_ANNOUNCEMENTS, 'New announcement: Harvest', '', 'https://portal.example/a', 1) === true);
$r = $one('SELECT * FROM tblChatAlerts ORDER BY alertID DESC LIMIT 1');
$reqs = httpsStandinRequests($standin);
ca_check('D2 it arrived at the right company, once, as a POST over verified TLS', count($reqs) === 1 && $reqs[0]['host'] === 'hooks.slack.com' && $reqs[0]['method'] === 'POST' && $reqs[0]['status'] === 200 && $reqs[0]['bytes'] > 20, json_encode($reqs));
ca_check('D3 the row is delivered after one attempt, with no reason', $r !== null && $r['status'] === 'delivered' && (int) $r['attemptCount'] === 1 && $r['reason'] === null && $r['nextRetryAt'] === null);
$say(500);
ChatAlerts::emit(ChatAlerts::KIND_ANNOUNCEMENTS, 'New announcement: Fete', '', '', 1);
$f = $one('SELECT * FROM tblChatAlerts ORDER BY alertID DESC LIMIT 1');
ca_check('D4 an error answer is queued as failed, with the one word and a time to try again', $f !== null && $f['status'] === 'failed' && (int) $f['attemptCount'] === 1 && $f['reason'] === 'http-status' && $f['nextRetryAt'] !== null && (int) $f['responseCode'] === 500, json_encode($f));
$sum = ChatAlerts::retryDue();
ca_check('D5 it is NOT tried again before its time', $sum['checked'] === 0);
$say(200);
$mysqli->query('UPDATE tblChatAlerts SET nextRetryAt = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE alertID = ' . (int) $f['alertID']);
$sum = ChatAlerts::retryDue();
$f2  = $one('SELECT * FROM tblChatAlerts WHERE alertID = ' . (int) $f['alertID']);
ca_check('D6 once due, the sweep sends it and it is delivered on attempt two', $sum['checked'] === 1 && $sum['delivered'] === 1 && $f2['status'] === 'delivered' && (int) $f2['attemptCount'] === 2 && $f2['reason'] === null, json_encode($sum));
$drop();
ChatAlerts::emit(ChatAlerts::KIND_ANNOUNCEMENTS, 'New announcement: Quiz', '', '', 1);
$d = $one('SELECT * FROM tblChatAlerts ORDER BY alertID DESC LIMIT 1');
ca_check('D7 no answer at all is recorded as the word "unreachable"', $d['status'] === 'failed' && $d['reason'] === 'unreachable', json_encode($d));
$say(500);
for ($i = 0; $i < 5; $i++) {
    $mysqli->query('UPDATE tblChatAlerts SET nextRetryAt = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE alertID = ' . (int) $d['alertID']);
    ChatAlerts::retryDue();
}
$d2 = $one('SELECT * FROM tblChatAlerts WHERE alertID = ' . (int) $d['alertID']);
ca_check('D8 the sixth failure is dead and is never tried again', $d2['status'] === 'dead' && (int) $d2['attemptCount'] === 6 && $d2['nextRetryAt'] === null, json_encode($d2));
httpsStandinRequests($standin);
ChatAlerts::retryDue();
ca_check('D8b ...nothing more is sent for it', count(httpsStandinRequests($standin)) === 0);
$backoff = $one('SELECT TIMESTAMPDIFF(SECOND, lastAttemptAt, nextRetryAt) s FROM tblChatAlerts WHERE alertID = ' . (int) $f['alertID']);
ca_check('D9 (after delivery the retry time is cleared)', $backoff !== null && $backoff['s'] === null);
// Backoff doubles: 120 s after the first failure.
$say(500);
ChatAlerts::emit(ChatAlerts::KIND_ANNOUNCEMENTS, 'New announcement: Backoff', '', '', 1);
$b = $one('SELECT TIMESTAMPDIFF(SECOND, lastAttemptAt, nextRetryAt) s FROM tblChatAlerts ORDER BY alertID DESC LIMIT 1');
ca_check('D10 the first retry is 120 seconds after the first failure (60 x 2 to the power of the tries)', $b !== null && abs((int) $b['s'] - 120) <= 2, json_encode($b));
// A removed address ends the queue.
$gone = ChatAlerts::remove($mysqli, 1, null);
$mysqli->query('UPDATE tblChatAlerts SET nextRetryAt = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE status = \'failed\'');
httpsStandinRequests($standin);
$sum = ChatAlerts::retryDue();
ca_check('D11 with the address removed, waiting notes are given up on and nothing is sent', $gone['saved'] === true && $sum['dead'] >= 1 && count(httpsStandinRequests($standin)) === 0 && ($one("SELECT COUNT(*) c FROM tblChatAlerts WHERE status = 'failed'")['c'] ?? 1) === '0' && ($one("SELECT reason FROM tblChatAlerts WHERE title LIKE '%Backoff'")['reason'] ?? '') === 'not-set-up');
ChatAlerts::save($mysqli, 1, $slackUrl, [ChatAlerts::KIND_ANNOUNCEMENTS, ChatAlerts::KIND_URGENT, ChatAlerts::KIND_ROTA], null);
// Retention.
$mysqli->query("UPDATE tblChatAlerts SET createdAt = DATE_SUB(NOW(), INTERVAL 40 DAY) WHERE title LIKE '%Harvest'");
$mysqli->query("UPDATE tblChatAlerts SET createdAt = DATE_SUB(NOW(), INTERVAL 5 DAY) WHERE title LIKE '%Fete'");
$sum = ChatAlerts::retryDue();
ca_check('D12 a delivered note 40 days old is deleted; one 5 days old is kept', $sum['deleted'] === 1 && ($one("SELECT COUNT(*) c FROM tblChatAlerts WHERE title LIKE '%Harvest'")['c'] ?? 1) === '0' && ($one("SELECT COUNT(*) c FROM tblChatAlerts WHERE title LIKE '%Fete'")['c'] ?? 0) === '1');
// The test button.
$say(200);
httpsStandinRequests($standin);
$t = ChatAlerts::sendTest($mysqli, 1, null);
ca_check('D13 the test message goes out and says it was accepted, by name', $t['ok'] === true && str_contains($t['message'], 'Slack') && count(httpsStandinRequests($standin)) === 1);
ca_check('D13b ...and is not queued', ($one("SELECT COUNT(*) c FROM tblChatAlerts WHERE title LIKE 'Test message%'")['c'] ?? 1) === '0');
$say(404);
$t = ChatAlerts::sendTest($mysqli, 1, null);
ca_check('D14 a rejected test says so in plain words, with no address', $t['ok'] === false && $t['reason'] === 'http-status' && str_contains($t['message'], 'answered with an error') && str_contains($t['message'], CA_TOKEN) === false);
$none = ChatAlerts::sendTest($mysqli, CA_OTHER_SITE, null);
ca_check('D15 a test with no address says to save one first and sends nothing', $none['ok'] === false && str_contains($none['message'], 'Paste one'));
// Each company, by its own host.
$say(200);
foreach ([[$googleUrl, 'chat.googleapis.com'], [$teamsUrl, 'prod-12.westeurope.logic.azure.com'], [$slackUrl, 'hooks.slack.com']] as [$url, $host]) {
    ChatAlerts::save($mysqli, 1, $url, [ChatAlerts::KIND_ROTA], null);
    httpsStandinRequests($standin);
    $t = ChatAlerts::sendTest($mysqli, 1, null);
    $q = httpsStandinRequests($standin);
    ca_check("D16 $host: the test arrives at that host only", $t['ok'] === true && count($q) === 1 && $q[0]['host'] === $host, json_encode($q));
}

// ============================================================================
ca_head('F. What posts, and what never does');
// ============================================================================
ChatAlerts::save($mysqli, 1, $slackUrl, [ChatAlerts::KIND_ANNOUNCEMENTS], null);
$mysqli->query('DELETE FROM tblChatAlerts');
$ann = static function (string $slug, string $priority, int $published, ?string $publishAt, ?string $expiresAt) use ($mysqli): int {
    $stmt = $mysqli->prepare("INSERT INTO tblAnnouncements (siteID, title, slug, body, priority, isPublished, publishAt, expiresAt) VALUES (1, ?, ?, 'PRIVATE BODY WORDS Mrs Smith is ill', ?, ?, ?, ?)");
    $title = 'Title ' . $slug;
    $stmt->bind_param('sssiss', $title, $slug, $priority, $published, $publishAt, $expiresAt);
    $stmt->execute();

    return (int) $mysqli->insert_id;
};
$id = $ann('ca-selftest-normal', 'normal', 1, null, null);
ChatAlerts::announcementPublished($mysqli, 1, $id);
$r = $one('SELECT * FROM tblChatAlerts ORDER BY alertID DESC LIMIT 1');
ca_check('F1 a published announcement posts its TITLE as the announcements kind', $r !== null && $r['kind'] === 'announcements' && $r['title'] === 'New announcement: Title ca-selftest-normal');
ca_check('F2 ...and never the words of the announcement', $r !== null && str_contains(json_encode($r), 'PRIVATE') === false && str_contains(json_encode($r), 'Smith') === false && $r['body'] === '');
$before = $alerts();
ChatAlerts::announcementPublished($mysqli, 1, $ann('ca-selftest-draft', 'normal', 0, null, null));
ChatAlerts::announcementPublished($mysqli, 1, $ann('ca-selftest-later', 'normal', 1, gmdate('Y-m-d H:i:s', time() + 3600), null));
ChatAlerts::announcementPublished($mysqli, 1, $ann('ca-selftest-over', 'normal', 1, null, gmdate('Y-m-d H:i:s', time() - 3600)));
ca_check('F3 an unpublished, a scheduled-for-later and an already-expired announcement post nothing', $alerts() === $before);
$uid = $ann('ca-selftest-urgent', 'urgent', 1, null, null);
ChatAlerts::announcementPublished($mysqli, 1, $uid);
ca_check('F4 an urgent announcement is NOT posted when only "announcements" is ticked', $alerts() === $before);
ChatAlerts::save($mysqli, 1, null, [ChatAlerts::KIND_URGENT], null);
ChatAlerts::announcementPublished($mysqli, 1, $uid);
ChatAlerts::announcementPublished($mysqli, 1, $id);
$u = $one("SELECT * FROM tblChatAlerts WHERE kind = 'urgent_alerts'");
ca_check('F5 with only "urgent alerts" ticked, the urgent one posts as that kind and the ordinary one does not', $u !== null && str_starts_with((string) $u['title'], 'Urgent: ') && $alerts() === $before + 1, json_encode($u));
ChatAlerts::announcementPublishedAfterCommit(1, $uid);
$n = $alerts();
ChatAlerts::flushAfterCommit();
ca_check('F6 an announcement noted inside a transaction posts at the end of the request, not before', $alerts() === $n + 1);
$mysqli->query('UPDATE tblAnnouncements SET isPublished = 0 WHERE announcementID = ' . $uid);
ChatAlerts::announcementPublishedAfterCommit(1, $uid);
ChatAlerts::flushAfterCommit();
ca_check('F6b ...and a rolled-back approval (still unpublished) posts nothing', $alerts() === $n + 1);

$n = $alerts();
ChatAlerts::textBroadcast(1, 'critical_alerts', 'The hall is closed: burst pipe');
ChatAlerts::textBroadcast(1, 'emergency_comms', 'Evacuate the building');
ChatAlerts::textBroadcast(1, 'rota_changes', 'Not urgent');
ChatAlerts::textBroadcast(1, 'something_else', 'Not urgent');
ca_check('F7 only the kinds Sms::NEVER_HELD names are posted as urgent texts (2 of 4)', $alerts() === $n + 2 && ($one("SELECT body FROM tblChatAlerts WHERE body LIKE 'Evacuate%'")['body'] ?? '') === 'Evacuate the building');
ChatAlerts::save($mysqli, 1, null, [ChatAlerts::KIND_ROTA], null);
$mysqli->query("INSERT INTO tblRotaRoleType (siteID, name) VALUES (1, 'CA selftest Reader')");
$role = (int) $mysqli->insert_id;
$n = $alerts();
ChatAlerts::rotaChanged($mysqli, 1, $role, '2027-03-14', 'changed');
$r = $one("SELECT * FROM tblChatAlerts WHERE kind = 'rota_changes' ORDER BY alertID DESC LIMIT 1");
ca_check('F8 a rota note carries the role and the day', $r !== null && $r['title'] === 'Rota duty changed' && $r['body'] === 'CA selftest Reader on Sunday 14 March 2027.', json_encode($r));
ChatAlerts::rotaChanged($mysqli, 1, $role, 'not a date', 'changed');
ChatAlerts::rotaChanged($mysqli, 1, 99999999, '2027-03-14', 'changed');
ca_check('F8b a bad date or an unknown role posts nothing', $alerts() === $n + 1);
ChatAlerts::rotaChanged($mysqli, 1, $role, '2027-03-14', 'swapped');
ca_check('F8c a swap is worded as one', ($one("SELECT title FROM tblChatAlerts WHERE kind = 'rota_changes' ORDER BY alertID DESC LIMIT 1")['title'] ?? '') === 'Rota swap agreed');
$n = $alerts();
foreach (ChatAlerts::NEVER as $never) {
    ca_check("F9 '$never' is not a kind, and posting it sends nothing", array_key_exists($never, ChatAlerts::KINDS) === false && ChatAlerts::emit($never, 'Somebody needs prayer', 'Mrs Smith', '', 1) === false);
}
ca_check('F9b ...and none of that wrote a row', $alerts() === $n);
ca_check('F10 exactly three kinds exist', array_keys(ChatAlerts::KINDS) === ['announcements', 'urgent_alerts', 'rota_changes']);
$mentions = [];
foreach (ChatAlerts::NEVER_APPS as $app) {
    $dir = $root . '/web/_apps/' . $app;
    if (is_dir($dir) === false) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() === true && str_ends_with($file->getFilename(), '.php') === true && str_contains((string) file_get_contents($file->getPathname()), 'ChatAlerts') === true) {
            $mentions[] = $app . '/' . $file->getFilename();
        }
    }
}
ca_check('F11 no file of a personal app (prayer requests, care, kids, giving, visitors...) mentions the class', $mentions === [], implode(', ', $mentions));
$apps = 0;
foreach (ChatAlerts::NEVER_APPS as $app) {
    $apps += is_dir($root . '/web/_apps/' . $app) === true ? 1 : 0;
}
ca_check('F11b ...and the list names folders that really exist (so the scan is not empty)', $apps >= 8, (string) $apps);

// ============================================================================
ca_head('E. Nothing leaks');
// ============================================================================
$haystack = $dump('SELECT * FROM tblChatAlerts') . $dump('SELECT * FROM tblActivityLogs') . $dump('SELECT * FROM tblErrors')
    . $dump("SELECT settingKey, defaultValue, updatedAt FROM tblSettings WHERE settingKey LIKE 'chatAlerts.%'")
    . $dump("SELECT settingValue FROM tblSettings WHERE settingKey = 'chatAlerts.address'");
ca_check('E1 the secret part of the address is in no queue row, activity row, error row or stored setting', str_contains($haystack, CA_TOKEN) === false);
$phpLog = (string) @file_get_contents($errorLog);
ca_check('E2 ...nor in PHP\'s error log', str_contains($phpLog, CA_TOKEN) === false && str_contains($phpLog, 'hooks.slack.com') === false, substr($phpLog, 0, 300));
$words = json_encode([ChatAlerts::save($mysqli, 1, $slackUrl . 'x', [ChatAlerts::KIND_ROTA], null), ChatAlerts::remove($mysqli, 1, null), ChatAlerts::sendTest($mysqli, 1, null)]);
ca_check('E3 ...nor in anything the class says back', str_contains((string) $words, CA_TOKEN) === false);
$activity = $dump("SELECT * FROM tblActivityLogs WHERE activityType LIKE 'ChatAlerts%'");
ca_check('E4 the activity log records saves, tests and removals (so they are not invisible)', str_contains($activity, 'ChatAlertsSaved') && str_contains($activity, 'ChatAlertsTest') && str_contains($activity, 'ChatAlertsRemoved'));
$source = (string) file_get_contents($core . 'ChatAlerts.php');
preg_match_all('/Logger::activity\((.*?)\);/s', $source, $calls);
$badCall = array_filter($calls[1], static fn (string $c): bool => preg_match('/\$typed|\$checked\[.url.\]|\$address|\$sealed/', $c) === 1);
ca_check('E5 no log call in the class names a variable that holds the address', $calls[1] !== [] && $badCall === [], (string) count($badCall));
$page = (string) file_get_contents($root . '/web/_apps/admin/integrations/chat-alerts/index.php') . (string) file_get_contents($root . '/web/_apps/admin/integrations/chat-alerts/save.php');
ca_check('E6 the admin page never writes the address into the page (no echo of the typed or stored value)', preg_match('/value="<\?php[^"]*(address|cfg\[.address.\])/i', $page) === 0 && str_contains($page, "\$cfg['address']") === false);

// ============================================================================
ca_head('G. Wiring');
// ============================================================================
$cron = (string) file_get_contents($root . '/web/_apps/cron/webhook-retry.php');
ca_check('G1 the scheduled retry job sweeps the chat queue', substr_count($cron, 'ChatAlerts::retryDue()') === 2);
foreach ([
    'web/_apps/announcements/save.php'           => 'ChatAlerts::announcementPublished(',
    'web/_apps/announcements/_workflow-gate.php' => 'ChatAlerts::announcementPublished(',
    'web/_core/Workflow.php'                     => 'ChatAlerts::announcementPublishedAfterCommit(',
    'web/_apps/admin/sms/send.php'               => 'ChatAlerts::textBroadcast(',
    'web/_apps/rota/slot-save.php'               => 'ChatAlerts::rotaChanged(',
    'web/_apps/rota/swap-respond.php'            => 'ChatAlerts::rotaChanged(',
    'web/_apps/settings/save.php'                => 'ChatAlerts::lockedInGeneralEditor(',
    'web/_apps/settings/index.php'               => 'ChatAlerts::lockedInGeneralEditor(',
] as $file => $needle) {
    ca_check("G2 $file calls $needle", str_contains((string) file_get_contents($root . '/' . $file), $needle) === true);
}
$mig = (string) file_get_contents($root . '/web/_sql/337_chat_alerts.sql');
$full = (string) file_get_contents($root . '/web/_sql/full_schema.sql');
ca_check('G3 the table is in both the migration and the install script, and they agree', str_contains($mig, 'CREATE TABLE IF NOT EXISTS `tblChatAlerts`') && str_contains($full, 'CREATE TABLE IF NOT EXISTS `tblChatAlerts`')
    && preg_match('/CREATE TABLE IF NOT EXISTS `tblChatAlerts`.*?ENGINE=InnoDB[^;]*;/s', $mig, $m1) === 1 && preg_match('/CREATE TABLE IF NOT EXISTS `tblChatAlerts`.*?ENGINE=InnoDB[^;]*;/s', $full, $m2) === 1 && $m1[0] === $m2[0]);
ca_check('G4 no settings row is seeded (a missing row IS "not set up")', str_contains($mig, "'chatAlerts.") === false && str_contains($full, "'chatAlerts.address'") === false);

echo "\n{$pass} passed, {$fail} failed, {$ran} ran\n";
exit($fail === 0 ? 0 : 1);
