<?php
/**
 * tools/settings-delegation-selftest.php
 *
 * Handing a page of Settings to a role or to a named person (#1240), over real
 * HTTP against a real database: who can open what, what they can save, and
 * what a hand-written request is refused. The web server, the scratch copy of
 * web/ and the sign-in are set up the way tools/settings-topics-selftest.php
 * does it.
 *
 *   SELFTEST_DB_NAME=selftest_settingsdelegation SELFTEST_DB_PORT=... \
 *   SELFTEST_WEB_PORT=9949 php tools/settings-delegation-selftest.php
 */

declare(strict_types=1);



function refuse(string $why): never
{
    echo "REFUSED — {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes and deletes rows");
}
// sodium: to read what an encrypted row MEANS (see meaning() below).
foreach (['curl_init', 'proc_open', 'sodium_crypto_secretbox_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this PHP has no {$needed}()");
    }
}
// 🧪 The form is read the way a browser reads it, with the engine a browser uses.
//    Required, not skipped: a regular expression gets `selected` and `checked`
//    wrong on attribute order, and a check that quietly does not run is believed.
if (class_exists('Dom\HTMLDocument') === false) {
    refuse('this PHP has no Dom\HTMLDocument (PHP 8.4+), which this test needs to read a form as a browser would');
}

$repo      = (string) realpath(dirname(__DIR__));
$webSrc    = $repo . DIRECTORY_SEPARATOR . 'web';
$parentRaw = getenv('SELFTEST_WEB_DIR');
$parent    = realpath(($parentRaw === false || $parentRaw === '') ? sys_get_temp_dir() : (string) $parentRaw);
if ($parent === false || is_dir($parent) === false) {
    refuse('the scratch parent folder (SELFTEST_WEB_DIR) does not exist');
}
if (str_starts_with($repo . DIRECTORY_SEPARATOR, $parent . DIRECTORY_SEPARATOR) === true
    || str_starts_with($parent . DIRECTORY_SEPARATOR, $repo . DIRECTORY_SEPARATOR) === true) {
    refuse("the scratch parent folder '{$parent}' and the repository must not contain each other; choose another with SELFTEST_WEB_DIR");
}
$portRaw = getenv('SELFTEST_WEB_PORT');
$port    = ($portRaw === false || $portRaw === '') ? 9943 : (int) $portRaw;
if ($port < 1024 || $port > 65535) {
    refuse('SELFTEST_WEB_PORT must be between 1024 and 65535');
}

mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$db = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$db->set_charset('utf8mb4');

$pass = 0;
$fail = 0;

/** ✅ Report one check. `$detail` is shown only on failure. */
function ok(string $label, bool $passed, string $detail = ''): void
{
    global $pass, $fail;
    if ($passed === true) {
        $pass++;
        echo 'PASS — ' . $label . "\n";

        return;
    }
    $fail++;
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . mb_substr($detail, 0, 1200)) . "\n";
}

function head(string $text): void
{
    echo "\n=== " . $text . " ===\n";
}

/** @param list<mixed> $params @return list<array<string,mixed>> */
function q(string $sql, string $types = '', array $params = []): array
{
    global $db;
    $stmt = $db->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows   = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

/** @param list<mixed> $params */
function one(string $sql, string $types = '', array $params = []): ?array
{
    return q($sql, $types, $params)[0] ?? null;
}

// =============================================================================
// 🗺️ The made-up world
// =============================================================================
const ORG         = 943001;   // organisation A: holds its own value for every key
const GLOBALADMIN = 943011;   // a GLOBAL administrator (tblUsers.isRootAdmin), a member of A
const ZONE        = 'Europe/London';

/**
 * 🌐 The first part of every address this run asks for. With no organisation in
 * the address `Site::preDetect()` would fall back to organisation 1, and the page
 * would merge SOMEBODY ELSE'S rows — the whole fault would be invisible. So the
 * installation is switched to telling organisations apart by the first part of
 * the address (recorded and put back by the clean-up).
 */
const ADDR = '/selftest-pf';

/**
 * 📋 THE PAGES. For each: where it is, how to find its form, every key the form
 * shows (with the installation's value, A's own value, and what the browser
 * would submit for that control as drawn from the INSTALLATION's value — null
 * meaning "not submitted", which is an unticked box), the secrets it must leave
 * alone, and one probe change that a working save must write.
 *
 * Every installation value is written in the shape its saver writes back (for
 * example `0.250` for a sample rate, because the saver formats it `%.3f`), so an
 * untouched save that works writes back exactly what was seeded.
 *
 * `org` null means "no row for A": used where a different value for A would make
 * the saver REFUSE the old faulty prefill for an unrelated reason (the hymn
 * lookup validates its address over the network only when switched on), which
 * would hide the fault rather than show it.
 *
 * @var array<string,array{path:string,match:array{0:string,1?:string},seed:list<array{0:string,1:string,2:string,3:?string,4:?string}>,secrets:list<string>,probe:array{set:array<string,string>,key:string,expect:string},appSwitch?:string}>
 */
$pages = [];
$addr = ADDR;   // set to '' while the one-organisation checks run

/** Every key this run may touch installation-wide, so the clean-up can put each back. */
function keysTouched(array $pages): array
{
    $keys = ['multisite.enabled', 'multisite.detectionMode', 'calendar.defaultView', 'rota.reminder_days_before', 'visitors.enabled', 'visitors.followup_initial_days', 'capabilities.locked'];
    foreach ($pages as $page) {
        foreach ($page['seed'] as $row) {
            $keys[] = $row[0];
        }
        foreach ($page['secrets'] as $key) {
            $keys[] = $key;
        }
        $keys[] = $page['probe']['key'];
    }

    return array_values(array_unique($keys));
}

$encKeyContents = '';   // this run's enc.key, set when the scratch copy is made

$state = [
    'proc'    => null,
    'child'   => '',
    'token'   => bin2hex(random_bytes(16)),
    'started' => false,
    'cleaned' => false,
    // 🗄️ Every installation-wide row this run may touch, AS FOUND (null = no row),
    //    so the clean-up puts each back exactly — "there was no row" included.
    //    These rows belong to the whole installation and a throwaway database is
    //    still somebody's.
    'found'   => [],
];

function portAnswers(int $port): bool
{
    $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
    if (is_resource($socket) === true) {
        fclose($socket);

        return true;
    }

    return false;
}

/** Everything this run put in the database, taken out again. */
function removeWorld(): void
{
    global $db;
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['tblCapabilityUserGrant', 'tblUserRoles', 'tblRoles'] as $table) {
        q('DELETE FROM `' . $table . '` WHERE `siteID` IN (943001, 943002)');
    }
    q('DELETE FROM `tblCapabilityUserGrant` WHERE `userID` BETWEEN 943000 AND 943099');
    q('DELETE FROM `tblCapabilityMapRole` WHERE `mapID` IN (SELECT `mapID` FROM `tblCapabilityMap` WHERE `siteID` IN (943001, 943002))');
    q('DELETE FROM `tblCapabilityMap` WHERE `siteID` IN (943001, 943002)');
    q('DELETE FROM `tblAuditTrail` WHERE `userID` BETWEEN 943000 AND 943099');
    q('DELETE FROM `tblSettings` WHERE `siteID` = 943002');
    q('DELETE FROM `tblSites` WHERE `siteID` = 943002');
    q('DELETE FROM `tblLocalAccounts` WHERE `userID` BETWEEN 943000 AND 943099');
    q('DELETE FROM `tblActivityLogs` WHERE `userID` BETWEEN 943000 AND 943099 OR `siteID` = ?', 'i', [ORG]);
    q('DELETE FROM `tblErrors` WHERE `userID` BETWEEN 943000 AND 943099 OR `siteID` = ?', 'i', [ORG]);
    q('DELETE FROM `tblUserSites` WHERE `siteID` = ? OR `userID` BETWEEN 943000 AND 943099', 'i', [ORG]);
    q('DELETE FROM `tblUsers` WHERE `userID` BETWEEN 943000 AND 943099');
    q('DELETE FROM `tblSettings` WHERE `siteID` = ?', 'i', [ORG]);
    q('DELETE FROM `tblSites` WHERE `siteID` = ?', 'i', [ORG]);
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
}

/** Put back everything this run changed, ONCE. Also a shutdown function. */
function cleanup(): void
{
    global $state;
    if ($state['started'] === false || $state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        $until = microtime(true) + 5;
        while (proc_get_status($state['proc'])['running'] === true && microtime(true) < $until) {
            usleep(50000);
        }
        if (proc_get_status($state['proc'])['running'] === true) {
            proc_terminate($state['proc'], 9);
        }
        proc_close($state['proc']);
        $state['proc'] = null;
    }
    try {
        foreach ($state['found'] as $key => $before) {
            if ($before === null) {
                q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [(string) $key]);
                continue;
            }
            q(
                'UPDATE `tblSettings` SET `settingValue` = ?, `defaultValue` = ?, `isSensitive` = ? WHERE `settingID` = ?',
                'ssii',
                [$before['settingValue'], $before['defaultValue'], (int) $before['isSensitive'], (int) $before['settingID']]
            );
        }
        removeWorld();
    } catch (Throwable $e) {
        echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_link($child) === false
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.install-wide-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}

/**
 * One real HTTP request to the server this run started. Redirects are never
 * followed. An answer without this run's header came from somewhere else and is
 * returned as status -1, which no check expects.
 *
 * `$body` is the request body already encoded, because a browser may send one
 * name twice and an array cannot hold that.
 *
 * @return array{status:int, location:string, body:string}
 */
function req(string $jar, string $method, string $path, ?string $body = null): array
{
    global $port, $state;
    $handle = curl_init('http://127.0.0.1:' . $port . $GLOBALS['addr'] . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => ['Expect:'], CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
    ]);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, $body ?? '');
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle)];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $head     = substr((string) $raw, 0, $headSize);
    if (preg_match('/^X-Install-Wide-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer without this run\'s header: it came from a server this run did not start'];
    }

    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S+)\s*$/mi', $head, $l) === 1 ? $l[1] : '',
        'body'     => substr((string) $raw, $headSize),
    ];
}

/** A list of [name, value] pairs encoded as a browser encodes a form. */
function encodePairs(array $pairs): string
{
    return implode('&', array_map(
        static fn (array $p): string => rawurlencode($p[0]) . '=' . rawurlencode($p[1]),
        $pairs
    ));
}

/**
 * 📨 The form on a page whose controls include `$match` (a name, or a name and a
 * value), read the way a browser SUBMITS it as drawn: enabled controls only; a
 * box or radio only when ticked (and as "on" when it has no value); a list's
 * selected option, or its FIRST when none is selected — which is exactly what
 * makes a list with nothing selected dangerous, and why it is imitated rather
 * than skipped; a text area's text.
 *
 * @param array{0:string,1?:string} $match
 *
 * @return array{action:?string, pairs:list<array{0:string,1:string}>}|null
 */
function formOnPage(string $html, array $match): ?array
{
    $doc = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    foreach ($doc->getElementsByTagName('form') as $form) {
        $pairs = [];
        $found = false;
        foreach ($form->querySelectorAll('input, select, textarea') as $control) {
            $name = (string) $control->getAttribute('name');
            if ($name === '' || $control->hasAttribute('disabled') === true) {
                continue;
            }
            $tag = strtolower($control->localName);
            if ($tag === 'input') {
                $type = strtolower((string) ($control->getAttribute('type') ?? 'text'));
                if (in_array($type, ['submit', 'button', 'reset', 'image', 'file'], true) === true) {
                    continue;
                }
                $value = (string) ($control->getAttribute('value') ?? (in_array($type, ['checkbox', 'radio'], true) === true ? 'on' : ''));
                if (in_array($type, ['checkbox', 'radio'], true) === true && $control->hasAttribute('checked') === false) {
                    if ($name === $match[0] && isset($match[1]) === false) {
                        $found = true;   // the control is in this form even if unticked
                    }
                    continue;
                }
                $pairs[] = [$name, $value];
            } elseif ($tag === 'select') {
                $chosen = [];
                $first  = null;
                foreach ($control->getElementsByTagName('option') as $option) {
                    $optionValue = $option->getAttribute('value') ?? (string) $option->textContent;
                    $first ??= (string) $optionValue;
                    if ($option->hasAttribute('selected') === true) {
                        $chosen[] = (string) $optionValue;
                    }
                }
                if ($chosen === [] && $first !== null && $control->hasAttribute('multiple') === false) {
                    $chosen = [$first];
                }
                foreach ($control->hasAttribute('multiple') === true ? $chosen : array_slice($chosen, -1) as $value) {
                    $pairs[] = [$name, $value];
                }
            } else {
                $pairs[] = [$name, (string) $control->textContent];
            }
            if ($name === $match[0] && (isset($match[1]) === false || end($pairs)[1] === $match[1])) {
                $found = true;
            }
        }
        if ($found === true) {
            return ['action' => $form->getAttribute('action'), 'pairs' => $pairs];
        }
    }

    return null;
}

/** The value a list of pairs holds for one name (the last, as PHP reads it), or null. */
function pairValue(array $pairs, string $name): ?string
{
    $value = null;
    foreach ($pairs as [$n, $v]) {
        if ($n === $name) {
            $value = $v;
        }
    }

    return $value;
}

/** The address a form posts to, as this run's req() wants it (without ADDR). */
function postPath(?string $action, string $pagePath): string
{
    if ($action === null || $action === '') {
        return $pagePath;
    }
    $path = (string) parse_url($action, PHP_URL_PATH);
    if (str_starts_with($path, ADDR . '/') === true) {
        return substr($path, strlen(ADDR));
    }

    return $path;
}

/**
 * 🔓 What a stored value MEANS. A saver may store a value encrypted (the bot-check
 * site keys are, and every secret), and encryption takes a fresh random nonce each
 * time, so the same meaning is a different text after every save. Comparing the
 * text would call an untouched save a change. So a row marked sensitive is opened
 * here exactly as `decrypt_setting()` in `web/_core/bootstrap.php` opens it — the
 * key is the SHA-256 of this run's own `enc.key` — and compared by what it says.
 * A row that cannot be opened reads as a distinct marker, never as '' (which would
 * match an empty value by accident).
 */
function meaning(?array $row): ?string
{
    global $encKeyContents;
    if ($row === null) {
        return null;
    }
    $stored = (string) $row['settingValue'];
    if ((int) $row['isSensitive'] !== 1 || $stored === '') {
        return $stored;
    }
    $bin = base64_decode($stored, true);
    if ($bin === false || strlen($bin) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return $stored;   // stored as plain text under the sensitive flag: it means itself
    }
    $opened = sodium_crypto_secretbox_open(
        substr($bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        sodium_hex2bin(hash('sha256', $encKeyContents))
    );

    return $opened === false ? '(could not be opened: ' . $stored . ')' : $opened;
}

/** The installation-wide value of a key, by what it means (null = no row). */
function installValue(string $key): ?string
{
    return meaning(one('SELECT `settingValue`, `isSensitive` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]));
}

/** Organisation A's own value of a key (null = no row). */
function orgValue(string $key): ?string
{
    return meaning(one('SELECT `settingValue`, `isSensitive` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?', 'si', [$key, ORG]));
}

/** Set the installation's own value of a key (inserting the row if there is none). */
function setInstall(string $key, string $value): void
{
    $row = one('SELECT `settingID` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
    if ($row === null) {
        q(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, ?, 0)',
            'sss',
            [$key, $value, $value]
        );

        return;
    }
    // isSensitive = 0: the seeded secrets here are plain test strings, and a
    // sensitive row holding plain text would be read as a scramble.
    q('UPDATE `tblSettings` SET `settingValue` = ?, `isSensitive` = 0 WHERE `settingID` = ?', 'si', [$value, (int) $row['settingID']]);
}

/** Give organisation A its own value for a key (replacing any it had), or take it away (null). */
function setOrg(string $key, ?string $value): void
{
    q('DELETE FROM `tblSettings` WHERE `siteID` = ? AND `settingKey` = ?', 'is', [ORG, $key]);
    if ($value === null) {
        return;
    }
    q(
        'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0)',
        'isss',
        [ORG, $key, $value, $value]
    );
}

/**
 * 🔑 The test secret seeded for one key at one level. Distinctive on purpose:
 * long, and unlike anything a page prints, so finding it means it leaked.
 */
function secretFor(string $whose, string $key): string
{
    return 'selftest-' . ($whose === 'installation' ? 'instsecret' : 'orgsecret') . '-' . $key;
}

/** The text of the install-wide notice on a page, or null when there is none. */
function noticeText(string $html): ?string
{
    $doc    = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $notice = $doc->querySelector('[data-install-wide-notice]');

    return $notice === null ? null : (string) $notice->textContent;
}

/**
 * Does `$text` hold `$value` as a whole token? Whole, so that a value such as
 * `org` is not found inside the notice's own word "organisation", and `1` not
 * inside `ms365`. The characters that count as "part of the same token" are
 * letters, digits and `_ . @ -`; anything else (a space, `=`, `:`, a bracket)
 * separates, so `sms.enabled=1` or `name (value)` is caught.
 */
function holdsValue(string $text, string $value): bool
{
    if ($value === '') {
        return false;
    }

    return preg_match('/(?<![A-Za-z0-9_.@-])' . preg_quote($value, '/') . '(?![A-Za-z0-9_.@-])/', $text) === 1;
}

/**
 * Every password box on a page drawn with a non-empty `value`, named. A
 * password box is filled only by the page that drew it, so a value here is a
 * secret handed to whoever opens the page (P12 put the installation's API key
 * into one and left every earlier check green).
 *
 * @return list<string>
 */
function filledPasswordBoxes(string $html): array
{
    $doc   = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $named = [];
    foreach ($doc->querySelectorAll('input') as $input) {
        if (strtolower((string) ($input->getAttribute('type') ?? '')) === 'password'
            && (string) ($input->getAttribute('value') ?? '') !== '') {
            $named[] = (string) ($input->getAttribute('name') ?? '(no name)');
        }
    }

    return $named;
}

// =============================================================================
// 🌍 Build the world
// =============================================================================
removeWorld();
foreach (keysTouched($pages) as $key) {
    $state['found'][$key] = one(
        'SELECT `settingID`, `settingValue`, `defaultValue`, `isSensitive` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL',
        's',
        [$key]
    );
}

q(
    "INSERT INTO `tblSites` (`siteID`, `siteKey`, `siteName`, `isActive`, `timezone`) VALUES (?, 'selftest-pf', 'Selftest prefill', 1, ?)",
    'is',
    [ORG, ZONE]
);
// 👤 ONE person: a GLOBAL administrator (tblUsers.isRootAdmin, the flag
//    App::isRootAdmin() reads), and a member of A. Every saver refuses anybody
//    else, so this is the only person whose untouched Save can do the harm.
q(
    'INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, 0, 1)',
    'iss',
    [GLOBALADMIN, 'Gail Global', 'u943011.pf@selftest.invalid']
);
q(
    'INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, 0, 0)',
    'ii',
    [GLOBALADMIN, ORG]
);
setInstall('multisite.enabled', 'true');
setInstall('multisite.detectionMode', 'path');

$password = bin2hex(random_bytes(12)) . 'Aa1!';
q(
    'INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)',
    'iss',
    [GLOBALADMIN, 'selftest-pf-global', password_hash($password, PASSWORD_DEFAULT)]
);

// The scratch copy of web/, with a throwaway connection file and key.
$sep   = DIRECTORY_SEPARATOR;
$child = $parent . $sep . 'install-wide-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.install-wide-selftest-owner', $state['token']); // the marker FIRST
register_shutdown_function('cleanup');
$state['started'] = true;

mkdir($child . $sep . 'web', 0700);
$copied = 0;
$tree   = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($webSrc, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
foreach ($tree as $path => $info) {
    $rel = substr((string) $path, strlen($webSrc) + 1);
    if (in_array(explode($sep, $rel)[0], ['_auth_keys', '_uploads', '_backups', '_libraries'], true) === true) {
        continue;
    }
    if ($info->isLink() === true) {
        refuse('web/ holds a link (' . $rel . '); refusing to copy it');
    }
    if ($info->isDir() === true) {
        mkdir($child . $sep . 'web' . $sep . $rel, 0700);
    } else {
        copy((string) $path, $child . $sep . 'web' . $sep . $rel);
        $copied++;
    }
}
if ($copied < 100) {
    refuse("the copy of web/ holds only {$copied} files");
}
foreach (['_auth_keys', '_uploads', '_backups'] as $folder) {
    mkdir($child . $sep . 'web' . $sep . $folder, 0700);
}
mkdir($child . $sep . 'sessions', 0700);

$creds = [
    'db_host' => getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    'db_user' => getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    'db_pass' => getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    'db_name' => $dbName,
    'db_port' => getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306,
];
file_put_contents(
    $child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php',
    "<?php\n// Written by tools/install-wide-prefill-selftest.php for one run; deleted with its folder.\nreturn "
    . var_export($creds, true) . ";\n"
);
$encKeyContents = bin2hex(random_bytes(32));
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', $encKeyContents);

// The router: imitates web/public_html/.htaccess and marks every answer.
$router = <<<'ROUTER'
<?php
// Written by tools/install-wide-prefill-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Install-Wide-Selftest: __TOKEN__');
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (preg_match('#(^|/)\.(?!well-known)#', $uri) === 1) { http_response_code(403); exit('403'); }
if (preg_match('#\.(php\d?|phtml|phar)$#i', $uri) === 1 && in_array($uri, ['/index.php', '/api-docs/index.php', '/error.php'], true) === false) { http_response_code(404); exit('404'); }
// Required at the TOP LEVEL, never inside a function: the portal's start-up
// sets $mysqli and $SETTINGS as globals.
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
ROUTER;
file_put_contents($child . $sep . 'router.php', str_replace('__TOKEN__', $state['token'], $router));

// The server: its command as a LIST (no shell in between), ONE process.
$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS']);
$env['PORTAL_ENV'] = 'prod';
$state['proc']     = proc_open(
    [
        PHP_BINARY,
        '-d', 'session.save_path=' . $child . $sep . 'sessions',
        '-d', 'error_log=' . $child . $sep . 'php-errors.log',
        '-d', 'log_errors=1',
        '-d', 'display_errors=0',
        '-S', '127.0.0.1:' . $port,
        '-t', $child . $sep . 'web' . $sep . 'public_html',
        $child . $sep . 'router.php',
    ],
    [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $child . $sep . 'server-output.log', 'a'],
        2 => ['file', $child . $sep . 'server-output.log', 'a'],
    ],
    $pipes,
    $child,
    $env
);
if (is_resource($state['proc']) === false) {
    refuse('the web server could not be started');
}
$deadline = microtime(true) + 10;
while (portAnswers($port) === false && microtime(true) < $deadline) {
    usleep(100000);
}
if (portAnswers($port) === false) {
    refuse('the web server never answered on port ' . $port);
}

echo "Handing out pages of Settings — self-test (#1240)\n";
echo 'server process ' . (int) proc_get_status($state['proc'])['pid'] . ', port ' . $port
    . ', PHP ' . PHP_VERSION . ', database ' . (string) one('SELECT VERSION() AS v')['v']
    . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";

// 🔐 Signed in BEFORE any setting is seeded. Seeding a bot-check site key and
//    secret installation-wide switches the bot check ON for the sign-in form,
//    which this run cannot answer; the session outlives that.
$jar = $child . $sep . 'jar-global.txt';
if (preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', req($jar, 'GET', '/login')['body'], $m) !== 1) {
    refuse('the sign-in page drew no form token');
}
$signed = req($jar, 'POST', '/login', encodePairs([
    ['csrf_token', $m[1]], ['username', 'selftest-pf-global'], ['password', $password],
]));
if ($signed['status'] !== 302 && $signed['status'] !== 303) {
    refuse("could not sign the global administrator in (status {$signed['status']}); nothing below would mean anything");
}


// The keys these checks write, remembered so they are put back.
$rowOf = static function (string $key): array {
    return q('SELECT `siteID`, `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND (`siteID` IS NULL OR `siteID` = ?) ORDER BY `siteID`', 'si', [$key, ORG]);
};
$snap = static function (): string {
    return md5(serialize(q('SELECT `settingKey`, `siteID`, `settingValue` FROM `tblSettings` WHERE `settingKey` NOT LIKE \'geo.%\' ORDER BY `settingKey`, `siteID`')));
};
$draw = static function (string $jar, string $topic): array {
    $page = req($jar, 'GET', '/settings?topic=' . $topic);
    $pairs = [];
    $form = formOnPage($page['body'], ['settings/topic-save']);
    return ['page' => $page, 'form' => $form];
};
$press = static function (string $jar, string $topic, array $change, array $extra = []) use ($draw): array {
    $page = req($jar, 'GET', '/settings?topic=' . $topic);
    $doc = \Dom\HTMLDocument::createFromString($page['body'], LIBXML_NOERROR);
    $pairs = [];
    foreach ($doc->querySelectorAll('form[action$="settings/topic-save"] input, form[action$="settings/topic-save"] select, form[action$="settings/topic-save"] textarea') as $el) {
        $name = $el->getAttribute('name');
        if ($name === null || $name === '') { continue; }
        if (strtolower($el->tagName) === 'select') {
            $sel = $el->querySelector('option[selected]') ?? $el->querySelector('option');
            $pairs[] = [$name, $sel === null ? '' : (string) $sel->getAttribute('value')];
        } elseif (strtolower($el->tagName) === 'textarea') {
            $pairs[] = [$name, $el->textContent];
        } elseif ($el->getAttribute('type') === 'checkbox') {
            if ($el->hasAttribute('checked') === true) { $pairs[] = [$name, (string) $el->getAttribute('value')]; }
        } else {
            $pairs[] = [$name, (string) $el->getAttribute('value')];
        }
    }
    foreach ($change as $name => $value) {
        $pairs = array_values(array_filter($pairs, static fn (array $p): bool => $p[0] !== $name));
        $pairs[] = [$name, $value];
    }
    foreach ($extra as $p) { $pairs[] = $p; }
    $answer = req($jar, 'POST', '/settings/topic-save', encodePairs($pairs));
    $after = req($jar, 'GET', '/settings?topic=' . $topic);
    return ['status' => $answer['status'], 'after' => $after['body']];
};


const ORG2      = 943002;   // a second organisation
const SITEADMIN = 943012;   // administrator of A, not a global administrator
const PAT       = 943013;   // an ordinary member of A and of the second organisation
const ROWAN     = 943014;   // an ordinary member of A who will hold a role
const OUTSIDER  = 943015;   // an ordinary person who is NOT a member of A
const CAL       = 'settings.topic.calendar';

$mk = static function (int $id, string $name, string $login, array $sites, bool $siteAdmin) use ($db): string {
    $pw = bin2hex(random_bytes(12)) . 'Aa1!';
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, 0, 0)', 'iss', [$id, $name, 'u' . $id . '.pf@selftest.invalid']);
    foreach ($sites as $site) {
        q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$id, $site, $siteAdmin === true ? 1 : 0]);
    }
    q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, $login, password_hash($pw, PASSWORD_DEFAULT)]);

    return $pw;
};
$signIn = static function (string $login, string $pw) use ($child, $sep): string {
    $jar = $child . $sep . 'jar-' . $login . '.txt';
    preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', req($jar, 'GET', '/login')['body'], $m);
    $in = req($jar, 'POST', '/login', encodePairs([['csrf_token', $m[1] ?? ''], ['username', $login], ['password', $pw]]));
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("could not sign {$login} in (status {$in['status']})");
    }

    return $jar;
};

q("INSERT INTO `tblSites` (`siteID`, `siteKey`, `siteName`, `isActive`, `timezone`) VALUES (?, 'selftest-pg', 'Selftest second', 1, ?)", 'is', [ORG2, ZONE]);
$pwAdmin = $mk(SITEADMIN, 'Sam Secretary', 'selftest-pf-site', [ORG], true);
$pwPat   = $mk(PAT, 'Pat Planner', 'selftest-pf-pat', [ORG, ORG2], false);
$pwRowan = $mk(ROWAN, 'Rowan Roleholder', 'selftest-pf-rowan', [ORG], false);
$mk(OUTSIDER, 'Ola Outsider', 'selftest-pf-ola', [ORG2], false);
q("INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`) VALUES (?, 'selftest_diary', 'Diary keeper')", 'i', [ORG]);
q('INSERT INTO `tblUserRoles` (`userID`, `siteID`, `roleID`) SELECT ?, ?, `roleID` FROM `tblRoles` WHERE `siteID` = ? AND `roleKey` = \'selftest_diary\'', 'iii', [ROWAN, ORG, ORG]);

// Seeded after the global administrator signed in, before anybody is asked anything.
setInstall('calendar.defaultView', 'month');
setInstall('rota.reminder_days_before', '3');
setInstall('visitors.enabled', 'true');
setInstall('visitors.followup_initial_days', '7');
setInstall('capabilities.locked', '');

$admin = $signIn('selftest-pf-site', $pwAdmin);
$pat   = $signIn('selftest-pf-pat', $pwPat);
$rowan = $signIn('selftest-pf-rowan', $pwRowan);

$token = static function (string $jar, string $path): string {
    // The account page has a form for everybody, whether or not they can open Settings.
    foreach ([$path, '/account'] as $where) {
        if (preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', req($jar, 'GET', $where)['body'], $m) === 1) {
            return $m[1];
        }
    }
    refuse('no form token could be read for ' . $path);
};
$access = static function (string $jar, string $topic, array $pairs, string $tokenFrom = '/settings?topic=calendar') use ($token): array {
    $answer = req($jar, 'POST', '/settings/topic-access', encodePairs(array_merge([['csrf_token', $token($jar, $tokenFrom)], ['topic', $topic]], $pairs)));
    $after  = req($jar, 'GET', '/settings?topic=' . $topic);

    return ['status' => $answer['status'], 'after' => $after['body']];
};
$save = static function (string $jar, string $topic, array $pairs) use ($token): array {
    $answer = req($jar, 'POST', '/settings/topic-save', encodePairs(array_merge([['csrf_token', $token($jar, '/settings?topic=calendar')], ['topic', $topic]], $pairs)));

    return ['status' => $answer['status'], 'after' => req($jar, 'GET', '/settings?topic=' . $topic)['body']];
};
$answer = static function (string $key, string $was, string $new): array {
    return [['was[' . $key . ']', $was], ['v[' . $key . ']', $new]];
};
$named = static function (int $user, string $cap = CAL, int $site = ORG): bool {
    return one('SELECT 1 AS x FROM `tblCapabilityUserGrant` WHERE `siteID` = ? AND `capabilityKey` = ? AND `userID` = ?', 'isi', [$site, $cap, $user]) !== null;
};
$snap = static function (): string {
    return md5(serialize(q('SELECT `settingKey`, `siteID`, `settingValue` FROM `tblSettings` WHERE `settingKey` NOT LIKE \'geo.%\' AND `settingKey` NOT LIKE \'activityLog.%\' ORDER BY `settingKey`, `siteID`')));
};
$dv = 'calendar.defaultView';

head('The hand-out list itself');
$data = require $webSrc . '/_core/data/settings-schema.php';
$delegable = $data['delegable'];
ok('there is a hand-out list', count($delegable) > 0);
foreach (['people', 'privacy', 'advanced', 'apps'] as $never) {
    ok("the {$never} page cannot be handed out", isset($delegable[$never]) === false);
}
$badShape = [];
foreach ($delegable as $slug => $keys) {
    foreach ($keys as $key) {
        if (preg_match('/^(auth|invites|captcha|giving|expenses|payments|api|multisite|mail|sms|privacy|gdpr|capabilities|public_website|backup)\.|secret|token|password|api_?key|public_?website|retention/i', $key) === 1) {
            $badShape[] = $slug . ': ' . $key;
        }
    }
}
ok('nothing about sign-in, money, mail, keys or retention is on it', $badShape === [], implode(', ', $badShape));

head('Before anything is handed out');
ok('an ordinary member cannot open Settings', req($pat, 'GET', '/settings')['status'] === 403);
ok('nor a topic of it', req($pat, 'GET', '/settings?topic=calendar')['status'] === 403);
$before = $snap();
$r = $save($pat, 'calendar', $answer($dv, 'month', 'week'));
ok('nor save to one', $snap() === $before);
ok('and their menu has no Settings link', preg_match('#href="[^"]*/settings"#', req($pat, 'GET', '/account')['body']) === 0);

head('The card an administrator sees');
$p = req($admin, 'GET', '/settings?topic=calendar');
foreach (['Who can change these?', 'Administrators (always)', 'Diary keeper', 'Add a person', 'Save access', 'Pat Planner'] as $words) {
    ok('the Calendar page shows "' . $words . '"', $p['status'] === 200 && str_contains($p['body'], $words), 'status ' . $p['status']);
}
ok('somebody from another organisation is not offered', str_contains($p['body'], 'Ola Outsider') === false);
$p = req($admin, 'GET', '/settings?topic=people');
ok('People says administrators only, with no way to hand it out', str_contains($p['body'], 'This page cannot be handed to anybody else') && str_contains($p['body'], 'settings/topic-access') === false);
$p = req($admin, 'GET', '/settings?topic=privacy');
ok('so does Privacy', str_contains($p['body'], 'This page cannot be handed to anybody else') && str_contains($p['body'], 'settings/topic-access') === false);
ok('Apps links to each app\'s own card', str_contains(req($admin, 'GET', '/settings?topic=apps')['body'], 'topic=app-visitors#who-can-change'));
$p = req($admin, 'GET', '/settings?topic=app-visitors');
ok('one app has its own page with the card', $p['status'] === 200 && str_contains($p['body'], 'name="topic" value="app-visitors"'), 'status ' . $p['status']);

head('Handing a page to a person');
$r = $access($admin, 'calendar', [['add', (string) PAT]]);
ok('an administrator can add them', $named(PAT) === true && str_contains($r['after'], 'Saved.'));
ok('their name appears with a Remove button', str_contains($r['after'], 'name="remove" value="' . PAT . '"'));
$r = $access($admin, 'calendar', [['add', (string) OUTSIDER]]);
ok('somebody who is not a member cannot be added', $named(OUTSIDER) === false && str_contains($r['after'], 'not an active member'));
$access($admin, 'people', [['add', (string) PAT]]);
ok('People cannot be handed out by posting it', one("SELECT 1 AS x FROM `tblCapabilityUserGrant` WHERE `userID` = ? AND `capabilityKey` <> ?", 'is', [PAT, CAL]) === null);

head('What the person sees');
$p = req($pat, 'GET', '/settings');
ok('Settings opens, on the page they were given', $p['status'] === 200 && str_contains($p['body'], 'name="topic" value="calendar"'), 'status ' . $p['status']);
ok('their menu has a Settings link', preg_match('#href="[^"]*/settings"#', req($pat, 'GET', '/account')['body']) === 1);
ok('it has a question that was handed over', str_contains($p['body'], 'name="v[' . $dv . ']"'));
preg_match_all('/name="v\[([^\]]+)\]"/', $p['body'], $mm);
ok('every box on it is on the hand-out list', $mm[1] !== [] && array_diff($mm[1], $delegable['calendar']) === [], implode(', ', array_diff($mm[1], $delegable['calendar'])));
ok('it has no card for handing the page on', str_contains($p['body'], 'Who can change these?') === false && str_contains($p['body'], 'topic-access') === false);
ok('its menu has no other topic', str_contains($p['body'], 'topic=people') === false && str_contains($p['body'], 'topic=privacy') === false && str_contains($p['body'], 'topic=advanced') === false);
foreach (['people', 'privacy', 'advanced', 'church', 'apps', 'app-visitors', 'nonsense'] as $t) {
    ok("?topic={$t} is refused", req($pat, 'GET', '/settings?topic=' . $t)['status'] === 403);
}
ok('?find= is refused', req($pat, 'GET', '/settings?find=site')['status'] === 403);
$p = req($pat, 'GET', '/settings?q=password');
ok('search finds nothing from the pages they do not have', $p['status'] === 200 && str_contains($p['body'], 'How short may a password be?') === false && str_contains($p['body'], 'Nothing on these pages matches'));
ok('and offers no search of Advanced', str_contains($p['body'], 'Advanced') === false);

head('What the person can save');
$r = $save($pat, 'calendar', $answer($dv, 'month', 'week'));
ok('their organisation\'s own answer is stored', orgValue($dv) === 'week', 'status ' . $r['status']);
ok('the installation\'s answer is untouched', installValue($dv) === 'month');
ok('the page says Saved and shows the new answer', str_contains($r['after'], 'Saved.'));
$save($pat, 'calendar', $answer($dv, 'week', 'list'));
ok('a second change updates the same row', count(q('SELECT 1 FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?', 'si', [$dv, ORG])) === 1 && orgValue($dv) !== 'week');
setOrg($dv, null);

head('What a hand-written request is refused');
$before = $snap();
$refusedBefore = (int) one("SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `userID` = ?", 'i', [PAT])['n'];
$save($pat, 'calendar', array_merge($answer($dv, 'month', 'week'), $answer('auth.password.minLength', '12', '8')));
ok('a form naming a setting that was not handed over saves nothing at all', $snap() === $before);
ok('and the refusal is recorded against them', (int) one("SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `userID` = ?", 'i', [PAT])['n'] > $refusedBefore);
$save($pat, 'calendar', [['v[api.events.list.enabled]', 'true']]);
ok('nor one naming a setting with no page', $snap() === $before);
$save($pat, 'people', $answer('auth.password.minLength', '12', '8'));
ok('nor one naming a page that was not handed over', $snap() === $before);
$save($pat, 'church', $answer('display.timeFormat', '', 'H:i'));
ok('nor one naming another page that could be handed over but was not', $snap() === $before);
setOrg($dv, 'week');
$withOwn = $snap();
$save($pat, 'calendar', [['same[' . $dv . ']', '1']]);
ok('they cannot remove the organisation\'s answer', $snap() === $withOwn);
setOrg($dv, null);
$a = req($pat, 'POST', '/settings/save', encodePairs([['csrf_token', $token($pat, '/settings')], ['settingKey', $dv], ['settingValue', 'week']]));
ok('the Advanced editor\'s save refuses them', $a['status'] === 403 && $snap() === $before, 'status ' . $a['status']);
$a = req($pat, 'POST', '/settings', encodePairs([['csrf_token', $token($pat, '/settings')], ['action', 'delete'], ['settingID', '1']]));
ok('so does the Advanced page\'s delete', $a['status'] === 403 && $snap() === $before, 'status ' . $a['status']);
$a = $access($pat, 'calendar', [['add', (string) ROWAN]]);
ok('they cannot hand their page on', $named(ROWAN) === false);
$access($pat, 'calendar', [['roles[]', 'selftest_diary']]);
ok('nor tick a role for it', one('SELECT 1 AS x FROM `tblCapabilityMap` WHERE `siteID` = ? AND `capabilityKey` = ?', 'is', [ORG, CAL]) === null);
$a = req($pat, 'POST', '/settings/topic-save', encodePairs(array_merge([['csrf_token', str_repeat('0', 64)], ['topic', 'calendar']], $answer($dv, 'month', 'week'))));
ok('a wrong form token saves nothing', $snap() === $before);

head('Handing a page to a role');
ok('before the role is ticked, its holder has nothing', req($rowan, 'GET', '/settings')['status'] === 403);
$r = $access($admin, 'calendar', [['roles[]', 'selftest_diary']]);
ok('the administrator ticks the role', str_contains($r['after'], 'Saved.') && preg_match('/value="selftest_diary" checked/', $r['after']) === 1);
ok('its holder can now open the page', req($rowan, 'GET', '/settings?topic=calendar')['status'] === 200);
$r = $access($admin, 'calendar', [['roles[]', 'not_a_role_here']]);
ok('a role that is not one of the organisation\'s is refused', str_contains($r['after'], 'not one of ours') && req($rowan, 'GET', '/settings')['status'] === 200);
$access($admin, 'calendar', []);
ok('unticking it takes the page away', req($rowan, 'GET', '/settings')['status'] === 403);
ok('and leaves the named person alone', $named(PAT) === true && req($pat, 'GET', '/settings')['status'] === 200);

head('One app, on its own');
$access($admin, 'app-visitors', [['add', (string) ROWAN]]);
$p = req($rowan, 'GET', '/settings');
ok('somebody handed one app sees that app and no other', $p['status'] === 200 && str_contains($p['body'], 'name="topic" value="app-visitors"') && req($rowan, 'GET', '/settings?topic=apps')['status'] === 403 && req($rowan, 'GET', '/settings?topic=app-worship')['status'] === 403);
$save($rowan, 'app-visitors', $answer('visitors.followup_initial_days', '7', '10'));
ok('and can save its answer for their organisation', orgValue('visitors.followup_initial_days') === '10' && installValue('visitors.followup_initial_days') === '7');
setOrg('visitors.followup_initial_days', null);
$access($admin, 'app-visitors', [['remove', (string) ROWAN]]);

head('Several organisations');
ok('a page handed over in one organisation is theirs in that one', $named(PAT) === true && $named(PAT, CAL, ORG2) === false);
$addr = '/selftest-pg';
$other = req($pat, 'GET', '/settings?topic=calendar');
ok('and is not theirs in another they belong to', $other['status'] !== 200 || str_contains($other['body'], 'name="v[') === false, 'status ' . $other['status']);
$addr = ADDR;

head('A membership that has ended');
q('UPDATE `tblUserSites` SET `isActive` = 0 WHERE `userID` = ? AND `siteID` = ?', 'ii', [PAT, ORG]);
$before = $snap();
$p = req($pat, 'GET', '/settings?topic=calendar');
ok('a switched-off member cannot open the page', $p['status'] !== 200 || str_contains($p['body'], 'name="v[') === false, 'status ' . $p['status']);
q('UPDATE `tblUserSites` SET `isActive` = 1 WHERE `userID` = ? AND `siteID` = ?', 'ii', [PAT, ORG]);

head('A page the installation has reserved');
setInstall('capabilities.locked', CAL);
$p = req($admin, 'GET', '/settings?topic=calendar');
ok('the organisation\'s administrator is told so, and given no form', str_contains($p['body'], 'has reserved this one') && str_contains($p['body'], 'settings/topic-access') === false);
$a = req($admin, 'POST', '/settings/topic-access', encodePairs([['csrf_token', $token($admin, '/settings?topic=church')], ['topic', 'calendar'], ['remove', (string) PAT]]));
ok('and a posted change is refused', $named(PAT) === true);
$access($jar, 'calendar', [['add', (string) ROWAN]]);
ok('a global administrator can still change it', $named(ROWAN) === true);
$access($jar, 'calendar', [['remove', (string) ROWAN]]);
setInstall('capabilities.locked', '');

head('Taking it away again');
$r = $access($admin, 'calendar', [['remove', (string) PAT]]);
ok('the administrator removes the person', $named(PAT) === false && str_contains($r['after'], 'Removed.'));
ok('and they are back to having no Settings at all', req($pat, 'GET', '/settings')['status'] === 403);
$before = $snap();
$save($pat, 'calendar', $answer($dv, 'month', 'week'));
ok('including by posting the form they had', $snap() === $before);

head('An administrator of one organisation');
$save($admin, 'calendar', $answer($dv, 'month', 'week'));
ok('can give their organisation its own answer to a hand-out-able question', orgValue($dv) === 'week' && installValue($dv) === 'month');
$before = $snap();
$save($admin, 'people', $answer('auth.password.minLength', (string) installValue('auth.password.minLength'), '9'));
ok('but not to any other the installation answers', $snap() === $before);
setOrg($dv, null);

head('A portal with one organisation');
setInstall('multisite.enabled', 'false');
$addr = '';
$one = 943016;
$pwOne = $mk($one, 'Una Onesite', 'selftest-pf-una', [1], false);
q('INSERT INTO `tblCapabilityUserGrant` (`siteID`, `capabilityKey`, `userID`, `grantedAtUtc`) VALUES (1, ?, ?, UTC_TIMESTAMP())', 'si', [CAL, $one]);
$own1 = q('SELECT `settingValue`, `defaultValue`, `isSensitive` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = 1', 's', [$dv]);
q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = 1', 's', [$dv]);
$una = $signIn('selftest-pf-una', $pwOne);
$p = req($una, 'GET', '/settings');
ok('a member handed a page can open it', $p['status'] === 200 && str_contains($p['body'], 'name="v[' . $dv . ']"'), 'status ' . $p['status']);
$save($una, 'calendar', $answer($dv, 'month', 'week'));
$row = one('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = 1', 's', [$dv]);
ok('and their answer is stored for that organisation', ($row['settingValue'] ?? null) === 'week');
ok('without touching the installation\'s', installValue($dv) === 'month');
$p = req($una, 'GET', '/settings?topic=calendar');
$chosen = Dom\HTMLDocument::createFromString($p['body'], LIBXML_NOERROR)->querySelector('input[name="was[' . $dv . ']"]');
ok('and the page then shows it', $chosen !== null && $chosen->getAttribute('value') === 'week');
q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = 1', 's', [$dv]);
foreach ($own1 as $kept) {
    q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (1, ?, ?, ?, ?)', 'sssi', [$dv, $kept['settingValue'], $kept['defaultValue'], (int) $kept['isSensitive']]);
}
$addr = ADDR;

cleanup();
echo "\n" . str_repeat('-', 72) . "\n";
echo 'checks: ' . ($pass + $fail) . ', passed ' . $pass . ', failed ' . $fail . "\n";
if ($fail > 0) {
    echo "VERDICT: FAILED\n";
    exit(1);
}
echo "VERDICT: PASSED\n";
exit(0);
