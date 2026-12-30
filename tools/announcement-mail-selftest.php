<?php
// Path: tools/announcement-mail-selftest.php
/**
 * -----------------------------------------------------------------------------
 * E-mailing an announcement: who gets it, and that it goes once 📢✉️ (#1224)
 * -----------------------------------------------------------------------------
 * REAL MySQL and PHP's built-in web server, on a copy of web/. The real job
 * address (/cron/mail-queue), the real form, save handler and API are driven,
 * and the mail queue's rows are read back (and decrypted with this run's own
 * key). The mail server is a closed port on this machine: NOTHING IS SENT.
 *
 * Each kind of person who must NOT be e-mailed has a person of their own, so
 * that removing one condition turns one check red.
 *
 * Approval is stood in for by the one statement Workflow runs on approval
 * (isPublished = 1, updatedByID): the approval screens are not driven here.
 *
 * SELFTEST_PLANT="find|||replace" edits the copy of _core/AnnouncementMail.php
 * (or of SELFTEST_PLANT_FILE, a path under web/) before the run, to prove a
 * check goes red.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_DB_PASS=…] \
 *         [SELFTEST_WEB_PORT=9001] php tools/announcement-mail-selftest.php
 *         The database must be a FRESH load of web/_sql/full_schema.sql; the
 *         account needs PROCESS (information_schema.INNODB_TRX).
 * Exit:   0 only when every check ran and passed; 1 on a failure; 2 refused.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1224
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$sep    = DIRECTORY_SEPARATOR;
$repo   = dirname(__DIR__);
$passed = 0;
$failed = 0;
$state  = ['proc' => null, 'child' => null];

function refuse(string $why): never
{
    echo "REFUSED: {$why}.\nA skipped test reads exactly like a passing one, so this refuses.\n";
    exit(2);
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok === true) {
        $passed++;
        echo "  ✓ {$name}\n";

        return;
    }
    $failed++;
    echo "  ✗ {$name}\n";
    if ($detail !== '') {
        echo '      ' . substr($detail, 0, 600) . "\n";
    }
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    refuse('set SELFTEST_DB_NAME to a database whose name starts with selftest_');
}
foreach (['curl_multi_init', 'proc_open', 'sodium_crypto_secretbox'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this test needs {$needed}()");
    }
}
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$db->set_charset('utf8mb4');
$db->query("SET time_zone = '+00:00'");
if ((int) $db->query('SELECT COUNT(*) FROM tblAnnouncements')->fetch_row()[0] > 0) {
    refuse('the database already holds announcements; load a fresh full_schema.sql');
}

function q(string $sql, array $params = []): array
{
    global $db;
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $result = $stmt->get_result();
    $rows   = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

function setting(string $key, string $value, int $secret = 0): void
{
    $have = q('SELECT 1 FROM tblSettings WHERE settingKey = ? AND siteID IS NULL', [$key]);
    if ($have === []) {
        q('INSERT INTO tblSettings (siteID, settingKey, settingValue, isSensitive) VALUES (NULL, ?, ?, ?)', [$key, $value, $secret]);

        return;
    }
    q('UPDATE tblSettings SET settingValue = ?, isSensitive = ? WHERE settingKey = ? AND siteID IS NULL', [$value, $secret, $key]);
}

// ── A copy of web/, with this run's own connection file and key ──────────────
$child = sys_get_temp_dir() . $sep . 'announce-mail-' . bin2hex(random_bytes(6));
$state['child'] = $child;
mkdir($child . $sep . 'sessions', 0700, true);
$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . $sep . 'web', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($walk as $entry) {
    $to = $child . $sep . 'web' . substr($entry->getPathname(), strlen($repo . $sep . 'web'));
    $entry->isDir() === true ? mkdir($to, 0700, true) : copy($entry->getPathname(), $to);
}
@mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
file_put_contents($child . '/web/_auth_keys/auth_creds.php', "<?php\nreturn " . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true) . ";\n");
$keyText = bin2hex(random_bytes(32));
file_put_contents($child . '/web/_auth_keys/enc.key', $keyText);

$plant = (string) getenv('SELFTEST_PLANT');
if ($plant !== '') {
    [$find, $replace] = explode('|||', $plant, 2);
    $file = $child . '/web/' . ((string) getenv('SELFTEST_PLANT_FILE') ?: '_core/AnnouncementMail.php');
    $code = (string) file_get_contents($file);
    if (substr_count($code, $find) < 1) {
        refuse('the planted text was not found');
    }
    file_put_contents($file, str_replace($find, $replace, $code));
    echo "PLANTED: {$find} -> {$replace}\n";
}

file_put_contents($child . '/router.php', <<<'ROUTER'
<?php
declare(strict_types=1);
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$real = $uri === '/' ? false : realpath($root . $uri);
if ($real !== false && is_file($real) === true && str_ends_with($real, '.php') === false) { readfile($real); return true; }
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
chdir($root);
require $root . '/index.php';
return true;
ROUTER);

register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        // The server's workers are its children: end them with it.
        $pid = (int) proc_get_status($state['proc'])['pid'];
        exec('pkill -P ' . $pid);
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_dir($state['child']) === true) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($state['child'], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $e) {
            $e->isDir() === true ? @rmdir($e->getPathname()) : @unlink($e->getPathname());
        }
        @rmdir($state['child']);
    }
});

// ── Settings: an SMTP route that reaches nobody, and the job's token ─────────
$nonce  = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
$sealed = base64_encode($nonce . sodium_crypto_secretbox('pw', $nonce, sodium_hex2bin(hash('sha256', $keyText))));
foreach (['mail.provider' => 'smtp', 'mail.smtp.host' => '127.0.0.1', 'mail.smtp.port' => '1', 'mail.smtp.security' => 'starttls',
    'mail.smtp.username' => 'box@selftest.invalid', 'mail.defaultFromAddress' => 'office@selftest.invalid', 'site.url' => 'https://portal.selftest.invalid'] as $k => $v) {
    setting($k, $v);
}
setting('mail.smtp.password', $sealed, 1);
$token = 'selftest' . bin2hex(random_bytes(12));
setting('maintenance.cronToken', $token);

// ── Two organisations and one person of each kind ────────────────────────────
q('INSERT INTO tblSites (siteID, siteName, siteKey, isActive) VALUES (2, ?, ?, 1)', ['Second Organisation', 'second']);
$person = static function (string $name, string $email, array $o = []) use ($db): int {
    q('INSERT INTO tblUsers (fullName, emailAddress, isActive, isRootAdmin, isAdmin, notifyPrefs) VALUES (?, ?, ?, ?, ?, ?)',
        [$name, $email, $o['active'] ?? 1, $o['root'] ?? 0, $o['root'] ?? 0, $o['prefs'] ?? null]);
    $id = (int) $db->insert_id;
    foreach ($o['sites'] ?? [1 => 1] as $site => $active) {
        q('INSERT INTO tblUserSites (siteID, userID, isActive) VALUES (?, ?, ?)', [$site, $id, $active]);
    }

    return $id;
};
$off   = json_encode(['announcementsNew' => false]);
$admin = $person('Admin Person', 'admin@selftest.invalid', ['root' => 1]);
$person('Plain Member', 'member@selftest.invalid');
$person('Said No', 'said-no@selftest.invalid', ['prefs' => $off]);
// A shared mailbox: the one who refused has the LOWER number. The database
// keeps addresses unique, so the only way two accounts read one mailbox here
// is a stray space in front (which it counts as different, and sending does not).
$person('Shares No', 'shared@selftest.invalid', ['prefs' => $off]);
$person('Shares Yes', ' Shared@selftest.invalid');
$person('Twin One', 'twins@selftest.invalid');
$person('Twin Two', ' twins@selftest.invalid');
$person('Both No 1', 'bothno@selftest.invalid', ['prefs' => $off]);
$person('Both No 2', ' bothno@selftest.invalid', ['prefs' => $off]);
$person('Switched Off', 'off@selftest.invalid', ['active' => 0]);
$person('Left Here', 'left@selftest.invalid', ['sites' => [1 => 0, 2 => 1]]);
$person('No Membership', 'nomember@selftest.invalid', ['sites' => []]);
$person('Other Org', 'other@selftest.invalid', ['sites' => [2 => 1]]);
$person('Bad Address', 'not-an-address');
$person('[Deleted User]', 'deleted_0@removed.invalid', ['active' => 0]);
$merged = $person('Merged Away', 'merged@selftest.invalid');
$kept   = $person('Kept Account', 'kept@selftest.invalid');

// The erased account exactly as an erasure leaves it. NOT A SEPARATE PROOF:
// the one test of "erased" includes "switched off", so the switched-off
// condition keeps it out too.
$erasedSrc = (string) file_get_contents($repo . '/web/_core/GdprEraser.php');
preg_match("/TOMBSTONE_EMAIL\s*=\s*'([^']+)'/", $erasedSrc, $m) === 1 || refuse('TOMBSTONE_EMAIL was not found');
q('UPDATE tblUsers SET emailAddress = ? WHERE fullName = ?', [str_replace('{rid}', '77', $m[1]), '[Deleted User]']);
q("INSERT INTO tblAccountMergeRequest (siteID, requestedAtUtc, expiresAtUtc, notBeforeUtc, status) VALUES (1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), 'completed')");
$mergeId = (int) $db->insert_id;
q("INSERT INTO tblAccountMergeSide (requestID, userID, side) VALUES (?, ?, 'duplicate')", [$mergeId, $merged]);

$password = 'Sel' . bin2hex(random_bytes(8)) . '!9x';
q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', [$admin, 'selftest-announce', password_hash($password, PASSWORD_DEFAULT)]);

$EXPECT_ONE = ['admin@selftest.invalid', 'kept@selftest.invalid', 'member@selftest.invalid', 'shared@selftest.invalid', 'twins@selftest.invalid'];

// ── The web server ───────────────────────────────────────────────────────────
$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9001;
$env  = getenv();
$env['PORTAL_ENV'] = 'prod';
$env['PHP_CLI_SERVER_WORKERS'] = '4';
$state['proc'] = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . '/sessions', '-d', 'error_log=' . $child . '/php-errors.log', '-d', 'log_errors=1',
        '-d', 'display_errors=0', '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . $port, '-t', $child . '/web/public_html', $child . '/router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . '/server.log', 'a'], 2 => ['file', $child . '/server.log', 'a']],
    $pipes, $child, $env
);

$jar    = $child . '/cookies.txt';
$handle = static function (string $path, ?string $post, array $headers = [], bool $cookies = true) use ($port, $jar): CurlHandle {
    $h = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => array_merge(['Expect:'], $headers)]);
    if ($cookies === true) {
        curl_setopt_array($h, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    }
    if ($post !== null) {
        curl_setopt($h, CURLOPT_POSTFIELDS, $post);
    }

    return $h;
};
$http = static function (string $path, ?array $post = null) use ($handle): string {
    $h    = $handle($path, $post === null ? null : http_build_query($post));
    $body = (string) curl_exec($h);
    unset($h); // writes the cookie jar

    return $body;
};
for ($i = 0; $i < 80; $i++) {
    usleep(250000);
    if ($http('/login') !== '') {
        break;
    }
}
$csrf = static function (string $html): string {
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m);

    return $m[1] ?? '';
};
$http('/login', ['csrf_token' => $csrf($http('/login')), 'username' => 'selftest-announce', 'password' => $password]);

$job = static function () use ($handle, $token): string {
    $h = $handle('/cron/mail-queue', null, ['Authorization: Bearer ' . $token], false);

    return (string) curl_exec($h);
};

/** The addresses queued for one announcement, lower-cased and sorted. */
$queued = static function (int $id): array {
    $list = array_map(static fn (array $r): string => strtolower($r['toRecipients']), q('SELECT toRecipients FROM tblMailQueue WHERE origin = ?', ['announcement:' . $id]));
    sort($list);

    return $list;
};
$row  = static fn (int $id): array => q('SELECT * FROM tblAnnouncements WHERE announcementID = ?', [$id])[0];
$make = static function (array $o = []) use ($db): int {
    static $n = 0;
    $n++;
    // `emailLiveAt` as the portal's own routes leave it: set when live AND ticked.
    $liveAt = ($o['published'] ?? 1) === 1 && ($o['tick'] ?? 1) === 1 ? ($o['createdAt'] ?? gmdate('Y-m-d H:i:s')) : null;
    $liveAt = array_key_exists('liveAt', $o) === true ? $o['liveAt'] : $liveAt;
    q('INSERT INTO tblAnnouncements (siteID, title, slug, body, isPublished, isDeleted, emailMembers, publishAt, expiresAt, createdAt, updatedAt, emailLiveAt) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, UTC_TIMESTAMP()), COALESCE(?, UTC_TIMESTAMP()), ?)', [
            $o['site'] ?? 1, $o['title'] ?? 'Notice ' . $n, 'notice-' . $n, $o['body'] ?? 'Words of notice ' . $n,
            $o['published'] ?? 1, $o['deleted'] ?? 0, $o['tick'] ?? 1, $o['publishAt'] ?? null, $o['expiresAt'] ?? null,
            $o['createdAt'] ?? null, $o['updatedAt'] ?? null, $liveAt,
        ]);

    return (int) $db->insert_id;
};
$at = static fn (string $when): string => gmdate('Y-m-d H:i:s', strtotime($when));

echo "\nA  Who is e-mailed, once\n";
$a   = $make(['title' => 'Boiler <b>broken</b>', 'body' => "No heating.\n<a href=\"https://evil.invalid\">Press</a>"]);
$was = $row($a)['updatedAt'];
sleep(1);
$answer = $job();
check('A01 the job answers ok', str_contains($answer, '"status":"ok"') || str_contains($answer, '"status":"busy"'), $answer);
check('A02 exactly the members who may have it, one message per address', $queued($a) === $EXPECT_ONE, implode(', ', $queued($a)));
$r = $row($a);
check('A03 the claim and the number are recorded', $r['emailedAt'] !== null && (int) $r['emailedCount'] === count($EXPECT_ONE), json_encode($r));
check('A04 sending did not count as an edit', $r['updatedAt'] === $was);
$m = q('SELECT * FROM tblMailQueue WHERE origin = ? LIMIT 1', ['announcement:' . $a])[0];
$open = static function (string $stored) use ($keyText): string {
    $bin = (string) base64_decode($stored, true);

    return (string) sodium_crypto_secretbox_open(substr($bin, 24), substr($bin, 0, 24), sodium_hex2bin(hash('sha256', $keyText)));
};
$text = $open((string) $m['bodyText']);
$html = $open((string) $m['bodyHtml']);
check('A05 bulk priority, the organisation, a use-by time', (int) $m['priority'] === 9 && (int) $m['siteID'] === 1 && $m['expiresAt'] !== null, json_encode([$m['priority'], $m['siteID'], $m['expiresAt']]));
check('A06 title, words, the link and how to switch off', str_contains($text, 'Boiler <b>broken</b>') && str_contains($text, 'No heating.')
    && str_contains($text, 'https://portal.selftest.invalid/announcements/view?slug=notice-') && str_contains($text, 'https://portal.selftest.invalid/account/notifications'), $text);
check('A07 what the author typed is never HTML', str_contains($html, '&lt;a href=') && str_contains($html, '<a href="https://evil') === false && str_contains($html, '<b>broken') === false, $html);
// A later second: MySQL counts a row "changed" only when a value differs, so a
// re-claim in the same second would report nothing and hide a missing guard.
sleep(2);
$job();
check('A08 a second run sends nothing more', count($queued($a)) === count($EXPECT_ONE));
q('UPDATE tblAnnouncements SET title = ?, updatedAt = UTC_TIMESTAMP() WHERE announcementID = ?', ['Edited', $a]);
$job();
check('A09 an edit afterwards does not send again', count($queued($a)) === count($EXPECT_ONE));
$o = $make(['site' => 2]);
$job();
check('A10 the second organisation gets only its own members', $queued($o) === ['left@selftest.invalid', 'other@selftest.invalid'], implode(', ', $queued($o)));

echo "\nB  What is not due\n";
$no = [
    'B01 not ticked (every announcement from before the upgrade)' => $make(['tick' => 0]),
    'B02 a draft'                                                 => $make(['published' => 0]),
    'B03 deleted before sending'                                  => $make(['deleted' => 1]),
    'B04 a future publish time'                                   => $make(['publishAt' => $at('+1 day')]),
    'B05 already expired'                                         => $make(['expiresAt' => $at('-1 minute')]),
    'B06 went live more than three days ago'                      => $make(['publishAt' => $at('-5 days'), 'createdAt' => $at('-6 days'), 'updatedAt' => $at('-6 days')]),
];
$job();
foreach ($no as $name => $id) {
    check($name, $queued($id) === [] && $row($id)['emailedAt'] === null, implode(', ', $queued($id)));
}
$later = $no['B04 a future publish time'];
q('UPDATE tblAnnouncements SET publishAt = ? WHERE announcementID = ?', [$at('-1 minute'), $later]);
$job();
check('B07 once its time arrives it goes', count($queued($later)) === count($EXPECT_ONE));
/** Run the portal's own code in a child, with its start-up. Returns [status, output]. */
$portal = static function (string $code) use ($child): array {
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('$_SERVER["HTTP_HOST"]="localhost"; $_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["REQUEST_URI"]="/"; '
        . 'require ' . var_export($child . '/web/_core/bootstrap.php', true) . '; ' . $code) . ' 2>&1', $output, $status);

    return [$status, implode(' ', $output)];
};
// Written ten days ago, approved now: Workflow's own publish step.
$appr = $make(['published' => 0, 'createdAt' => $at('-10 days'), 'updatedAt' => $at('-10 days')]);
$approve = $portal('$m = new ReflectionMethod(\\Portal\\Core\\Workflow::class, "applySubjectEffect"); '
    . '$m->invoke(null, \\Portal\\Core\\App::db(), ["workflowKey" => "announcement_publish", "recordID" => ' . $appr . ', "siteID" => 1], "approved", ' . $admin . ');');
$job();
check('B08 approved days after it was written, it goes', count($queued($appr)) === count($EXPECT_ONE));

echo "\nC  Nothing is used up when it cannot go, or half-goes\n";
setting('mail.smtp.host', '');
$c = $make();
$job();
check('C01 with no mail route set up it is not claimed', $row($c)['emailedAt'] === null && $queued($c) === []);
setting('mail.smtp.host', '127.0.0.1');
// The queue refuses the THIRD message: the claim and the first two must go too.
$db->query("CREATE TRIGGER zzAnnounceRefuse BEFORE INSERT ON tblMailQueue FOR EACH ROW BEGIN "
    . "IF NEW.origin = 'announcement:{$c}' AND (SELECT COUNT(*) FROM tblMailQueue WHERE origin = NEW.origin) >= 2 THEN SIGNAL SQLSTATE '45000'; END IF; END");
$answer = $job();
check('C02 a failure part way: nothing kept, not claimed', $row($c)['emailedAt'] === null && $queued($c) === [], json_encode($queued($c)));
check('C03 ...and the job still answers for its mail and text steps', str_contains($answer, '"textsRan"'), $answer);
$db->query('DROP TRIGGER zzAnnounceRefuse');
$job();
check('C04 the next run sends it, once each', $queued($c) === $EXPECT_ONE, implode(', ', $queued($c)));

echo "\nD  Two runs at once\n";
$d    = $make();
$hold = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$hold->begin_transaction();
$hold->query("SELECT 1 FROM tblAnnouncements WHERE announcementID = {$d} FOR UPDATE");
$multi = curl_multi_init();
$two   = [];
foreach ([0, 1] as $i) {
    $two[$i] = $handle('/cron/mail-queue', null, ['Authorization: Bearer ' . $token], false);
    curl_multi_add_handle($multi, $two[$i]);
}
$waiting = 0;
for ($i = 0; $i < 200 && $waiting < 2; $i++) {
    curl_multi_exec($multi, $running);
    usleep(100000);
    $waiting = (int) $db->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'")->fetch_row()[0];
}
$hold->commit();
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.2);
} while ($running > 0);
check('D01 both runs really were waiting on the same announcement', $waiting === 2, "waiting: {$waiting}");
check('D02 it was queued once', $queued($d) === $EXPECT_ONE, implode(', ', $queued($d)));

echo "\nE  The form, the save, the page and the API\n";
q('UPDATE tblMailRouteState SET jobLastRanAt = UTC_TIMESTAMP() - INTERVAL 2 HOUR');
$form = $http('/announcements/manage?edit=0');
check('E01 the box is offered, off, with the number it would reach', preg_match('/name="emailMembers" value="1"\s*>/', $form) === 1 && str_contains($form, 'It would reach 5 email addresses') === false && str_contains($form, 'It would reach 5 e-mail addresses'), substr(strip_tags($form), 0, 200));
$post = ['csrf_token' => $csrf($form), 'announcementID' => '0', 'title' => 'From the form', 'body' => 'Typed', 'isPublished' => '1', 'emailMembersShown' => '1', 'emailMembers' => '1', 'publishAt' => '2099-01-01T10:00'];
$page = $http('/announcements/save', $post);
$f    = (int) q("SELECT announcementID FROM tblAnnouncements WHERE title = 'From the form'")[0]['announcementID'];
check('E02 the save stores the tick', (int) $row($f)['emailMembers'] === 1);
$page = $http('/announcements/manage?edit=' . $f);
check('E03 it says it will go when live, and that the job is not running', str_contains($page, 'It will be e-mailed when it goes live.') && str_contains($page, 'has not run in the last 15 minutes'));
$post = ['csrf_token' => $csrf($page), 'announcementID' => (string) $f, 'title' => 'From the form', 'body' => 'Typed', 'isPublished' => '1', 'publishAt' => '2099-01-01T10:00'];
$http('/announcements/save', $post);
check('E04 a save from a form that drew no box leaves the tick', (int) $row($f)['emailMembers'] === 1);
$post['csrf_token']        = $csrf($http('/announcements/manage?edit=' . $f));
$post['emailMembersShown'] = '1';
$http('/announcements/save', $post);
check('E05 unticking it is saved', (int) $row($f)['emailMembers'] === 0);
$page = $http('/announcements/manage?edit=' . $a);
check('E06 once queued with messages waiting: said, and the box stays to stop them', str_contains($page, 'E-mail put in the queue for 5 people on ') && str_contains($page, 'Still waiting to go: 5.') && str_contains($page, 'Untick and save to stop'));
$post = ['csrf_token' => $csrf($page), 'announcementID' => (string) $a, 'title' => 'Edited again', 'body' => 'x', 'isPublished' => '1', 'emailMembersShown' => '1'];
$http('/announcements/save', $post);
check('E07 unticking one already queued is saved and stops what was waiting; it stays queued-once', (int) $row($a)['emailMembers'] === 0 && $row($a)['emailedAt'] !== null && $queued($a) === []);
check('E07b with nothing waiting there is no box any more', str_contains($http('/announcements/manage?edit=' . $a), 'name="emailMembers"') === false);
$view = $http('/announcements/view?slug=' . $row($a)['slug']);
check('E08 the announcement\'s page tells an administrator', str_contains($view, 'E-mail put in the queue for 5 people'));

$api = static function (string $action, array $body) use ($handle, $http, $csrf): array {
    $token = $csrf($http('/announcements/manage?edit=0'));
    $h     = $handle('/api/announcements/' . $action, (string) json_encode($body), ['Content-Type: application/json', 'X-CSRF-TOKEN: ' . $token]);
    $raw   = (string) curl_exec($h);
    $code  = (int) curl_getinfo($h, CURLINFO_HTTP_CODE);
    unset($h);

    return ['code' => $code, 'data' => (array) (json_decode($raw, true)['data'] ?? []), 'raw' => $raw];
};
$made = $api('create', ['title' => 'By API', 'body' => 'b', 'isPublished' => false, 'emailMembers' => true]);
$n    = (int) ($made['data']['announcementID'] ?? 0);
check('E09 the API accepts the tick and returns the facts', $made['code'] === 201 && ($made['data']['emailMembers'] ?? null) === true && array_key_exists('emailedAt', $made['data']) && $made['data']['emailedAt'] === null, $made['raw']);
$bad = $api('create', ['title' => 'Text false', 'body' => 'b', 'emailMembers' => 'false']);
check('E10 the text "false" is refused, not read as yes', $bad['code'] === 400, $bad['raw']);
$up = $api('update', ['announcementID' => $a, 'emailMembers' => false]);
check('E11 an API update of one already queued keeps how many were queued', ($up['data']['emailMembers'] ?? null) === false && ($up['data']['emailedCount'] ?? null) === 5 && ($up['data']['emailsStopped'] ?? null) === 0, $up['raw']);
$up = $api('update', ['announcementID' => $n, 'emailMembers' => false]);
check('E12 ...and can untick one that is waiting', ($up['data']['emailMembers'] ?? null) === false && (int) $row($n)['emailMembers'] === 0, $up['raw']);

echo "\nG  Withdrawn after it was queued: what is still waiting does not go\n";
$waitingOne = static function () use ($make, $job, $queued, $EXPECT_ONE): int {
    static $n = 0;
    $n++;
    $id = $make(['title' => 'Withdraw ' . $n]);
    $job();
    $queued($id) === $EXPECT_ONE || refuse('a withdrawal check could not queue its announcement first');

    return $id;
};
/** Post the edit form as drawn, with the given changes (a null value leaves the field out). */
$save = static function (int $id, array $changes) use ($http, $csrf, $row): string {
    $page = $http('/announcements/manage?edit=' . $id);
    $post = array_filter(array_merge(['csrf_token' => $csrf($page), 'announcementID' => (string) $id, 'title' => $row($id)['title'], 'body' => 'b',
        'isPublished' => '1', 'emailMembersShown' => '1', 'emailMembers' => '1'], $changes), static fn ($v): bool => $v !== null);
    $http('/announcements/save', $post);

    return $http('/announcements/manage');
};
$words = 'e-mails still waiting were stopped; ones already sent cannot be recalled.';
$keep  = $waitingOne();

$x    = $waitingOne();
$form = $http('/announcements/manage?edit=' . $x);
check('G01 while messages wait, the form says how many and offers to stop them', str_contains($form, 'Still waiting to go: 5.') && str_contains($form, 'Untick and save to stop'));
$after = $save($x, ['title' => 'Only the title']);
check('G02 an ordinary edit stops nothing and says nothing of it', $queued($x) === $EXPECT_ONE && str_contains($after, 'still waiting were stopped') === false, implode(', ', $queued($x)));
$after = $save($x, ['isPublished' => null]);
check('G03 unpublished on the page: stopped, and the page says how many', $queued($x) === [] && str_contains($after, '5 ' . $words), implode(', ', $queued($x)));
$page = $http('/announcements/manage?edit=' . $x);
check('G03b the page then says they were stopped, not that people have it', str_contains($page, 'E-mail put in the queue for 5 people') && str_contains($page, 'but 5 of those messages were stopped before being sent'));
$save($x, []);
$job();
check('G04 published again: not sent again', (int) $row($x)['isPublished'] === 1 && $queued($x) === []);

$x     = $waitingOne();
$after = $save($x, ['emailMembers' => null]);
check('G05 the tick removed on the page', $queued($x) === [] && str_contains($after, '5 ' . $words), implode(', ', $queued($x)));
$x = $waitingOne();
$save($x, ['publishAt' => '2099-01-01T10:00']);
check('G06 moved to a future publish time', $queued($x) === [], implode(', ', $queued($x)));
$x = $waitingOne();
$save($x, ['expiresAt' => '2001-01-01T10:00']);
check('G07 expired', $queued($x) === [], implode(', ', $queued($x)));

$x    = $waitingOne();
$form = $http('/announcements/manage');
$http('/announcements/delete', ['csrf_token' => $csrf($form), 'announcementID' => (string) $x]);
$after = $http('/announcements/manage');
check('G08 deleted on the page', $queued($x) === [] && str_contains($after, 'Announcement deleted. 5 ' . $words), implode(', ', $queued($x)));
$x  = $waitingOne();
$up = $api('delete', ['announcementID' => $x]);
check('G09 deleted through the API', $queued($x) === [] && ($up['data']['emailsStopped'] ?? null) === 5, $up['raw']);
$x  = $waitingOne();
$up = $api('update', ['announcementID' => $x, 'isPublished' => false]);
check('G10 unpublished through the API', $queued($x) === [] && ($up['data']['emailsStopped'] ?? null) === 5, $up['raw']);
$x  = $waitingOne();
$up = $api('update', ['announcementID' => $x, 'emailMembers' => false]);
check('G11 the tick removed through the API', $queued($x) === [] && ($up['data']['emailsStopped'] ?? null) === 5, $up['raw']);

// Any other route (nobody's page): only the mail job's own check can catch it,
// and it must do so BEFORE it sends, so no sending attempt is made.
$x = $waitingOne();
q('UPDATE tblMailQueue SET nextAttemptAt = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, attempts = 0 WHERE origin = ?', ['announcement:' . $x]);
q('UPDATE tblAnnouncements SET isDeleted = 1 WHERE announcementID = ?', [$x]);
$before = (int) q('SELECT COALESCE(MAX(emailLogID), 0) AS n FROM tblEmailLog')[0]['n'];
$job();
$lines = q('SELECT errorCode FROM tblEmailLog WHERE emailLogID > ? AND subject = ?', [$before, $row($x)['title']]);
check('G12 withdrawn by any other route: the job drops them before sending', $queued($x) === [] && count($lines) === 5 && array_unique(array_column($lines, 'errorCode')) === ['withdrawn'], json_encode($lines));
check('G13 another announcement\'s waiting messages are untouched', $queued($keep) === $EXPECT_ONE, implode(', ', $queued($keep)));

// Erasing a person takes their waiting message (the erasure's own queue step).
[$status, $output] = $portal('\\Portal\\Core\\MailQueue::eraseAddress(\\Portal\\Core\\App::db(), "member@selftest.invalid");');
check('G14 an erasure removes that person\'s waiting message and nobody else\'s', $status === 0 && $queued($keep) === array_values(array_diff($EXPECT_ONE, ['member@selftest.invalid'])), implode(', ', $queued($keep)) . ' ' . $output);

echo "\nH  Old news is never e-mailed, and only going live starts the three days\n";
$old  = $at('-40 days');
$stamp = static fn (int $id): ?string => $row($id)['emailLiveAt'];
$pinned = $make(['createdAt' => $old, 'updatedAt' => $old]);
$save($pinned, ['isPinned' => '1']);
$moved = $row($pinned)['updatedAt'] > $at('-1 hour');
$job();
check('H01 pinning a 40-day-old, never-sent announcement sends nothing', $moved && (int) $row($pinned)['isPinned'] === 1 && $queued($pinned) === [] && $stamp($pinned) === $old, implode(', ', $queued($pinned)));
check('H02 ...and the page says why', str_contains($http('/announcements/manage?edit=' . $pinned), 'It was not e-mailed: more than 3 days have passed since it went live with the box ticked.'));
$author = $person('Old Author', 'old-author@selftest.invalid', ['sites' => []]);
$erased = $make(['createdAt' => $old, 'updatedAt' => $old]);
q('UPDATE tblAnnouncements SET createdByID = ? WHERE announcementID = ?', [$author, $erased]);
q('UPDATE tblAnnouncements SET updatedAt = ? WHERE announcementID = ?', [$old, $erased]);
// What an erasure does to the row: the author's number is cleared, which moves updatedAt.
q('UPDATE tblAnnouncements SET createdByID = NULL WHERE announcementID = ?', [$erased]);
$moved = $row($erased)['updatedAt'] > $at('-1 hour');
$job();
check('H03 erasing its author sends nothing', $moved && $queued($erased) === [], implode(', ', $queued($erased)));
$never = $make(['liveAt' => null]);
$job();
check('H04 a ticked, published row with no live moment is never due', $queued($never) === [] && $row($never)['emailedAt'] === null);

// Each route that publishes or ticks. A past stamp shows that it was set anew, or left alone.
$draft = static fn (): int => $make(['published' => 0, 'createdAt' => $old, 'updatedAt' => $old, 'liveAt' => null]);
$fresh = static fn (int $id): bool => $stamp($id) !== null && $stamp($id) > $at('-1 hour');
$y = $draft();
$save($y, []);
check('H05 published on the page: the days start', $fresh($y));
$y = $make(['tick' => 0, 'createdAt' => $old, 'updatedAt' => $old]);
$save($y, []);
check('H06 ticked on the page while live: the days start', $fresh($y));
$y = $make(['createdAt' => $old, 'updatedAt' => $old]);
$save($y, ['title' => 'Only a new title']);
check('H07 an edit of one already live and ticked leaves the moment alone', $stamp($y) === $old);
$token2 = $csrf($http('/announcements/manage?edit=0'));
$http('/announcements/save', ['csrf_token' => $token2, 'announcementID' => '0', 'title' => 'New and live', 'body' => 'b', 'isPublished' => '1', 'emailMembersShown' => '1', 'emailMembers' => '1']);
check('H08 created on the page, live and ticked: the days start', $fresh((int) q("SELECT announcementID FROM tblAnnouncements WHERE title = 'New and live'")[0]['announcementID']));
$y = (int) ($api('create', ['title' => 'API live', 'body' => 'b', 'emailMembers' => true])['data']['announcementID'] ?? 0);
check('H09 created through the API, live and ticked: the days start', $y > 0 && $fresh($y));
$y = $draft();
$api('update', ['announcementID' => $y, 'isPublished' => true]);
check('H10 published through the API: the days start', $fresh($y));
$y = $make(['tick' => 0, 'createdAt' => $old, 'updatedAt' => $old]);
$api('update', ['announcementID' => $y, 'emailMembers' => true]);
check('H11 ticked through the API while live: the days start', $fresh($y));
$y = $make(['createdAt' => $old, 'updatedAt' => $old]);
$api('update', ['announcementID' => $y, 'isPinned' => true]);
check('H12 an API edit of one already live and ticked leaves the moment alone', $stamp($y) === $old);
$y = $draft();
q("DELETE FROM tblWorkflowSteps WHERE workflowID IN (SELECT workflowID FROM tblWorkflows WHERE workflowKey = 'announcement_publish')");
[$status, $output] = $portal('require ' . var_export($child . '/web/_apps/announcements/_workflow-gate.php', true) . '; '
    . '$r = announcements_workflow_gate_publish(\\Portal\\Core\\App::db(), 1, ' . $y . ', ' . $admin . ', "x", "x", "updated"); echo $r["status"];');
check('H13 published by the approval gate with no approval set up: the days start', str_contains($output, 'published_direct') && $fresh($y), $output);

// A run takes five announcements at most: clear what the checks above left due.
$job();
$job();
$job();
// Ticked while scheduled 40 days ago, so invisible ever since; now let it out.
$scheduled = static fn (): int => $make(['createdAt' => $old, 'updatedAt' => $old, 'publishAt' => '2099-01-01 10:00:00']);
$y = $scheduled();
$save($y, []); // the helper posts no publish time, which clears it
$sentNow = $fresh($y);
$job();
check('H14 a scheduled one whose time is cleared on the page is sent', $sentNow && $queued($y) !== [], $stamp($y) . ' / ' . implode(', ', $queued($y)));
$y = $scheduled();
$api('update', ['announcementID' => $y, 'publishAt' => gmdate('c', time() - 30)]);
$sentNow = $fresh($y);
$job();
check('H15 a scheduled one brought forward to now through the API is sent', $sentNow && $queued($y) !== [], $stamp($y) . ' / ' . implode(', ', $queued($y)));
$y = $make(['createdAt' => $old, 'updatedAt' => $old, 'publishAt' => $at('-39 days')]);
$api('update', ['announcementID' => $y, 'publishAt' => gmdate('c', time() - 30 * 86400)]);
$job();
check('H16 changing the time of one already visible does not restart the days', $stamp($y) === $old && $queued($y) === [], implode(', ', $queued($y)));
$y = $make(['createdAt' => $old, 'updatedAt' => $old, 'expiresAt' => $at('-30 days')]);
$api('update', ['announcementID' => $y, 'expiresAt' => '2099-01-01T00:00:00Z']);
$api('update', ['announcementID' => $y, 'expiresAt' => null]);
$save($y, []);
$job();
check('H17 an old expired one, extended or un-expired, is not sent', $stamp($y) === $old && $queued($y) === [], implode(', ', $queued($y)));

echo "\nF  Records\n";
$log = q("SELECT activityDescription AS description FROM tblActivityLogs WHERE activityType = 'AnnouncementsEmailed'");
check('F01 the job records numbers, never an address or a title', $log !== [] && preg_grep('/@|Notice|Boiler/', array_column($log, 'description')) === [], json_encode($log));
$errors = (string) @file_get_contents($child . '/php-errors.log');
check('F02 no PHP warning or fatal error', preg_match('/PHP (Fatal|Warning|Parse|Notice|Deprecated)/', $errors) !== 1, $errors);

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 && $passed > 0 ? 0 : 1);
