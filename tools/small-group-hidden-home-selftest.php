<?php
// Path: tools/small-group-hidden-home-selftest.php
/**
 * -----------------------------------------------------------------------------
 * A switched-off host's home is hidden from their small group, never deleted
 * (#1086; D-306) — self-test over HTTP, on the real pages
 * -----------------------------------------------------------------------------
 * A group's usual meeting place and each home on its list name a HOST. While
 * that account is switched off, no page or export may print the address, map
 * position, what3words, short name or map link; nothing is written, so it comes
 * back when the account is switched on; and saving a form must not overwrite
 * the hidden address. A place nobody lives at stays visible.
 *
 * The address look-up company is stood in for by a small local server (the
 * copy of Geocoder.php is pointed at it), which writes down what it was asked,
 * so section F shows a stored hidden address is never sent to it.
 *
 * WHAT IT CANNOT DO, said plainly: it reads the HTML and drives one worker, so
 * it does not show the confirmation box a real browser draws.
 *
 * SAFETY: writes rows, so it REFUSES unless the database name starts
 * `selftest_`. Its people are numbered 918601-918604 and its group 918601;
 * they are removed at the start and the end. It switches `small-groups.enabled`
 * on and puts it back.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_hidden SELFTEST_DB_PASS=… SELFTEST_DB_PORT=… \
 *         php tools/small-group-hidden-home-selftest.php
 *         The database must already hold `web/_sql/full_schema.sql`. The
 *         look-up stand-in takes SELFTEST_WEB_PORT + 2.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1086
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$sep  = DIRECTORY_SEPARATOR;
$repo = dirname(__DIR__);

$passed = 0;
$failed = 0;
$state  = ['proc' => null, 'stub' => null, 'child' => null, 'setting' => false, 'geo' => null, 'started' => false, 'cleaned' => false];

const LEADER = 918601;
const HOST   = 918602; // host of the usual place
const HOST2  = 918603; // host of a listed home
const MEMBER = 918604;
const SGROUP = 918601;

function refuse(string $why): never
{
    echo "REFUSED: {$why}.\n";
    echo "Nothing more was checked, and this run fails. A skipped test reads exactly\n";
    echo "like a passing one, which is why this refuses rather than skipping.\n";
    exit(2);
}
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok === true) {
        $passed += 1;
        echo "  ✓ {$name}\n";
        return;
    }
    $failed += 1;
    echo "  ✗ {$name}\n";
    if ($detail !== '') {
        echo '      ' . $detail . "\n";
    }
}
function head(string $title): void
{
    echo "\n{$title}\n";
}

// ── What it needs ────────────────────────────────────────────────────────────
$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}')");
}
foreach (['curl_init', 'proc_open', 'token_get_all'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this test needs {$needed}(), which this PHP does not have");
    }
}
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;
$port   = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 8802;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
} catch (Throwable $e) {
    refuse("could not reach {$dbName} on {$dbHost}:{$dbPort}");
}
$tables = (int) ($db->query('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetch_assoc()['n'] ?? 0);
if ($tables < 100) {
    refuse("the database holds only {$tables} tables — load web/_sql/full_schema.sql first");
}

function q(string $sql, string $types = '', array $values = [])
{
    global $db;
    $stmt = $db->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$values);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();

    return $result === false ? true : $result;
}
function one(string $sql, string $types = '', array $values = []): ?array
{
    $result = q($sql, $types, $values);
    if ($result === true) {
        return null;
    }
    $row = $result->fetch_assoc();

    return $row === null ? null : $row;
}

function removeWorld(): void
{
    global $db;
    $list = implode(',', [LEADER, HOST, HOST2, MEMBER]);
    $db->query('DELETE FROM `tblSmallGroups` WHERE `groupID` = ' . SGROUP);
    $rs = $db->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'tblUsers'");
    while ($row = $rs->fetch_assoc()) {
        try {
            $db->query('DELETE FROM `' . $row['TABLE_NAME'] . '` WHERE `' . $row['COLUMN_NAME'] . "` IN ({$list})");
        } catch (Throwable $e) {
        }
    }
    $db->query("DELETE FROM `tblActivityLogs` WHERE `userID` IN ({$list})");
    $db->query("DELETE FROM `tblUsers` WHERE `userID` IN ({$list})");
}

function cleanup(): void
{
    global $state;
    if ($state['started'] === false || $state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    foreach (['proc', 'stub'] as $which) {
        if (is_resource($state[$which]) === true) {
            proc_terminate($state[$which]);
            proc_close($state[$which]);
        }
    }
    try {
        if (is_array($state['geo']) === true) {
            foreach ($state['geo'] as $key => $value) {
                if ($value === null) {
                    q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
                } else {
                    q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL', 'ss', [$value, $key]);
                }
            }
            q('DELETE FROM `tblGeocodeCache` WHERE `latitude` = 11.1111111');
        }
        if ($state['setting'] !== false) {
            if ($state['setting'] === null) {
                q("DELETE FROM `tblSettings` WHERE `settingKey` = 'small-groups.enabled' AND `siteID` IS NULL");
            } else {
                q("UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = 'small-groups.enabled' AND `siteID` IS NULL", 's', [$state['setting']]);
            }
        }
        removeWorld();
    } catch (Throwable $e) {
        echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_dir($child) === true && str_starts_with($child, sys_get_temp_dir()) === true) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $entry) {
            $entry->isDir() === true ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($child);
    }
}

// ── Set-up ──────────────────────────────────────────────────────────────────
$state['started'] = true;
register_shutdown_function('cleanup');
removeWorld();

$row = one("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'small-groups.enabled' AND `siteID` IS NULL");
$state['setting'] = $row === null ? null : (string) $row['settingValue'];
if ($row === null) {
    q("INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, 'small-groups.enabled', '1', '0', 0)");
} else {
    q("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingKey` = 'small-groups.enabled' AND `siteID` IS NULL");
}
$siteId = (int) (one('SELECT MIN(`siteID`) AS n FROM `tblSites` WHERE `isActive` = 1')['n'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
foreach ([LEADER => 'leader', HOST => 'host', HOST2 => 'host2', MEMBER => 'member'] as $id => $who) {
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`, `createdAt`) VALUES (?, ?, ?, 1, 0, 0, NOW())',
        'iss', [$id, 'Selftest Hidden ' . $who, $who . '.hidden@selftest.invalid']);
    q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'selftest-hidden-' . $who, $hash]);
    q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, 0, 0)', 'ii', [$id, $siteId]);
}

// ── A copy of web/, so a planted fault never touches the repository ─────────
$child = sys_get_temp_dir() . $sep . 'hidden-home-' . bin2hex(random_bytes(6));
$state['child'] = $child;
mkdir($child, 0700, true);
$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . $sep . 'web', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
$copied = 0;
foreach ($walk as $entry) {
    $to = $child . $sep . 'web' . substr($entry->getPathname(), strlen($repo . $sep . 'web'));
    if ($entry->isDir() === true) {
        mkdir($to, 0700, true);
        continue;
    }
    copy($entry->getPathname(), $to);
    $copied++;
}
if ($copied < 100) {
    refuse("the copy of web/ holds only {$copied} files");
}
// 🌍 The copy's two look-up addresses point at a local stand-in, which writes
//    down every address it is asked about. Each must be found exactly once.
$stubPort = $port + 2;
$geoPath  = $child . $sep . 'web' . $sep . '_core' . $sep . 'Geocoder.php';
$geoSrc   = (string) file_get_contents($geoPath);
foreach (["'https://maps.googleapis.com/maps/api/geocode/json'" => "'http://127.0.0.1:{$stubPort}/google'",
          "'https://nominatim.openstreetmap.org'"               => "'http://127.0.0.1:{$stubPort}/nominatim'"] as $from => $to) {
    if (substr_count($geoSrc, $from) !== 1) {
        refuse("the copy of Geocoder.php does not hold {$from} exactly once");
    }
    $geoSrc = str_replace($from, $to, $geoSrc);
}
file_put_contents($geoPath, $geoSrc);
file_put_contents($child . $sep . 'stub.php', <<<'STUB'
<?php
declare(strict_types=1);
file_put_contents(__DIR__ . '/stub-asked.log', (string) ($_GET['q'] ?? $_GET['address'] ?? '?') . "\n", FILE_APPEND);
header('Content-Type: application/json');
echo json_encode([['lat' => '11.1111111', 'lon' => '0.2222222', 'display_name' => 'Stand-in place']]);
STUB);
touch($child . $sep . 'stub-asked.log');
$state['stub'] = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $stubPort, $child . $sep . 'stub.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'stub.log', 'a'], 2 => ['file', $child . $sep . 'stub.log', 'a']], $pipes, $child);
if (is_resource($state['stub']) === false) {
    refuse('could not start the look-up stand-in');
}
/** What was asked since the last reading, so each check answers for its own request. */
$asked = static function () use ($child, $sep): string {
    $raw = trim((string) file_get_contents($child . $sep . 'stub-asked.log'));
    file_put_contents($child . $sep . 'stub-asked.log', '');

    return $raw;
};

@mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
mkdir($child . $sep . 'sessions', 0700);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));
file_put_contents($child . $sep . 'router.php', <<<'ROUTER'
<?php
// Written by tools/small-group-hidden-home-selftest.php for ONE run. Imitates .htaccess.
declare(strict_types=1);
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (preg_match('#(^|/)\.(?!well-known)#', $uri) === 1) { http_response_code(403); exit('403'); }
if (preg_match('#\.(php\d?|phtml|phar)$#i', $uri) === 1 && in_array($uri, ['/index.php', '/api-docs/index.php', '/error.php'], true) === false) { http_response_code(404); exit('404'); }
$target = $root . '/index.php';
$real   = ($uri === '/' || preg_match('#^/assets/?$#', $uri) === 1) ? false : realpath($root . $uri);
if ($real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR) === true && is_file($real) === true) {
    if (strtolower(pathinfo($real, PATHINFO_EXTENSION)) === 'php') { $target = $real; } else { readfile($real); return true; }
}
$_SERVER['SCRIPT_NAME']     = substr($target, strlen($root));
$_SERVER['PHP_SELF']        = $_SERVER['SCRIPT_NAME'];
$_SERVER['SCRIPT_FILENAME'] = $target;
chdir(dirname($target));
require $target;
return true;
ROUTER);

$startServer = static function () use (&$state, $child, $sep, $port): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
        $state['proc'] = null;
        usleep(400000);
    }
    $env = getenv();
    unset($env['PHP_CLI_SERVER_WORKERS']);
    $env['PORTAL_ENV'] = 'prod';
    $state['proc'] = proc_open(
        [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log',
         '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'max_execution_time=120', '-d', 'opcache.enable=0',
         '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server.log', 'a'], 2 => ['file', $child . $sep . 'server.log', 'a']],
        $pipes,
        $child,
        $env
    );
    if (is_resource($state['proc']) === false) {
        refuse('could not start PHP\'s web server');
    }
};

function req(string $jar, string $method, string $path, ?array $post = null, string $host = ''): array
{
    global $port;
    $handle  = curl_init('http://127.0.0.1:' . $port . $path);
    $headers = ['Expect:', 'Accept-Language: en'];
    if ($host !== '') {
        $headers[] = 'Host: ' . $host;
    }
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => $headers]);
    if ($jar !== '') {
        curl_setopt($handle, CURLOPT_COOKIEJAR, $jar);
        curl_setopt($handle, CURLOPT_COOKIEFILE, $jar);
    }
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post ?? []));
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => '', 'head' => ''];
    }
    $size = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $head = substr((string) $raw, 0, $size);

    return ['status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
            'location' => preg_match('/^Location:\s*(\S+)\s*$/mi', $head, $m) === 1 ? $m[1] : '',
            'body' => substr((string) $raw, $size), 'head' => $head];
}
function token(string $html): string
{
    if (preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m) === 1) {
        return $m[1];
    }

    return preg_match('/<meta name="csrf-token" content="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

function signIn(string $who): string
{
    global $child, $sep, $password;
    $jar = $child . $sep . 'jar-' . $who . '.txt';
    $tok = token(req($jar, 'GET', '/login')['body']);
    $in  = req($jar, 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-hidden-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 || str_contains($in['location'], 'login') === true) {
        refuse("signing in as selftest-hidden-{$who} did not work (HTTP {$in['status']} {$in['location']})");
    }

    return $jar;
}

$startServer();
$up = false;
for ($i = 0; $i < 80; $i++) {
    if (req('', 'GET', '/login')['status'] > 0) {
        $up = true;
        break;
    }
    usleep(250000);
}
if ($up === false) {
    refuse('the test server never answered');
}

/** Any form on a page, as a browser would send it untouched; `$change` overrides fields, null removes one. */
$formAt = static function (string $jar, string $url, string $actionHas, array $change = []): array {
    $page = req($jar, 'GET', $url);
    $dom  = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $page['body']);
    libxml_clear_errors();
    $fields = [];
    $xpath  = '//form[contains(@action, "' . $actionHas . '")][.//input[@name="action" and @value!="remove"] or not(.//input[@name="action"])]'
        . '//*[self::input or self::select or self::textarea]';
    foreach ((new DOMXPath($dom))->query($xpath) as $el) {
        $name = $el->getAttribute('name');
        if ($name === '' || $el->hasAttribute('disabled') === true) {
            continue;
        }
        if ($el->nodeName === 'select') {
            $value = '';
            foreach ($el->getElementsByTagName('option') as $i => $opt) {
                if ($i === 0 || $opt->hasAttribute('selected') === true) {
                    $value = $opt->getAttribute('value');
                }
            }
            $fields[$name] = $value;
        } elseif ($el->nodeName === 'textarea') {
            $fields[$name] = $el->textContent;
        } elseif ($el->getAttribute('type') === 'checkbox') {
            if ($el->hasAttribute('checked') === true) {
                $fields[$name] = $el->getAttribute('value');
            }
        } else {
            $fields[$name] = $el->getAttribute('value');
        }
    }
    $fields['_status'] = $page['status'];
    $fields['_html']   = $page['body'];
    foreach ($change as $k => $v) {
        if ($v === null) {
            unset($fields[$k]);
        } else {
            $fields[$k] = $v;
        }
    }

    return $fields;
};
$postTo = static function (string $jar, string $to, array $fields): array {
    unset($fields['_status'], $fields['_html']);

    return req($jar, 'POST', $to, $fields);
};

// =============================================================================
// The world
// =============================================================================
q("INSERT INTO `tblSmallGroups` (`groupID`, `siteID`, `groupName`, `groupSlug`, `addressLine1`, `city`, `postcode`, `countryCode`, "
    . "`latitude`, `longitude`, `what3words`, `locationVisibility`, `isActive`, `hostUserID`, `placeEnteredByID`, `placeMapAgreed`) "
    . "VALUES (?, ?, 'Selftest Hidden Group', 'selftest-hidden-group', '12 Usualsecret Lane', 'Usualtown', 'US1 1AA', 'GB', "
    . "52.2111111, 0.1333333, 'usual.secret.words', 'site', 1, ?, ?, 1)", 'iiii', [SGROUP, $siteId, HOST, HOST]);
foreach ([[LEADER, 'leader'], [HOST, 'member'], [HOST2, 'member'], [MEMBER, 'member']] as [$who, $role]) {
    q("INSERT INTO `tblSmallGroupMembers` (`siteID`, `groupID`, `userID`, `memberRole`, `status`, `joinedAt`) VALUES (?, ?, ?, ?, 'active', NOW())",
        'iiis', [$siteId, SGROUP, $who, $role]);
}
$addPlace = static function (string $label, string $line1, string $post, string $lat, string $w3w, ?int $host, int $notHome) use ($db, $siteId): int {
    q('INSERT INTO `tblSmallGroupPlaces` (`siteID`, `groupID`, `placeLabel`, `addressLine1`, `city`, `postcode`, `countryCode`, `latitude`, `longitude`, '
        . "`what3words`, `hostUserID`, `placeEnteredByID`, `placeMapAgreed`, `notAHome`) VALUES (?, ?, ?, ?, 'Listtown', ?, 'GB', ?, 0.2, ?, ?, ?, ?, ?)",
        'iisssssiiii', [$siteId, SGROUP, $label, $line1, $post, $lat, $w3w, $host, $host, $host === null ? 0 : 1, $notHome]);

    return (int) $db->insert_id;
};
$homeId = $addPlace('Hanslabel Cottage', '9 Listedsecret Close', 'LC2 2BB', '52.3222222', 'listed.secret.words', HOST2, 0);
$hallId = $addPlace('Selftest Hall', '1 Hall Road', 'HA1 1LL', '52.4444444', 'hall.open.words', null, 1);
$meeting = static function (string $date, ?int $place) use ($db, $siteId): int {
    q('INSERT INTO `tblSmallGroupMeetings` (`siteID`, `groupID`, `meetingDate`, `placeID`) VALUES (?, ?, ?, ?)', 'iisi', [$siteId, SGROUP, $date, $place]);

    return (int) $db->insert_id;
};
$pastUsual = $meeting('2025-01-07', null);
$pastHome  = $meeting('2025-01-14', $homeId);
$next      = $meeting('2099-01-06', $homeId);

// Everything that would say where either home is.
$usualSecrets = ['12 Usualsecret', 'Usualtown', 'US1 1AA', 'US1+1AA', 'usual.secret.words', '52.2111', '0.1333'];
$homeSecrets  = ['Listedsecret', 'LC2 2BB', 'LC2+2BB', 'listed.secret.words', '52.3222', 'Hanslabel'];
$secrets      = array_merge($usualSecrets, $homeSecrets);
$WORDS        = 'Held at a home that is not shown at the moment.';
$found        = static fn (string $body, array $needles): array => array_values(array_filter($needles, static fn (string $n): bool => stripos($body, $n) !== false));
$switch       = static function (int $who, int $on): void {
    q('UPDATE `tblUsers` SET `isActive` = ? WHERE `userID` = ?', 'ii', [$on, $who]);
};
$groupRow = static fn (): array => one('SELECT `addressLine1`, `addressLine2`, `city`, `region`, `postcode`, `countryCode`, `latitude`, `longitude`, `what3words`, '
    . '`hostUserID`, `placeEnteredByID`, `placeMapAgreed`, `notAHome`, `geocodedAt`, `geocodeSource` FROM `tblSmallGroups` WHERE `groupID` = ?', 'i', [SGROUP]) ?? [];
$homeRow  = static fn (): array => one('SELECT `placeLabel`, `addressLine1`, `addressLine2`, `city`, `region`, `postcode`, `countryCode`, `latitude`, `longitude`, `what3words`, '
    . '`hostUserID`, `placeEnteredByID`, `placeMapAgreed`, `notAHome`, `isActive` FROM `tblSmallGroupPlaces` WHERE `placeID` = ?', 'i', [$homeId]) ?? [];

$jarLeader = signIn('leader');
$jarMember = signIn('member');

$base  = '/small-groups';
$pages = [
    'group page (member)'          => [$jarMember, "{$base}/group?id=" . SGROUP],
    'group page (leader)'          => [$jarLeader, "{$base}/group?id=" . SGROUP],
    'edit group'                   => [$jarLeader, "{$base}/manage?id=" . SGROUP],
    'edit group, different place'  => [$jarLeader, "{$base}/manage?id=" . SGROUP . '&newPlace=1'],
    'record a meeting'             => [$jarLeader, "{$base}/meeting?id=" . SGROUP],
    'past meeting at usual place'  => [$jarLeader, "{$base}/meeting?id=" . SGROUP . '&meetingID=' . $pastUsual],
    'past meeting at listed home'  => [$jarLeader, "{$base}/meeting?id=" . SGROUP . '&meetingID=' . $pastHome],
    'planned meeting'              => [$jarLeader, "{$base}/meeting?id=" . SGROUP . '&meetingID=' . $next],
    'add a home'                   => [$jarLeader, "{$base}/place?id=" . SGROUP],
    'edit the listed home'         => [$jarLeader, "{$base}/place?id=" . SGROUP . '&placeID=' . $homeId],
    'directory'                    => [$jarMember, $base],
    'my groups'                    => [$jarMember, "{$base}/mine"],
    'members page'                 => [$jarLeader, "{$base}/members?id=" . SGROUP],
    'report'                       => [$jarLeader, "{$base}/report?id=" . SGROUP . '&from=2020-01-01&to=2099-12-31'],
    'roster export'                => [$jarLeader, "{$base}/export?type=roster&id=" . SGROUP],
    'attendance export'            => [$jarLeader, "{$base}/export?type=attendance&id=" . SGROUP . '&from=2020-01-01&to=2099-12-31'],
];
$get = static fn (string $name): array => req($pages[$name][0], 'GET', $pages[$name][1]);

head('A. Premise: with both hosts switched on, the pages do show the homes');
foreach (['group page (member)' => ['12 Usualsecret', 'Listedsecret', 'Hanslabel'], 'edit group' => ['12 Usualsecret'],
          'past meeting at usual place' => ['12 Usualsecret'], 'past meeting at listed home' => ['Listedsecret'],
          'edit the listed home' => ['Listedsecret']] as $name => $needles) {
    $page = $get($name);
    check("A {$name} shows " . implode(', ', $needles), $page['status'] === 200 && $found($page['body'], $needles) === $needles, "HTTP {$page['status']}");
}

head('B. Both hosts switched off: nothing anywhere says where either home is');
$before = [$groupRow(), $homeRow()];
$switch(HOST, 0);
$switch(HOST2, 0);
foreach (array_keys($pages) as $name) {
    $page = $get($name);
    $leak = $found($page['body'], $secrets);
    check("B {$name}: answers, and holds none of either address", $page['status'] === 200 && $leak === [], "HTTP {$page['status']} " . implode(', ', $leak));
}
$g = $get('group page (member)')['body'];
check('B2 the group page says the home is not shown (next meeting, usual place and listed home)', substr_count($g, $WORDS) === 3, (string) substr_count($g, $WORDS));
check('B3 the place that is nobody\'s home stays visible', str_contains($g, '1 Hall Road') === true && str_contains($g, 'Selftest Hall') === true);
foreach (['past meeting at usual place', 'past meeting at listed home', 'edit group', 'edit the listed home'] as $name) {
    check("B4 {$name} says why nothing is shown", str_contains($get($name)['body'], $WORDS) === true);
}
$leaderPage = $get('group page (leader)')['body'];
check('B5 the list of recent meetings names it as a home not shown, never as "no longer recorded"',
    str_contains($leaderPage, 'A home not shown at the moment') === true && str_contains($leaderPage, 'A place no longer recorded') === false);
check('B6 looking changed nothing stored', [$groupRow(), $homeRow()] === $before);

head('C. An unrelated Save keeps the hidden addresses byte for byte');
$manage = static fn (array $change = [], string $extra = ''): array => $formAt($jarLeader, '/small-groups/manage?id=' . SGROUP . $extra, 'small-groups/save', $change);
$form = $manage(['groupName' => 'Selftest Hidden Renamed']);
check('C1 the form draws no address box and no host chooser', array_key_exists('addressLine1', $form) === false && array_key_exists('latitude', $form) === false
    && array_key_exists('hostUserID', $form) === false && str_contains($form['_html'], 'newPlace=1') === true);
$r = $postTo($jarLeader, '/small-groups/save', $form);
check('C2 Save works and keeps every location column', $r['status'] === 302 && $groupRow() === $before[0]
    && (one('SELECT `groupName` AS n FROM `tblSmallGroups` WHERE `groupID` = ?', 'i', [SGROUP])['n'] ?? '') === 'Selftest Hidden Renamed', json_encode($groupRow()));
$empty = ['addressLine1' => '', 'addressLine2' => '', 'city' => '', 'region' => '', 'postcode' => '', 'countryCode' => '', 'latitude' => '', 'longitude' => '', 'what3words' => ''];
$postTo($jarLeader, '/small-groups/save', array_merge($manage(), $empty));
check('C3 a post with every box empty (a made-up or stale form) changes nothing', $groupRow() === $before[0], json_encode($groupRow()));
$postTo($jarLeader, '/small-groups/save', array_merge($manage(), ['addressLine1' => '5 Other Street', 'hostUserID' => '', 'notAHome' => '1', 'notAHomeAsked' => '1']));
check('C4 a post naming another place without asking to replace changes nothing', $groupRow() === $before[0], json_encode($groupRow()));
$postTo($jarLeader, '/small-groups/save', array_merge($manage([], '&newPlace=1'), ['hostUserID' => '']));
check('C5 "use a different place" saved with every box empty keeps the hidden home', $groupRow() === $before[0], json_encode($groupRow()));
$homePost = ['action' => 'update', 'groupID' => SGROUP, 'placeID' => $homeId,
    'csrf_token' => ''];
$place = static function (array $fields) use ($jarLeader, $homeId): array {
    $fields['csrf_token'] = token(req($jarLeader, 'GET', '/small-groups/place?id=' . SGROUP)['body']);

    return req($jarLeader, 'POST', '/small-groups/place-save', $fields);
};
unset($homePost['csrf_token']);
$place($homePost);
check('C6 a listed home: an update sending no boxes changes nothing', $homeRow() === $before[1], json_encode($homeRow()));
$place($homePost + ['addressLine1' => '5 Other Street', 'placeLabel' => 'x', 'hostUserID' => '']);
check('C7 a listed home: an update sending another address changes nothing', $homeRow() === $before[1], json_encode($homeRow()));
$place($homePost + ['addressLine1' => '5 Other Street', 'hostUserID' => HOST2]);
check('C7b a listed home: nor one that keeps the host and only "corrects" the address', $homeRow() === $before[1], json_encode($homeRow()));
$m = $formAt($jarLeader, $pages['planned meeting'][1], 'small-groups/meeting-save');
$postTo($jarLeader, '/small-groups/meeting-save', $m);
check('C8 saving the planned meeting as drawn keeps it at the hidden home',
    (int) (one('SELECT `placeID` AS p FROM `tblSmallGroupMeetings` WHERE `meetingID` = ?', 'i', [$next])['p'] ?? 0) === $homeId && $homeRow() === $before[1]);

head('D. Switched on again, both come back');
$switch(HOST, 1);
$switch(HOST2, 1);
$g = $get('group page (member)')['body'];
check('D1 both addresses are shown again', $found($g, ['12 Usualsecret', 'Listedsecret', 'Hanslabel']) === ['12 Usualsecret', 'Listedsecret', 'Hanslabel'] && str_contains($g, $WORDS) === false);
$f = $manage();
unset($f['addressLine1'], $f['city'], $f['postcode'], $f['latitude'], $f['longitude']);
$postTo($jarLeader, '/small-groups/save', $f);
check('D2 on a shown place, a box that is not sent keeps what is stored', $groupRow() === $before[0], json_encode($groupRow()));
$place($homePost + ['hostUserID' => HOST2]);
check('D3 on a shown listed home, an update sending no address boxes keeps them', $homeRow() === $before[1], json_encode($homeRow()));

head('E. Using a different place, on purpose');
$switch(HOST, 0);
$form = $manage([], '&newPlace=1');
check('E1 the form has empty boxes, a warning and nothing of the hidden address', ($form['addressLine1'] ?? '?') === '' && ($form['latitude'] ?? '?') === ''
    && ($form['replaceHiddenPlace'] ?? '') === '1' && $found($form['_html'], $usualSecrets) === []);
$postTo($jarLeader, '/small-groups/save', array_merge($form, ['addressLine1' => '7 New Hall Way', 'notAHome' => '1']));
$now = $groupRow();
check('E2 a new place entered there replaces the hidden one, with no host and no agreement',
    ($now['addressLine1'] ?? '') === '7 New Hall Way' && $now['hostUserID'] === null && (int) $now['placeMapAgreed'] === 0 && $now['what3words'] === null, json_encode($now));
check('E3 ...and the group page shows it', str_contains($get('group page (member)')['body'], '7 New Hall Way') === true);

head('F. A removed member: the switched-off host is marked, and the button says what goes');
$usualNow = $groupRow();
q('UPDATE `tblSmallGroups` SET `hostUserID` = ?, `placeEnteredByID` = ?, `notAHome` = 0 WHERE `groupID` = ?', 'iii', [HOST, HOST, SGROUP]);
$switch(HOST2, 1);
$switch(HOST, 0);
$switch(MEMBER, 0);
/** The badge and the remove button's question, from one member's row. */
$rowOf = static function (string $who) use ($jarLeader): array {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . req($jarLeader, 'GET', '/small-groups/members?id=' . SGROUP)['body']);
    libxml_clear_errors();
    $xp  = new DOMXPath($dom);
    $row = $xp->query('//div[contains(@class, "portal-data-row")][.//strong[normalize-space()="Selftest Hidden ' . $who . '"]]')->item(0);
    if ($row === null) {
        refuse("the members page has no row for {$who}");
    }
    $button = $xp->query('.//button[@title="Remove"]', $row)->item(0);

    return ['off' => $xp->query('.//*[contains(@class, "portal-account-off")]', $row)->length === 1,
            'ask' => $button === null ? '' : $button->getAttribute('data-confirm'),
            'red' => $button !== null && $button->getAttribute('data-confirm-destructive') === 'true'];
};
$plain = 'Remove this member from the group?';
$h = $rowOf('host');
check('F1 a switched-off host is marked, and the question says their home will be deleted for good',
    $h['off'] === true && str_contains($h['ask'], 'deletes that home\'s address for good') === true && $h['red'] === true, json_encode($h));
$m = $rowOf('member');
check('F2 a switched-off member with no home here is marked, with the ordinary question', $m === ['off' => true, 'ask' => $plain, 'red' => false], json_encode($m));
$h2 = $rowOf('host2');
check('F3 a switched-on host is not marked, with the ordinary question', $h2 === ['off' => false, 'ask' => $plain, 'red' => false], json_encode($h2));
$switch(HOST2, 0);
$h2 = $rowOf('host2');
check('F4 a switched-off host of a LISTED home gets the warning too', $h2['off'] === true && str_contains($h2['ask'], 'for good') === true, json_encode($h2));
$switch(MEMBER, 1);
$switch(HOST2, 1);

head('G. "Use a different place" left empty keeps the home, even if the host has been switched back on since');
$form = $manage([], '&newPlace=1');
$switch(HOST, 1);
$stored = $groupRow();
check('G1 premise: the form was drawn replacing, with empty boxes', ($form['replaceHiddenPlace'] ?? '') === '1' && ($form['addressLine1'] ?? '?') === '');
$r = $postTo($jarLeader, '/small-groups/save', $form);
check('G2 saving it changes no location column', $r['status'] === 302 && $groupRow() === $stored, json_encode($groupRow()));

head('H. A hidden address is never sent to the address look-up company');
$state['geo'] = [];
foreach (['geo.autoGeocode' => 'true', 'geo.google.apiKey' => '', 'geo.nominatim.lastCallAt' => ''] as $key => $value) {
    $old = one('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
    $state['geo'][$key] = $old === null ? null : (string) $old['settingValue'];
    if ($old === null) {
        q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, ?, 0)', 'sss', [$key, $value, $value]);
    } else {
        q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL', 'ss', [$value, $key]);
    }
}
q("UPDATE `tblSmallGroups` SET `addressLine1` = '12 Usualsecret Lane', `city` = 'Usualtown', `notAHome` = 0, `latitude` = NULL, `longitude` = NULL WHERE `groupID` = ?", 'i', [SGROUP]);
$switch(HOST, 1);
$shown = $manage();
unset($shown['addressLine1']);
$postTo($jarLeader, '/small-groups/save', $shown);
$said = $asked();
check('H1 a shown place saved without its address box sends nothing', $said === '', $said);
$switch(HOST, 0);
$postTo($jarLeader, '/small-groups/save', array_merge($manage(), ['addressLine1' => '5 Other Street', 'latitude' => '', 'longitude' => '']));
$said = $asked();
check('H2 a hidden place: a stale post naming an address sends nothing', $said === '', $said);
$postTo($jarLeader, '/small-groups/save', $manage([], '&newPlace=1'));
$said = $asked();
check('H3 a hidden place: "use a different place" saved empty sends nothing', $said === '', $said);
$switch(HOST, 1);
$postTo($jarLeader, '/small-groups/save', $manage());
$said = $asked();
check('H4 premise: with the host switched on an ordinary save IS looked up, so H1-H3 could have seen it',
    str_contains($said, '12 Usualsecret Lane') === true, $said);

$log = (string) @file_get_contents($child . $sep . 'php-errors.log');
check('Z01 the server logged no PHP error or warning', preg_match('/PHP (Fatal|Warning|Notice|Deprecated|Parse)|Uncaught/', $log) !== 1, substr($log, 0, 600));

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
