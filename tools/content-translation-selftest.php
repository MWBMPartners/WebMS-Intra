<?php
// Path: tools/content-translation-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Content translation, on the REAL pages and the REAL endpoint — self-test 🌐
 * -----------------------------------------------------------------------------
 * `tools/audit-checks/check_translation_text_from_db.py` reads this feature as
 * text: it pins the allow-list, insists one file calls the engine, and insists
 * that file takes its words from `ContentTranslation::readSourceText()`. It
 * cannot run the thing. This file runs the portal and asks it.
 *
 * WHAT IT IS FOR
 * --------------
 * #485 is the owner's decision (D-049) to finish content translation, which had
 * been built and connected to nothing. #761 is the three faults that would have
 * gone live the moment it was connected, and two of them are invisible to any
 * check that does not make a real request:
 *
 *   • **Reading back another organisation's words.** `lookupCached()` is keyed
 *     on the source row and asks nothing about who is reading, so posting a row
 *     number was enough. Section D is what fails if that comes back, and D02 is
 *     the decisive one: organisation B's announcement is REALLY TRANSLATED
 *     first, so the cache holds its words, and then a member of A asks for it
 *     by number. A fixture where nothing had ever been translated would pass on
 *     the broken code.
 *   • **Translating whatever was posted.** The old handler took the text from
 *     `$_POST['text']`, so the allow-list constrained the LABEL and not the
 *     words. C02 posts a `text` field carrying something else entirely and
 *     requires the answer to be a translation of the ROW, not of the posted
 *     text. **It is the one check in this file that fails on the old design
 *     while everything else about the feature still works** — the button
 *     translates, something comes back, the cache fills.
 *
 *   • **Serving the translation of words a piece no longer says (#799).**
 *     The cache was found by which piece it was, never by what it said, so
 *     an edited announcement went on being answered with its OLD words'
 *     translation. Section E3 edits a real row between two presses and
 *     requires the second answer to translate the NEW words, with one more
 *     provider call and one more request counted; it also requires an
 *     unchanged piece to cost nothing, a row with no fingerprint never to be
 *     served, and an edited piece to be REFUSED, not answered with the old
 *     words, once the month's limit is reached. Before the fix E3-02 to E3-04
 *     were red over real HTTP (measured 7 November 2026).
 *
 * NO OUTSIDE COMPANY IS CALLED. The run starts a SECOND tiny server of its
 * own, points `translation.libre.baseUrl` at it, and that stub answers in
 * LibreTranslate's shape. It also RECORDS what it was asked to translate and
 * how many times, which is what lets C02 prove the provider saw the row's
 * words and E01 prove the cache saved a call. Nothing in this run reaches the
 * internet, and no API key is needed.
 *
 * WHAT THIS CANNOT SHOW, said plainly because an overstated guarantee is worse
 * than none
 * ---------------------------------------------------------------------------
 *   • **It cannot prove the money limit is obeyed by a PAID provider.** The
 *     stub is reached through the `libre` route, and `libreTranslate()`
 *     reports NO cost by design. So spending is made to happen by writing
 *     the month's record directly (in pounds, the installation's currency set
 *     for this run; since #993 the money lives in `tblProviderSpend`, in the
 *     company's own currency), and section F proves the
 *     LIMIT is obeyed, not that any provider's own figure is right. That a
 *     reported cost is ADDED to the record is proved by F3-04, which drives
 *     the real `Translation::settle()` through a probe page in the scratch
 *     copy, and F3-05 requires the hard gate
 *     `tools/audit-checks/check_translation_engine_pinned.py` to pass — it pins
 *     the WHOLE engine file as code, because no request here can reach a
 *     provider that reports more than 0. **The
 *     `libre` route adds nothing to the money figure**, which is why the
 *     number limit exists (#762, D-059); section F2 proves THAT one bites on
 *     this route with the money limit left untouched.
 *   • **It cannot race two presses**, so the claim that the number limit holds
 *     under concurrency (one conditional UPDATE in `reserveCall()`) is read,
 *     not measured: one worker never overlaps two requests.
 *   • **It cannot drive a real browser**, so the control's behaviour after the
 *     press — the toggle, the deadline, the abort path, and the sharing of the
 *     replacement form token across the page — is not exercised here at all.
 *     H03 proves the ROTATION really happens, by making two presses in
 *     sequence, and H04-H06 prove the SHAPE of the clash the sharing exists to
 *     prevent; the sharing itself is pinned by check F of
 *     `tools/audit-checks/check_translation_text_from_db.py`, which reads the
 *     script as text. **Said plainly rather than implied: no test in this
 *     repository runs that script.**
 *   • **It cannot tell the ENGINE's order from the HANDLER's gate, nor the
 *     handler's gate from the ROUTER's.** All three ask the same
 *     `translation.enabled` switch, and since D-075 (#792) the ROUTER asks
 *     first — `ApiRouter` refuses `api/translation/…` while the Translation app
 *     is off, before the handler is loaded. So with the app switched off, no
 *     request reaches the handler's own test or the engine's, and neither can
 *     be exercised here. E02 proves what a member meets and that the router is
 *     what refused it; the two later tests are defence in depth. **The one
 *     way past the router is a switch stored as `'true'`**, which the router
 *     counts as on and the engine as off: section E2 (#831) stores it and
 *     proves the HANDLER refuses, after the form token was spent, with the
 *     replacement handed back and nothing sent or counted.
 *   • **It runs ONE worker** (`PHP_CLI_SERVER_WORKERS` is unset), so two
 *     presses never overlap. A test of two members translating the same piece
 *     at the same moment would pass on broken code and is not written.
 *   • It does not judge whether a translation is any good. The stub's answer is
 *     a marker, not a translation.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PASS=… \
 *             SELFTEST_WEB_DIR=/a/quiet/folder php tools/content-translation-selftest.php
 *         SELFTEST_DB_HOST (default 127.0.0.1), SELFTEST_DB_USER (default
 *         root), SELFTEST_DB_PORT (default 3306), SELFTEST_WEB_PORT (default
 *         9671 — a port of its own, so it can run beside the other tests; the
 *         stub takes the next port up). The database must already hold
 *         `web/_sql/full_schema.sql`. Needs PHP's curl and `proc_open()`.
 *
 * @package   WebMS-Intra / tools
 * @author    Claude Opus 5 (for MWBM Partners Ltd, t/a MWservices)
 * @copyright All Rights Reserved -- MWBM Partners Ltd
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/485
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/761
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/799
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/831
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/** Every row this test inserts is numbered in this range. */
const CT_LOW  = 927000;
const CT_HIGH = 927999;
const MEMBER_A = 927001;   // an ordinary member of organisation A
const ADMIN_A  = 927003;   // a global administrator, for the admin page

function refuse(string $why): never
{
    echo "REFUSED — {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
foreach (['curl_init', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this PHP has no {$needed}()");
    }
}
$sep  = DIRECTORY_SEPARATOR;
$repo = (string) realpath(dirname(__DIR__));
$webSrc = $repo . $sep . 'web';
foreach (['_core' . $sep . 'ContentTranslation.php', '_apps' . $sep . 'translation' . $sep . 'api' . $sep . 'content.php',
          '_core' . $sep . 'templates' . $sep . 'translate-control.php'] as $needed) {
    if (is_file($webSrc . $sep . $needed) === false) {
        refuse("web/{$needed} is not there");
    }
}
$parentRaw = getenv('SELFTEST_WEB_DIR');
$parent    = realpath(($parentRaw === false || $parentRaw === '') ? sys_get_temp_dir() : (string) $parentRaw);
if ($parent === false || is_dir($parent) === false) {
    refuse('the scratch parent folder (SELFTEST_WEB_DIR) does not exist');
}
if (str_starts_with($repo . $sep, $parent . $sep) === true || str_starts_with($parent . $sep, $repo . $sep) === true) {
    refuse("the scratch parent folder '{$parent}' and the repository must not contain each other; choose another with SELFTEST_WEB_DIR");
}
$portRaw = getenv('SELFTEST_WEB_PORT');
$port    = ($portRaw === false || $portRaw === '') ? 9671 : (int) $portRaw;
if ($port < 1024 || $port > 65534) {
    refuse('SELFTEST_WEB_PORT must be between 1024 and 65534 (the stub takes the next port up)');
}
$stubPort = $port + 1;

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

function ok(string $label, bool $passed, string $detail = ''): void
{
    global $pass, $fail;
    if ($passed === true) {
        $pass++;
        echo 'PASS — ' . $label . "\n";
        return;
    }
    $fail++;
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . $detail) . "\n";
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

/**
 * Remove every row this test's numbers reach, and every row the PORTAL wrote
 * about its people. Returns how many are LEFT, which must be none.
 *
 * The second half matters: signing in and opening pages makes the portal write
 * rows that point at a person (the activity log, for one), and the database
 * then refuses to remove the person.
 */
function removeWorld(): int
{
    $columns = q(
        "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE "
        . "WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'tblUsers' "
        . "UNION SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c "
        . "JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE' "
        . "WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME IN ('userID', 'siteID', 'announcementID', 'projectID', 'updateID', 'requestID', 'translationID')"
    );
    foreach ([['tblLocalAccounts', 'userID'], ['tblUserSites', 'userID'], ['tblUsers', 'userID'],
              ['tblUserTranslationPref', 'userID'], ['tblSites', 'siteID']] as [$table, $column]) {
        $columns[] = ['t' => $table, 'c' => $column];
    }
    $left = 0;
    q('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach ([1, 2] as $round) {
            foreach ($columns as $column) {
                $where = '`' . $column['c'] . '` BETWEEN ' . CT_LOW . ' AND ' . CT_HIGH;
                if ($round === 1) {
                    q('DELETE FROM `' . $column['t'] . '` WHERE ' . $where);
                } else {
                    $left += (int) (one('SELECT COUNT(*) AS n FROM `' . $column['t'] . '` WHERE ' . $where)['n'] ?? 0);
                }
            }
        }
        // The cache is keyed on the SOURCE row, not on a number of its own in
        // this range, so it is cleared by the rows it points at.
        q('DELETE FROM `tblContentTranslation` WHERE `sourceID` BETWEEN ' . CT_LOW . ' AND ' . CT_HIGH);
    } finally {
        q('SET FOREIGN_KEY_CHECKS = 1');
    }
    return $left;
}

function portAnswers(int $port): bool
{
    $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
    if (is_resource($socket) === true) {
        fclose($socket);
        return true;
    }
    return false;
}

$state = ['started' => false, 'cleaned' => false, 'proc' => null, 'stub' => null, 'child' => '',
          'token' => bin2hex(random_bytes(16)), 'left' => -1, 'settings' => [],
          'usageRows' => null, 'usageRenamed' => false, 'usageTrigger' => false,
          // #792: the organisation's OWN `translation.enabled` row that section
          // E writes for one check, so the clean-up can remove it if the run
          // stops part way. 0 = none written.
          'orgSwitchSite' => 0];

/**
 * Put back everything this run changed, ONCE. Also a shutdown function.
 *
 * The translation settings are portal-wide, so they are written down before
 * being changed and put back exactly — including rows that did NOT exist,
 * which are deleted rather than left behind.
 *
 * **"Everything this run changed" means every key `$state['settings']` holds,
 * and nothing else.** That is not the same as every key the run CAUSED to
 * change: a page this test presses can write settings the test never named,
 * and two were being left at the handler's defaults until 5 November 2026.
 * `rememberSetting()` is how a key the PORTAL changes gets into that list, and
 * anything pressing a settings page must call it first.
 *
 * **ONE RESIDUE IT DOES NOT PUT BACK, named rather than left to be found:
 * `tblSettings.updatedAt`.** The save handler sets `updatedAt = NOW()`; this
 * puts `settingValue` back and the column has no `ON UPDATE`, so those rows
 * keep the run's timestamp. The VALUES are right and this only ever runs on a
 * throwaway database, so it is cosmetic — but it is #694's shape exactly
 * ("the right key, the right value and the wrong last-changed date"), and that
 * is why it is written down instead of being covered by "put back everything".
 */
function cleanup(): void
{
    global $state, $db;
    if ($state['started'] === false || $state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    foreach (['proc', 'stub'] as $which) {
        if (is_resource($state[$which]) === true) {
            proc_terminate($state[$which]);
            $until = microtime(true) + 5;
            while (proc_get_status($state[$which])['running'] === true && microtime(true) < $until) {
                usleep(50000);
            }
            if (proc_get_status($state[$which])['running'] === true) {
                proc_terminate($state[$which], 9);
            }
            proc_close($state[$which]);
            $state[$which] = null;
        }
    }
    try {
        // 🧾 #762: if section F2 was killed while the usage record was renamed
        //    out of the way, put it back FIRST, or every later run (and the
        //    portal itself) finds no record and refuses every translation.
        if ($state['usageTrigger'] === true) {
            $db->query('DROP TRIGGER IF EXISTS `ct_selftest_usage_refuses`');
            $state['usageTrigger'] = false;
        }
        if ($state['usageRenamed'] === true) {
            q('RENAME TABLE `tblTranslationUsage_ct_hidden` TO `tblTranslationUsage`');
            $state['usageRenamed'] = false;
        }
        // 🧾 THE WHOLE USAGE RECORD IS PUT BACK EXACTLY AS IT WAS. Organisation
        //    A is a real row, outside this test's number range, so
        //    `removeWorld()` cannot reach its usage — and a planted fault can
        //    write a row for an organisation nobody named (planting "every
        //    organisation shares row 0" left one behind when only A's rows
        //    were restored). The table is small and this database is a
        //    throwaway, so the whole of it is written down and put back.
        if (is_array($state['usageRows']) === true) {
            q('DELETE FROM `tblTranslationUsage`');
            foreach ($state['usageRows'] as $row) {
                q('INSERT INTO `tblTranslationUsage` (`siteID`, `monthStartUtc`, `calls`) VALUES (?, ?, ?)',
                    'isi', [(int) $row['siteID'], (string) $row['monthStartUtc'], (int) $row['calls']]);
            }
        }
        // 💱 #993: the money is in its own table; the whole of it is put back too.
        if (is_array($state['spendRows'] ?? null) === true) {
            q('DELETE FROM `tblProviderSpend`');
            foreach ($state['spendRows'] as $row) {
                q('INSERT INTO `tblProviderSpend` (`siteID`, `monthStartUtc`, `service`, `costCurrency`, `costMillionths`) VALUES (?, ?, ?, ?, ?)',
                    'isssi', [(int) $row['siteID'], (string) $row['monthStartUtc'], (string) $row['service'], (string) $row['costCurrency'], (int) $row['costMillionths']]);
            }
        }
        if ((int) $state['orgSwitchSite'] > 0) {
            q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?',
                'si', ['translation.enabled', (int) $state['orgSwitchSite']]);
            $state['orgSwitchSite'] = 0;
        }
        foreach ($state['settings'] as $key => $was) {
            if ($was === null) {
                q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
            } else {
                q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL', 'ss', [$was, $key]);
            }
        }
        $state['left'] = removeWorld();
    } catch (Throwable $e) {
        echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_link($child) === false
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.content-translation-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}

/**
 * Write down what a portal-wide setting holds now, WITHOUT changing it, so the
 * clean-up can put it back.
 *
 * 🚨 THIS EXISTS BECAUSE THE PORTAL CHANGES SETTINGS THIS TEST NEVER
 *    TOUCHES. `admin/translation/save` upserts SIX installation-wide keys from
 *    its own `??` defaults whenever a field is absent from the form — so
 *    section J, which posts five fields and presses Save eleven times, silently
 *    reset `translation.anthropic.model` and `translation.openai.model` to the
 *    handler's defaults. Measured with marker values: both came back as
 *    defaults after a run that reported "88 passed, 0 failed" with Z01 green.
 *
 *    **The lesson, because this is the second time: it is not enough to track
 *    the settings the TEST writes. Track every setting anything the test
 *    PRESSES can write.** Round 3 found the same thing one key over
 *    (`translation.libre.baseUrl`) and the fix then was to post that one field
 *    — which closed the instance, not the class. Z01 cannot see any of this,
 *    because it counts rows in this test's own number range and a settings row
 *    is not in it.
 */
function rememberSetting(string $key): void
{
    global $state;
    if (array_key_exists($key, $state['settings']) === true) {
        return;
    }
    $row = one('SELECT `settingValue` AS v FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL LIMIT 1', 's', [$key]);
    $state['settings'][$key] = $row === null ? null : (string) $row['v'];
}

/**
 * Set a portal-wide setting for this run, remembering what it was so the
 * clean-up can put it back. A key that did not exist is remembered as null and
 * deleted at the end.
 */
function setSetting(string $key, string $value): void
{
    global $state;
    rememberSetting($key);
    if ($state['settings'][$key] === null) {
        q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, ?, 0)',
            'sss', [$key, $value, $value]);
        // Remembered as null above, so the clean-up deletes it.
        return;
    }
    q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL', 'ss', [$value, $key]);
}

/**
 * One real HTTP request. Redirects are never followed. An answer without this
 * run's header came from somewhere else and is returned as status -1, which no
 * check expects.
 *
 * `$json` is sent as a JSON body, because `ApiAuth::body()` reads ONLY
 * `php://input` as JSON and never looks at `$_POST` — so a form-encoded post
 * to this endpoint arrives with no fields at all, the form token included.
 * Established by reading the method, after a first draft sent a form post and
 * every request was refused for a missing token.
 *
 * @param array<string,mixed>|null $form
 * @param array<string,mixed>|null $json
 * @param list<string>             $headers
 *
 * @return array{status:int, location:string, body:string, head:string, json:array<string,mixed>|null}
 */
function req(string $jar, string $method, string $path, ?array $form = null, ?array $json = null, array $headers = []): array
{
    global $port, $state;
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
    $send   = array_merge(['Expect:', 'Accept-Language: en'], $headers);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 150,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
    ]);
    if ($jar !== '') {
        curl_setopt($handle, CURLOPT_COOKIEJAR, $jar);
        curl_setopt($handle, CURLOPT_COOKIEFILE, $jar);
    }
    if ($json !== null) {
        $send[] = 'Content-Type: application/json';
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, (string) json_encode($json));
    } elseif ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($form ?? []));
    }
    curl_setopt($handle, CURLOPT_HTTPHEADER, $send);
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle), 'head' => '', 'json' => null];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $head     = substr((string) $raw, 0, $headSize);
    if (preg_match('/^X-Content-Translation-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer without this run\'s header: it came from a server this run did not start', 'head' => '', 'json' => null];
    }
    $body    = substr((string) $raw, $headSize);
    $decoded = json_decode($body, true);
    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S*)\s*$/mi', $head, $l) === 1 ? $l[1] : '',
        'body'     => $body,
        'head'     => $head,
        'json'     => is_array($decoded) === true ? $decoded : null,
    ];
}

/** The form token on a page. */
function token(string $html): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

/** The form token the control carries, which is what the real press uses. */
function controlToken(string $html): string
{
    return preg_match('/data-csrf="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

/** What the stub was asked, and how often. Read from its own log. */
function stubCalls(): array
{
    global $state;
    $path = (string) $state['child'] . DIRECTORY_SEPARATOR . 'stub-calls.log';
    $raw  = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $out = [];
    foreach (explode("\n", trim($raw)) as $line) {
        $row = json_decode($line, true);
        if (is_array($row) === true) {
            $out[] = $row;
        }
    }
    return $out;
}

/** How much PHP has written to its own error log. A page that throws lands here. */
function errorLogSize(): int
{
    global $state;
    clearstatcache(true);
    $path = (string) $state['child'] . DIRECTORY_SEPARATOR . 'php-errors.log';
    return is_file($path) === true ? (int) filesize($path) : 0;
}

register_shutdown_function('cleanup');

// =============================================================================
// 🏗️ The world: two organisations, three people, four pieces of content
// =============================================================================
$state['started'] = true;
if (removeWorld() > 0) {
    refuse('rows with this test\'s numbers (' . CT_LOW . ' to ' . CT_HIGH . ') are in the database and could not be removed');
}

// 🏢 ORGANISATION A IS THE ONE THE PORTAL REALLY SERVES, not a new row.
//    This matters and a first draft got it wrong: it made two fresh
//    organisations, and every lookup then answered 404 — correctly, because
//    the harness has no host detection switched on, so `Site::id()` resolves
//    to the installation's own first organisation and the content belonged to
//    neither of the new ones. The fix is to put A's content where the portal
//    is actually looking.
//
//    Organisation B is a second row, and nobody is ever SERVED as B. That is
//    a real limit of this harness and section D says so at the point it
//    matters: B's cached translation is written with SQL rather than earned by
//    B's own member pressing the button. The state is one production reaches
//    easily (B's member translates B's announcement), which is what makes the
//    fixture legitimate — a fixture in a state production can never reach
//    tests nothing.
$siteA = (int) (one('SELECT MIN(siteID) AS s FROM `tblSites` WHERE isActive = 1')['s'] ?? 0);
if ($siteA <= 0) {
    refuse('the database has no organisation: load web/_sql/full_schema.sql first');
}
$siteB = CT_LOW + 11;
// 🧾 The usage record, written down before anything presses Translate, so
//    the clean-up can put it back exactly (#762).
$state['usageRows'] = q('SELECT `siteID`, `monthStartUtc`, `calls` FROM `tblTranslationUsage`');
$state['spendRows'] = q('SELECT `siteID`, `monthStartUtc`, `service`, `costCurrency`, `costMillionths` FROM `tblProviderSpend`');
// ⚠️ THE COLUMN IS `siteKey`, NOT `siteSlug`. A first draft guessed
//    `siteSlug` and the run died on its first line with "Unknown column" —
//    CLAUDE.md's "name things by the right identifier" trap, which says to
//    check a name against the thing that uses it (`web/_sql/full_schema.sql`)
//    rather than against what looks similar. Caught by running it.
q('INSERT INTO `tblSites` (`siteID`, `siteName`, `siteKey`, `isActive`, `timezone`) VALUES (?, ?, ?, 1, ?)',
    'isss', [$siteB, 'CT Selftest B', 'ct-selftest-b', 'Europe/London']);

$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
// `locale` is the language each person reads in. Member A reads Welsh, so a
// translation really has somewhere to go; the English source is what makes
// `Translation::detect()` answer 'en' and the two differ.
foreach ([[MEMBER_A, 'member-a', $siteA, 0, 'cy'], [ADMIN_A, 'admin-a', $siteA, 1, 'en']]
         as [$id, $who, $site, $admin, $locale]) {
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`, `locale`) VALUES (?, ?, ?, 1, ?, ?, ?)',
        'issiis', [$id, 'CT Selftest ' . $who, "selftest-ct-{$who}@content-translation.selftest.invalid", $admin, $admin, $locale]);
    q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, ?)',
        'iiii', [$id, $site, $admin, $admin]);
    q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)',
        'iss', [$id, 'selftest-ct-' . $who, $hash]);
}

// The content. Each body is distinctive, so an answer can be traced to the row
// it really came from — which is the whole of section C.
$annA      = CT_LOW + 20;   // organisation A, published
$annB      = CT_LOW + 21;   // organisation B, published
$annDraft  = CT_LOW + 22;   // organisation A, NOT published
$annGone   = CT_LOW + 23;   // organisation A, expired
$bodyA     = 'The hall roof is being mended on Tuesday and the side door will be shut.';
$bodyB     = 'Organisation B is holding its own meeting about the car park.';
foreach ([[$annA, $siteA, 'ct-ann-a', $bodyA, 1, null, null],
          [$annB, $siteB, 'ct-ann-b', $bodyB, 1, null, null],
          [$annDraft, $siteA, 'ct-ann-draft', 'A draft nobody has published yet.', 0, null, null],
          [$annGone, $siteA, 'ct-ann-gone', 'An announcement that stopped being shown last year.', 1, null, '2025-01-01 00:00:00']]
         as [$id, $site, $slug, $body, $published, $publishAt, $expiresAt]) {
    q('INSERT INTO `tblAnnouncements` (`announcementID`, `siteID`, `title`, `slug`, `body`, `isPublished`, `isDeleted`, `publishAt`, `expiresAt`) '
      . 'VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)',
        'iissssss', [$id, $site, 'CT ' . $slug, $slug, $body, (string) $published, $publishAt, $expiresAt]);
}

$projA   = CT_LOW + 30;
$updA    = CT_LOW + 31;
// ⚠️ NO STANDALONE " a " IN THIS SENTENCE, ON PURPOSE. The first version
//    read "...money for a new boiler..." and `Translation::detect()` called it
//    WELSH: " a " is one of its Welsh markers, the English markers in that
//    sentence scored the same 1, and the tie goes to whichever language the
//    list reaches first — which is Welsh. The press then answered "already in
//    that language" and translated nothing. The detector is a cheap guess and
//    api-spec.json says so; this is a fixture working round it, not a fault.
$descA   = 'We are raising money to replace the boiler in our church hall this winter.';
$updBody = 'Thank you: the first thousand pounds came in this week.';
q('INSERT INTO `tblProject` (`projectID`, `siteID`, `slug`, `title`, `description`, `targetAmountPence`, `currency`, `status`, `isPublic`) '
  . 'VALUES (?, ?, ?, ?, ?, 500000, \'EUR\', ?, 1)',
    'iissss', [$projA, $siteA, 'ct-proj-a', 'CT Boiler appeal', $descA, 'active']);
q('INSERT INTO `tblProjectUpdate` (`updateID`, `projectID`, `content`) VALUES (?, ?, ?)', 'iis', [$updA, $projA, $updBody]);

// 🚨 THESE THREE EXIST BECAUSE WITHOUT THEM TWO CONDITIONS WERE PINNED BY
//    NOTHING, and an independent check measured it: the organisation test on
//    the project and project-update statements could be replaced with
//    `(p.siteID = ? OR 1 = 1)`, and `AND p.isPublic = 1` could be DELETED from
//    the PROJECT statement, and this test stayed at "66 passed, 0 failed" with
//    the hard gate green. The world had organisation B's ANNOUNCEMENT but no
//    project and no update of B, and no non-public project at all — so there
//    was nothing for either condition to refuse.
//
//    ⚠️ AND THESE THREE ROWS DID NOT CLOSE THE CLASS, which a first version
//    of this note claimed: a SECOND round found the project-UPDATE's own
//    `isPublic`, and the announcement's `isDeleted` and `publishAt` clauses,
//    equally untrippable. Three more rows below, with three more checks.
//    **Five conditions, not two — do not describe this as two.**
//
//    **A condition no fixture can trip is not a condition.** With the first
//    plant a member of A reads another organisation's project description and
//    its updates; with the second, a member reads a project
//    `projects/view.php` itself refuses to show.
$projB     = CT_LOW + 32;   // organisation B's project
$updB      = CT_LOW + 33;   // ...and an update on it
$projHidden = CT_LOW + 34;  // organisation A's own project, NOT public
$descB      = 'Organisation B is raising money to re-lay its own car park surface.';
$updBodyB   = 'B reports that the car park tender has been awarded this month.';
$descHidden = 'A quiet appeal nobody has published yet, for the vestry window.';
q('INSERT INTO `tblProject` (`projectID`, `siteID`, `slug`, `title`, `description`, `targetAmountPence`, `currency`, `status`, `isPublic`) '
  . 'VALUES (?, ?, ?, ?, ?, 400000, \'EUR\', ?, 1)',
    'iissss', [$projB, $siteB, 'ct-proj-b', 'CT B car park', $descB, 'active']);
q('INSERT INTO `tblProjectUpdate` (`updateID`, `projectID`, `content`) VALUES (?, ?, ?)', 'iis', [$updB, $projB, $updBodyB]);
q('INSERT INTO `tblProject` (`projectID`, `siteID`, `slug`, `title`, `description`, `targetAmountPence`, `currency`, `status`, `isPublic`) '
  . 'VALUES (?, ?, ?, ?, ?, 300000, \'EUR\', ?, 0)',
    'iissss', [$projHidden, $siteA, 'ct-proj-hidden', 'CT hidden appeal', $descHidden, 'planning']);

// 🚨 AND THREE MORE, because a SECOND round of the independent check found
//    that three further conditions were still pinned by nothing — the first
//    round's fix had closed two of five. Each of these was measured: delete
//    the matching clause and every check stayed green.
//
//      • an update on the NON-PUBLIC project, for `tblProjectUpdate`'s own
//        `isPublic` test (the only update in the world had a public parent);
//      • a SOFT-DELETED announcement, for `isDeleted = 0` (every fixture had
//        `isDeleted = 0`);
//      • an announcement whose `publishAt` is in the FUTURE, for the embargo
//        clause (every fixture had `publishAt` NULL).
//
//    All three are content the displaying page itself refuses to show, and
//    translating one would send it to an outside company and cache it where
//    the next reader of that row gets it.
$updHidden = CT_LOW + 35;   // an update on the not-public project
$annGonea  = CT_LOW + 36;   // soft-deleted
$annLater  = CT_LOW + 37;   // published, but not yet
$updHiddenBody = 'A quiet note about the vestry window, on an appeal nobody has published.';
q('INSERT INTO `tblProjectUpdate` (`updateID`, `projectID`, `content`) VALUES (?, ?, ?)',
    'iis', [$updHidden, $projHidden, $updHiddenBody]);
q('INSERT INTO `tblAnnouncements` (`announcementID`, `siteID`, `title`, `slug`, `body`, `isPublished`, `isDeleted`) '
  . 'VALUES (?, ?, ?, ?, ?, 1, 1)',
    'iisss', [$annGonea, $siteA, 'CT withdrawn', 'ct-ann-withdrawn',
              'A withdrawn notice about the burst pipe, which nobody should read now.']);
q('INSERT INTO `tblAnnouncements` (`announcementID`, `siteID`, `title`, `slug`, `body`, `isPublished`, `isDeleted`, `publishAt`) '
  . 'VALUES (?, ?, ?, ?, ?, 1, 0, DATE_ADD(NOW(), INTERVAL 1 DAY))',
    'iisss', [$annLater, $siteA, 'CT embargoed', 'ct-ann-embargoed',
              'An embargoed notice about the new minister, not to be seen until tomorrow.']);

// ✏️ TWO PIECES THAT SECTION E3 EDITS (#799), and nothing else touches. They
//    are their own rows on purpose: E3 changes their words part-way through
//    the run, and every other section compares an answer with the words its
//    fixture was given, so editing a shared fixture would make those checks
//    compare against text that is no longer in the row.
$annEdit      = CT_LOW + 24;   // organisation A, published, edited during E3
$updEdit      = CT_LOW + 38;   // an update on project A, edited during E3
$editFirst    = 'The harvest supper is on Saturday the tenth, in the church hall.';
$editSecond   = 'The harvest supper has moved to Saturday the seventeenth, in the church hall.';
$editThird    = 'The harvest supper is cancelled this year because the hall kitchen is closed.';
$updEditFirst = 'Thank you: the scaffolding goes up on Monday morning.';
$updEditNext  = 'Thank you: the scaffolding now goes up on Thursday morning instead.';
q('INSERT INTO `tblAnnouncements` (`announcementID`, `siteID`, `title`, `slug`, `body`, `isPublished`, `isDeleted`) '
  . 'VALUES (?, ?, ?, ?, ?, 1, 0)',
    'iisss', [$annEdit, $siteA, 'CT edited notice', 'ct-ann-edited', $editFirst]);
q('INSERT INTO `tblProjectUpdate` (`updateID`, `projectID`, `content`) VALUES (?, ?, ?)',
    'iis', [$updEdit, $projA, $updEditFirst]);

// A prayer request, so section B refuses a row that really exists rather than
// one that happens to be missing. A refusal on a missing row would pass on
// code that had no allow-list at all.
$prayerA = CT_LOW + 40;
q('INSERT INTO `tblPrayerRequests` (`requestID`, `siteID`, `submitterID`, `subject`, `body`, `visibility`, `status`) '
  . 'VALUES (?, ?, ?, ?, ?, ?, ?)',
    'iiissss', [$prayerA, $siteA, MEMBER_A, 'CT prayer subject', 'Please pray for my mother, who goes into hospital on Friday.', 'congregation', 'active']);

// ── the scratch copy of web/ ─────────────────────────────────────────────────
$child = $parent . $sep . 'content-translation-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.content-translation-selftest-owner', $state['token']);   // the marker FIRST
mkdir($child . $sep . 'web', 0700);
$copied = 0;
$tree   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webSrc, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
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
mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
mkdir($child . $sep . 'sessions', 0700);
$creds = [
    'db_host' => getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    'db_user' => getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    'db_pass' => getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    'db_name' => $dbName,
    'db_port' => getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306,
];
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php',
    "<?php\n// Written by tools/content-translation-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// 🔬 A PROBE PAGE, in the SCRATCH COPY only and answering only this run's
//    token, so section F3 can drive `Translation::settle()` with a cost above
//    0 (#762, independent check). The one route a test can reach, `libre`,
//    reports no cost, so without this nothing proved a REPORTED cost ever
//    reaches the month's record — deleting that write left every check green
//    while the money limit stopped moving on every paid provider. It boots the
//    real portal and calls the real private method; it holds no copy of the
//    rule. Its output is buffered, because anything printed before a header
//    would make start-up's own headers fail.
$probe = <<<'PROBE'
<?php
// Written by tools/content-translation-selftest.php for ONE run. Test only.
declare(strict_types=1);
ob_start();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR . 'bootstrap.php';
ob_end_clean();
header('Content-Type: application/json');
if (($_SERVER['HTTP_X_CT_PROBE'] ?? '') !== '__TOKEN__') {
    http_response_code(403);
    exit('{}');
}
$settle = new ReflectionMethod(\Portal\Core\Translation::class, 'settle');
$words  = $settle->invoke(null, (int) $_GET['site'], (string) $_GET['month'],
    ['text' => 'probe words', 'cost' => ['currency' => 'GBP', 'millionths' => (int) $_GET['cost'] * 10000]],
    'tblAnnouncements', (int) $_GET['source'], 'body', 'en', 'fr', 'probe', hash('sha256', 'probe source words'));
echo json_encode(['words' => $words]);
PROBE;
file_put_contents($child . $sep . 'web' . $sep . 'public_html' . $sep . 'ct-probe.php', str_replace('__TOKEN__', $state['token'], $probe));

// ── the stub translation service ─────────────────────────────────────────────
// Answers in LibreTranslate's shape and writes down what it was asked. It is a
// SEPARATE process on its own port, because the portal's own server runs one
// worker: a stub served by the same server could never answer a request the
// portal made while handling a request.
$stub = <<<'STUB'
<?php
// Written by tools/content-translation-selftest.php for ONE run. Test only.
declare(strict_types=1);
$raw = (string) file_get_contents('php://input');
$in  = json_decode($raw, true);
$ask = is_array($in) === true ? (string) ($in['q'] ?? '') : '';
file_put_contents(
    __DIR__ . '/stub-calls.log',
    json_encode(['q' => $ask, 'source' => is_array($in) ? ($in['source'] ?? '') : '', 'target' => is_array($in) ? ($in['target'] ?? '') : '']) . "\n",
    FILE_APPEND
);
// 🔢 PORTUGUESE ALWAYS FAILS, on purpose (#762). Section F2 needs a request
//    the provider REFUSES, to prove such a request still counts against the
//    month's number limit. The call is logged above first, so the test can see
//    it really was made.
if (is_array($in) === true && (string) ($in['target'] ?? '') === 'pt') {
    http_response_code(500);
    echo 'stub refuses Portuguese';
    exit;
}
header('Content-Type: application/json');
// A marker rather than a translation: the test only needs to know WHICH words
// reached the provider, and a marker makes that unmistakable.
echo json_encode(['translatedText' => '[[CY]] ' . $ask]);
STUB;
file_put_contents($child . $sep . 'stub.php', $stub);
touch($child . $sep . 'stub-calls.log');
$state['stub'] = proc_open(
    [PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
        '-S', '127.0.0.1:' . $stubPort, $child . $sep . 'stub.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'stub-output.log', 'a'], 2 => ['file', $child . $sep . 'stub-output.log', 'a']],
    $stubPipes,
    $child
);
if (is_resource($state['stub']) === false) {
    refuse('the stub translation service could not be started');
}

// ── the settings this run needs ──────────────────────────────────────────────
// Written down and put back by cleanup(). `libre` is the route, pointed at the
// stub; `monthCapPence` is set high so section F can lower it deliberately.
setSetting('translation.enabled', '1');
setSetting('translation.provider', 'libre');
setSetting('translation.libre.baseUrl', 'http://127.0.0.1:' . $stubPort);
setSetting('translation.libre.apiKey', '');
setSetting('translation.monthCapPence', '5000');
setSetting('translation.monthCallCap', '1000');
setSetting('api.translation.content.enabled', 'true');
// 💱 #993: a money limit is compared in the installation's currency, and with none
//    chosen a limit in force refuses (D-192). Pounds for this run; put back by cleanup().
setSetting('org.currency', 'GBP');

// ── the portal's own server ──────────────────────────────────────────────────
$router = <<<'ROUTER'
<?php
// Written by tools/content-translation-selftest.php for ONE run. Test only.
declare(strict_types=1);
header('X-Content-Translation-Selftest: __TOKEN__');
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (preg_match('#(^|/)\.(?!well-known)#', $uri) === 1) { http_response_code(403); exit('403'); }
if (preg_match('#\.(php\d?|phtml|phar)$#i', $uri) === 1 && in_array($uri, ['/index.php', '/api-docs/index.php', '/error.php', '/ct-probe.php'], true) === false) { http_response_code(404); exit('404'); }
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

$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS']);
$env['PORTAL_ENV'] = 'prod';
$state['proc'] = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log',
        '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'max_execution_time=120',
        '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
        '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server-output.log', 'a'], 2 => ['file', $child . $sep . 'server-output.log', 'a']],
    $pipes,
    $child,
    $env
);
if (is_resource($state['proc']) === false) {
    refuse('the web server could not be started');
}
foreach ([$port, $stubPort] as $which) {
    $deadline = microtime(true) + 10;
    while (portAnswers($which) === false && microtime(true) < $deadline) {
        usleep(100000);
    }
    if (portAnswers($which) === false) {
        refuse('nothing answered on port ' . $which);
    }
}

echo "\nContent translation, on the real pages and endpoint — self-test (#485, #761)\n";
echo 'portal on port ' . $port . ', stub provider on port ' . $stubPort . ', PHP ' . PHP_VERSION
    . ', database ' . (string) one('SELECT VERSION() AS v')['v'] . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";
echo "organisations {$siteA} and {$siteB}; NOTHING in this run reaches the internet.\n";

/** Sign one made-up person in through the real sign-in page; returns their cookie jar. */
function signIn(string $who): string
{
    global $child, $sep, $password;
    $file   = $child . $sep . 'jar-' . $who . '-' . bin2hex(random_bytes(3)) . '.txt';
    $tok    = token(req($file, 'GET', '/login')['body']);
    $answer = req($file, 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-ct-' . $who, 'password' => $password]);
    if ($answer['status'] !== 302 || str_contains($answer['location'], '/login') === true) {
        refuse("signing in as selftest-ct-{$who} did not work (HTTP {$answer['status']} {$answer['location']})");
    }
    return $file;
}

/** Say that one person has permitted translation for their own account. */
function optIn(int $userId, bool $on): void
{
    q('INSERT INTO `tblUserTranslationPref` (`userID`, `autoTranslate`) VALUES (?, ?) '
      . 'ON DUPLICATE KEY UPDATE `autoTranslate` = VALUES(`autoTranslate`)',
        'ii', [$userId, $on === true ? 1 : 0]);
}

/**
 * One press of the control, as the script makes it: a JSON body with the form
 * token in both the body and the header.
 *
 * @param array<string,mixed> $extra Anything else to put in the body — used by
 *                                   C02 to send a `text` field the handler must
 *                                   ignore.
 */
function press(string $jar, string $table, int $id, string $language, string $tok, array $extra = []): array
{
    $body = array_merge([
        'sourceTable'    => $table,
        'sourceID'       => $id,
        'targetLanguage' => $language,
        'csrf_token'     => $tok,
    ], $extra);
    return req($jar, 'POST', '/api/translation/content', null, $body, ['X-CSRF-Token: ' . $tok]);
}

/** A fresh form token for a person, taken from a real page. */
function freshToken(string $jar): string
{
    return token(req($jar, 'GET', '/account/translation')['body']);
}

$jarA = signIn('member-a');
$jarAdmin = signIn('admin-a');

// =============================================================================
// A. THE GATE: signed in, switched on, opted in, and a form token
// =============================================================================
head('A. The gate: nothing is sent without a sign-in, the switch, the opt-in and a token');

optIn(MEMBER_A, false);

$answer = req('', 'POST', '/api/translation/content', null,
    ['sourceTable' => 'tblAnnouncements', 'sourceID' => $annA, 'targetLanguage' => 'cy', 'csrf_token' => 'x']);
ok('A01 a request with no sign-in is refused with 401', $answer['status'] === 401,
    'got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 200));

$tokA = freshToken($jarA);
ok('A02 a real form token was found on the account page', strlen($tokA) === 64, 'got ' . strlen($tokA) . ' characters');

$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', $tokA);
ok('A03 a member who has not opted in is refused with 403', $answer['status'] === 403,
    'got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300));
ok('A04 and the refusal tells them where to switch it on',
    str_contains(strtolower((string) ($answer['json']['message'] ?? '')), 'account') === true,
    'said: ' . (string) ($answer['json']['message'] ?? '(nothing)'));
ok('A05 nothing was sent to the provider while they had not opted in', count(stubCalls()) === 0,
    count(stubCalls()) . ' call(s) reached the stub');

optIn(MEMBER_A, true);
$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', 'not-a-real-token');
ok('A06 a press with a token that is not this session\'s is refused', $answer['status'] === 403,
    'got HTTP ' . $answer['status']);
ok('A07 and still nothing reached the provider', count(stubCalls()) === 0, count(stubCalls()) . ' call(s)');

$answer = req($jarA, 'GET', '/api/translation/content');
ok('A08 only POST is accepted', $answer['status'] === 405, 'got HTTP ' . $answer['status']);

$answer2 = req($jarA, 'POST', '/api/translation/content', null,
    ['sourceTable' => 'tblAnnouncements', 'sourceID' => $annA, 'targetLanguage' => 'cy', 'csrf_token' => freshToken($jarA)],
    ['Authorization: Bearer ' . 'wbms_' . str_repeat('ab12', 8)]);
ok('A09 a request carrying an API key is refused with 403', $answer2['status'] === 403,
    'got HTTP ' . $answer2['status'] . ': ' . substr($answer2['body'], 0, 200));
ok('A10 and the refusal says a key cannot hold a member\'s own permission',
    str_contains(strtolower((string) ($answer2['json']['message'] ?? '')), 'permission') === true,
    'said: ' . (string) ($answer2['json']['message'] ?? '(nothing)'));

// =============================================================================
// B. THE ALLOW-LIST: a prayer request that really exists is still refused
// =============================================================================
head('B. The allow-list: a prayer request is refused although the row is really there');

$row = one('SELECT `body` AS b FROM `tblPrayerRequests` WHERE `requestID` = ?', 'i', [$prayerA]);
ok('B01 the prayer request really is in the database, so B02 refuses a row that EXISTS',
    $row !== null && str_contains((string) $row['b'], 'my mother') === true,
    'the fixture row is missing, so the next check would pass on code with no allow-list at all');

$tokA = freshToken($jarA);
$answer = press($jarA, 'tblPrayerRequests', $prayerA, 'cy', $tokA);
ok('B02 a prayer request is refused with 403, not translated', $answer['status'] === 403,
    'got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300));
ok('B03 and nothing about it reached the provider', count(stubCalls()) === 0,
    'the stub was asked: ' . json_encode(stubCalls()));

$tokA = freshToken($jarA);
$answer = press($jarA, 'tblUsers', ADMIN_A, 'cy', $tokA);
ok('B04 a table that is not on the list is refused with 403', $answer['status'] === 403, 'got HTTP ' . $answer['status']);
ok('B05 and nothing reached the provider', count(stubCalls()) === 0, json_encode(stubCalls()));

$tokA = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annA, '', $tokA);
ok('B06 a press with no language is refused with 403', $answer['status'] === 403, 'got HTTP ' . $answer['status']);

// ⚠️ THIS PAIR FOUND A CLAUSE THAT COULD NOT FAIL. The gate's
//    "no language" test used to normalise the value first, and
//    `Translation::normaliseLocale('')` answers `'en'` — so the branch never
//    fired: a press with no language was read as English and came back
//    "already in that language" with HTTP 200. B06 is what caught it.
$before = count(stubCalls());
$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annA, 'zz', $tokA);
ok('B07 a language the portal does not offer is refused, before any money is spent',
    $answer['status'] === 403 && count(stubCalls()) === $before,
    'HTTP ' . $answer['status'] . '; calls before ' . $before . ', after ' . count(stubCalls())
    . ' — a made-up code would otherwise be paid for and the rubbish cached against a real row');

// =============================================================================
// C. THE WORDS COME FROM THE DATABASE (#761 fault 2)
// =============================================================================
head('C. The words come from the database, never from the request');

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', $tokA);
ok('C01 a good press answers 200', $answer['status'] === 200,
    'got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 400));
ok('C01b and the answer is a translation of the announcement',
    (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $bodyA,
    'got: ' . (string) ($answer['json']['data']['translation'] ?? '(nothing)'));
$calls = stubCalls();
ok('C01c the provider was asked exactly once, for the ROW\'s own words',
    count($calls) === 1 && (string) ($calls[0]['q'] ?? '') === $bodyA,
    'the stub was asked: ' . json_encode($calls));

// The decisive one. A `text` field is posted carrying something else entirely.
// On the old design this was THE source of the words, so the answer would be a
// translation of the posted text and the cache would hold it against this real
// row's number.
$planted = 'PLANTED TEXT THAT IS IN NO ROW OF ANY TABLE ANYWHERE.';
$tokA    = freshToken($jarA);
$answer  = press($jarA, 'tblAnnouncements', $annA, 'de', $tokA, ['text' => $planted, 'sourceField' => 'title']);
ok('C02 a posted `text` field is ignored: the answer translates the ROW, not the request',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $bodyA,
    'HTTP ' . $answer['status'] . ', translation: ' . (string) ($answer['json']['data']['translation'] ?? '(nothing)'));
$calls = stubCalls();
$everAsked = '';
foreach ($calls as $call) {
    $everAsked .= (string) ($call['q'] ?? '');
}
ok('C02b the planted text never reached the provider at all',
    str_contains($everAsked, 'PLANTED') === false,
    'the stub was asked: ' . json_encode($calls));
ok('C02c a posted `sourceField` is ignored too — the field is fixed per table',
    one('SELECT COUNT(*) AS n FROM `tblContentTranslation` WHERE `sourceID` = ? AND `sourceField` <> ?', 'is', [$annA, 'body'])['n'] === '0'
    || (int) one('SELECT COUNT(*) AS n FROM `tblContentTranslation` WHERE `sourceID` = ? AND `sourceField` <> ?', 'is', [$annA, 'body'])['n'] === 0,
    'a cache row was written against a field the request chose');

$cached = one('SELECT `translatedContent` AS t, `sourceField` AS f, `targetLanguage` AS l FROM `tblContentTranslation` '
    . 'WHERE `sourceTable` = ? AND `sourceID` = ? AND `targetLanguage` = ?', 'sis', ['tblAnnouncements', $annA, 'cy']);
ok('C03 the cache holds the translation of the row\'s own words, against `body`',
    $cached !== null && (string) $cached['t'] === '[[CY]] ' . $bodyA && (string) $cached['f'] === 'body',
    'cached: ' . json_encode($cached));

// The project and its update, so all three allow-listed kinds are exercised.
$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblProject', $projA, 'cy', $tokA);
ok('C04 a project\'s description translates', $answer['status'] === 200
    && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $descA,
    'HTTP ' . $answer['status'] . ': ' . (string) ($answer['json']['data']['translation'] ?? ''));
$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblProjectUpdate', $updA, 'cy', $tokA);
ok('C05 an update posted against a project translates, found through its parent\'s organisation',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $updBody,
    'HTTP ' . $answer['status'] . ': ' . (string) ($answer['json']['data']['translation'] ?? ''));

// =============================================================================
// D. ANOTHER ORGANISATION, AND ROWS NOBODY MAY SEE (#761 faults 1 and 3)
// =============================================================================
head('D. Another organisation\'s words, and rows nobody may see');

// FIRST put organisation B's announcement in the cache, ALREADY TRANSLATED.
// Without this, D02 would pass on the broken code: there would be nothing for
// the cache to hand over, so a leak could not show. It is inserted with SQL
// because nobody in this run is SERVED as organisation B (see the note beside
// the world above) — but it is a state production reaches the moment B's own
// member presses the button, which is what makes it a fair fixture.
// 🔏 WITH THE FINGERPRINT OF B's REAL WORDS (#799), so the row is one the cache
//    would really answer from. Written without it, the row would be "stale" and
//    never served, and D02 would then be testing the fingerprint rather than the
//    organisation test it exists for.
q('INSERT INTO `tblContentTranslation` (`sourceTable`, `sourceID`, `sourceField`, `sourceLanguage`, '
  . '`targetLanguage`, `translatedContent`, `sourceHash`, `provider`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
    'sissssss', ['tblAnnouncements', $annB, 'body', 'en', 'cy', '[[CY]] ' . $bodyB, hash('sha256', $bodyB), 'libre']);
$cachedB = one('SELECT `translatedContent` AS t FROM `tblContentTranslation` WHERE `sourceID` = ? LIMIT 1', 'i', [$annB]);
ok('D01 organisation B\'s translated words really are in the cache, which is what makes D02 decisive',
    $cachedB !== null && str_contains((string) $cachedB['t'], 'car park') === true,
    'nothing cached for B: D02 would then pass on code that leaks the cache');

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annB, 'cy', $tokA);
ok('D02 a member of A asking for B\'s announcement gets 404', $answer['status'] === 404,
    'got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300));
ok('D02b and B\'s words are nowhere in the answer',
    str_contains($answer['body'], 'car park') === false && str_contains($answer['body'], 'Organisation B') === false,
    'the answer carried B\'s content: ' . substr($answer['body'], 0, 400));

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annDraft, 'cy', $tokA);
ok('D03 an unpublished announcement of this organisation gets 404', $answer['status'] === 404, 'got HTTP ' . $answer['status']);

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annGone, 'cy', $tokA);
ok('D04 an expired announcement gets 404', $answer['status'] === 404, 'got HTTP ' . $answer['status']);

// 🚨 D04b-D04h: THE FIVE VISIBILITY CONDITIONS THAT WERE PINNED BY NOTHING.
//    Four checks closed two of them on 5 November 2026; the three below closed
//    the rest after a second round found them. **Each of these seven checks
//    was measured to go RED with its own condition removed** — counted that
//    way rather than by how many checks there are, because an earlier version
//    of this comment said "each of these four" about three conditions.
$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblProject', $projB, 'cy', $tokA);
ok('D04b another organisation\'s project description gets 404',
    $answer['status'] === 404, 'got HTTP ' . $answer['status']
    . ' — without this, deleting the organisation test from the project statement is invisible');
ok('D04c and none of B\'s words are in the answer',
    str_contains($answer['body'], 'car park surface') === false,
    'the answer carried B\'s description: ' . substr($answer['body'], 0, 300));

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblProjectUpdate', $updB, 'cy', $tokA);
ok('D04d another organisation\'s project UPDATE gets 404, found through its parent',
    $answer['status'] === 404 && str_contains($answer['body'], 'tender') === false,
    'HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300));

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblProject', $projHidden, 'cy', $tokA);
ok('D04e this organisation\'s own NOT-PUBLIC project gets 404',
    $answer['status'] === 404 && str_contains($answer['body'], 'vestry') === false,
    'HTTP ' . $answer['status'] . ' — `projects/view.php` refuses to show it, so translating it '
    . 'would read out something the page itself hides');

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblProjectUpdate', $updHidden, 'cy', $tokA);
ok('D04f an update on a NOT-PUBLIC project gets 404, through its parent',
    $answer['status'] === 404 && str_contains($answer['body'], 'vestry window') === false,
    'HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300)
    . ' — the project statement\'s isPublic test was closed first and the UPDATE\'s was not');

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annGonea, 'cy', $tokA);
ok('D04g a soft-deleted announcement gets 404',
    $answer['status'] === 404 && str_contains($answer['body'], 'burst pipe') === false,
    'HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300));

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annLater, 'cy', $tokA);
ok('D04h an announcement still under embargo gets 404',
    $answer['status'] === 404 && str_contains($answer['body'], 'new minister') === false,
    'HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300)
    . ' — nothing should be sent to an outside company before members may read it');

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', 0, 'cy', $tokA);
ok('D05 a row number of nought gets 404', $answer['status'] === 404, 'got HTTP ' . $answer['status']);
ok('D06 a missing row and a row this reader may not see give the SAME answer, so neither says which',
    $answer['status'] === 404,
    'the two must not be distinguishable: that is how a refusal would reveal a row exists');

// =============================================================================
// E. THE CACHE, AND THE SWITCH
// =============================================================================
head('E. The cache saves a call, and switching translation off really stops it');

$before = count(stubCalls());
$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', $tokA);
ok('E01 a second press of the same piece answers from the cache, with no new provider call',
    $answer['status'] === 200 && count(stubCalls()) === $before,
    'HTTP ' . $answer['status'] . '; calls before ' . $before . ', after ' . count(stubCalls()));

setSetting('translation.enabled', '0');
$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', $tokA);
// ⚠️ WHAT THIS PROVES, EXACTLY, AND WHAT IT DOES NOT. It proves the
//    USER-FACING guarantee: with translation switched off, a member pressing
//    the control on something already translated is refused. It does NOT
//    prove the ENGINE asks the switch before reading its cache, although
//    `Translation::translate()` was reordered to do so in the same change.
//    Measured, not assumed: putting the old order back leaves this check
//    GREEN, because the handler's own gate (`whyNotOffered()`) refuses with
//    403 before the engine is ever called, so no HTTP path can tell the two
//    orders apart. An earlier label here claimed it caught the reorder, which
//    was a reassurance the check could not support.
//
//    The reorder stays as defence in depth for any future caller, and the
//    hard gate `check_translation_text_from_db.py` is what forbids a second
//    caller appearing without its own checks.
ok('E02 with translation switched off, even an ALREADY CACHED piece is refused',
    $answer['status'] === 403,
    'got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300));
// 🔌 D-075 (#792): THE REFUSAL MUST COME FROM THE ROUTER, IN EVERY OTHER
//    SWITCHED-OFF APP'S WORDS. E02 alone cannot tell, because the handler's own
//    test also answers 403 ("Translation is switched off for this
//    organisation." — no "app"). Planted: with `api/translation` tied back to
//    null in `AppRegistry::API_FOLDER_APPS`, E02 stays GREEN and E02b goes red.
$routerSentence = 'The Translation app is switched off for this organisation.';
ok('E02b and the ROUTER refused it, with the sentence every switched-off app gives (D-075)',
    $answer['status'] === 403 && str_contains($answer['body'], $routerSentence) === true,
    'expected "' . $routerSentence . '"; got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300)
    . '. If this is the handler\'s own sentence, api/translation is not tied to the Translation app\'s switch.');
ok('E02c nothing reached the translation company while it was off',
    count(stubCalls()) === $before,
    'calls before ' . $before . ', after ' . count(stubCalls()));
// 🔑 Refused BEFORE the form token is replaced, so the token the page holds is
//    still good. Before #792 the handler refused AFTER `requireWrite()` had
//    replaced it. Proved by using the SAME token again once it is back on.
ok('E02d the refusal carries no replacement token, because none was made',
    str_contains($answer['body'], 'csrfToken') === false,
    substr($answer['body'], 0, 300));
setSetting('translation.enabled', '1');
$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', $tokA);
ok('E02e switched back on, the SAME form token works: the refusal had not used it up',
    $answer['status'] === 200,
    'got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300));

// 🏢 ONE ORGANISATION SWITCHING IT OFF FOR ITSELF. The installation says on and
//    organisation A's own row says off; the merged settings let A's row win, as
//    they do for every app, so A's members must be refused while the
//    installation-wide switch is untouched. Written with SQL because no page
//    writes a per-organisation app switch today (Admin → Apps writes the
//    installation's row) — said plainly, it tests the rule, not a control.
if (one('SELECT `settingID` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?',
        'si', ['translation.enabled', $siteA]) !== null) {
    refuse('organisation A already holds its own translation.enabled row, which this test would overwrite');
}
q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0)',
    'isss', [$siteA, 'translation.enabled', '0', '0']);
$state['orgSwitchSite'] = $siteA;
$before = count(stubCalls());
$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', $tokA);
ok('E02f switched off by the ORGANISATION alone (the installation says on): refused at the router',
    $answer['status'] === 403 && str_contains($answer['body'], $routerSentence) === true && count(stubCalls()) === $before,
    'got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300));
$page = req($jarA, 'GET', '/announcements/view?slug=ct-ann-a');
ok('E02g …and the Translate control is not drawn for that organisation',
    $page['status'] === 200 && str_contains($page['body'], 'data-portal-translate') === false,
    'the control was drawn although the organisation has switched translation off');
q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?', 'si', ['translation.enabled', $siteA]);
$state['orgSwitchSite'] = 0;

// =============================================================================
// E2. A SWITCH STORED AS 'true', AND A WITHDRAWAL WHILE SWITCHED OFF (#831)
// =============================================================================
// 🔌 TWO READERS OF ONE SWITCH THAT DO NOT AGREE ABOUT ONE SPELLING. The
//    router (`AppRegistry::isEnabled()`) counts `'1'` AND `'true'` as on; the
//    pinned engine (`Translation::translate()`) counts only `'1'`. So
//    `ContentTranslation::isSwitchedOn()` asks for BOTH — the router's answer
//    and exactly `'1'` — or a hand-written `'true'` would draw a Translate
//    button whose every press answers 503. That second half was pinned by
//    NOTHING (#792 round 1 planted it out and every check stayed green),
//    because no fixture ever stored `'true'`. This section stores it.
//
//    WHY THE PRESS IS ON A PIECE NEVER TRANSLATED INTO THAT LANGUAGE.
//    Announcement A has never been asked for in French, so a press that got
//    past the gate would have to call the provider and count a request — which
//    is what makes "nothing was sent, nothing was counted" a check that CAN
//    fail. A press on something already cached would pass those two whether
//    the gate held or not. E2-08 then proves the instruments really do see
//    such a press, by making the very same press once the switch says `'1'`.
//
//    The handler, not the router, is what must refuse here: the router lets
//    `'true'` through, so the refusal arrives AFTER `ApiAuth::requireWrite()`
//    has spent the form token, and must hand back the replacement or the page
//    is left holding a dead token (#625).
head('E2. A switch stored as \'true\', and a withdrawal made while translation is off (#831)');

setSetting('translation.enabled', 'true');
$page = req($jarA, 'GET', '/announcements/view?slug=ct-ann-a');
ok('E2-01 with the switch stored as \'true\', the announcement page still opens and FINISHES',
    $page['status'] === 200 && str_contains($page['body'], '</html>') === true,
    'HTTP ' . $page['status'] . '; without a finished page E2-02 would pass on a page that never drew anything');
ok('E2-02 …and the Translate control is NOT drawn, because the engine would refuse every press',
    str_contains($page['body'], 'data-portal-translate') === false,
    'the control was drawn while translation.enabled is \'true\', which the engine reads as off — every press would answer 503');
$account = req($jarA, 'GET', '/account/translation');
ok('E2-03 the member\'s own Translation page says translation is switched off here',
    $account['status'] === 200 && str_contains($account['body'], 'id="translation-switched-off"') === true,
    'HTTP ' . $account['status'] . '; a page saying "a Translate button appears" while none can is untrue');

$before      = count(stubCalls());
$usageBefore = usageOf($siteA) ?? ['calls' => 0, 'pence' => 0];
$cachedFr    = static fn (): int => (int) (one('SELECT COUNT(*) AS n FROM `tblContentTranslation` '
    . 'WHERE `sourceTable` = ? AND `sourceID` = ? AND `targetLanguage` = ?', 'sis', ['tblAnnouncements', $annA, 'fr'])['n'] ?? -1);
ok('E2-04 (premise) announcement A has never been translated into French, so a press that got through would need a NEW call',
    $cachedFr() === 0,
    'a cached French row exists, so E2-06 and E2-07 below could pass whether or not the gate held');
$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annA, 'fr', $tokA);
$switchedOffWords = 'Translation is switched off for this organisation.';
ok('E2-05 a press is refused by the HANDLER with 403 and its own words — not by the router',
    $answer['status'] === 403
    && (string) ($answer['json']['message'] ?? '') === $switchedOffWords
    && str_contains($answer['body'], $routerSentence) === false,
    'expected HTTP 403 "' . $switchedOffWords . '"; got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300)
    . '. A 503 means the press reached the engine; the router\'s sentence means the router stopped counting \'true\' as on');
$handedBackTrue = (string) ($answer['json']['meta']['csrfToken'] ?? '');
ok('E2-05b …and it carries meta.csrfToken: the token was spent before the handler refused, so a replacement is owed',
    strlen($handedBackTrue) === 64 && $handedBackTrue !== $tokA,
    'token length ' . strlen($handedBackTrue) . ($handedBackTrue === $tokA ? ' (the SAME token, so nothing was replaced)' : '')
    . '; without it every other control and form on the page holds a dead token');
ok('E2-06 nothing reached the translation company',
    count(stubCalls()) === $before,
    'calls before ' . $before . ', after ' . count(stubCalls()));
$usageAfter = usageOf($siteA) ?? ['calls' => 0, 'pence' => 0];
ok('E2-07 nothing was counted against the month (no request, no money) and nothing was cached',
    $usageAfter === $usageBefore && $cachedFr() === 0,
    'usage ' . json_encode($usageBefore) . ' → ' . json_encode($usageAfter) . '; French rows cached: ' . $cachedFr());

// 🔬 SO THAT E2-06 AND E2-07 CAN FAIL: the same press, with the handed-back
//    token, once the switch says '1'. It must reach the stub and be counted.
//    If it did not, the two checks above would be reading instruments that
//    cannot see a press at all.
setSetting('translation.enabled', '1');
$answer = press($jarA, 'tblAnnouncements', $annA, 'fr', $handedBackTrue);
$usageOn = usageOf($siteA) ?? ['calls' => 0, 'pence' => 0];
ok('E2-08 switched to \'1\', the SAME press with the handed-back token is accepted, reaches the provider and is counted',
    $answer['status'] === 200 && count(stubCalls()) === $before + 1 && $usageOn['calls'] === $usageBefore['calls'] + 1,
    'HTTP ' . $answer['status'] . '; calls before ' . $before . ', after ' . count(stubCalls())
    . '; counted ' . $usageBefore['calls'] . ' → ' . $usageOn['calls']);

// 🚪 A MEMBER CAN ALWAYS WITHDRAW (D-075, #792). The account page stays open
//    while the app is switched off for exactly this, and G04b proves it OPENS
//    — but nothing ever POSTED to it while off, so a handler that refused (or
//    quietly ignored) a save while the app is off would have left a member
//    unable to take their permission back, with every check green. Switched
//    off at the installation, which is what Admin → Apps writes.
setSetting('translation.enabled', '0');
optIn(MEMBER_A, true);
$storedChoice = static fn (): int => (int) (one('SELECT `autoTranslate` AS a FROM `tblUserTranslationPref` WHERE `userID` = ?',
    'i', [MEMBER_A])['a'] ?? -1);
$account = req($jarA, 'GET', '/account/translation');
ok('E2-09 (premise) with translation off, the page opens, says so, and shows the permission as GIVEN',
    $account['status'] === 200 && str_contains($account['body'], 'id="translation-switched-off"') === true
    && str_contains($account['body'], 'name="autoTranslate" value="1" checked') === true && $storedChoice() === 1,
    'HTTP ' . $account['status'] . ', stored ' . $storedChoice() . '; from a choice already withdrawn, E2-11 would pass whatever the save did');
// The tick-box is simply left out of the post, which is how a browser sends
// an unticked box.
$answer = req($jarA, 'POST', '/account/translation', ['csrf_token' => token($account['body'])]);
ok('E2-10 the withdrawal is accepted while translation is off (302 back to the page)',
    $answer['status'] === 302 && str_contains($answer['location'], '/account/translation') === true,
    'HTTP ' . $answer['status'] . ' ' . $answer['location'] . ': ' . substr($answer['body'], 0, 200));
ok('E2-11 …and the stored choice reads back as WITHDRAWN', $storedChoice() === 0,
    'tblUserTranslationPref.autoTranslate is ' . $storedChoice() . ' for the member who has just withdrawn');
$account = req($jarA, 'GET', '/account/translation');
ok('E2-12 the page then shows the box unticked and says the preference was saved',
    $account['status'] === 200 && str_contains($account['body'], 'name="autoTranslate" value="1" checked') === false
    && str_contains($account['body'], 'Translation preferences saved.') === true,
    'HTTP ' . $account['status'] . '; a member told nothing, or shown the box still ticked, has no way to know the withdrawal held');
optIn(MEMBER_A, true);
setSetting('translation.enabled', '1');

// =============================================================================
// E3. AN EDITED ORIGINAL IS TRANSLATED AFRESH (#799)
// =============================================================================
// 🧾 THE FAULT THIS SECTION EXISTS FOR. The cache was keyed on the source row,
//    field and language and nothing else, and nothing ever cleared a row, so
//    once a piece had been translated into a language every later reader of
//    that language was handed the translation of the words it USED to say —
//    after a corrected date, a moved event, a cancellation. Since #799 each
//    cached translation carries a fingerprint of the exact words it was made
//    from, and a cached row whose fingerprint does not match the words in the
//    row NOW is a miss: translated again, through the same limits and the same
//    count as any other request.
//
//    The decisive pair is E3-02 and E3-01: E3-02 fails on the old code (the
//    answer is the OLD words' translation and the provider is never asked),
//    and E3-01 fails on any version that "fixes" it by never using the cache,
//    which would pay for every press.
head('E3. An edited original is translated afresh, and paid for like any request (#799)');

/** The words a cached row holds, its fingerprint, and how many rows the key has. */
$cacheRow = static function (string $table, int $id, string $lang): array {
    $rows = q('SELECT `translatedContent` AS t, `sourceHash` AS h FROM `tblContentTranslation` '
        . 'WHERE `sourceTable` = ? AND `sourceID` = ? AND `targetLanguage` = ?', 'sis', [$table, $id, $lang]);
    return ['count' => count($rows), 'text' => (string) ($rows[0]['t'] ?? ''),
            'hash' => $rows[0]['h'] ?? null];
};
$callsNow = static fn (): int => (int) (usageOf($siteA)['calls'] ?? 0);

// The premise: the piece is translated once, the ordinary way.
$beforeStub  = count(stubCalls());
$beforeCount = $callsNow();
$answer      = press($jarA, 'tblAnnouncements', $annEdit, 'cy', freshToken($jarA));
ok('E3-00 the piece is translated the first time, which every check below builds on',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $editFirst
    && count(stubCalls()) === $beforeStub + 1 && $callsNow() === $beforeCount + 1,
    'HTTP ' . $answer['status'] . ': ' . (string) ($answer['json']['data']['translation'] ?? '')
    . '; provider calls ' . (count(stubCalls()) - $beforeStub) . ', counted ' . ($callsNow() - $beforeCount));

// Unchanged words: the cache answers, nothing is sent, nothing is counted.
$beforeStub  = count(stubCalls());
$beforeCount = $callsNow();
$answer      = press($jarA, 'tblAnnouncements', $annEdit, 'cy', freshToken($jarA));
ok('E3-01 while the words are unchanged the cache answers: no provider call, nothing counted',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $editFirst
    && count(stubCalls()) === $beforeStub && $callsNow() === $beforeCount,
    'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $beforeStub)
    . ', counted ' . ($callsNow() - $beforeCount) . ' — a fix that never reads the cache pays for every press');

// The organisation corrects its announcement, as its own editor would.
q('UPDATE `tblAnnouncements` SET `body` = ? WHERE `announcementID` = ?', 'si', [$editSecond, $annEdit]);
$beforeStub  = count(stubCalls());
$beforeCount = $callsNow();
$answer      = press($jarA, 'tblAnnouncements', $annEdit, 'cy', freshToken($jarA));
ok('E3-02 after the original is edited, the answer is a translation of the NEW words',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $editSecond,
    'HTTP ' . $answer['status'] . ': ' . (string) ($answer['json']['data']['translation'] ?? '(nothing)')
    . ' — the translation of the old words, served after the original changed, is #799');
$calls = stubCalls();
ok('E3-03 the provider was asked exactly once more, for the new words',
    count($calls) === $beforeStub + 1 && (string) ($calls[count($calls) - 1]['q'] ?? '') === $editSecond,
    'provider calls ' . (count($calls) - $beforeStub) . '; last asked: ' . json_encode($calls[count($calls) - 1] ?? null));
ok('E3-04 and the month\'s count of requests rose by exactly one, like any other request',
    $callsNow() === $beforeCount + 1, 'counted ' . ($callsNow() - $beforeCount));
$row = $cacheRow('tblAnnouncements', $annEdit, 'cy');
ok('E3-05 the cache holds ONE row for this piece and language: the old translation was replaced, not kept',
    $row['count'] === 1 && $row['text'] === '[[CY]] ' . $editSecond,
    json_encode($row));
ok('E3-05b and its fingerprint is SHA-256 of exactly the words now in the row',
    is_string($row['hash']) === true && hash_equals(hash('sha256', $editSecond), (string) $row['hash']),
    'stored ' . var_export($row['hash'], true) . ', expected ' . hash('sha256', $editSecond)
    . ' — a fingerprint of anything else cannot tell an edited original from an unchanged one');
$providerStored = (string) (one('SELECT `provider` AS p FROM `tblContentTranslation` WHERE `sourceTable` = ? AND `sourceID` = ? '
    . 'AND `targetLanguage` = ?', 'sis', ['tblAnnouncements', $annEdit, 'cy'])['p'] ?? '');
ok('E3-05c and the row records the provider by NAME — the store bound it as a number until #799, so every row said 0',
    $providerStored === 'libre', 'stored provider: ' . var_export($providerStored, true));

// The new fingerprint was stored: the next press is a cache hit again. Fails if
// the update clause of the upsert forgets the fingerprint, which would make
// every press of an edited piece a paid call for ever.
$beforeStub  = count(stubCalls());
$beforeCount = $callsNow();
$answer      = press($jarA, 'tblAnnouncements', $annEdit, 'cy', freshToken($jarA));
ok('E3-06 the re-translation is itself cached: the next press sends nothing and counts nothing',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $editSecond
    && count(stubCalls()) === $beforeStub && $callsNow() === $beforeCount,
    'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $beforeStub)
    . ', counted ' . ($callsNow() - $beforeCount));

// 🕳️ A ROW WITH NO FINGERPRINT — every row cached before migration 256 — is
//    treated as STALE: nobody can tell which words it was made from, so it is
//    translated again on the next press rather than shown as current. The row
//    below holds words that are in no source anywhere, so an answer carrying
//    them could only have come from serving it.
q('UPDATE `tblContentTranslation` SET `translatedContent` = ?, `sourceHash` = NULL '
  . 'WHERE `sourceTable` = ? AND `sourceID` = ? AND `targetLanguage` = ?',
    'ssis', ['[[STALE]] words cached before fingerprints existed', 'tblAnnouncements', $annEdit, 'cy']);
$beforeStub  = count(stubCalls());
$beforeCount = $callsNow();
$answer      = press($jarA, 'tblAnnouncements', $annEdit, 'cy', freshToken($jarA));
ok('E3-07 a cached row with NO fingerprint is never served: it is translated afresh',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $editSecond
    && str_contains($answer['body'], 'STALE') === false,
    'HTTP ' . $answer['status'] . ': ' . (string) ($answer['json']['data']['translation'] ?? ''));
ok('E3-07b and that costs one request, counted like any other',
    count(stubCalls()) === $beforeStub + 1 && $callsNow() === $beforeCount + 1,
    'provider calls ' . (count(stubCalls()) - $beforeStub) . ', counted ' . ($callsNow() - $beforeCount));
$row = $cacheRow('tblAnnouncements', $annEdit, 'cy');
ok('E3-07c and the row now carries the fingerprint, so it is a cache hit from here on',
    $row['count'] === 1 && is_string($row['hash']) === true && hash_equals(hash('sha256', $editSecond), (string) $row['hash']),
    json_encode($row));

// ⛔ AN EDIT DOES NOT GET ROUND THE LIMITS, AND A REFUSAL DOES NOT FALL BACK
//    TO THE OLD WORDS. With the month's number of requests used up, the edited
//    piece needs a new request and is refused — and the answer must not carry
//    the previous translation, which is now a translation of words the
//    organisation no longer says.
$usageSaved = usageOf($siteA) ?? ['calls' => 0, 'pence' => 0];
setUsage($siteA, 1000, $usageSaved['pence']);   // translation.monthCallCap is 1000 in this run
q('UPDATE `tblAnnouncements` SET `body` = ? WHERE `announcementID` = ?', 'si', [$editThird, $annEdit]);
$beforeStub = count(stubCalls());
$answer     = press($jarA, 'tblAnnouncements', $annEdit, 'cy', freshToken($jarA));
ok('E3-08 with the month\'s limit reached, an edited piece is refused rather than translated',
    $answer['status'] === 503 && count(stubCalls()) === $beforeStub,
    'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $beforeStub));
ok('E3-08b and the refusal carries neither the old translation nor the old words',
    str_contains($answer['body'], 'seventeenth') === false && str_contains($answer['body'], '[[CY]]') === false,
    'the answer was: ' . substr($answer['body'], 0, 300));
ok('E3-08c and a refused request is not counted', $callsNow() === 1000, 'record says ' . $callsNow());
setUsage($siteA, $usageSaved['calls'], $usageSaved['pence']);

// The same rule on a second kind of source, whose words live in another column
// of another table — the fingerprint belongs to the engine, not to one page.
$answer = press($jarA, 'tblProjectUpdate', $updEdit, 'cy', freshToken($jarA));
ok('E3-09 a project update is translated the first time',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $updEditFirst,
    'HTTP ' . $answer['status'] . ': ' . (string) ($answer['json']['data']['translation'] ?? ''));
q('UPDATE `tblProjectUpdate` SET `content` = ? WHERE `updateID` = ?', 'si', [$updEditNext, $updEdit]);
$beforeStub = count(stubCalls());
$answer     = press($jarA, 'tblProjectUpdate', $updEdit, 'cy', freshToken($jarA));
ok('E3-09b after the update is edited, the answer translates its new words, with one more provider call',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $updEditNext
    && count(stubCalls()) === $beforeStub + 1,
    'HTTP ' . $answer['status'] . ': ' . (string) ($answer['json']['data']['translation'] ?? '')
    . '; provider calls ' . (count(stubCalls()) - $beforeStub));

// =============================================================================
// F. THE MONTHLY LIMIT
// =============================================================================
head('F. The monthly limit is obeyed where the money is spent');

/**
 * 🧾 Set one organisation's usage record for THIS month, as whole figures
 *    (#762). Since migration 254 both limits read `tblTranslationUsage`, not
 *    the cache, so this is how spending is made to happen on a route whose
 *    provider reports no cost. The month is worked out exactly as
 *    `Translation::usageMonth()` does, on the same machine.
 */
function setUsage(int $site, int $calls, int $pence): void
{
    q('INSERT INTO `tblTranslationUsage` (`siteID`, `monthStartUtc`, `calls`) VALUES (?, ?, ?) '
      . 'ON DUPLICATE KEY UPDATE `calls` = VALUES(`calls`)',
        'isi', [$site, gmdate('Y-m-01'), $calls]);
    // The money, as the pounds the old figure stood for: `$pence` hundredths of a
    // pound is `$pence` x 10,000 millionths (D-173; written to `tblProviderSpend`).
    q('DELETE FROM `tblProviderSpend` WHERE `siteID` = ? AND `monthStartUtc` = ? AND `service` = ?', 'iss', [$site, gmdate('Y-m-01'), 'translation']);
    if ($pence > 0) {
        q('INSERT INTO `tblProviderSpend` (`siteID`, `monthStartUtc`, `service`, `costCurrency`, `costMillionths`) VALUES (?, ?, ?, ?, ?)',
            'isssi', [$site, gmdate('Y-m-01'), 'translation', 'GBP', $pence * 10000]);
    }
}

/** @return array{calls:int, pence:int}|null One organisation's usage this month, or null when it has no row. */
function usageOf(int $site): ?array
{
    $row = one('SELECT `calls` FROM `tblTranslationUsage` WHERE `siteID` = ? AND `monthStartUtc` = ?',
        'is', [$site, gmdate('Y-m-01')]);
    if ($row === null) {
        return null;
    }
    // The money in pounds, as hundredths (the unit this test has always used for it).
    $money = one('SELECT COALESCE(SUM(`costMillionths`), 0) AS m FROM `tblProviderSpend` WHERE `siteID` = ? AND `monthStartUtc` = ? AND `service` = ? AND `costCurrency` = ?',
        'isss', [$site, gmdate('Y-m-01'), 'translation', 'GBP']);
    return ['calls' => (int) $row['calls'], 'pence' => intdiv((int) ($money['m'] ?? 0), 10000)];
}

// Spending is made to happen by writing the month's usage record, because the
// stub is reached through the `libre` route and that route reports 0 pence by
// design. See "WHAT THIS CANNOT SHOW" at the top, and #762.
$usageBeforeF = usageOf($siteA) ?? ['calls' => 0, 'pence' => 0];
setUsage($siteA, $usageBeforeF['calls'], 9999);
setSetting('translation.monthCapPence', '100');

$before = count(stubCalls());
$tokA   = freshToken($jarA);
// A piece never translated before, so it would need a paid call.
$answer = press($jarA, 'tblProjectUpdate', $updA, 'fr', $tokA);
ok('F01 past the month\'s limit, a piece never translated before is refused with 503',
    $answer['status'] === 503, 'got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300));
ok('F01b and nothing was sent to the provider', count(stubCalls()) === $before,
    'calls before ' . $before . ', after ' . count(stubCalls()));
ok('F01c the refusal says the limit is reached, not that the service failed',
    str_contains(strtolower((string) ($answer['json']['message'] ?? '')), 'limit') === true,
    'said: ' . (string) ($answer['json']['message'] ?? '(nothing)'));
// ⚠️ A refusal on MONEY must not use up a request slot: money is asked
//    first precisely so it does not (see the order in `translate()`).
ok('F01d and a refusal on money took no slot from the number limit',
    (usageOf($siteA)['calls'] ?? -1) === $usageBeforeF['calls'],
    'requests counted before ' . $usageBeforeF['calls'] . ', after ' . (usageOf($siteA)['calls'] ?? -1));

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', $tokA);
ok('F02 past the limit, a piece ALREADY translated is still served',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $bodyA,
    'HTTP ' . $answer['status'] . ': ' . (string) ($answer['json']['data']['translation'] ?? ''));

// An organisation may hold itself to LESS than the installation allows and
// never to more (D-013). This row is written with raw SQL on purpose: the
// settings page refuses to add a per-organisation row for a key the
// installation already holds, so it is a state no administrator can produce —
// and the reader must still cap it (#668: a save-time cap is not a cap).
setSetting('translation.monthCapPence', '100');
q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0)',
    'isss', [$siteA, 'translation.monthCapPence', '999999', '5000']);
$before = count(stubCalls());
$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblProjectUpdate', $updA, 'fr', $tokA);
ok('F03 an organisation row ABOVE the installation\'s limit does not raise it',
    $answer['status'] === 503 && count(stubCalls()) === $before,
    'HTTP ' . $answer['status'] . '; calls before ' . $before . ', after ' . count(stubCalls())
    . ' — the installation\'s figure must win, whatever the organisation\'s row says');
q('DELETE FROM `tblSettings` WHERE `siteID` = ? AND `settingKey` = ?', 'is', [$siteA, 'translation.monthCapPence']);

// 🎯 THE BOUNDARY: spend EXACTLY equal to the limit must refuse. F01 is far
//    past it (9,999p against 100p), so `>=` turned into `>` left every check
//    green while a press at exactly the limit still sent (#762 check). A limit
//    of £1 is reached AT £1.
setUsage($siteA, $usageBeforeF['calls'], 100);
setSetting('translation.monthCapPence', '100');
$before = count(stubCalls());
$answer = press($jarA, 'tblProjectUpdate', $updA, 'fr', freshToken($jarA));
ok('F01e spend EXACTLY equal to the money limit is refused, and nothing is sent',
    $answer['status'] === 503 && count(stubCalls()) === $before,
    'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $before));

// 💱 #993 (D-192): a limit in force and NO currency to compare it in is REFUSED, with
//    words that name the way out, and nothing is sent. Then a limit of 0 (= no limit
//    for translation) needs no currency and translates.
setUsage($siteA, $usageBeforeF['calls'], 0);
setSetting('translation.monthCapPence', '5000');
setSetting('org.currency', '');
$before = count(stubCalls());
$answer = press($jarA, 'tblProjectUpdate', $updA, 'fr', freshToken($jarA));
ok('F01f with no currency chosen and a limit in force, a piece never translated before is refused with 503 and nothing is sent',
    $answer['status'] === 503 && count(stubCalls()) === $before,
    'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $before));
ok('F01g ...and the member is told no currency has been chosen and an administrator can choose one (NOT "add an exchange rate", which would fix nothing, and not "the limit is reached")',
    str_contains((string) ($answer['json']['message'] ?? ''), 'no currency has been chosen') === true
    && str_contains((string) ($answer['json']['message'] ?? ''), 'Admin, Settings, Organisation') === true
    && str_contains((string) ($answer['json']['message'] ?? ''), 'Exchange rates') === false,
    'said: ' . (string) ($answer['json']['message'] ?? '(nothing)'));
setSetting('translation.monthCapPence', '0');
$before = count(stubCalls());
$answer = press($jarA, 'tblProjectUpdate', $updA, 'fr', freshToken($jarA));
ok('F01h a money limit of 0 means NO limit for translation: with no currency chosen the same piece IS translated',
    $answer['status'] === 200 && count(stubCalls()) === $before + 1,
    'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $before));
// The piece is now cached; take its row away so later sections find it as they did.
q('DELETE FROM `tblContentTranslation` WHERE `sourceTable` = ? AND `sourceID` = ? AND `targetLanguage` = ?', 'sis', ['tblProjectUpdate', $updA, 'fr']);
setSetting('org.currency', 'GBP');

// Put the money back so the page sections are not refused.
setUsage($siteA, $usageBeforeF['calls'], 0);
setSetting('translation.monthCapPence', '5000');

// =============================================================================
// F2. THE LIMIT ON THE NUMBER OF REQUESTS (#762, D-059)
// =============================================================================
// 🔢 THE POINT OF THIS SECTION IS THAT THE MONEY LIMIT CANNOT HELP. Every press
//    goes through the `libre` route, whose provider reports 0 pence, and the
//    money limit is set to ONE PENNY throughout: if the number limit did not
//    exist, nothing here would ever be refused. That is the gap #762 is.
head('F2. The limit on the NUMBER of requests bites where money cannot');

/** The administrator's page, and which limit it says is stopping translation. */
$adminSays = static function () use ($jarAdmin): array {
    $page = req($jarAdmin, 'GET', '/admin/translation');
    $which = preg_match('/data-limit-reached="([a-z]+)"/', $page['body'], $m) === 1 ? $m[1] : '';
    return ['page' => $page, 'which' => $which,
            'words' => strtolower((string) preg_replace('/\s+/u', ' ',
                html_entity_decode(strip_tags($page['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8')))];
};

setUsage($siteA, 0, 0);
setSetting('translation.monthCapPence', '1');
setSetting('translation.monthCallCap', '2');

$before = count(stubCalls());
$first  = press($jarA, 'tblProjectUpdate', $updA, 'de', freshToken($jarA));
$second = press($jarA, 'tblProject', $projA, 'de', freshToken($jarA));
$used   = usageOf($siteA) ?? ['calls' => -1, 'pence' => -1];
ok('F2-01 two requests under a limit of two are both translated',
    $first['status'] === 200 && $second['status'] === 200 && count(stubCalls()) === $before + 2,
    'HTTP ' . $first['status'] . ' and ' . $second['status'] . '; provider calls ' . (count(stubCalls()) - $before));
ok('F2-01b both are COUNTED, and the money recorded is still nothing — the route reports no cost',
    $used['calls'] === 2 && $used['pence'] === 0,
    'record says ' . $used['calls'] . ' request(s) and ' . $used['pence'] . ' pence');

$before = count(stubCalls());
$answer = press($jarA, 'tblAnnouncements', $annA, 'zh', freshToken($jarA));
ok('F2-02 the third request is refused with 503 although the money limit is nowhere near',
    $answer['status'] === 503, 'got HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300));
ok('F2-02b and nothing was sent to the provider', count(stubCalls()) === $before,
    'calls before ' . $before . ', after ' . count(stubCalls()));
// The MEMBER is told the organisation's limit is reached, in the same words
// as for money, and never which: see the note in `api/translation/content`.
$said = strtolower((string) ($answer['json']['message'] ?? ''));
ok('F2-02c the member is told the limit is reached, and nothing about money',
    str_contains($said, 'limit') === true && str_contains($said, 'money') === false
    && str_contains($said, 'pence') === false && str_contains($said, '£') === false,
    'said: ' . $said);
ok('F2-02d and a refused request is not counted', (usageOf($siteA)['calls'] ?? -1) === 2,
    'record says ' . (usageOf($siteA)['calls'] ?? -1));

$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', freshToken($jarA));
ok('F2-03 past the number limit, a piece ALREADY translated is still served',
    $answer['status'] === 200 && (string) ($answer['json']['data']['translation'] ?? '') === '[[CY]] ' . $bodyA,
    'HTTP ' . $answer['status']);

$admin = $adminSays();
ok('F2-04 the administrator\'s page opens and finishes',
    $admin['page']['status'] === 200 && str_contains($admin['page']['body'], '</html>') === true,
    'HTTP ' . $admin['page']['status']);
ok('F2-04b it says the NUMBER limit is what is stopping translation — not money',
    $admin['which'] === 'calls' && str_contains($admin['words'], 'number of translations is reached') === true,
    'marked "' . $admin['which'] . '"');
ok('F2-04c and it says raising the money limit will not change that',
    str_contains($admin['words'], 'raising the money limit will not change this') === true,
    'without this, an administrator raises the budget and nothing changes — the cost D-059 named');
// F2-04e: the "not fully set up" warning must be ABSENT on a complete set-up
// — LibreTranslate pointed at the stub, translation on. F3-03 proves it
// appears when it should; without this, a condition that showed it on EVERY
// portal would pass (#762 round 2 measured that), telling every working
// installation that nothing is being sent.
ok('F2-04e on a complete set-up the admin page does NOT say translation is not set up',
    str_contains($admin['page']['body'], 'data-provider-not-ready') === false
    && str_contains($admin['words'], 'not fully set up') === false,
    'a working portal must not be told nothing is being sent');
ok('F2-04d it says LibreTranslate tells the portal nothing about cost',
    str_contains($admin['page']['body'], 'data-libre-reports-no-cost') === true
    && str_contains($admin['words'], 'libretranslate does not tell the portal what it charges') === true
    && str_contains($admin['words'], 'add nothing to the money spent this month') === true,
    'the honest sentence D-059 welcomed as an addition');

// An organisation row ABOVE the installation's figure does not raise it, and
// one of 0 — "no limit" — does not either, because 0 is the LARGEST value and
// is allowed only where the installation itself allows no limit (#668).
foreach ([['F2-05', '999999', 'a figure above the installation\'s'],
          ['F2-05b', '0', '"no limit" (0), which is the LARGEST figure, not the smallest']] as [$label, $orgFigure, $what]) {
    q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0)',
        'isss', [$siteA, 'translation.monthCallCap', $orgFigure, '1000']);
    $before = count(stubCalls());
    $answer = press($jarA, 'tblAnnouncements', $annA, 'es', freshToken($jarA));
    ok($label . ' an organisation row of ' . $what . ' does not lift the installation\'s number limit',
        $answer['status'] === 503 && count(stubCalls()) === $before,
        'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $before));
    q('DELETE FROM `tblSettings` WHERE `siteID` = ? AND `settingKey` = ?', 'is', [$siteA, 'translation.monthCallCap']);
}

// ...and one BELOW it is obeyed: an organisation may hold itself to less.
setSetting('translation.monthCallCap', '50');
q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0)',
    'isss', [$siteA, 'translation.monthCallCap', '2', '1000']);
$before = count(stubCalls());
$answer = press($jarA, 'tblAnnouncements', $annA, 'es', freshToken($jarA));
ok('F2-05c an organisation holding itself to LESS than the installation is held to it',
    $answer['status'] === 503 && count(stubCalls()) === $before,
    'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $before));
// #674: the box on the admin page is filled from the INSTALLATION's row,
// because that is what Save writes — never from the organisation's.
$admin = $adminSays();
ok('F2-05d the admin page\'s box shows the installation\'s figure, not the organisation\'s',
    preg_match('/name="monthCalls" value="50"/', $admin['page']['body']) === 1,
    'a box showing the organisation\'s 2 would make one untouched Save everybody\'s limit');
q('DELETE FROM `tblSettings` WHERE `siteID` = ? AND `settingKey` = ?', 'is', [$siteA, 'translation.monthCallCap']);
setSetting('translation.monthCallCap', '2');

// 🏢 ONE ORGANISATION'S USE DOES NOT COUNT AGAINST ANOTHER'S. Organisation B
//    is far over the limit; A has used nothing. Nobody can be SERVED as B in
//    this harness (see the world's notes), so B's use is written directly — a
//    state production reaches the ordinary way, by B's members pressing.
//    B is over the MONEY limit too (99,999 pence against one penny), so a
//    money figure summed across organisations would also stop A here.
setUsage($siteB, 50, 99999);
setUsage($siteA, 0, 0);
$before = count(stubCalls());
$answer = press($jarA, 'tblAnnouncements', $annA, 'es', freshToken($jarA));
ok('F2-06 organisation B being far over BOTH limits does not stop organisation A',
    $answer['status'] === 200 && count(stubCalls()) === $before + 1,
    'HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 200));
ok('F2-06b and A\'s request was counted on A\'s record only — B\'s is untouched',
    (usageOf($siteA)['calls'] ?? -1) === 1 && (usageOf($siteB)['calls'] ?? -1) === 50,
    'A ' . (usageOf($siteA)['calls'] ?? -1) . ', B ' . (usageOf($siteB)['calls'] ?? -1));

// 📞 A REQUEST THE PROVIDER REFUSES STILL COUNTS (the stub fails Portuguese).
//    Deliberate: such a call may have been billed, and a provider failing
//    every time would otherwise be called without end. See `translate()`.
setSetting('translation.monthCallCap', '10');
$before = count(stubCalls());
$answer = press($jarA, 'tblAnnouncements', $annA, 'pt', freshToken($jarA));
$said   = strtolower((string) ($answer['json']['message'] ?? ''));
ok('F2-07 a request the provider refuses really reached the provider, and is answered 503',
    $answer['status'] === 503 && count(stubCalls()) === $before + 1,
    'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $before));
ok('F2-07b the member is told the service did not answer — NOT that a limit is reached',
    str_contains($said, 'did not answer') === true && str_contains($said, 'limit') === false,
    'said: ' . $said . ' — "the limit is reached" when the service merely failed is untrue');
ok('F2-07c and the failed request IS counted against the number limit',
    (usageOf($siteA)['calls'] ?? -1) === 2,
    'record says ' . (usageOf($siteA)['calls'] ?? -1) . ' (1 before the failed request)');
$admin = $adminSays();
ok('F2-07d with neither limit reached, the admin page says no limit is stopping translation',
    $admin['which'] === '', 'marked "' . $admin['which'] . '"');

// 💷 AND THE OTHER WAY ROUND: money reached, number not.
setUsage($siteA, 0, 1);
$admin = $adminSays();
ok('F2-08 with the MONEY limit reached, the admin page says money — not the number',
    $admin['which'] === 'money' && str_contains($admin['words'], 'monthly money limit is reached') === true
    && str_contains($admin['words'], 'raising the limit on the number of translations will not change this') === true,
    'marked "' . $admin['which'] . '"');
// ⚠️ F2-08c: THE LibreTranslate NOTE IN THE STATE IT WAS WRONG IN (#762
//    check). The month's record is per organisation, not per provider, so
//    money spent earlier on a paid company stays in it after switching to
//    LibreTranslate. The first note said the figure "stays at £0.00" and the
//    money limit "can never stop a translation" — directly under a banner
//    saying the money limit WAS stopping them. This is that state: provider
//    libre, money reached.
ok('F2-08c with money reached on LibreTranslate, its note never says money cannot stop translation',
    str_contains($admin['page']['body'], 'data-libre-reports-no-cost') === true
    && str_contains($admin['words'], 'add nothing to the money spent this month') === true
    && str_contains($admin['words'], 'stays at £0.00') === false
    && str_contains($admin['words'], 'can never stop') === false
    && str_contains($admin['words'], 'is what stops them here') === false,
    'the note must not contradict the money banner above it');
setUsage($siteA, 10, 1);
$admin = $adminSays();
ok('F2-08b with BOTH reached it says both',
    $admin['which'] === 'both' && str_contains($admin['words'], 'both monthly limits are reached') === true,
    'marked "' . $admin['which'] . '"');

// ⛔ "COULD NOT READ" REFUSES — it never means "nothing used, go ahead". The
//    record is moved out of the way for a moment (put back in `finally`, and
//    by `cleanup()` if this run is killed in between), which is the state of a
//    server whose files arrived before anybody pressed "Run migrations".
setUsage($siteA, 0, 0);
$before = count(stubCalls());
q('RENAME TABLE `tblTranslationUsage` TO `tblTranslationUsage_ct_hidden`');
$state['usageRenamed'] = true;
try {
    $answer = press($jarA, 'tblAnnouncements', $annA, 'ko', freshToken($jarA));
    $admin  = $adminSays();
} finally {
    q('RENAME TABLE `tblTranslationUsage_ct_hidden` TO `tblTranslationUsage`');
    $state['usageRenamed'] = false;
}
$said = strtolower((string) ($answer['json']['message'] ?? ''));
ok('F2-09 when this month\'s use cannot be read, nothing is sent',
    $answer['status'] === 503 && count(stubCalls()) === $before,
    'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $before)
    . ' — an unreadable record must never become "nothing used yet"');
ok('F2-09b and the member is told the limit could not be checked, not that it is reached',
    str_contains($said, 'could not check') === true && str_contains($said, 'reached') === false,
    'said: ' . $said);
ok('F2-09c the admin page still opens, and says the record could not be read',
    $admin['page']['status'] === 200 && str_contains($admin['page']['body'], '</html>') === true
    && $admin['which'] === 'unreadable',
    'HTTP ' . $admin['page']['status'] . ', marked "' . $admin['which'] . '"');

// ⛔ AND THE RESERVATION'S OWN FAILURE (#762 check). F2-09 is refused by
//    `monthUsage()`, so `reserveCall()`'s failure path was never reached, and
//    changing its catch to "reserved" left every check green — an uncounted
//    call sent whenever the WRITE failed (a lock-wait timeout, a database user
//    that may read but not write). Here the read SUCCEEDS and the write is
//    refused by a trigger, the technique of password-writer-selftest.php
//    section H. The row exists first, so the reservation's insert takes its
//    "already there" branch, which is an UPDATE and fires the trigger.
setUsage($siteA, 0, 0);
$before = count(stubCalls());
// `query()`, not `q()`: a trigger cannot be created through a prepared
// statement ("not supported in the prepared statement protocol").
$db->query("CREATE TRIGGER `ct_selftest_usage_refuses` BEFORE UPDATE ON `tblTranslationUsage` FOR EACH ROW "
  . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'content-translation-selftest refuses this write'");
$state['usageTrigger'] = true;
try {
    $answer = press($jarA, 'tblAnnouncements', $annA, 'ko', freshToken($jarA));
} finally {
    $db->query('DROP TRIGGER IF EXISTS `ct_selftest_usage_refuses`');
    $state['usageTrigger'] = false;
}
$said = strtolower((string) ($answer['json']['message'] ?? ''));
ok('F2-10 when the month\'s use can be READ but the request cannot be COUNTED, nothing is sent',
    $answer['status'] === 503 && count(stubCalls()) === $before && str_contains($said, 'could not check') === true,
    'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $before) . '; said: ' . $said);

// =============================================================================
// F3. NOTHING IS COUNTED FOR A REQUEST THAT IS NEVER SENT, AND A REPORTED
//     COST REACHES THE RECORD (#762 independent check)
// =============================================================================
head('F3. A request never sent is not counted; a reported cost is recorded');

// 🔌 No key: `anthropicTranslate()` answers null without contacting anybody.
//    Asked after the reservation, that used a slot and the admin page called
//    it "sent" — measured by the independent check: two presses, nothing sent,
//    the month's limit of two exhausted. The key is set to empty by name so
//    the run never depends on what this database happens to hold.
setUsage($siteA, 0, 0);
setSetting('translation.monthCallCap', '2');
setSetting('translation.anthropic.apiKey', '');
foreach ([['F3-01', 'anthropic', 'a paid company with NO KEY'],
          ['F3-02', 'no-such-company', 'a provider name the portal does not know']] as [$label, $chosen, $what]) {
    setSetting('translation.provider', $chosen);
    $before = count(stubCalls());
    $answer = press($jarA, 'tblAnnouncements', $annA, 'ja', freshToken($jarA));
    $said   = strtolower((string) ($answer['json']['message'] ?? ''));
    ok($label . ' with ' . $what . ', nothing is sent, nothing is COUNTED, and the member is told why',
        $answer['status'] === 503 && count(stubCalls()) === $before
        && (usageOf($siteA)['calls'] ?? 0) === 0 && str_contains($said, 'not been fully set up') === true,
        'HTTP ' . $answer['status'] . '; provider calls ' . (count(stubCalls()) - $before)
        . '; counted ' . (usageOf($siteA)['calls'] ?? 0) . '; said: ' . $said);
}
setSetting('translation.provider', 'anthropic');
$admin = $adminSays();
ok('F3-03 the admin page says the chosen company has no key, and calls nothing "sent"',
    str_contains($admin['page']['body'], 'data-provider-not-ready') === true && $admin['which'] === '',
    'marked "' . $admin['which'] . '"');
setSetting('translation.provider', 'libre');

// 💷 A REPORTED COST REACHES THE MONTH'S RECORD. Driven through the probe page,
//    which calls the real `Translation::settle()` with 37 pence.
$before = usageOf($siteA) ?? ['calls' => 0, 'pence' => 0];
$probeAnswer = (static function () use ($port, $state, $siteA): array {
    $handle = curl_init('http://127.0.0.1:' . $port . '/ct-probe.php?site=' . $siteA . '&month=' . gmdate('Y-m-01')
        . '&cost=37&source=' . (CT_LOW + 90));
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => ['X-CT-Probe: ' . $state['token']]]);
    $raw = curl_exec($handle);
    return ['status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE), 'body' => (string) $raw];
})();
$after = usageOf($siteA) ?? ['calls' => 0, 'pence' => 0];
ok('F3-04 a cost the provider REPORTS is added to this month\'s money figure',
    $probeAnswer['status'] === 200 && $after['pence'] === $before['pence'] + 37,
    'HTTP ' . $probeAnswer['status'] . ' ' . substr($probeAnswer['body'], 0, 200)
    . '; pence ' . $before['pence'] . ' → ' . $after['pence']);
ok('F3-04b and it is not counted as a second request — the slot was taken before the call',
    $after['calls'] === $before['calls'], 'requests ' . $before['calls'] . ' → ' . $after['calls']);

// 📌 THE WHOLE ENGINE FILE IS PINNED, by a hard gate this check runs. No
//    request here can reach a provider that reports more than 0, so nothing
//    that RUNS can see a paid translation skip a limit or record a wrong cost.
//
//    ⚠️ FIVE REVIEW ROUNDS, EACH DEFEATED BY ONE LINE JUST OUTSIDE WHAT WAS
//       PINNED: two substrings; then from the provider call (a `$month`
//       reassignment above it); then from the provider choice (a paid-provider
//       shortcut above it); then the whole of `translate()` (the same shortcut
//       moved into `lookupCached()`, `capPence()`, `callCap()` or `settle()`,
//       and a second `translate()` whose name differed only in CAPITALS, which
//       PHP treats as the same name). The #485/#763 ending: pin the unit PHP
//       loads. `check_translation_engine_pinned.py` pins all of
//       `web/_core/Translation.php` as one token per line, read by PHP's own
//       tokeniser, so comments and spacing (`if(` or `if (`) are free and any
//       change to the code is red until it is repinned on purpose. It runs
//       before every push and on every pull request; this check runs it too,
//       so the self-test cannot pass with the engine changed.
//
//    ROUND 6 then found a pinned line could still change MEANING: inside
//    `namespace Portal\Core` an unqualified `ceil()` is looked up in that
//    namespace first, so one `function ceil()` in ANY other `Portal\Core`
//    file zeroed every paid cost with all of this green. Every built-in in the
//    engine is now written with a leading `\`, and the gate refuses one that
//    is not.
//
//    WHAT NEITHER CAN SEE: the code of the classes the engine calls by design
//    — `SettingLimit`, `App`, `Site`, `ContentTranslation` — and the endpoint
//    that calls the engine. Any could be edited to treat paid providers
//    differently, and nothing here reaches a paid provider; review of a change
//    to them is what covers it.
$engineGate = (static function () use ($repo): array {
    $out = [];
    $code = 1;
    // From the repository root: the gate's paths are relative to it, and this
    // test has changed directory by now.
    exec('cd ' . escapeshellarg($repo) . ' && python3 tools/audit-checks/check_translation_engine_pinned.py 2>&1',
        $out, $code);
    return [$code, implode("\n", $out)];
})();
ok('F3-05 the whole translation engine (`Translation.php`) matches its pinned code',
    $engineGate[0] === 0, $engineGate[1]);

// 🔌 `providerReady()` AS A TABLE, BOTH DIRECTIONS (#762 round 2). It is
//    public and needs no database, so every case is cheap — and round 2 found
//    half of it pinned by nothing: LibreTranslate's case could answer `true`
//    for an empty address (counting a request never sent), and `case
//    'google':` could be deleted (refusing a paying customer's working set-up),
//    each with every other check green. The REAL class is loaded from the
//    repository; nothing here copies its rule.
require_once $webSrc . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR . 'Translation.php';
$readyCases = [];
foreach (['anthropic', 'openai', 'google', 'deepl'] as $paid) {
    $readyCases[] = [$paid . ' with a key', $paid, [$paid => ['apiKey' => 'k-123']], true];
    $readyCases[] = [$paid . ' with an EMPTY key', $paid, [$paid => ['apiKey' => '']], false];
    $readyCases[] = [$paid . ' with NO key setting at all', $paid, [], false];
    $readyCases[] = [$paid . ' with somebody ELSE\'s key only', $paid, ['libre' => ['apiKey' => 'k-123', 'baseUrl' => 'http://x']], false];
}
$readyCases[] = ['libre with an address', 'libre', ['libre' => ['baseUrl' => 'http://127.0.0.1:1']], true];
$readyCases[] = ['libre with an address and no key (its key is optional)', 'libre', ['libre' => ['baseUrl' => 'https://lt.example', 'apiKey' => '']], true];
$readyCases[] = ['libre with an EMPTY address', 'libre', ['libre' => ['baseUrl' => '']], false];
$readyCases[] = ['libre with an address of only "/"', 'libre', ['libre' => ['baseUrl' => '/']], false];
$readyCases[] = ['libre with no address setting (the built-in one applies)', 'libre', [], true];
$readyCases[] = ['an unknown provider name, even with a key', 'no-such-company', ['no-such-company' => ['apiKey' => 'k']], false];
$readyCases[] = ['an empty provider name', '', [], false];
$readyWrong = [];
foreach ($readyCases as [$what, $name, $settingsCase, $expected]) {
    if (\Portal\Core\Translation::providerReady($name, $settingsCase) !== $expected) {
        $readyWrong[] = $what . ' should be ' . ($expected === true ? 'READY' : 'NOT ready');
    }
}
ok('F3-07 `providerReady()` answers every case in its table, both ways (' . count($readyCases) . ' cases)',
    $readyWrong === [] && count($readyCases) === 23,
    implode('; ', $readyWrong) . ' (cases: ' . count($readyCases) . ', pinned at 23 so a deleted case is seen)');

// 🗂️ THE CACHED-TRANSLATIONS CARD COUNTS THIS ORGANISATION, and counts at all
//    (#800 item 2): it printed a key its query never produced, so it showed 0
//    on every installation, and it counted the whole installation. One row of
//    organisation B is put in the cache so a whole-installation count differs.
q('INSERT INTO `tblContentTranslation` (`sourceTable`, `sourceID`, `sourceField`, `sourceLanguage`, `targetLanguage`, '
  . '`translatedContent`, `provider`, `siteID`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
    'sisssssi', ['tblAnnouncements', CT_LOW + 91, 'body', 'en', 'fr', 'B words', 'libre', $siteB]);
$ownCount = (int) (one('SELECT COUNT(*) AS n FROM `tblContentTranslation` WHERE `siteID` = ?', 'i', [$siteA])['n'] ?? -1);
$allCount = (int) (one('SELECT COUNT(*) AS n FROM `tblContentTranslation`')['n'] ?? -1);
$admin = $adminSays();
$shown = preg_match('/data-cached-count="(\d+)"/', $admin['page']['body'], $m) === 1 ? (int) $m[1] : -1;
ok('F3-06 the "Cached translations" card shows this organisation\'s count, which is not nought',
    $ownCount > 0 && $shown === $ownCount && $shown !== $allCount,
    'card ' . $shown . '; this organisation ' . $ownCount . '; whole installation ' . $allCount);

setUsage($siteA, 0, 0);
setUsage($siteB, 0, 0);
setSetting('translation.monthCallCap', '1000');
setSetting('translation.monthCapPence', '5000');

// =============================================================================
// G. THE PAGES
// =============================================================================
head('G. The control appears exactly where the rule allows it');

$logBefore = errorLogSize();
$answer    = req($jarA, 'GET', '/announcements/view?slug=ct-ann-a');
ok('G01 the announcement page opens for a member', $answer['status'] === 200, 'got HTTP ' . $answer['status']);
ok('G01b and it FINISHED — the closing tag is there and PHP logged nothing',
    str_contains($answer['body'], '</html>') === true && errorLogSize() === $logBefore,
    'log grew by ' . (errorLogSize() - $logBefore) . ' bytes; a page that throws part-way still answers 200');
ok('G02 the control is on the page, naming this announcement',
    str_contains($answer['body'], 'data-portal-translate') === true
    && str_contains($answer['body'], 'data-table="tblAnnouncements"') === true
    && str_contains($answer['body'], 'data-id="' . $annA . '"') === true,
    'the control is missing or names the wrong row');
preg_match('/data-language="([a-z-]*)"/', $answer['body'], $langSeen);
ok('G02b it carries the reader\'s OWN STORED language (cy), although the interface is English',
    str_contains($answer['body'], 'data-language="cy"') === true,
    'member A\'s tblUsers.locale is cy, so the control must ask for cy; it asked for "'
    . (string) ($langSeen[1] ?? '(no data-language at all)') . '"');
ok('G02c and a real form token', strlen(controlToken($answer['body'])) === 64,
    'got ' . strlen(controlToken($answer['body'])) . ' characters');
ok('G02d the control\'s address does not end in .php',
    preg_match('/data-url="[^"]*\.php/', $answer['body']) !== 1,
    'an address ending in .php is answered 404 by .htaccess');

optIn(MEMBER_A, false);
$answer = req($jarA, 'GET', '/announcements/view?slug=ct-ann-a');
ok('G03 with the opt-in off the control is GONE from the page',
    $answer['status'] === 200 && str_contains($answer['body'], 'data-portal-translate') === false,
    'the control was still drawn for somebody who has not permitted it');
optIn(MEMBER_A, true);

setSetting('translation.enabled', '0');
$answer = req($jarA, 'GET', '/announcements/view?slug=ct-ann-a');
ok('G04 with translation switched off the control is gone too',
    $answer['status'] === 200 && str_contains($answer['body'], 'data-portal-translate') === false,
    'the control was drawn although translation is off for the organisation');
// 🔌 D-075 (#792): what the member's own page and the admin page do while the
//    app is off. The account page stays OPEN (a member must always be able to
//    withdraw their permission) and says the switch is off; the admin page
//    belongs to the app and is closed by the router, like any other app page.
$answer = req($jarA, 'GET', '/account/translation');
ok('G04b the member\'s own Translation page still opens, and says translation is switched off here',
    $answer['status'] === 200 && str_contains($answer['body'], 'id="translation-switched-off"') === true
    && str_contains($answer['body'], '</html>') === true,
    'HTTP ' . $answer['status'] . '; a member reading "a Translate button appears" while none can is told something untrue');
$answer = req($jarAdmin, 'GET', '/admin/translation');
ok('G04c the Translation admin page is the "Translation is disabled" page (403), as for any app switched off',
    $answer['status'] === 403 && str_contains($answer['body'], 'Translation is disabled</h1>') === true,
    'HTTP ' . $answer['status']);
setSetting('translation.enabled', '1');
$answer = req($jarA, 'GET', '/account/translation');
ok('G04d switched back on, the account page no longer says it is off (so G04b can fail)',
    $answer['status'] === 200 && str_contains($answer['body'], 'id="translation-switched-off"') === false,
    'the "switched off" notice is shown while translation is on');
$answer = req($jarAdmin, 'GET', '/admin/translation');
ok('G04e …and the admin page opens, saying its tick-box is the same switch as Admin → Apps',
    $answer['status'] === 200 && str_contains($answer['body'], 'The same switch as Translation in') === true,
    'HTTP ' . $answer['status'] . '; an administrator who unticks it would otherwise think the page had broken');

$logBefore = errorLogSize();
$answer    = req($jarA, 'GET', '/projects/view?slug=ct-proj-a');
ok('G05 the project page opens and finishes',
    $answer['status'] === 200 && str_contains($answer['body'], '</html>') === true && errorLogSize() === $logBefore,
    'HTTP ' . $answer['status'] . ', log grew ' . (errorLogSize() - $logBefore));
ok('G05b it carries a control for the project and one for its update',
    str_contains($answer['body'], 'data-table="tblProject"') === true
    && str_contains($answer['body'], 'data-table="tblProjectUpdate"') === true
    && str_contains($answer['body'], 'data-id="' . $updA . '"') === true,
    'one of the two controls is missing or names the wrong row');

$answer = req('', 'GET', '/projects/view?slug=ct-proj-a');
ok('G06 a visitor who is NOT signed in sees the public project page',
    $answer['status'] === 200, 'got HTTP ' . $answer['status']);
ok('G06b and NO control, so a passer-by cannot spend the organisation\'s money',
    str_contains($answer['body'], 'data-portal-translate') === false,
    'the control was drawn for somebody not signed in, on a page anybody can open');

$answer = req($jarA, 'GET', '/prayer-requests');
ok('G07 the prayer requests page carries no translate control at all',
    str_contains($answer['body'], 'data-portal-translate') === false,
    'a prayer request must never offer translation (D-049)');

// =============================================================================
// H. THE REPLACEMENT FORM TOKEN
// =============================================================================
head('H. Every answer hands back the replacement form token');

$tokA   = freshToken($jarA);
$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', $tokA);
$handedBack = (string) ($answer['json']['meta']['csrfToken'] ?? '');
ok('H01 a success carries meta.csrfToken', strlen($handedBack) === 64, 'got ' . strlen($handedBack) . ' characters');
ok('H01b and it is a DIFFERENT token from the one just spent', $handedBack !== $tokA && $handedBack !== '',
    'the token was not replaced, so a second press would be refused');

$answer = press($jarA, 'tblAnnouncements', $annB, 'cy', $handedBack);
ok('H02 a refusal reached after the rotation carries the replacement too',
    $answer['status'] === 404 && strlen((string) ($answer['json']['meta']['csrfToken'] ?? '')) === 64,
    'HTTP ' . $answer['status'] . ', token length '
    . strlen((string) ($answer['json']['meta']['csrfToken'] ?? '')));

$next = (string) ($answer['json']['meta']['csrfToken'] ?? '');
$answer = press($jarA, 'tblAnnouncements', $annA, 'cy', $next);
ok('H03 the handed-back token really works for the next press, with no page reload',
    $answer['status'] === 200, 'got HTTP ' . $answer['status'] . ' — two presses in a row must both be accepted');

// 🚨 H04-H06: WHY THE SCRIPT HAS TO SHARE THE TOKEN WITH THE WHOLE PAGE.
//    An independent check measured the harm on 5 November 2026: press Translate
//    on `/projects/view`, then pledge, and the pledge was refused with a bare
//    "Bad request" and what the member typed was gone. A second Translate
//    control on the same page was refused for ever, and a refused form token is
//    the ONE refusal that carries no replacement.
//
//    **WHAT THESE THREE CHECKS CAN AND CANNOT DO, said plainly.** Nothing here
//    drives a browser, so they cannot prove the script really redistributes the
//    replacement — that is pinned by check F of
//    `tools/audit-checks/check_translation_text_from_db.py`, which fails when
//    the sharing call goes. What they DO prove is the SHAPE of the harm: that
//    the page's own form and the control carry one token, and that a press
//    spends it. So if somebody ever concludes the sharing is unnecessary,
//    these say why it is not.
head('H2. One form token for the whole page, which is why the script shares it');

$projectPage = req($jarA, 'GET', '/projects/view?slug=ct-proj-a');
$pageToken   = token($projectPage['body']);
$ctrlToken   = controlToken($projectPage['body']);
ok('H04 the pledge form and the Translate control carry the SAME token',
    $pageToken !== '' && $pageToken === $ctrlToken,
    'form token "' . substr($pageToken, 0, 12) . '…", control token "' . substr($ctrlToken, 0, 12) . '…"'
    . ' — if these ever differ, read the note above before deleting anything');

$countControls = preg_match_all('/data-portal-translate(?![a-z-])/', $projectPage['body']);
ok('H05 the page really carries more than one control, so the clash is reachable',
    $countControls >= 2,
    'found ' . $countControls . ' control(s); with only one, H06 proves nothing');

$answer = press($jarA, 'tblProject', $projA, 'cy', $pageToken);
$replacement = (string) ($answer['json']['meta']['csrfToken'] ?? '');
ok('H06 a press SPENDS that one token and hands back a replacement',
    $answer['status'] === 200 && strlen($replacement) === 64 && $replacement !== $pageToken,
    'HTTP ' . $answer['status'] . ', replacement length ' . strlen($replacement)
    . ' — every other control AND the pledge form on that page are now holding a spent '
    . 'token, which is exactly why `shareToken()` writes the replacement into all of them');

// =============================================================================
// I. THE MEMBER'S OWN PAGE AND THE ADMINISTRATOR'S
// =============================================================================
head('I. What the two pages tell a person');

$answer = req($jarA, 'GET', '/account/translation');
$words  = strtolower($answer['body']);
ok('I01 the member\'s page opens and finishes',
    $answer['status'] === 200 && str_contains($answer['body'], '</html>') === true, 'HTTP ' . $answer['status']);
ok('I02 it says the text goes to an outside company', str_contains($words, 'outside') === true,
    'this is the consent box: it cannot ask for permission without saying what for');
ok('I03 it says prayer requests are never translated', str_contains($words, 'prayer request') === true,
    'a member must not be left thinking their prayer request may be sent away');
ok('I04 it no longer claims to translate automatically',
    str_contains($words, 'always translate') === false,
    'the old label promised something the portal does not do');

$answer = req($jarAdmin, 'GET', '/admin/translation');
$words  = strtolower($answer['body']);
ok('I05 the administrator\'s page opens and finishes',
    $answer['status'] === 200 && str_contains($answer['body'], '</html>') === true, 'HTTP ' . $answer['status']);
ok('I06 it no longer says nothing is being translated',
    str_contains($words, 'nothing is being translated') === false,
    'that warning was true until this feature was finished, and is now false');
ok('I07 it names what members can translate, and says prayer requests are not',
    str_contains($words, 'announcement') === true && str_contains($words, 'prayer request') === true,
    'an administrator cannot see the allow-list from the settings alone');
ok('I08 it says each member must switch it on for themselves',
    str_contains($words, 'account') === true, 'otherwise an administrator expects members to see translations at once');

// =============================================================================
// J. THE MONEY LIMIT'S OWN SAVE HANDLER
// =============================================================================
// 🚨 NOTHING POSTED TO THIS PAGE UNTIL 5 November 2026. An independent
//    check found that the whole refusal block could be deleted — leaving an
//    empty, negative or non-numeric figure to become 0, which means NO LIMIT
//    and is the most expensive outcome there is — with every check in this
//    file and all sixty-one audit scripts green. `grep -rn "monthCap" tools/`
//    found nothing.
//
//    This is the ONE page where the money limit is set, and D-049 makes the
//    limit's trustworthiness a condition of shipping the feature. A good value
//    is posted BEFORE each bad one, so "the figure did not change" cannot be
//    mistaken for "the bad figure was stored".
head('J. The monthly limit\'s save handler refuses what it cannot read');

// 📝 EVERY KEY `admin/translation/save` CAN WRITE is written down before this
//    section presses it eleven times. See `rememberSetting()` for what went
//    wrong when only the keys this test writes were tracked. The five
//    `*.apiKey` rows are not listed because that handler writes one only when
//    its field arrives non-empty, and this section sends none — stated rather
//    than assumed, having read the handler.
foreach (['translation.enabled', 'translation.provider', 'translation.monthCapPence',
          'translation.monthCallCap', 'translation.anthropic.model', 'translation.openai.model',
          'translation.libre.baseUrl'] as $pressable) {
    rememberSetting($pressable);
}

/** What the installation's stored limit is, in pence. */
$capNow = static function (): int {
    $row = one('SELECT `settingValue` AS v FROM `tblSettings` '
        . 'WHERE `settingKey` = ? AND `siteID` IS NULL LIMIT 1', 's', ['translation.monthCapPence']);
    return $row === null ? -1 : (int) $row['v'];
};

/**
 * Post the admin form with one monthly figure; answers the stored pence after.
 *
 * ⚠️ `libre_base` IS SENT, POINTING AT THIS RUN'S OWN STUB. The first
 *    version left it out, and the handler's `?? 'https://libretranslate.com'`
 *    then rewrote the setting to a REAL OUTSIDE ADDRESS on each of the eleven
 *    saves. Nothing was sent there, because this is the last section and no
 *    press follows it — but that is an accident of ORDER, and a test whose
 *    safety depends on where it sits in the file is one reordering away from
 *    posting a member's words to a company nobody chose.
 */
$saveCap = static function (string $typed, mixed $calls = '1000') use ($jarAdmin, $stubPort): array {
    $page = req($jarAdmin, 'GET', '/admin/translation');
    $tok  = token($page['body']);
    // `monthCalls` is sent too (#762): the handler refuses a save without it,
    // exactly as it refuses one without a money figure, so leaving it out would
    // make every money case below fail for the wrong reason.
    $answer = req($jarAdmin, 'POST', '/admin/translation/save', [
        'csrf_token' => $tok,
        'provider'   => 'libre',
        'enabled'    => '1',
        'libre_base' => 'http://127.0.0.1:' . $stubPort,
        'monthCap'   => $typed,
        'monthCalls' => $calls,
    ]);
    return $answer;
};

$refusalsBefore = (int) (one('SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `activityType` = ?',
    's', ['TranslationCapRefused'])['n'] ?? 0);

$capCases = [
    ['J01', '7',       700,    true,  'an ordinary figure is stored'],
    ['J02', '',        700,    false, 'an EMPTY box is refused — no crafted request needed: the box is prefilled and min="0" does not stop it being submitted'],
    ['J03', '8',       800,    true,  'and the page still works afterwards'],
    ['J04', '-5',      800,    false, 'a negative figure is refused, not clamped to 0'],
    ['J05', '9',       900,    true,  'and the page still works afterwards'],
    ['J06', 'abc',     900,    false, 'text that is not a figure is refused'],
    ['J07', '0',       0,      true,  'a deliberate 0 IS accepted — it is how "no limit" is said'],
    ['J08', ' 50 ',    5000,   true,  'spaces round a figure are trimmed, not refused'],
    ['J09', '50.00',   5000,   true,  'pence are accepted'],
    ['J10', '1000',    100000, true,  'the hard maximum exactly is accepted'],
    // ⚠️ J10b EXISTS SO J11 CAN FAIL (#762). Without a smaller figure between
    //    them, J11's "stays at 100000" is satisfied equally by a refusal and
    //    by a CLAMP to the maximum — the silent reduction #668 forbids. Found
    //    by planting a clamp in the number limit's twin of this check, which
    //    stayed green for exactly this reason.
    ['J10b', '12',     1200,   true,  'and the page still works afterwards'],
    ['J11', '2000',    1200,   false, 'above the hard maximum is refused, not reduced to it'],
];
foreach ($capCases as [$label, $typed, $expected, $shouldStore, $what]) {
    $before = $capNow();
    $answer = $saveCap($typed);
    $after  = $capNow();
    $stored = $after === $expected;
    $unchanged = $after === $before;
    ok(
        $label . ' typed "' . $typed . '": ' . $what,
        $answer['status'] === 302 && ($shouldStore === true ? $stored : $unchanged),
        'HTTP ' . $answer['status'] . ', stored ' . $before . ' → ' . $after
        . ', expected ' . ($shouldStore === true ? 'to become ' . $expected : 'to stay ' . $before)
    );
}

$refusalsAfter = (int) (one('SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `activityType` = ?',
    's', ['TranslationCapRefused'])['n'] ?? 0);
// ⚠️ THE EXPECTED NUMBER IS DERIVED FROM THE CASES, not typed. A hand-written
//    4 was safe — it goes red if a case is added — but it would go red for the
//    wrong reason, and a number in a label is the shape that goes stale.
$shouldRefuse = count(array_filter($capCases, static fn (array $row): bool => $row[3] === false));
ok('J12 every refusal is recorded in the activity log',
    $refusalsAfter - $refusalsBefore === $shouldRefuse,
    'recorded ' . ($refusalsAfter - $refusalsBefore) . ' refusal(s); ' . $shouldRefuse
    . ' figure(s) were refused. A refusal nobody can see is not a refusal that helps anybody');

// J13 (#1004): a figure the page's own nine-digit pattern admits but which is
// above the hard maximum must reach the HARD-MAXIMUM refusal, which says what
// the limit is — not "could not be read as a figure", which is untrue. Round 1
// of #1004 put the converter in front with the INT column's default maximum
// (21,474,836.47), so 21,474,837 to 999,999,999.99 got the wrong sentence.
// Both ends of that band are posted; each must leave the stored figure alone.
foreach (['J13' => '21474837', 'J13b' => '999999999.99'] as $label => $typed) {
    $before = $capNow();
    $saveCap($typed);
    $page   = html_entity_decode(req($jarAdmin, 'GET', '/admin/translation')['body'], ENT_QUOTES, 'UTF-8');
    $logged = one('SELECT `activityDescription` AS d FROM `tblActivityLogs` WHERE `activityType` = ? ORDER BY `logID` DESC LIMIT 1',
        's', ['TranslationCapRefused']);
    ok(
        $label . ' typed "' . $typed . '": above the hard maximum, the page says the limit ("cannot be more than … 1,000.00 …") and the log says "above the most", never "could not be read as a figure"',
        str_contains($page, 'Nothing was saved. The monthly translation limit cannot be more than ') === true
        && str_contains($page, '1,000.00. Enter 0 for no limit, or a smaller figure.') === true
        && str_contains((string) ($logged['d'] ?? ''), 'above the most this portal allows') === true
        && $capNow() === $before,
        'log: ' . (string) ($logged['d'] ?? '(none)') . '; stored ' . $before . ' → ' . $capNow()
    );
}

setSetting('translation.monthCapPence', '5000');

// =============================================================================
// J2. THE NUMBER LIMIT'S OWN SAVE (#762)
// =============================================================================
// The same discipline as J: a good value before each bad one, so "unchanged"
// cannot be mistaken for "the bad value was stored", and every refusal must
// be recorded under its OWN activity type, so the log says which of the two
// limits somebody tried to set wrongly.
head('J2. The number limit\'s save refuses what it cannot read, and never clamps');

/** What the installation's stored number limit is. */
$callsNow = static function (): int {
    $row = one('SELECT `settingValue` AS v FROM `tblSettings` '
        . 'WHERE `settingKey` = ? AND `siteID` IS NULL LIMIT 1', 's', ['translation.monthCallCap']);
    return $row === null ? -1 : (int) $row['v'];
};
$callRefusalsBefore = (int) (one('SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `activityType` = ?',
    's', ['TranslationCallCapRefused'])['n'] ?? 0);

$callCases = [
    ['J2-01', '7',       7,      true,  'an ordinary number is stored'],
    ['J2-02', '',        7,      false, 'an EMPTY box is refused — (int) would make it 0, which is NO LIMIT'],
    ['J2-03', '8',       8,      true,  'and the page still works afterwards'],
    ['J2-04', '-3',      8,      false, 'a negative number is refused, not clamped to 0'],
    ['J2-05', '9',       9,      true,  'and the page still works afterwards'],
    ['J2-06', '12.5',    9,      false, 'a fraction is refused, not rounded to a figure nobody typed'],
    ['J2-07', 'abc',     9,      false, 'text that is not a number is refused'],
    ['J2-08', ['5'],     9,      false, 'an ARRAY posted as the value is refused'],
    ['J2-09', '0',       0,      true,  'a deliberate 0 IS accepted — it is how "no limit" is said'],
    ['J2-10', ' 40 ',    40,     true,  'spaces round a number are trimmed, not refused'],
    ['J2-11', '100000',  100000, true,  'the hard maximum exactly is accepted'],
    // J2-11b: a smaller number first, or a CLAMP to the maximum would leave
    // J2-12 reading "unchanged" — see J10b.
    ['J2-11b', '11',     11,     true,  'and the page still works afterwards'],
    ['J2-12', '100001',  11,     false, 'one above the hard maximum is refused, not reduced to it'],
];
foreach ($callCases as [$label, $typed, $expected, $shouldStore, $what]) {
    $before = $callsNow();
    $answer = $saveCap('50', $typed);
    $after  = $callsNow();
    ok(
        $label . ' typed ' . json_encode($typed) . ': ' . $what,
        $answer['status'] === 302 && ($shouldStore === true ? $after === $expected : $after === $before),
        'HTTP ' . $answer['status'] . ', stored ' . $before . ' → ' . $after
        . ', expected ' . ($shouldStore === true ? 'to become ' . $expected : 'to stay ' . $before)
    );
}
$callRefusalsAfter = (int) (one('SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `activityType` = ?',
    's', ['TranslationCallCapRefused'])['n'] ?? 0);
$shouldRefuseCalls = count(array_filter($callCases, static fn (array $row): bool => $row[3] === false));
ok('J2-13 every refusal of a number limit is recorded, under its own type',
    $callRefusalsAfter - $callRefusalsBefore === $shouldRefuseCalls,
    'recorded ' . ($callRefusalsAfter - $callRefusalsBefore) . '; ' . $shouldRefuseCalls . ' were refused');

// A bad number must not take the money figure (or anything else) down with
// it: both are judged BEFORE anything is written.
$saveCap('50', '100');
$moneyBefore = $capNow();
$answer = $saveCap('33', 'abc');
ok('J2-14 a refused number limit saves NOTHING — the money figure typed beside it is not stored either',
    $answer['status'] === 302 && $capNow() === $moneyBefore && $callsNow() === 100,
    'money ' . $moneyBefore . ' → ' . $capNow() . ', number ' . $callsNow());

setSetting('translation.monthCapPence', '5000');
setSetting('translation.monthCallCap', '1000');

// =============================================================================
head('K. Saved translations of deleted or changed text are cleared away (#828)');
// =============================================================================
require_once $webSrc . $sep . '_core' . $sep . 'ContentTranslation.php';

// Each case is a source row (or none) and a saved copy of it. `[label, table,
// field, the id, the words the copy was made from (null = no fingerprint)]`.
$kAnn   = CT_LOW + 50;
$kGone  = CT_LOW + 51;
$kWords = 'Words that are still the same as when they were translated.';
foreach ([[0, 1, 0, 'kept and published'], [1, 1, 0, 'edited since'], [2, 0, 0, 'unpublished'], [3, 1, 1, 'deleted'], [4, 1, 0, 'no fingerprint']]
         as [$n, $published, $deleted, $label]) {
    q('INSERT INTO `tblAnnouncements` (`announcementID`, `siteID`, `title`, `slug`, `body`, `isPublished`, `isDeleted`) VALUES (?, ?, ?, ?, ?, ?, ?)',
        'iisssii', [$kAnn + 2 + $n, $siteA, 'CT k ' . $label, 'ct-k-' . $n, $kWords, $published, $deleted]);
}
// A project and a project update too, each unchanged and edited, so a wrong
// words column for either table shows: the unchanged copy would go.
foreach ([$kAnn + 8, $kAnn + 9] as $kProj) {
    q('INSERT INTO `tblProject` (`projectID`, `siteID`, `slug`, `title`, `description`, `targetAmountPence`, `currency`, `status`, `isPublic`) '
        . "VALUES (?, ?, ?, 'CT k project', ?, 100, 'GBP', 'active', 1)", 'iiss', [$kProj, $siteA, 'ct-k-proj-' . $kProj, $kWords]);
}
foreach ([$kAnn + 10, $kAnn + 11] as $kUpd) {
    q('INSERT INTO `tblProjectUpdate` (`updateID`, `projectID`, `content`) VALUES (?, ?, ?)', 'iis', [$kUpd, $kAnn + 8, $kWords]);
}
$kRows = [
    'announcement unchanged'              => ['tblAnnouncements', 'body', $kAnn + 2, $kWords],
    'announcement edited since'           => ['tblAnnouncements', 'body', $kAnn + 3, 'The words before the edit.'],
    'announcement unpublished, unchanged' => ['tblAnnouncements', 'body', $kAnn + 4, $kWords],
    'announcement deleted'                => ['tblAnnouncements', 'body', $kAnn + 5, $kWords],
    'announcement with no fingerprint'    => ['tblAnnouncements', 'body', $kAnn + 6, null],
    'announcement gone altogether'        => ['tblAnnouncements', 'body', $kGone, $kWords],
    'project unchanged'                   => ['tblProject', 'description', $kAnn + 8, $kWords],
    'project edited since'                => ['tblProject', 'description', $kAnn + 9, 'The words before the edit.'],
    'project update unchanged'            => ['tblProjectUpdate', 'content', $kAnn + 10, $kWords],
    'project update edited since'         => ['tblProjectUpdate', 'content', $kAnn + 11, 'The words before the edit.'],
    'project gone'                        => ['tblProject', 'description', $kGone, $kWords],
    'project update gone'                 => ['tblProjectUpdate', 'content', $kGone, $kWords],
    'a table this class does not know'    => ['tblSomethingElse', 'body', $kGone, $kWords],
];
$kPlant = static function () use ($kRows): void {
    // Every saved copy goes first (a throwaway database, and the sections above
    // are done): the counts below are installation-wide, so copies left by an
    // earlier section would be counted too.
    q('DELETE FROM `tblContentTranslation`');
    foreach ($kRows as [$table, $field, $id, $words]) {
        q('INSERT INTO `tblContentTranslation` (`sourceTable`, `sourceID`, `sourceField`, `sourceLanguage`, `targetLanguage`, `translatedContent`, `sourceHash`) '
            . "VALUES (?, ?, ?, 'en', 'cy', 'saved copy', ?)", 'siss', [$table, $id, $field, $words === null ? null : hash('sha256', $words)]);
    }
};
$kLeft = static function () use ($kRows): array {
    $left = [];
    foreach ($kRows as $label => [$table, $field, $id]) {
        if (one('SELECT 1 AS x FROM `tblContentTranslation` WHERE `sourceTable` = ? AND `sourceID` = ? AND `sourceField` = ?', 'sis', [$table, $id, $field]) !== null) {
            $left[] = $label;
        }
    }

    return $left;
};
$kStay = ['announcement unchanged', 'announcement unpublished, unchanged', 'project unchanged', 'project update unchanged', 'a table this class does not know'];

$kPlant();
$kCount = \Portal\Core\ContentTranslation::removeStale($db, false);
ok('K-1 counting what is due counts the eight stale copies and deletes nothing',
    $kCount === 8 && $kLeft() === array_keys($kRows), $kCount . ' | ' . implode(', ', $kLeft()));
$kGoneCount = \Portal\Core\ContentTranslation::removeStale($db, true);
ok('K-2 removing them takes the eight (gone, deleted, edited, or with no fingerprint) and keeps the unchanged of every table, the unpublished and a table it does not know',
    $kGoneCount === 8 && $kLeft() === $kStay, $kGoneCount . ' | left: ' . implode(', ', $kLeft()));

// The nightly job, through the Retention page: the card says how many are due,
// and "Run Sweep Now" removes them and says so.
$kPlant();
$kPage = req($jarAdmin, 'GET', '/admin/maintenance/retention');
ok('K-3 the Retention page lists saved translations, with the number due',
    preg_match('/data-saved-translations-due[^>]*>\s*8\b/', $kPage['body']) === 1,
    'HTTP ' . $kPage['status'] . ' ' . (preg_match('/data-saved-translations-due.{0,80}/s', $kPage['body'], $m) === 1 ? $m[0] : 'no card'));
$kRun = req($jarAdmin, 'POST', '/admin/maintenance/retention', ['csrf_token' => token($kPage['body']), 'action' => 'sweep']);
ok('K-4 "Run Sweep Now" removes them and says how many',
    str_contains($kRun['body'], 'Deleted 8 saved translation(s) of removed or changed text.') && $kLeft() === $kStay,
    'HTTP ' . $kRun['status'] . ' | left: ' . implode(', ', $kLeft()));

// A source that cannot be READ is not a source that is gone: nothing of it is
// deleted, and the page says the step did not run.
$kPlant();
q('RENAME TABLE `tblAnnouncements` TO `tblAnnouncementsK828`');
try {
    $kThrew = false;
    try {
        \Portal\Core\ContentTranslation::removeStale($db, true);
    } catch (\Throwable $e) {
        $kThrew = true;
    }
    $kLeftUnread = $kLeft();
} finally {
    q('RENAME TABLE `tblAnnouncementsK828` TO `tblAnnouncements`');
}
ok('K-5 when the originals cannot be read it FAILS, and no saved translation of them is deleted',
    $kThrew === true && $kLeftUnread === array_keys($kRows), var_export($kThrew, true) . ' | left: ' . implode(', ', $kLeftUnread));
q('DELETE FROM `tblContentTranslation` WHERE `sourceID` BETWEEN ? AND ?', 'ii', [$kAnn, $kAnn + 11]);

// =============================================================================
// The verdict
// =============================================================================
head('Result');
echo "This run called NO outside company: every translation came from the stub on port {$stubPort}.\n";
echo "It did NOT prove a paid provider's own cost figure is right, did not drive a browser,\n";
echo "and ran one worker, so two presses never overlapped. See the file's header.\n\n";

cleanup();
if ($state['left'] > 0) {
    ok('Z01 the clean-up removed every row this run made', false, $state['left'] . ' row(s) are left behind');
} else {
    ok('Z01 the clean-up removed every row this run made', true);
}

echo "\n" . $pass . ' passed, ' . $fail . " failed.\n";
if ($fail === 0) {
    echo "REACHED THE END — content translation is reachable, gated, and takes its words from the database.\n";
}
exit($fail === 0 ? 0 : 1);
