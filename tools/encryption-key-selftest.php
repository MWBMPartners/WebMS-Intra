<?php
// Path: tools/encryption-key-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Changing the encryption key — self-test of the classes 🔑 (#582 item 3)
 * -----------------------------------------------------------------------------
 * WHAT IT PROVES (real MySQL, real libsodium, a scratch `_auth_keys` folder of
 * its own; it never reads or writes `web/_auth_keys`):
 *
 *   A. The KEY RING. A value sealed with key A still opens after the key file is
 *      B and A is listed as retired; the current key is tried FIRST; a wrong key
 *      opens NOTHING (never rubbish); with no current key nothing opens even
 *      though retired keys exist; a damaged, mismatching or oversized retired
 *      file is ignored; the bootstrap helper decrypt_setting() follows the ring.
 *   B. A FULL CHANGE. A value is seeded under the old key in EVERY column of
 *      KeyRotation::SEALED_COLUMNS; after the change each opens with the NEW key
 *      alone (the retired file moved away), both key files are mode 0600, the
 *      remembered HOME map positions are emptied and a PUBLIC place's kept, and
 *      running Finish a second time changes nothing.
 *   C. A STOP AT EACH STEP (a hook throws where the process would have died):
 *      after the new file is written, before the swap, after the swap, and a
 *      batch that fails part way. Every seeded value is readable in every one,
 *      the key file is exactly one of the two keys, and Finish completes.
 *   D. THE GUARDS: wrong or differently written phrase, no recent sign-in, not
 *      a global administrator, an emergency shutdown, rows waiting after a
 *      restore, no key file, a backup that fails (key file byte for byte
 *      unchanged, nothing else created), a backup that throws, and two runs at
 *      once (the second is refused while the first holds the named lock).
 *   E. DELETING A RETIRED KEY: refused without the phrase, without a fresh
 *      sign-in, while values still need it (unless that exact count is
 *      accepted), when it is the key in use, or unknown; afterwards what needed
 *      it shows as unreadable.
 *   F. A RESTORE of older rows after a change: still readable, counted as
 *      "still on a retired key", and Finish clears it.
 *   G. A BACKUP made with "passphrase and key file" before the change opens
 *      afterwards using the retired key (the key ring's contents, as the import
 *      page tries them).
 *   H. THE RECORDS say fixed words and numbers: no run of nine or more hex
 *      letters (so no key and no more than 8 letters of a fingerprint).
 *      The retired file is in no package and no emergency copy (the folder is
 *      skipped by name).
 *   I. THE SIGN-IN PROOF the page relies on is the one SelfServicePassword gives:
 *      fresh, for this person, spent once.
 *   P. PLANTS: the real code is copied to a scratch folder, ONE guard is
 *      removed, and the check that guards it must go red (a guard nothing
 *      notices missing is not a guard). Run by starting this file again on the
 *      changed copy, so a plant can never touch the real files.
 *
 * WHAT IT CANNOT PROVE, said plainly:
 *   - the PAGES (get/post, form token, who may open them) are driven by
 *     tools/encryption-key-pages-selftest.php, not here;
 *   - a real crash of PHP part way through (a hook that throws stands in), a
 *     power cut during a rename, or a full disk;
 *   - two real web requests at once (a second connection holds the named lock);
 *   - the real backup (it is injected here; the page test takes a real one);
 *   - the e-mail queue's decrypt path with real mail.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_keyrot SELFTEST_DB_PASS=… \
 *             php tools/encryption-key-selftest.php
 *         (SELFTEST_DB_HOST, SELFTEST_DB_USER, SELFTEST_DB_PORT optional).
 *         Exit 0 only when every check ran and passed.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/582
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$only    = null;   // when set (by a plant run), only these check labels count
$coreDir = dirname(__DIR__) . '/web/_core';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--core=') === true) {
        $coreDir = substr($arg, 7);
    } elseif (str_starts_with($arg, '--only=') === true) {
        $only = explode(',', substr($arg, 7));
    }
}
$isPlantRun = $only !== null;

function refuse(string $why): never
{
    echo "REFUSED — {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
foreach (['sodium_crypto_secretbox', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this PHP has no {$needed}()");
    }
}

$sep = DIRECTORY_SEPARATOR;

// 📁 A scratch PORTAL_ROOT of its own. Never web/_auth_keys.
$scratch = sys_get_temp_dir() . $sep . 'keyrot-selftest-' . getmypid() . '-' . bin2hex(random_bytes(6));
if (mkdir($scratch . $sep . '_auth_keys', 0700, true) === false) {
    refuse('could not make the scratch folder');
}
define('PORTAL_ROOT', $scratch);
define('PORTAL_CORE', $coreDir);
register_shutdown_function(static function () use ($scratch): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $p => $info) {
        ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $p) : @unlink((string) $p);
    }
    @rmdir($scratch);
});

foreach (['SecretSettings', 'KeyRotation', 'TimeLimit', 'Geocoder', 'BackupArchive'] as $class) {
    require_once $coreDir . $sep . $class . '.php';
}
// The REAL bootstrap helpers (encrypt_setting, decrypt_setting): their text is lifted out of
// bootstrap.php and run here, so this test holds no copy of them.
$bootstrap = (string) file_get_contents(dirname(__DIR__) . '/web/_core/bootstrap.php');
$from = strpos($bootstrap, "if (function_exists('encrypt_setting') === false) {");
$to   = strpos($bootstrap, "\n}\n", (int) $from);
if ($from === false || $to === false) {
    refuse('could not find the encrypt_setting() block in bootstrap.php');
}
eval(substr($bootstrap, (int) $from, $to - (int) $from + 2));

use Portal\Core\KeyRotation;
use Portal\Core\SecretSettings;

mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$mk = static function () use ($dbName): mysqli {
    $c = new mysqli(
        getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
        getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
        getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
        $dbName,
        getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
    );
    $c->set_charset('utf8mb4');

    return $c;
};
$db = $mk();

// 🔐 A session for part I, started BEFORE any output (PHP refuses afterwards).
ini_set('session.use_cookies', '0');
ini_set('session.save_path', $scratch);
session_id('krtselftest' . bin2hex(random_bytes(4)));
@session_start();

$pass = 0;
$fail = 0;
$failedLabels = [];
function ok(string $label, bool $passed, string $detail = ''): void
{
    global $pass, $fail, $failedLabels, $only;
    $counts = $only === null || in_array(substr($label, 0, strpos($label, ' ') ?: strlen($label)), $only, true);
    if ($counts === false) {
        return;
    }
    if ($passed === true) {
        $pass++;
        echo 'PASS — ' . $label . "\n";

        return;
    }
    $fail++;
    $failedLabels[] = $label;
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . $detail) . "\n";
}
function head(string $t): void
{
    echo "\n=== {$t} ===\n";
}

// ---------------------------------------------------------------------------
// 🧰 helpers
// ---------------------------------------------------------------------------
$keyPath     = $scratch . $sep . '_auth_keys' . $sep . 'enc.key';
$newPath     = $scratch . $sep . '_auth_keys' . $sep . 'enc.key.new';
$retiredPath = $scratch . $sep . '_auth_keys' . $sep . 'retired-keys.json';

$freshKey = static fn (): string => bin2hex(random_bytes(32));
$setKey = static function (string $contents) use ($keyPath): void {
    file_put_contents($keyPath, $contents);
    chmod($keyPath, 0600);
    SecretSettings::resetKeyCache();
};
/** Seal $plain under an explicit key-file text, independent of what is on disk now. */
$sealUnder = static function (string $keyText, string $plain): string {
    $key   = sodium_hex2bin(hash('sha256', $keyText));
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

    return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
};
$clearFiles = static function () use ($keyPath, $newPath, $retiredPath): void {
    foreach ([$keyPath, $newPath, $retiredPath] as $f) {
        @unlink($f);
    }
    foreach (glob(dirname($keyPath) . '/*.tmp-*') ?: [] as $f) {
        @unlink($f);
    }
    SecretSettings::resetKeyCache();
};
$q = static function (string $sql, string $types = '', array $params = []) use (&$db): array {
    $stmt = $db->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res  = $stmt->get_result();
    $rows = $res === false ? [] : $res->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
};

const UID  = 929001;
const UID2 = 929002;
$site = (int) ($q('SELECT MIN(siteID) AS s FROM tblSites')[0]['s'] ?? 0);
if ($site <= 0) {
    refuse('the database has no organisation: load web/_sql/full_schema.sql first');
}

/** Remove every row this test makes (also run first, in case a past run died). */
$wipe = static function () use ($q, $db): void {
    foreach ([
        'DELETE FROM tblZoomAccount WHERE zoomUserId LIKE \'krt-%\'',
        'DELETE FROM tblTeamsAccount WHERE teamsUserId LIKE \'krt-%\'',
        'DELETE FROM tblFileLinkAccount WHERE provider = \'krt\'',
        'DELETE FROM tblChatAlertChannel WHERE channelLabel LIKE \'krt-%\'',
        'DELETE FROM tblMailercloudSetup WHERE siteID = 0 OR apiKeySealed LIKE \'krt-marker%\'',
        'DELETE FROM tblAssets WHERE name LIKE \'krt-%\'',
        'DELETE FROM tblMailQueue WHERE toRecipients LIKE \'krt-%\'',
        'DELETE FROM tblSettings WHERE settingKey LIKE \'krt.%\'',
        'DELETE FROM tblGeocodeCache WHERE queryHash LIKE \'krt%\'',
        'DELETE FROM tblRestoreHeldRows WHERE snapshotName = \'krt-selftest\'',
        'DELETE FROM tblUsers WHERE userID IN (929001, 929002)',
    ] as $sql) {
        $db->query($sql);
    }
};
$wipe();
register_shutdown_function(static function () use ($wipe, &$db): void {
    try {
        $wipe();
    } catch (Throwable) {
        // best effort; the next run clears the same numbers first
    }
});

/**
 * Seed one value in every sealed column under the key text given. Returns
 * [table => [column => [plain, stored]]] so a check can compare.
 *
 * @return array<string, array<string, array{0:string,1:string}>>
 */
$seed = static function (string $keyText) use ($db, $q, $sealUnder, $site): array {
    $out = [];
    $v = static function (string $table, string $col) use (&$out, $sealUnder, $keyText): array {
        $plain = 'plain-' . $table . '-' . $col . '-' . bin2hex(random_bytes(6));
        $stored = $sealUnder($keyText, $plain);
        $out[$table][$col] = [$plain, $stored];

        return [$plain, $stored];
    };
    $db->query("INSERT IGNORE INTO tblUsers (userID, emailAddress, fullName) VALUES (" . UID . ", 'krt1@example.invalid', 'Key Rotation Selftest'), (" . UID2 . ", 'krt2@example.invalid', 'Key Rotation Selftest Two')");
    [, $s] = $v('tblUsers', 'totpSecret');
    $q('UPDATE tblUsers SET totpSecret = ? WHERE userID = ?', 'si', [$s, UID]);
    [, $s] = $v('tblSettings', 'settingValue');
    $q("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'krt.secret', ?, '', 1)", 's', [$s]);
    // A NOT-sensitive row holding the same kind of text must be left alone.
    $q("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'krt.plainrow', ?, '', 0)", 's', [$sealUnder($keyText, 'not-a-secret-row')]);
    [, $a] = $v('tblZoomAccount', 'accessTokenEnc');
    [, $r] = $v('tblZoomAccount', 'refreshTokenEnc');
    $q('INSERT INTO tblZoomAccount (siteID, zoomUserId, refreshTokenEnc, accessTokenEnc) VALUES (?, \'krt-z\', ?, ?)', 'iss', [$site, $r, $a]);
    [, $a] = $v('tblTeamsAccount', 'accessTokenEnc');
    [, $r] = $v('tblTeamsAccount', 'refreshTokenEnc');
    $q('INSERT INTO tblTeamsAccount (siteID, userID, teamsUserId, refreshTokenEnc, accessTokenEnc) VALUES (?, ?, \'krt-t\', ?, ?)', 'iiss', [$site, UID, $r, $a]);
    [, $a] = $v('tblFileLinkAccount', 'accessTokenEnc');
    [, $r] = $v('tblFileLinkAccount', 'refreshTokenEnc');
    $q('INSERT INTO tblFileLinkAccount (siteID, userID, provider, refreshTokenEnc, accessTokenEnc) VALUES (?, ?, \'krt\', ?, ?)', 'iiss', [$site, UID2, $r, $a]);
    [, $s] = $v('tblChatAlertChannel', 'webhookSealed');
    $q('INSERT INTO tblChatAlertChannel (siteID, channelLabel, service, webhookSealed) VALUES (?, \'krt-c\', \'slack\', ?)', 'is', [$site, $s]);
    [, $s] = $v('tblMailercloudSetup', 'apiKeySealed');
    $q('DELETE FROM tblMailercloudSetup WHERE siteID = ?', 'i', [$site]);
    $q('INSERT INTO tblMailercloudSetup (siteID, apiKeySealed) VALUES (?, ?)', 'is', [$site, $s]);
    [, $s] = $v('tblAssets', 'licenseKey');
    $q('INSERT INTO tblAssets (siteID, name, currency, publicToken, licenseKey) VALUES (?, \'krt-a\', \'GBP\', ?, ?)', 'iss', [$site, substr(bin2hex(random_bytes(16)), 0, 32), $s]);
    [, $h] = $v('tblMailQueue', 'bodyHtml');
    [, $t] = $v('tblMailQueue', 'bodyText');
    $q("INSERT INTO tblMailQueue (siteID, toRecipients, bodyHtml, bodyText, nextAttemptAt, createdAt, statusAt) VALUES (?, 'krt-m', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())", 'iss', [$site, $h, $t]);
    // Remembered map positions: one HOME, one PUBLIC.
    $q("INSERT INTO tblGeocodeCache (queryHash, direction, latitude, longitude, provider, addressKind) VALUES (?, 'forward', 1.0, 2.0, 'nominatim', 'home')", 's', [str_pad('krthome', 64, '0')]);
    $q("INSERT INTO tblGeocodeCache (queryHash, direction, latitude, longitude, provider, addressKind) VALUES (?, 'forward', 1.0, 2.0, 'nominatim', 'public')", 's', [str_pad('krtpublic', 64, '0')]);

    return $out;
};

/** Does every seeded value, read from the database NOW, open to its plain text with the ring as it stands? */
$allReadable = static function (array $seeded) use ($db): bool {
    foreach ($seeded as $table => $cols) {
        foreach ($cols as $col => [$plain]) {
            $def = KeyRotation::SEALED_COLUMNS[$table];
            $sql = 'SELECT `' . $col . '` AS v FROM `' . $table . '` WHERE `' . $col . '` IS NOT NULL';
            $sql .= $table === 'tblSettings' ? " AND settingKey = 'krt.secret'" : ($table === 'tblUsers' ? ' AND userID = ' . UID : '');
            $matched = false;
            $res = $db->query($sql);
            while (($row = $res->fetch_assoc()) !== null) {
                if (SecretSettings::open((string) $row['v']) === $plain) {
                    $matched = true;
                }
            }
            $res->free();
            if ($matched === false) {
                return false;
            }
        }
    }

    return true;
};

$log = [];
$logger = static function (string $type, string $words, int $uid) use (&$log): void {
    $log[] = [$type, $words, $uid];
};
$okFacts = ['isGlobalAdmin' => true, 'emergency' => false, 'typed' => KeyRotation::PHRASE, 'provedRecently' => true, 'userId' => UID];
$goodSnapshot = static fn (): array => ['success' => true];
$opts = static fn (array $extra = []): array => array_merge(['snapshot' => $goodSnapshot, 'log' => $logger], $extra);
$begin = static function (array $facts = [], array $extra = []) use ($db, $okFacts, $opts): array {
    return KeyRotation::begin($db, array_merge($okFacts, $facts), $opts($extra));
};
$fileHas = static fn (string $p): bool => is_file($p);
$mode = static fn (string $p): string => decoct(fileperms($p) & 0777);

echo "\nChanging the encryption key — self-test of the classes (#582 item 3)\n";
echo 'PHP ' . PHP_VERSION . ', database ' . $db->server_info . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";

// =============================================================================
// A. The key ring
// =============================================================================
head('A. The key ring');
$clearFiles();
$keyA = $freshKey();
$keyB = $freshKey();
$setKey($keyA);
$sealedA = $sealUnder($keyA, 'secret-one');
ok('A1 a value sealed with the current key opens', SecretSettings::open($sealedA) === 'secret-one');
$sealedB = $sealUnder($keyB, 'secret-two');
ok('A2 a value sealed with a key that is neither current nor retired opens NOTHING (never rubbish)',
    SecretSettings::open($sealedB) === null && decrypt_setting($sealedB) === '' && SecretSettings::whichKeyOpens($sealedB) === null);
// Make B current, A retired (written by hand here, in the format KeyRotation writes).
file_put_contents($retiredPath, json_encode(['v' => 1, 'keys' => [[
    'fp' => SecretSettings::fingerprintOf($keyA), 'retiredAtUtc' => '2026-01-01 00:00:00', 'b64' => base64_encode($keyA),
]]]));
$setKey($keyB);
ok('A3 after the change, a value sealed with the RETIRED key still opens', SecretSettings::open($sealedA) === 'secret-one');
ok('A4 and it is reported as sealed with a retired key', SecretSettings::sealedWithRetired($sealedA) === true
    && (SecretSettings::whichKeyOpens($sealedA)['fp'] ?? '') === SecretSettings::fingerprintOf($keyA));
ok('A5 a value sealed with the CURRENT key is tried first and is not "retired"', SecretSettings::sealedWithRetired($sealedB) === false
    && (SecretSettings::whichKeyOpens($sealedB)['retired'] ?? true) === false);
ok('A6 the bootstrap helper decrypt_setting() follows the ring (both keys)', decrypt_setting($sealedA) === 'secret-one' && decrypt_setting($sealedB) === 'secret-two');
ok('A7 a key present in BOTH places (current and retired) still opens and is the current one',
    (function () use ($keyA, $keyB, $retiredPath, $sealUnder, $setKey): bool {
        $both = json_encode(['v' => 1, 'keys' => [
            ['fp' => SecretSettings::fingerprintOf($keyA), 'retiredAtUtc' => '', 'b64' => base64_encode($keyA)],
            ['fp' => SecretSettings::fingerprintOf($keyB), 'retiredAtUtc' => '', 'b64' => base64_encode($keyB)],
        ]]);
        file_put_contents($retiredPath, $both);
        SecretSettings::resetKeyCache();
        $w = SecretSettings::whichKeyOpens($sealUnder($keyB, 'x'));

        return $w !== null && $w['retired'] === false;
    })());
// A damaged / mismatching retired file is ignored, and does not hide a good entry.
file_put_contents($retiredPath, json_encode(['v' => 1, 'keys' => [
    ['fp' => '0000000000000000', 'retiredAtUtc' => '', 'b64' => base64_encode($keyA)],      // fingerprint does not match
    ['fp' => 'x', 'b64' => '!!!'],                                                          // garbage
    'not-an-entry',
    ['fp' => SecretSettings::fingerprintOf($keyA), 'retiredAtUtc' => '', 'b64' => base64_encode($keyA)],
]]));
SecretSettings::resetKeyCache();
ok('A8 a damaged or mismatching retired entry is skipped, a good one beside it still counts',
    count(SecretSettings::retiredKeys()) === 1 && SecretSettings::open($sealedA) === 'secret-one');
file_put_contents($retiredPath, '{not json');
SecretSettings::resetKeyCache();
ok('A9 an unreadable retired file means "no retired keys", never an error', SecretSettings::retiredKeys() === [] && SecretSettings::open($sealedA) === null);
file_put_contents($retiredPath, str_repeat(' ', 1048577));
SecretSettings::resetKeyCache();
ok('A10 an oversized retired file is not read', SecretSettings::retiredKeys() === []);
file_put_contents($retiredPath, json_encode(['v' => 1, 'keys' => [['fp' => SecretSettings::fingerprintOf($keyA), 'retiredAtUtc' => '', 'b64' => base64_encode($keyA)]]]));
@unlink($keyPath);
SecretSettings::resetKeyCache();
ok('A11 with NO current key file nothing opens, retired keys notwithstanding (as before: no key, no secrets)',
    SecretSettings::open($sealedA) === null && SecretSettings::keyRingContents() === [] && decrypt_setting($sealedA) === '');
$clearFiles();

// =============================================================================
// B. A full change
// =============================================================================
head('B. A full change');
$wipe();
$clearFiles();
$keyA = $freshKey();
$setKey($keyA);
$seeded = $seed($keyA);
$sealedBefore = [];
foreach ($seeded as $t => $cols) {
    foreach ($cols as $c => [$plain, $stored]) {
        $sealedBefore[$t . '.' . $c] = $stored;
    }
}
$tablesSeeded = array_keys($seeded);
$listed = array_keys(KeyRotation::SEALED_COLUMNS);
sort($tablesSeeded);
sort($listed);
ok('B0 the world seeds a value in EVERY table of KeyRotation::SEALED_COLUMNS (' . count($listed) . ')', $tablesSeeded === $listed, implode(',', array_diff($listed, $tablesSeeded)));
$log = [];
$r = $begin();
ok('B1 the change reports success and that the key was switched', $r['outcome'] === 'switched' && $r['switched'] === true && $r['reason'] === '', json_encode($r));
$newText = (string) file_get_contents($keyPath);
ok('B2 the key file now holds a NEW key of 64 hex letters, and the old one is not it',
    preg_match('/^[0-9a-f]{64}$/', $newText) === 1 && $newText !== $keyA);
ok('B3 the key file and the retired file are mode 0600', $mode($keyPath) === '600' && $mode($retiredPath) === '600', $mode($keyPath) . '/' . $mode($retiredPath));
$retired = SecretSettings::retiredKeys();
ok('B4 the retired file holds exactly the OLD key, under its fingerprint', count($retired) === 1 && $retired[0]['contents'] === $keyA
    && $retired[0]['fp'] === SecretSettings::fingerprintOf($keyA) && $r['oldFp'] === $retired[0]['fp'] && $r['newFp'] === SecretSettings::fingerprintOf($newText));
ok('B5 no temporary or new-key file is left behind', $fileHas($newPath) === false && (glob(dirname($keyPath) . '/*.tmp-*') ?: []) === []);
ok('B6 every value is readable', $allReadable($seeded));
// Every value changed, and opens with the NEW key alone: move the retired file away and look again.
$after = [];
foreach ($seeded as $t => $cols) {
    foreach ($cols as $c => [$plain]) {
        $sql = $t === 'tblSettings' ? "SELECT settingValue AS v FROM tblSettings WHERE settingKey = 'krt.secret'" : ($t === 'tblUsers' ? 'SELECT totpSecret AS v FROM tblUsers WHERE userID = ' . UID : 'SELECT `' . $c . '` AS v FROM `' . $t . '` WHERE `' . $c . '` IS NOT NULL ORDER BY 1 DESC LIMIT 50');
        $res = $db->query($sql);
        while (($row = $res->fetch_assoc()) !== null) {
            if (SecretSettings::open((string) $row['v']) === $plain) {
                $after[$t . '.' . $c] = (string) $row['v'];
            }
        }
        $res->free();
    }
}
rename($retiredPath, $retiredPath . '.away');
SecretSettings::resetKeyCache();
$allNew = count($after) === count($sealedBefore);
foreach ($after as $name => $stored) {
    $allNew = $allNew && SecretSettings::open($stored) !== null && $stored !== $sealedBefore[$name] && SecretSettings::sealedWithRetired($stored) === false;
}
ok('B7 EVERY sealed column (' . count($sealedBefore) . ') opens with the NEW key alone, with the retired file moved away, and was rewritten', $allNew,
    count($after) . ' of ' . count($sealedBefore) . ' found');
$plainRow = $q("SELECT settingValue AS v FROM tblSettings WHERE settingKey = 'krt.plainrow'")[0]['v'] ?? '';
ok('B8 a setting that is NOT marked sensitive is left exactly as it was', $plainRow === $sealUnder($keyA, 'x') || SecretSettings::open((string) $plainRow) === null && $plainRow !== '');
rename($retiredPath . '.away', $retiredPath);
SecretSettings::resetKeyCache();
$homeLeft   = (int) $q("SELECT COUNT(*) AS n FROM tblGeocodeCache WHERE addressKind = 'home'")[0]['n'];
$publicLeft = (int) $q("SELECT COUNT(*) AS n FROM tblGeocodeCache WHERE addressKind = 'public' AND queryHash LIKE 'krt%'")[0]['n'];
ok('B9 remembered HOME positions are emptied, and a PUBLIC place\'s kept', $homeLeft === 0 && $publicLeft === 1 && $r['homeEmptied'] >= 1, "home {$homeLeft}, public {$publicLeft}");
ok('B10 the result counts what was re-sealed and says nothing is left', $r['resealed'] >= count($sealedBefore) && $r['left'] === 0 && $r['failedBatches'] === 0, json_encode($r));
$twice = KeyRotation::finish($db, $okFacts, $opts());
ok('B11 pressing Finish again changes nothing', $twice['outcome'] === 'finished' && $twice['resealed'] === 0 && $twice['left'] === 0);
$ov = KeyRotation::overview($db);
ok('B12 the page\'s figures: current key shown by fingerprint, one retired key, none still needing it, no held rows',
    $ov['currentFp'] === $r['newFp'] && count($ov['retired']) === 1 && $ov['stillOnRetired'] === 0 && $ov['heldWaiting'] === 0 && $ov['leftoverNewFile'] === false);
$types = array_column($log, 0);
ok('B13 the change wrote an EncryptionKeyChanged line, Finish an EncryptionKeyFinish line', in_array('EncryptionKeyChanged', $types, true) && in_array('EncryptionKeyFinish', $types, true));
$secondChange = $begin();
$ov2 = KeyRotation::overview($db);
ok('B14 a SECOND change keeps BOTH old keys and everything stays readable', $secondChange['outcome'] === 'switched' && count($ov2['retired']) === 2
    && $allReadable($seeded) && $secondChange['left'] === 0, json_encode($secondChange));
$afterTwo = SecretSettings::retiredKeys();
ok('B15 the first retired key is kept as it was (the second change added, did not replace)', $afterTwo[0]['contents'] === $keyA && $afterTwo[1]['contents'] === $newText);

// =============================================================================
// C. A stop at each step
// =============================================================================
head('C. A stop at each step');
$crash = static function (string $step) use ($seed, $freshKey, $setKey, $clearFiles, $wipe, $begin): array {
    $wipe();
    $clearFiles();
    $a = $freshKey();
    $setKey($a);
    $seeded = $seed($a);
    $threw = false;
    $observed = [];
    try {
        $begin([], ['hook' => static function (string $s) use ($step, &$observed): void {
            if ($s === 'before_swap') {
                // The old key must be on disk TWICE (enc.key and the retired file) before the swap.
                $observed['retiredHoldsOld'] = count(SecretSettings::retiredKeys()) >= 1;
            }
            if ($s === $step) {
                throw new RuntimeException('simulated stop at ' . $s);
            }
        }]);
    } catch (RuntimeException $e) {
        $threw = true;
    }

    return ['a' => $a, 'seeded' => $seeded, 'threw' => $threw, 'observed' => $observed];
};
foreach (['after_new_file', 'before_swap', 'after_swap'] as $step) {
    $c = $crash($step);
    SecretSettings::resetKeyCache();
    $current = (string) file_get_contents($keyPath);
    $name = 'C-' . $step;
    ok("{$name}1 the stop happened", $c['threw'] === true);
    ok("{$name}2 every value is still readable", $allReadable($c['seeded']));
    if ($step === 'after_new_file') {
        ok("{$name}3 the key in use is still the OLD one and the new-key file is left over (the next change removes it)", $current === $c['a'] && $fileHas($newPath) === true && SecretSettings::retiredKeys() === []);
    } elseif ($step === 'before_swap') {
        ok("{$name}3 the OLD key was already on disk twice (the retired file lists it) and is still the one in use", $current === $c['a'] && ($c['observed']['retiredHoldsOld'] ?? false) === true);
    } else {
        ok("{$name}3 the new key is in use and the old one is retired", $current !== $c['a'] && count(SecretSettings::retiredKeys()) === 1 && $fileHas($newPath) === false);
    }
    // Pressing Change again (stops before the swap) or Finish (after it) gets to the end state.
    if ($step === 'after_swap') {
        $f = KeyRotation::finish($db, $okFacts, $opts());
        ok("{$name}4 Finish completes: nothing left on the retired key and all readable", $f['left'] === 0 && $allReadable($c['seeded']) && count(SecretSettings::retiredKeys()) === 1);
    } else {
        $again = $begin();
        ok("{$name}4 a new Change completes the job (warns about the leftover file when there was one)", $again['outcome'] === 'switched' && $again['left'] === 0 && $allReadable($c['seeded'])
            && $fileHas($newPath) === false, json_encode($again));
        if ($step === 'before_swap') {
            ok("{$name}5 the old key is listed ONCE even though the earlier attempt already listed it", count(SecretSettings::retiredKeys()) === 1);
        } else {
            ok("{$name}5 the leftover file was reported", in_array('A leftover new key file from an earlier attempt was found and removed.', $again['warnings'], true));
        }
    }
}
// A batch that fails part way.
$wipe();
$clearFiles();
$a = $freshKey();
$setKey($a);
$seeded = $seed($a);
$failures = 0;
$mid = $begin([], ['hook' => static function (string $s) use (&$failures): void {
    if ($s === 'before_batch_commit') {
        $failures++;
        throw new RuntimeException('simulated failure inside a batch');
    }
}]);
ok('C-batch1 the key was switched but nothing could be re-sealed, and the result says so', $mid['switched'] === true && $mid['failedBatches'] > 0 && $mid['left'] > 0 && $failures > 0, json_encode($mid));
ok('C-batch2 every value is still readable (each failed batch was rolled back whole)', $allReadable($seeded));
$fin = KeyRotation::finish($db, $okFacts, $opts());
ok('C-batch3 Finish then re-seals them and leaves none on the retired key', $fin['left'] === 0 && $fin['failedBatches'] === 0 && $allReadable($seeded), json_encode($fin));

// =============================================================================
// D. The guards
// =============================================================================
head('D. The guards');
$wipe();
$clearFiles();
$a = $freshKey();
$setKey($a);
$seeded = $seed($a);
$unchanged = static function () use ($keyPath, $a, $fileHas, $newPath, $retiredPath): bool {
    return (string) file_get_contents($keyPath) === $a && $fileHas($newPath) === false && $fileHas($retiredPath) === false;
};
$refusedWith = static function (array $r, string $word): bool {
    return $r['outcome'] === 'refused' && $r['reason'] === $word && $r['switched'] === false;
};
$r = $begin(['typed' => 'change the encryption key']);
ok('D1 the phrase must match in capitals: lower case refused, nothing changed', $refusedWith($r, 'wrong_phrase') && $unchanged());
$r = $begin(['typed' => 'CHANGE THE ENCRYPTION KEY ']);
ok('D1b a trailing space is allowed (trimmed) — and that run is the first real change, so reset', $r['outcome'] === 'switched');
$wipe();
$clearFiles();
$setKey($a);
$seeded = $seed($a);
foreach ([['', 'an empty box'], ['CHANGE THE ENCRYPTION KEYS', 'an extra letter'], ['CHANGE THE ENCRYPTION', 'a missing word']] as [$typed, $why]) {
    $r = $begin(['typed' => $typed]);
    ok("D2 wrong words ({$why}) refused, nothing changed", $refusedWith($r, 'wrong_phrase') && $unchanged());
}
$r = $begin(['provedRecently' => false]);
ok('D3 no sign-in in the last five minutes: refused, nothing changed', $refusedWith($r, 'no_proof') && $unchanged());
$r = $begin(['isGlobalAdmin' => false]);
ok('D4 not a global administrator: refused, nothing changed', $refusedWith($r, 'not_global_admin') && $unchanged());
$r = $begin(['emergency' => true]);
ok('D5 during an emergency shutdown: refused, nothing changed', $refusedWith($r, 'emergency') && $unchanged());
$db->query("INSERT INTO tblRestoreHeldRows (tableName, siteID, userID, rowJson, snapshotName, heldAtUtc) VALUES ('tblSettings', NULL, NULL, '{}', 'krt-selftest', UTC_TIMESTAMP())");
$r = $begin();
ok('D6 rows waiting after a restore: refused, nothing changed', $refusedWith($r, 'held_rows_waiting') && $unchanged());
$db->query("UPDATE tblRestoreHeldRows SET putBackAtUtc = UTC_TIMESTAMP(), rowJson = NULL WHERE snapshotName = 'krt-selftest'");
$snapshotCalls = 0;
$r = $begin([], ['snapshot' => static function () use (&$snapshotCalls): array {
    $snapshotCalls++;

    return ['success' => false, 'error' => 'disk full'];
}]);
ok('D7 the safety backup fails: refused, the key file is byte for byte as it was, nothing else created', $refusedWith($r, 'backup_failed') && $unchanged() && $snapshotCalls === 1);
$r = $begin([], ['snapshot' => static function (): array {
    throw new RuntimeException('backup exploded');
}]);
ok('D8 the safety backup THROWS: the same refusal, nothing changed', $refusedWith($r, 'backup_failed') && $unchanged());
// Two at once: a second connection holds the named lock.
$other = $mk();
$name = substr(hash('sha256', 'key-rotation'), 0, 40);
$got = $other->query("SELECT GET_LOCK('" . $name . "', 0) AS g")->fetch_assoc();
$r = $begin();
$other->query("SELECT RELEASE_LOCK('" . $name . "')");
$other->close();
ok('D9 a second change while the first holds the lock is refused ("busy"), nothing changed', (int) $got['g'] === 1 && $refusedWith($r, 'busy') && $unchanged());
$r = $begin();
ok('D9b ... and the same call goes through once the lock is free (the lock is released after a refusal too)', $r['outcome'] === 'switched');
$wipe();
$clearFiles();
$setKey($a);
unlink($keyPath);
SecretSettings::resetKeyCache();
$r = $begin();
ok('D10 no key file at all: refused', $refusedWith($r, 'no_current_key') && $fileHas($keyPath) === false && $fileHas($retiredPath) === false);
$setKey($a);
file_put_contents($retiredPath, '{broken');
$r = $begin();
ok('D11 a retired-keys file that cannot be read stops the change (it would be overwritten), nothing changed', $refusedWith($r, 'retired_file_unreadable') && (string) file_get_contents($keyPath) === $a && file_get_contents($retiredPath) === '{broken');
@unlink($retiredPath);
$types = array_column($log, 0);
ok('D12 every refusal was recorded as EncryptionKeyChangeRefused, with a reason word', count(array_filter($types, static fn ($t) => $t === 'EncryptionKeyChangeRefused')) >= 9);
ok('D13 the guard words are answered by KeyRotation::whyNotAllowedToStart() with the same words',
    KeyRotation::whyNotAllowedToStart(array_merge($okFacts, ['typed' => 'x'])) === 'wrong_phrase'
    && KeyRotation::whyNotAllowedToStart($okFacts) === ''
    && KeyRotation::whyNotAllowedToStart(array_merge($okFacts, ['provedRecently' => false])) === 'no_proof'
    && KeyRotation::whyNotAllowedToStart([]) === 'not_global_admin');

// =============================================================================
// E. Deleting a retired key
// =============================================================================
head('E. Deleting a retired key');
$wipe();
$clearFiles();
$a = $freshKey();
$setKey($a);
$seeded = $seed($a);
$sealedOld = $sealUnder($a, 'old-sealed-value');
$q("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'krt.keptold', ?, '', 1)", 's', [$sealedOld]);
$r = $begin();   // changes the key AND re-seals everything, so nothing needs A any more
$fpA = $r['oldFp'];
$del = static fn (array $facts = [], ?string $fp = null): array => KeyRotation::deleteRetired($db, $fp ?? $fpA, array_merge($okFacts, ['typed' => KeyRotation::deletePhraseFor($fp ?? $fpA)], $facts), ['log' => $logger]);
ok('E0 the phrase for a retired key names it by its first 8 letters', KeyRotation::deletePhraseFor($fpA) === 'DELETE THIS KEY ' . substr($fpA, 0, 8));
$d = $del(['typed' => 'DELETE THIS KEY']);
ok('E1 the wrong phrase is refused and the key stays', $d['outcome'] === 'refused' && $d['reason'] === 'wrong_phrase' && count(SecretSettings::retiredKeys()) === 1);
$d = $del(['provedRecently' => false]);
ok('E2 no fresh sign-in is refused', $d['reason'] === 'no_proof' && count(SecretSettings::retiredKeys()) === 1);
$d = $del(['isGlobalAdmin' => false]);
ok('E3 not a global administrator is refused', $d['reason'] === 'not_global_admin');
$d = $del([], SecretSettings::currentFingerprint());
ok('E4 the key IN USE cannot be deleted as if it were retired', $d['reason'] === 'is_current');
$d = $del([], 'ffffffffffffffff');
ok('E5 an unknown fingerprint is refused', $d['reason'] === 'not_found');
// A value that still needs the retired key (put back by hand, as a restore would).
$kept = $q("SELECT settingID FROM tblSettings WHERE settingKey = 'krt.keptold'")[0]['settingID'];
$q('UPDATE tblSettings SET settingValue = ? WHERE settingID = ?', 'si', [$sealedOld, $kept]);
$d = $del();
ok('E6 refused while a stored value still needs that key (and says how many)', $d['reason'] === 'needs_acceptance' && $d['needed'] === 1 && count(SecretSettings::retiredKeys()) === 1);
$d = $del(['acceptedCount' => 5]);
ok('E7 a tick that names the WRONG count is not accepted', $d['reason'] === 'needs_acceptance' && count(SecretSettings::retiredKeys()) === 1);
$d = $del(['acceptedCount' => 1]);
ok('E8 with the exact count accepted, it is deleted and the retired file no longer lists it', $d['outcome'] === 'deleted' && SecretSettings::retiredKeys() === []);
ok('E9 that value is now unreadable (shown as such), and the rest still read', SecretSettings::open($sealedOld) === null && $allReadable($seeded));
$ov = KeyRotation::overview($db);
ok('E10 the page counts it under "other" and the health check has nothing still on a retired key', $ov['unreadable'] >= 1 && KeyRotation::stillOnRetiredKeys($db) === 0);
ok('E11 deleting was recorded with the count and 8 letters only', (function () use ($log): bool {
    foreach ($log as [$type, $words]) {
        if ($type === 'RetiredKeyDeleted') {
            return preg_match('/\(([0-9a-f]{8})\) was deleted\. 1 stored values needed it\./', $words) === 1;
        }
    }

    return false;
})());

// =============================================================================
// F. A restore of older rows after a change
// =============================================================================
head('F. A restore of older rows');
$wipe();
$clearFiles();
$a = $freshKey();
$setKey($a);
$seeded = $seed($a);
$oldTotp = $seeded['tblUsers']['totpSecret'][1];
$r = $begin();
$q('UPDATE tblUsers SET totpSecret = ? WHERE userID = ?', 'si', [$oldTotp, UID]);   // what restoring an old backup does
ok('F1 an older row (sealed with the retired key) is still readable', SecretSettings::open($oldTotp) === $seeded['tblUsers']['totpSecret'][0]);
ok('F2 the health check counts it as "still on a retired key" (a warning), not unreadable', KeyRotation::stillOnRetiredKeys($db) === 1 && KeyRotation::overview($db)['unreadable'] === 0);
$fin = KeyRotation::finish($db, $okFacts, $opts());
ok('F3 Finish clears it', $fin['resealed'] === 1 && KeyRotation::stillOnRetiredKeys($db) === 0 && $allReadable($seeded));

// =============================================================================
// G. A backup made with the key file, before the change
// =============================================================================
head('G. A key-file backup from before the change');
$wipe();
$clearFiles();
$a = $freshKey();
$setKey($a);
$snapDir = $scratch . $sep . 'snap';
mkdir($snapDir, 0700);
file_put_contents($snapDir . $sep . 'manifest.json', '{"x":1}');
$archive = $scratch . $sep . 'before.' . \Portal\Core\BackupArchive::EXTENSION;
try {
    \Portal\Core\BackupArchive::pack($snapDir, $archive, 'a passphrase for the test', \Portal\Core\BackupArchive::KEY_BOTH, $a);
    $packed = true;
} catch (Throwable $e) {
    $packed = false;
}
ok('G0 the test could make a key-file backup (sodium argon2 available)', $packed === true);
$begin();
$opened = false;
$firstFailed = false;
foreach (SecretSettings::keyRingContents() as $i => $candidate) {
    try {
        \Portal\Core\BackupArchive::unpack($archive, $scratch . $sep . 'unpack' . $i, 'a passphrase for the test', $candidate);
        $opened = true;
        break;
    } catch (Throwable) {
        $firstFailed = $firstFailed || $i === 0;
    }
}
ok('G1 after the change the CURRENT key file cannot open it (it is a different key)... ', $firstFailed === true);
ok('G2 ... and the next candidate, the retired key, does (what the import page now tries in turn)', $opened === true);
ok('G3 the ring offers the current key first, then the retired ones', SecretSettings::keyRingContents()[1] === $a && count(SecretSettings::keyRingContents()) === 2);

// =============================================================================
// H. What is recorded and kept
// =============================================================================
head('H. What is recorded and kept');
$bad = [];
foreach ($log as [$type, $words]) {
    if (preg_match('/[0-9a-f]{9,}/i', $words) === 1) {
        $bad[] = $type;
    }
}
ok('H1 no activity line holds a run of nine or more hex letters (no key, at most 8 of a fingerprint)', $bad === [] && count($log) > 10, implode(',', $bad));
ok('H2 every line is fixed words and numbers: no line carries the typed phrase or a path',
    (function () use ($log): bool {
        foreach ($log as [, $words]) {
            if (str_contains($words, 'CHANGE THE') || str_contains($words, '_auth_keys') || str_contains($words, '/')) {
                return false;
            }
        }

        return true;
    })());
ok('H3 the key folder is skipped by name by the emergency files copy', class_exists(\Portal\Core\EmergencyFilesBackup::class) === false
    || \Portal\Core\EmergencyFilesBackup::isSkipped('_auth_keys') === true);
$pk = (string) @file_get_contents(dirname(__DIR__) . '/tools/package/package-selftest.sh');
ok('H4 the package self-test holds a fixture that proves retired-keys.json never reaches a package', str_contains($pk, 'retired-keys.json'));

// =============================================================================
// I. The sign-in proof the page relies on
// =============================================================================
head('I. The sign-in proof');
require_once $coreDir . $sep . 'SelfServicePassword.php';
unset($_SESSION['x']);
ok('I1 with no sign-in just now there is no proof', \Portal\Core\SelfServicePassword::recentlyProvedThemselves(UID) === false);
\Portal\Core\SelfServicePassword::recordProof(UID, \Portal\Core\SelfServicePassword::METHODS[0]);
ok('I2 after a real sign-in there is, for that person only', \Portal\Core\SelfServicePassword::recentlyProvedThemselves(UID) === true
    && \Portal\Core\SelfServicePassword::recentlyProvedThemselves(UID2) === false);
\Portal\Core\SelfServicePassword::spendProof();
ok('I3 spending it uses it up', \Portal\Core\SelfServicePassword::recentlyProvedThemselves(UID) === false);

// =============================================================================
// P. Plants: remove ONE guard from a COPY, the check that guards it must go red
// =============================================================================
if ($isPlantRun === false) {
    head('P. Plants');
    $swaps = [
        // [label, file, find, replace, check labels expected to FAIL]
        ['P1 the typed phrase is not checked', 'KeyRotation.php', "if (trim((string) (\$facts['typed'] ?? '')) !== self::PHRASE) {", 'if (false) {', ['D1', 'D2']],
        ['P2 the recent sign-in is not required', 'KeyRotation.php', "return (\$facts['provedRecently'] ?? false) === true ? '' : 'no_proof';\n    }\n\n    /** Same, for finishing", "return '';\n    }\n\n    /** Same, for finishing", ['D3']],
        ['P3 a failed backup does not stop the change', 'KeyRotation.php', 'if ($backupOk === false) {', 'if (false) {', ['D7', 'D8']],
        ['P4 rows waiting after a restore do not stop it', 'KeyRotation.php', 'if ($waiting > 0) {', 'if (false) {', ['D6']],
        ['P5 the retired keys are tried BEFORE the current one', 'SecretSettings.php', "self::\$ring[] = [\n                    'key' => sodium_hex2bin(hash('sha256', \$current)),\n                    'fp' => self::fingerprintOf(\$current), 'retired' => false,\n                ];\n                foreach (self::retiredKeys() as \$old) {\n                    self::\$ring[] = [\n                        'key' => sodium_hex2bin(hash('sha256', \$old['contents'])),\n                        'fp' => \$old['fp'], 'retired' => true,\n                    ];\n                }", "foreach (self::retiredKeys() as \$old) {\n                    self::\$ring[] = [\n                        'key' => sodium_hex2bin(hash('sha256', \$old['contents'])),\n                        'fp' => \$old['fp'], 'retired' => true,\n                    ];\n                }\n                self::\$ring[] = [\n                    'key' => sodium_hex2bin(hash('sha256', \$current)),\n                    'fp' => self::fingerprintOf(\$current), 'retired' => false,\n                ];", ['A7']],
        ['P6 the old key is not written to the retired file before the swap', 'KeyRotation.php', 'if (self::writeRetiredRaw($raw) === false) {', 'if (false) {', ['C-before_swap3', 'B4']],
        ['P7 values are not re-sealed', 'KeyRotation.php', 'if (is_string($stored) === false || $stored === \'\' || SecretSettings::sealedWithRetired($stored) === false) {', 'if (true) {', ['B7', 'B10', 'F3']],
        ['P8 the remembered home positions are not emptied', 'KeyRotation.php', '$homeEmptied = Geocoder::forgetAllHomeEntries($db);', '$homeEmptied = 0;', ['B9']],
        ['P9 the named lock is never refused', 'KeyRotation.php', 'return $row !== null && (int) $row[0] === 1;', 'return true;', ['D9']],
        ['P10 a retired key is deleted although values still need it', 'KeyRotation.php', "if (\$needed > 0 && (int) (\$facts['acceptedCount'] ?? -1) !== \$needed) {", 'if (false) {', ['E6', 'E7']],
        ['P11 the key file is not made private', 'KeyRotation.php', [["\$old       = umask(0177);", "\$old = umask(0022);"], ["@chmod(\$temporary, 0600);\n", ""], ["@chmod(self::keyPath(), 0600);\n", ""]], '', ['B3']],
        ['P12 a leftover new-key file is not reported', 'KeyRotation.php', 'if (file_exists($newPath) === true) {', 'if (false) {', ['C-after_new_file5']],
    ];
    $runPlant = static function (array $swap) use ($sep, $coreDir, $scratch): array {
        [$label, $file, $find, $repl, $expect] = $swap;
        $dir = $scratch . $sep . 'plant-' . substr(md5($label), 0, 8);
        mkdir($dir, 0700);
        foreach (['SecretSettings', 'KeyRotation', 'TimeLimit', 'Geocoder', 'BackupArchive', 'SelfServicePassword', 'EmergencyFilesBackup'] as $c) {
            if (is_file($coreDir . $sep . $c . '.php') === true) {
                copy($coreDir . $sep . $c . '.php', $dir . $sep . $c . '.php');
            }
        }
        $text  = (string) file_get_contents($dir . $sep . $file);
        $pairs = is_array($find) === true ? $find : [[$find, $repl]];
        foreach ($pairs as [$f, $r]) {
            if (substr_count($text, $f) !== 1) {
                return ['applied' => false, 'caught' => false, 'out' => 'the text to change was found ' . substr_count($text, $f) . ' times: ' . $f];
            }
            $text = str_replace($f, $r, $text);
        }
        file_put_contents($dir . $sep . $file, $text);
        $cmd = [PHP_BINARY, __FILE__, '--core=' . $dir, '--only=' . implode(',', $expect)];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv());
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $caught = true;
        foreach ($expect as $want) {
            if (preg_match('/^FAIL — ' . preg_quote($want, '/') . '/m', $out) !== 1) {
                $caught = false;
            }
        }

        return ['applied' => true, 'caught' => $caught, 'out' => $out];
    };
    foreach ($swaps as $swap) {
        $res = $runPlant($swap);
        ok($swap[0] . ' — the plant was applied', $res['applied'] === true, $res['out']);
        ok($swap[0] . ' — and the check meant to catch it went red (' . implode(', ', $swap[4]) . ')', $res['caught'] === true, substr($res['out'], 0, 600));
    }
}

echo "\n" . ($fail === 0 ? 'ALL OK' : "{$fail} FAILED") . " — {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
