<?php
// Path: tools/chat-alerts-selftest.php
/**
 * Self-test for Portal\Core\ChatAlerts (short notices in a Teams, Slack or Google Chat channel).
 * Needs no database and no network: it calls the pure methods, and stands a function in for the
 * web request (ChatAlerts::useTransportForTests).
 *
 * What it proves:
 *   A. An address is accepted only on each chat service's own hosts (and path, for Slack and
 *      Google Chat), and the look-alike tricks are refused: a longer name that merely starts or
 *      ends like a real host, a user name before an "@", a back slash, a port, http, another
 *      service's host, an address with the right host and the wrong path, and over-long text.
 *   B. The words of a notice are fixed: nothing a caller adds (a name, a title, an amount, the
 *      words of a prayer request) can reach them, a count is a plain number, and a "kind" is one
 *      of three fixed words.
 *   C. The body sent has the right shape for each service, carries only those words and a safe
 *      link, and an unsafe link is dropped, not repaired.
 *   D. deliver() never throws, never returns anything but a known word, never sends to a bad
 *      address, and never gives the address back.
 *   E. notify() never throws, even with no database, and ignores a key that is not offered.
 *   F. The saved list of notices round-trips and drops keys that are not offered.
 *   G. Source guards: ChatAlerts is the only file under web/ that names the chat hosts apart from
 *      the privacy-page list; it writes nothing to a log; every caller names a key that exists;
 *      the prayer-request callers gate on "shared with everyone".
 *
 * What it CANNOT prove: that Microsoft, Slack or Google accept the message (no real channel is
 * available), nor the database half (channel rows, the admin page).
 *
 * Run: php tools/chat-alerts-selftest.php   (exit 0 = all passed)
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$core = $root . '/web/_core/';
if (defined('PORTAL_CORE') === false) {
    define('PORTAL_CORE', rtrim($core, '/'));
}
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $core . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require_once $file;
        }
    }
});

use Portal\Core\ChatAlerts;

$passed = 0;
$failed = 0;
function check(string $what, bool $ok, string $saw = ''): void
{
    global $passed, $failed;
    if ($ok === true) {
        $passed++;
        echo "  ok    $what\n";
    } else {
        $failed++;
        echo "  FAIL  $what" . ($saw !== '' ? "  (saw: $saw)" : '') . "\n";
    }
}

// ── A. Addresses ─────────────────────────────────────────────────────────
echo "A. Addresses\n";
$goodSlack = 'https://hooks.slack.com/services/T000/B000/XXXXXXXX';
$goodChat  = 'https://chat.googleapis.com/v1/spaces/AAAA/messages?key=k&token=t';
$goodTeams = [
    'https://outlook.office.com/webhook/abc/IncomingWebhook/def/ghi',
    'https://contoso.webhook.office.com/webhookb2/abc@def/IncomingWebhook/x/y',
    'https://prod-12.westeurope.logic.azure.com:443/workflows/abc/triggers/manual/paths/invoke?api-version=2016-06-01&sig=s',
    'https://abc123.12.environment.api.powerplatform.com/powerautomate/automations/direct/workflows/w/triggers/manual/paths/invoke?api-version=1&sig=s',
];
check('A01 a Slack address is accepted', ChatAlerts::checkAddress('slack', $goodSlack)['ok'] === true);
check('A02 a Google Chat address is accepted', ChatAlerts::checkAddress('googlechat', $goodChat)['ok'] === true);
foreach ($goodTeams as $i => $u) {
    check('A03.' . $i . ' a Teams address is accepted', ChatAlerts::checkAddress('teams', $u)['ok'] === true, ChatAlerts::checkAddress('teams', $u)['reason']);
}
check('A04 the standard spelling drops the default port', str_contains(ChatAlerts::checkAddress('teams', $goodTeams[2])['url'], ':443') === false);
check('A05 the host is written in lower case', ChatAlerts::checkAddress('slack', 'https://HOOKS.Slack.com/services/T/B/X')['url'] === 'https://hooks.slack.com/services/T/B/X');

$bad = [
    'slack look-alike (real name first)'    => ['slack', 'https://hooks.slack.com.evil.example/services/T/B/X'],
    'slack look-alike (prefix)'             => ['slack', 'https://evilhooks.slack.com/services/T/B/X'],
    'slack look-alike (hyphen)'             => ['slack', 'https://evil-hooks.slack.com/services/T/B/X'],
    'slack sub-name (not allowed)'          => ['slack', 'https://a.hooks.slack.com/services/T/B/X'],
    'slack user name trick'                 => ['slack', 'https://hooks.slack.com@evil.example/services/T/B/X'],
    'slack user name before real host'      => ['slack', 'https://evil.example@hooks.slack.com/services/T/B/X'],
    'slack password trick'                  => ['slack', 'https://hooks.slack.com:x@evil.example/services/T/B/X'],
    'slack back slash trick'                => ['slack', 'https://evil.example\\@hooks.slack.com/services/T/B/X'],
    'slack in the path only'                => ['slack', 'https://evil.example/hooks.slack.com/services/T/B/X'],
    'slack in the query only'               => ['slack', 'https://evil.example/?u=hooks.slack.com'],
    'slack wrong path'                      => ['slack', 'https://hooks.slack.com/other/T/B/X'],
    'slack plain http'                      => ['slack', 'http://hooks.slack.com/services/T/B/X'],
    'slack odd port'                        => ['slack', 'https://hooks.slack.com:8443/services/T/B/X'],
    'slack number address'                  => ['slack', 'https://127.0.0.1/services/T/B/X'],
    'slack leading space then ftp'          => ['slack', 'ftp://hooks.slack.com/services/T/B/X'],
    'google look-alike'                     => ['googlechat', 'https://chat.googleapis.com.evil.example/v1/spaces/A/messages'],
    'google other google host'              => ['googlechat', 'https://www.googleapis.com/v1/spaces/A/messages'],
    'google wrong path'                     => ['googlechat', 'https://chat.googleapis.com/v1/other'],
    'google using slack host'               => ['googlechat', $goodSlack],
    'teams look-alike (suffix glued)'       => ['teams', 'https://evilwebhook.office.com/webhook/x'],
    'teams bare suffix host'                => ['teams', 'https://webhook.office.com/webhook/x'],
    'teams look-alike (name first)'         => ['teams', 'https://outlook.office.com.evil.example/webhook/x'],
    'teams other office host'               => ['teams', 'https://www.office.com/webhook/x'],
    'teams logic look-alike'                => ['teams', 'https://x.logic.azure.com.evil.example/workflows/x'],
    'teams bare logic host'                 => ['teams', 'https://logic.azure.com/workflows/x'],
    'teams using slack host'                => ['teams', $goodSlack],
    'slack using teams host'                => ['slack', $goodTeams[0]],
    'unknown service'                       => ['discord', $goodSlack],
    'empty'                                 => ['slack', ''],
    'spaces only'                           => ['slack', '   '],
    'inside a sentence'                     => ['slack', 'my address is ' . $goodSlack],
    'control character'                     => ['slack', "https://hooks.slack.com/services/T/B/X\r\nHost: evil"],
    'internationalised look-alike'          => ['slack', "https://h\u{043E}oks.slack.com/services/T/B/X"],
    'too long'                              => ['slack', 'https://hooks.slack.com/services/' . str_repeat('a', 600)],
];
foreach ($bad as $label => [$service, $typed]) {
    $r = ChatAlerts::checkAddress($service, $typed);
    check('A10 refused: ' . $label, $r['ok'] === false && $r['url'] === '' && $r['reason'] !== '');
}
$reasons = '';
foreach ($bad as [$service, $typed]) {
    $reasons .= ChatAlerts::checkAddress($service, $typed)['reason'];
}
check('A11 no refusal quotes what was typed', str_contains($reasons, 'evil') === false && str_contains($reasons, 'hooks.slack.com') === false);
check('A12 hostBelongsTo is exact for a whole host', ChatAlerts::hostBelongsTo('slack', 'hooks.slack.com') === true && ChatAlerts::hostBelongsTo('slack', 'xhooks.slack.com') === false);
check('A13 hostBelongsTo needs a real sub-name', ChatAlerts::hostBelongsTo('teams', 'a.webhook.office.com') === true && ChatAlerts::hostBelongsTo('teams', 'webhook.office.com') === false && ChatAlerts::hostBelongsTo('teams', '.webhook.office.com') === false);
check('A14 hostToShow gives the host and nothing after it', ChatAlerts::hostToShow($goodSlack) === 'hooks.slack.com');

// ── B. Words ─────────────────────────────────────────────────────────────
echo "B. The words of a notice\n";
$dirty = ['name' => 'ZED_NAME_Smith', 'subject' => 'ZED_SUBJECT_prayer', 'body' => 'ZED_BODY', 'amount' => '£123.45',
          'title' => 'ZED_TITLE', 'email' => 'zed@example.invalid', 'url' => 'https://evil.example/', 'count' => 3, 'kind' => 'moved'];
$all = '';
foreach (array_merge(array_keys(ChatAlerts::EVENTS), ['test']) as $key) {
    $m = ChatAlerts::messageFor($key, $dirty);
    $all .= $m . "\n";
    check('B01 ' . $key . ' has words', $m !== '');
}
check('B02 nothing a caller added reaches any message',
    str_contains($all, 'ZED') === false && str_contains($all, '£') === false && str_contains($all, 'example') === false && str_contains($all, 'evil') === false);
check('B03 an unknown key has no words', ChatAlerts::messageFor('nope') === '' && ChatAlerts::messageFor('') === '');
check('B04 visitors: one', ChatAlerts::messageFor('visitor.waiting', ['count' => 1]) === '1 new visitor is waiting for follow-up.');
check('B05 visitors: several', ChatAlerts::messageFor('visitor.waiting', ['count' => 4]) === '4 new visitors are waiting for follow-up.');
check('B06 a count that is not a plain number is ignored', ChatAlerts::messageFor('visitor.waiting', ['count' => '<b>9</b>']) === '1 new visitor is waiting for follow-up.'
    && ChatAlerts::messageFor('visitor.waiting', ['count' => -5]) === '1 new visitor is waiting for follow-up.'
    && ChatAlerts::messageFor('service.reminder', ['count' => 1.5]) === 'Events are coming up soon.');
check('B07 kinds are three fixed words', ChatAlerts::messageFor('event.changed', ['kind' => 'cancelled']) === 'An event was cancelled.'
    && ChatAlerts::messageFor('event.changed', ['kind' => 'postponed']) === 'An event was postponed.'
    && ChatAlerts::messageFor('event.changed', ['kind' => 'moved']) === 'An event was moved to a new time.');
check('B08 any other kind gives the general sentence', ChatAlerts::messageFor('event.changed', ['kind' => '<script>']) === 'An event was cancelled or moved.');
$prayer = ChatAlerts::messageFor('prayer.shared', ['subject' => 'ZED', 'body' => 'ZED']);
check('B09 a prayer notice says only that one was shared', $prayer === 'A new prayer request was shared.');
check('B09b the anonymous prayer notice uses the same words and says nothing more', ChatAlerts::messageFor('prayer.anonymous', ['subject' => 'ZED', 'body' => 'ZED']) === 'A new prayer request was shared.');
// The owner's approved seven, plus the two ported from the first chat-alerts build at the owner's request
// (urgent text message sent, rota changed). Pinned WHOLE so a tenth cannot arrive unseen.
check('B10 the offered notices are exactly the approved seven plus urgent text and rota', array_keys(ChatAlerts::EVENTS) === ['event.published', 'event.changed', 'prayer.shared', 'prayer.anonymous', 'expense.waiting', 'visitor.waiting', 'urgent.text', 'rota.changed', 'service.reminder']);

// ── C. Bodies ────────────────────────────────────────────────────────────
echo "C. The body sent\n";
$text = ChatAlerts::messageFor('event.published');
$link = 'https://portal.example.test/calendar';
$s = json_decode(ChatAlerts::payloadFor('slack', $text, $link), true);
check('C01 Slack: one text field with the words and a link', is_array($s) === true && array_keys($s) === ['text'] && $s['text'] === $text . ' <' . $link . '|Open in the portal>');
$g = json_decode(ChatAlerts::payloadFor('googlechat', $text, $link), true);
check('C02 Google Chat: one text field with the words and a link', is_array($g) === true && array_keys($g) === ['text'] && $g['text'] === $text . ' <' . $link . '|Open in the portal>');
$t = json_decode(ChatAlerts::payloadFor('teams', $text, $link), true);
check('C03 Teams: a message holding one Adaptive Card', is_array($t) === true && ($t['type'] ?? '') === 'message'
    && ($t['attachments'][0]['contentType'] ?? '') === 'application/vnd.microsoft.card.adaptive'
    && ($t['attachments'][0]['content']['type'] ?? '') === 'AdaptiveCard');
check('C04 Teams: the words and the link button', ($t['attachments'][0]['content']['body'][0]['text'] ?? '') === $text
    && ($t['attachments'][0]['content']['actions'][0]['url'] ?? '') === $link);
$noLink = json_decode(ChatAlerts::payloadFor('teams', $text, ''), true);
check('C05 no link means no button', isset($noLink['attachments'][0]['content']['actions']) === false);
foreach (['https://a.test/x|y', 'https://a.test/<b>', 'javascript:alert(1)', 'https://a.test/ x', '/calendar', 'https://a.test/>', "https://a.test/\n"] as $i => $unsafe) {
    $b = json_decode(ChatAlerts::payloadFor('slack', $text, $unsafe), true);
    check('C06.' . $i . ' an unsafe link is dropped', ChatAlerts::linkIsUsable($unsafe) === false && $b['text'] === $text);
}
check('C07 an ordinary link with a query is kept', ChatAlerts::linkIsUsable('https://portal.example.test/page?a=1&b=2') === true);

// ── D. deliver() ─────────────────────────────────────────────────────────
echo "D. Sending\n";
$calls = [];
ChatAlerts::useTransportForTests(static function (string $url, string $body, array $headers) use (&$calls): array {
    $calls[] = [$url, $body, $headers];
    return ['ok' => true, 'reason' => ''];
});
check('D01 a good send answers sent', ChatAlerts::deliver('slack', $goodSlack, $text, $link) === 'sent' && count($calls) === 1);
check('D02 it sent to the checked address, as JSON', $calls[0][0] === $goodSlack && json_decode($calls[0][1], true) !== null
    && in_array('Content-Type: application/json', $calls[0][2], true));
$calls = [];
check('D03 a bad address is never sent to', ChatAlerts::deliver('slack', 'https://hooks.slack.com.evil.example/services/T/B/X', $text) === 'bad-address' && count($calls) === 0);
check('D04 an address on the wrong service is never sent to', ChatAlerts::deliver('teams', $goodSlack, $text) === 'bad-address' && count($calls) === 0);
$map = ['refused' => 'refused', 'not-allowed' => 'refused', 'too-slow' => 'too-slow', 'unreachable' => 'unreachable', 'http-status' => 'rejected', 'no-curl' => 'no-curl', 'whatever' => 'failed', '' => 'failed'];
foreach ($map as $reason => $word) {
    ChatAlerts::useTransportForTests(static fn (): array => ['ok' => false, 'reason' => $reason]);
    $got = ChatAlerts::deliver('googlechat', $goodChat, $text);
    check('D05 reason "' . $reason . '" becomes "' . $word . '"', $got === $word && array_key_exists($got, ChatAlerts::RESULT_WORDS) === true, $got);
}
ChatAlerts::useTransportForTests(static function (): array {
    throw new RuntimeException('boom ' . 'https://hooks.slack.com/services/SECRET');
});
$threw = false;
$got   = '';
try {
    $got = ChatAlerts::deliver('slack', $goodSlack, $text);
} catch (\Throwable) {
    $threw = true;
}
check('D06 a failing transport never throws out of deliver()', $threw === false && $got === 'failed');
ChatAlerts::useTransportForTests(static fn (): array => ['ok' => true]);
$wordsText = implode(' ', ChatAlerts::RESULT_WORDS);
check('D07 no result word text carries an address or a host', str_contains($wordsText, 'hooks.slack') === false && str_contains($wordsText, '://') === false);
ChatAlerts::useTransportForTests(null);

// ── E. notify() ──────────────────────────────────────────────────────────
echo "E. notify() never throws\n";
$threw = false;
try {
    ChatAlerts::notify('nope');
    ChatAlerts::notify('event.published', ['name' => 'ZED']);
    ChatAlerts::notify('prayer.shared', [], 999999);
    ChatAlerts::flush();
} catch (\Throwable) {
    $threw = true;
}
check('E01 asking for a notice with no database never throws', $threw === false);

// ── F. The saved list ────────────────────────────────────────────────────
echo "F. Saved notice list\n";
check('F01 joined in the offered order, whatever the posted order', ChatAlerts::joinEvents(['visitor.waiting', 'event.published']) === 'event.published,visitor.waiting');
check('F02 keys that are not offered are dropped', ChatAlerts::joinEvents(['test', 'x', 'event.published', 7, ['a']]) === 'event.published');
check('F03 nothing posted means nothing chosen', ChatAlerts::joinEvents(null) === '' && ChatAlerts::joinEvents('event.published') === '');
check('F04 split drops unknown and repeated keys', ChatAlerts::splitEvents('event.published, nope,event.published,prayer.shared') === ['event.published', 'prayer.shared']);
check('F05 the test message is not a switchable notice', in_array('test', ChatAlerts::splitEvents('test'), true) === false);

// ── G. Source guards ─────────────────────────────────────────────────────
echo "G. Source guards\n";
$src = (string) file_get_contents($core . 'ChatAlerts.php');
$code = '';
foreach (token_get_all($src) as $tok) {
    if (is_array($tok) === true && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true) === true) {
        continue;
    }
    $code .= is_array($tok) === true ? $tok[1] : $tok;
}
check('G01 the only web request is SafeFetch::post', str_contains($code, 'SafeFetch::post(') === true
    && preg_match('~\b(curl_|file_get_contents|fsockopen|stream_socket_client|fopen\s*\(\s*[\'"]https?)~', $code) !== 1);
check('G02 it writes to no log and no error line (the address must never reach one)',
    preg_match('~\b(error_log|Logger::|trigger_error|var_dump|print_r|var_export)\b~', $code) !== 1);
check('G03 the address is sealed and opened only by SecretSettings', str_contains($code, 'SecretSettings::open(') === true && str_contains($code, 'encrypt_setting') === false);

$hosts = ['hooks.slack.com', 'chat.googleapis.com', 'outlook.office.com', 'webhook.office.com', 'logic.azure.com', 'api.powerplatform.com'];
$strays = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/web', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = (string) $f->getPathname();
    if ($f->isFile() === false || preg_match('~\.(php|js|sql)$~', $p) !== 1
        || str_ends_with($p, '/_core/ChatAlerts.php') || str_ends_with($p, '/_core/OutsideServices.php')) {
        continue;
    }
    $body = (string) file_get_contents($p);
    foreach ($hosts as $h) {
        if (str_contains($body, $h) === true) {
            $strays[] = substr($p, strlen($root) + 1) . ' ' . $h;
        }
    }
}
check('G04 no other file under web/ names a chat host', count($strays) === 0, implode('; ', $strays));

$callers = [
    'web/_apps/prayer-requests/save.php'        => ['prayer.shared', 'prayer.anonymous'],
    'web/_apps/prayer-requests/moderate.php'    => ['prayer.shared', 'prayer.anonymous'],
    'web/_apps/expenses/submit/save.php'        => ['expense.waiting'],
    'web/_apps/visitors/public-form.php'        => ['visitor.waiting'],
    'web/_apps/cron/event-reminders.php'        => ['service.reminder'],
    'web/_apps/calendar/manage/save.php'        => ['event.published', 'event.changed'],
    'web/_apps/admin/calendar/moderate.php'     => ['event.published'],
    'web/_apps/events/api/update.php'           => ['event.published', 'event.changed'],
    'web/_apps/calendar/manage/series-edit.php' => ['event.published', 'event.changed'],
    'web/_apps/admin/sms/send.php'              => ['urgent.text'],
    'web/_apps/rota/slot-save.php'              => ['rota.changed'],
    'web/_apps/rota/swap-respond.php'           => ['rota.changed'],
];
$seen = [];
foreach ($callers as $file => $keys) {
    $body = (string) file_get_contents($root . '/' . $file);
    foreach ($keys as $k) {
        check('G05 ' . $file . ' asks for ' . $k, str_contains($body, "ChatAlerts::notify('" . $k . "'") === true);
    }
    preg_match_all("~ChatAlerts::notify\\('([^']+)'~", $body, $m);
    foreach ($m[1] as $k) {
        $seen[$k] = true;
    }
}
check('G06 every key a caller asks for is one that is offered', count(array_diff(array_keys($seen), array_keys(ChatAlerts::EVENTS))) === 0);
$er = (string) file_get_contents($root . '/web/_apps/cron/event-reminders.php');
check('G06b the reminder job never sends a fixed count of 1 (one notice per organisation, with the real count)',
    preg_match("~notify\\('service\\.reminder',\\s*\\['count' => 1\\]~", $er) !== 1
    && str_contains($er, "['count' => \$chatCount]") === true);
check('G06c the reminder notice is sent after the per-event loop, not inside it',
    strpos($er, "\$stmt->close();\nforeach (\$chatEventCount") !== false
    && strpos($er, "ChatAlerts::notify('service.reminder'") > strpos($er, "\$stmt->close();\nforeach (\$chatEventCount"));
$pr = (string) file_get_contents($root . '/web/_apps/prayer-requests/save.php');
check('G07 a new prayer request is announced only when live and shared with everyone; an anonymous one only through its own notice',
    str_contains($pr, "if (\$initialStatus === 'active' && \$visibility === 'congregation') {") === true
    && str_contains($pr, "if (\$isAnonymous === 1) {\n        \\Portal\\Core\\ChatAlerts::notify('prayer.anonymous'") === true);
$pm = (string) file_get_contents($root . '/web/_apps/prayer-requests/moderate.php');
check('G08 a moderated request is announced only when it has just become live and shared, and is not anonymous',
    str_contains($pm, "\$nowStatus === 'active' && \$nowVisibility === 'congregation'") === true
    && str_contains($pm, "if ((int) (\$row['isAnonymous'] ?? 0) === 1) {\n            \\Portal\\Core\\ChatAlerts::notify('prayer.anonymous'") === true);
$notice = '';
foreach ($callers as $file => $_) {
    $notice .= (string) file_get_contents($root . '/' . $file);
}
check('G09 no caller passes a name, title or subject to notify()',
    preg_match("~ChatAlerts::notify\\([^)]*(subject|name|title|body|email|amount)~i", $notice) !== 1);

// ── H. Urgent text, rota, retry (ported from the first chat-alerts build) ──
echo "H. Urgent text, rota, retry\n";
check('H01 urgent text says only that a text went out', ChatAlerts::messageFor('urgent.text', ['body' => 'Fire at the hall', 'count' => 5]) === 'An urgent text message was just sent to the congregation.');
check('H02 rota words are fixed per kind', ChatAlerts::messageFor('rota.changed', ['kind' => 'added']) === 'A duty was added to the rota.'
    && ChatAlerts::messageFor('rota.changed', ['kind' => 'swapped']) === 'Two people agreed to swap a duty on the rota.'
    && ChatAlerts::messageFor('rota.changed', ['kind' => 'changed']) === 'A duty on the rota was changed.');
check('H03 an unknown rota kind, or a name, falls back and is never echoed', ChatAlerts::messageFor('rota.changed', ['kind' => 'Alice on Sunday']) === 'The rota was changed.');
check('H04 both new notices are offered, with labels and routes', isset(ChatAlerts::EVENTS['urgent.text'], ChatAlerts::EVENTS['rota.changed'])
    && ChatAlerts::EVENTS['rota.changed']['route'] === 'rota');
check('H05 both round-trip through the saved list', ChatAlerts::splitEvents('urgent.text,rota.changed,nonsense') === ['urgent.text', 'rota.changed']);
check('H06 the retry sweep never throws with no database and reports zeros', ChatAlerts::retryDue(null) === ['checked' => 0, 'delivered' => 0, 'retryLater' => 0, 'dropped' => 0]);
$retrySrc = $src;
check('H07 only transient results are kept for another try', preg_match("~RETRY_WORDS\s*=\s*\['unreachable',\s*'too-slow',\s*'failed'\]~", $retrySrc) === 1);
$mig2 = (string) file_get_contents($root . '/web/_sql/485_chat_alert_retry.sql');
check('H09 the retry table has no address or text column', preg_match('~`(webhook|address|url|body|text|title)[A-Za-z]*`~i', substr($mig2, (int) strpos($mig2, 'CREATE TABLE'))) !== 1);
$cron = (string) file_get_contents($root . '/web/_apps/cron/webhook-retry.php');
check('H10 the webhook retry job sweeps the chat queue in both branches', substr_count($cron, 'ChatAlerts::retryDue(') === 2);
$smsSrc = (string) file_get_contents($root . '/web/_apps/admin/sms/send.php');
check('H11 only the never-held SMS categories reach chat', str_contains($smsSrc, "in_array(\$category, Sms::NEVER_HELD, true) === true") === true);
$slot = (string) file_get_contents($root . '/web/_apps/rota/slot-save.php');
check('H12 the rota save announces after the commit, never the person or the duty', strpos($slot, "ChatAlerts::notify('rota.changed'") > strpos($slot, '$db->commit();')
    && preg_match("~notify\\('rota\\.changed',\\s*\\['kind' => \\\$chatKind\\]~", $slot) === 1);

// ── J. WhatsApp as a fourth service (official business service, group of a small team) ──
echo "J. WhatsApp\n";
$wa = '1234567890|GROUPabc123=|' . str_repeat('A1_-', 10);
$waOk = ChatAlerts::checkAddress('whatsapp', $wa);
check('J01 a phone-number|group|token line is accepted and kept as typed', $waOk['ok'] === true && $waOk['url'] === $wa);
foreach (['no bars' => 'abc', 'two parts' => '12345|GROUPabc', 'letters in the phone id' => '12ab5|GROUPabc|' . str_repeat('A', 30),
          'a web address' => 'https://graph.facebook.com/v21.0/1/messages', 'token too short' => '12345|GROUPabc|short',
          'a slash in the id' => '12/45|GROUPabc|' . str_repeat('A', 30), 'four parts' => '12345|GROUPabc|' . str_repeat('A', 30) . '|x',
          'a space in the group' => '12345|GROUP abc|' . str_repeat('A', 30)] as $label => $typed) {
    $r = ChatAlerts::checkAddress('whatsapp', $typed);
    check('J02 refused: ' . $label, $r['ok'] === false && $r['url'] === '' && $r['reason'] !== '' && str_contains($r['reason'], 'GROUPabc') === false);
}
check('J03 a WhatsApp line is not accepted for another service, nor a web address for WhatsApp', ChatAlerts::checkAddress('slack', $wa)['ok'] === false);
check('J04 the host shown is the business service and never a part of the line', ChatAlerts::hostToShow($wa) === 'graph.facebook.com');
$waCalls = [];
ChatAlerts::useTransportForTests(static function (string $url, string $body, array $headers) use (&$waCalls): array {
    $waCalls[] = [$url, $body, $headers];
    return ['ok' => true];
});
check('J05 a good send answers sent', ChatAlerts::deliver('whatsapp', $wa, $text, $link) === 'sent' && count($waCalls) === 1);
$waBody = json_decode($waCalls[0][1], true);
check('J06 it posts to the business service address with the phone id, and the token is NOT in the address or the body',
    $waCalls[0][0] === 'https://graph.facebook.com/v21.0/1234567890/messages'
    && str_contains($waCalls[0][0], 'A1_-') === false && str_contains($waCalls[0][1], 'A1_-') === false);
check('J07 the token travels in the Authorization header', in_array('Authorization: Bearer ' . str_repeat('A1_-', 10), $waCalls[0][2], true) === true);
check('J08 the body is a group text holding the fixed words and the link',
    is_array($waBody) === true && ($waBody['recipient_type'] ?? '') === 'group' && ($waBody['to'] ?? '') === 'GROUPabc123='
    && ($waBody['messaging_product'] ?? '') === 'whatsapp' && ($waBody['type'] ?? '') === 'text'
    && ($waBody['text']['body'] ?? '') === $text . ' ' . $link);
$waCalls = [];
check('J09 a bad line is never sent', ChatAlerts::deliver('whatsapp', '12345|bad', $text) === 'bad-address' && count($waCalls) === 0);
check('J10 WhatsApp is offered as a service', (ChatAlerts::SERVICES['whatsapp'] ?? '') !== '' && count(ChatAlerts::SERVICES) === 4);
ChatAlerts::useTransportForTests(static fn (): array => ['ok' => true]);

$card = require $core . 'apps/chat-alerts.php';
check('G10 the app card ships with its own switch and admin page', ($card['slug'] ?? '') === 'chat-alerts' && ($card['settingKey'] ?? '') === 'chatAlerts.enabled' && ($card['route'] ?? '') === 'admin/integrations/chat-alerts');
$mig = (string) file_get_contents($root . '/web/_sql/380_chat_alerts.sql');
check('G11 the app is seeded OFF', preg_match("~'chatAlerts\\.enabled',\\s+'0',\\s+'0',\\s+0~", $mig) === 1);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
