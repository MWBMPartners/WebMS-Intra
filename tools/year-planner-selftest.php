<?php
// Path: tools/year-planner-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The printed and PDF year planner 🖨️
 * -----------------------------------------------------------------------------
 * WHAT IT CHECKS
 *   A  no database: the choices are read and refused correctly, the months go
 *      on the right sheets, and dompdf really makes every offered combination
 *      (four papers, five spreads, two ways round) on exactly the number of
 *      pages asked for, with nothing drawn past the right-hand or bottom
 *      margin. "One sheet" is one page on A4, A3, A2 and A1.
 *   B  MySQL and real HTTP against a copy of web/: the form, the print page
 *      and the PDF are for members of the organisation only; a member sees
 *      members-only events; "only events everyone can see" leaves them out;
 *      drafts and (unless asked for) cancelled events are left out; and with
 *      the PDF tool taken away, the PDF address answers with the print page.
 *
 * WHAT IT CANNOT CHECK
 *   - Whether the planner looks good. A person has to look at one.
 *   - What a browser's own print window does with the print page
 *     (tools/year-planner-print-selftest.mjs prints it in a real browser).
 *   - The words inside a PDF: dompdf writes them as glyph numbers. The events
 *     are checked on the print page, which is the same markup.
 *
 * Its made-up people are numbered 941001 to 941099 and its made-up events
 * 941101 to 941199; all are removed at the start and at the end.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_yp SELFTEST_DB_PORT=… SELFTEST_DB_PASS=… \
 *             SELFTEST_DOMPDF_DIR=/somewhere/dompdf php tools/year-planner-selftest.php
 *         SELFTEST_DOMPDF_DIR is a folder made by `bash tools/download-dompdf.sh <folder>`;
 *         without it the test downloads dompdf into the scratch parent.
 *         SELFTEST_WEB_PORT (default 9141), SELFTEST_WEB_DIR (scratch parent).
 *         The database must already hold `web/_sql/full_schema.sql`.
 * Exit:   0 only when every check ran and passed; 1 otherwise.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const U_MEMBER   = 941001; // a member of the default organisation
const U_ORGADM   = 941002; // an administrator of the default organisation
const U_OUTSIDER = 941003; // a live account that belongs to no organisation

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
$sep       = DIRECTORY_SEPARATOR;
$repo      = (string) realpath(dirname(__DIR__));
$webSrc    = $repo . $sep . 'web';
$parentRaw = getenv('SELFTEST_WEB_DIR');
$parent    = realpath(($parentRaw === false || $parentRaw === '') ? sys_get_temp_dir() : (string) $parentRaw);
if ($parent === false || is_dir($parent) === false) {
    refuse('the scratch parent folder (SELFTEST_WEB_DIR) does not exist');
}
if (str_starts_with($repo . $sep, $parent . $sep) === true || str_starts_with($parent . $sep, $repo . $sep) === true) {
    refuse("the scratch parent folder '{$parent}' and the repository must not contain each other");
}
$portRaw = getenv('SELFTEST_WEB_PORT');
$port    = ($portRaw === false || $portRaw === '') ? 9141 : (int) $portRaw;
if ($port < 1024 || $port > 65535) {
    refuse('SELFTEST_WEB_PORT must be between 1024 and 65535');
}

mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$creds = [
    'db_host' => getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    'db_user' => getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    'db_pass' => getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    'db_name' => $dbName,
    'db_port' => getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306,
];
$db = new mysqli($creds['db_host'], $creds['db_user'], $creds['db_pass'], $creds['db_name'], $creds['db_port']);
$db->set_charset('utf8mb4');

$dompdfDir = (string) getenv('SELFTEST_DOMPDF_DIR');
if ($dompdfDir === '') {
    // Not given: fetch it once into the scratch parent, the way the package
    // build does. The PDFs are really made, so there is no running without it.
    $dompdfDir = $parent . $sep . 'year-planner-selftest-dompdf' . $sep . 'dompdf';
    if (is_readable($dompdfDir . $sep . 'autoload.inc.php') === false) {
        passthru('bash ' . escapeshellarg($repo . $sep . 'tools' . $sep . 'download-dompdf.sh') . ' ' . escapeshellarg($dompdfDir) . ' > /dev/null');
    }
}
if (is_readable($dompdfDir . $sep . 'autoload.inc.php') === false) {
    refuse("dompdf could not be found or downloaded (looked in '{$dompdfDir}'). Set SELFTEST_DOMPDF_DIR to a folder made by bash tools/download-dompdf.sh <folder>");
}
ini_set('memory_limit', '512M');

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

// =============================================================================
// A. THE CLASS, AND REAL PDFs (no database)
// =============================================================================
foreach (['I18n', 'Logger', 'Pdf', 'YearPlanner'] as $class) {
    require_once $webSrc . $sep . '_core' . $sep . $class . '.php';
}
use Portal\Core\YearPlanner;

echo "The printed and PDF year planner — self-test\n";
head('A. The choices and the sheets');
$read = YearPlanner::options([], 2027);
ok('A01 with nothing chosen: January, two sheets, A4, landscape, no problems', $read['problems'] === [] && $read['options']['month'] === 1 && $read['options']['sheets'] === 2 && $read['options']['paper'] === 'A4' && $read['options']['orientation'] === 'landscape');
ok('A02 times, key and themes start on; cancelled and public-only start off', $read['options']['times'] === true && $read['options']['key'] === true && $read['options']['themes'] === true && $read['options']['cancelled'] === false && $read['options']['publicOnly'] === false);
$sent = YearPlanner::options(['sent' => '1'], 2027);
ok('A03 a submitted form with the boxes unticked turns times, key and themes off', $sent['options']['times'] === false && $sent['options']['key'] === false && $sent['options']['themes'] === false);
foreach ([
    'A04 paper B5 is refused'            => ['paper' => 'B5'],
    'A05 five sheets is refused'         => ['sheets' => '5'],
    'A06 month 13 is refused'            => ['month' => '13'],
    'A07 year 27 is refused'             => ['year' => '27'],
    'A08 a way round of sideways is refused' => ['way' => 'sideways'],
    'A09 paper sent as a list is refused' => ['paper' => ['A4']],
    'A10 a category that is not a number is refused' => ['cat' => ['1; DROP']],
] as $label => $get) {
    ok($label, count(YearPlanner::options($get, 2027)['problems']) === 1);
}
$sept = YearPlanner::sheets(YearPlanner::options(['month' => '9', 'sheets' => '3'], 2027)['options']);
ok('A11 from September over three sheets: Sep-Dec 2027, Jan-Apr 2028, May-Aug 2028', count($sept) === 3 && $sept[0][0] === [2027, 9] && $sept[0][3] === [2027, 12] && $sept[1][0] === [2028, 1] && $sept[2][3] === [2028, 8]);
$lines = [];
foreach (['one', 'two', 'three', 'four'] as $word) {
    $lines[] = ['text' => $word, 'off' => false, 'colour' => null, 'style' => 'background'];
}
$fit = YearPlanner::fit($lines, 3, 40);
ok('A12 four events in room for three lines show two and "+2 more"', array_column($fit, 'text') === ['one', 'two', '+2 more']);
$one = YearPlanner::fit($lines, 1, 40);
ok('A13 four events in room for one line show the first and "+3"', array_column($one, 'text') === ['one +3']);

$a4 = YearPlanner::layout('A4', 'landscape', 6);
$two = YearPlanner::cellLines([
    ['text' => '10:30 Morning Worship', 'off' => false, 'colour' => null, 'style' => 'background'],
    ['text' => '18:00 Youth Fellowship Supper', 'off' => false, 'colour' => null, 'style' => 'text'],
], $a4);
ok('A14 on A4 over two sheets, a day with two events names both in full', array_column($two, 'text') === ['10:30 Morning Worship', '18:00 Youth Fellowship Supper']);

head('A. Real PDFs: every paper, spread and way round');
require $dompdfDir . $sep . 'autoload.inc.php';

/** @return array{pages:int, rightGapMm:float, bottomGapMm:float} */
function measure(string $pdf): array
{
    $pages = preg_match_all('#/Type\s*/Page\b#', $pdf);
    preg_match('#/MediaBox\s*\[\s*[\d.]+\s+[\d.]+\s+([\d.]+)\s+([\d.]+)#', $pdf, $box);
    $width = (float) ($box[1] ?? 0);
    $maxX  = 0.0;
    $minY  = 1e9;
    preg_match_all('#stream\r?\n(.*?)endstream#s', $pdf, $streams);
    foreach ($streams[1] as $raw) {
        $text = @gzuncompress($raw);
        if ($text === false) {
            continue;
        }
        preg_match_all('#(-?[\d.]+) (-?[\d.]+) (-?[\d.]+) (-?[\d.]+) re#', $text, $rects, PREG_SET_ORDER);
        foreach ($rects as $r) {
            if ((float) $r[3] > $width * 0.99) {
                continue; // the whole-page clip
            }
            $maxX = max($maxX, (float) $r[1], (float) $r[1] + (float) $r[3]);
            $minY = min($minY, (float) $r[2], (float) $r[2] + (float) $r[4]);
        }
        preg_match_all('#(-?[\d.]+) (-?[\d.]+) l\b#', $text, $points, PREG_SET_ORDER);
        foreach ($points as $p) {
            $maxX = max($maxX, (float) $p[1]);
            $minY = min($minY, (float) $p[2]);
        }
    }
    $mm = 72 / 25.4;

    return ['pages' => (int) $pages, 'rightGapMm' => ($width - $maxX) / $mm, 'bottomGapMm' => $minY / $mm];
}

// A busy year: two long-named events every Sunday, so every column is pushed
// as hard as a real calendar pushes it.
$busy = [];
$id   = 0;
$day  = new DateTimeImmutable('2027-01-03', new DateTimeZone('UTC'));
while ($day->format('Y') === '2027') {
    foreach (['10:30' => 'Morning Worship and Sabbath School', '18:00' => 'Evening fellowship and bring-and-share supper'] as $time => $name) {
        $busy[] = ['eventID' => ++$id, 'eventName' => $name, 'startDateTime' => $day->format('Y-m-d') . ' ' . $time . ':00', 'endDateTime' => null, 'isAllDay' => 0, 'status' => 'published', 'categoryColor' => '#3366cc', 'categoryDisplayStyle' => 'background', 'isPublicRow' => 0];
    }
    $day = $day->modify('+7 days');
}
$themes = ['2027-1' => 'New beginnings and a rather long theme to fit', '2027-12' => 'Hope'];
$words  = ['organisation' => 'Selftest Church', 'printed' => '16 December 2026', 'timeFormat' => 'H:i'];
$cats   = [['categoryID' => 1, 'categoryName' => 'Worship', 'color' => '#3366cc', 'displayStyle' => 'background']];
$n = 13;
foreach (array_keys(YearPlanner::PAPERS) as $paper) {
    foreach (array_keys(YearPlanner::SHEETS) as $sheets) {
        foreach (['landscape', 'portrait'] as $way) {
            $options = YearPlanner::options(['year' => '2027', 'paper' => $paper, 'sheets' => (string) $sheets, 'way' => $way], 2027)['options'];
            $html    = YearPlanner::html($options, $busy, $cats, $themes, $words);
            $dompdf  = new \Dompdf\Dompdf();
            $dompdf->loadHtml('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
            $dompdf->setPaper($paper, $way);
            $dompdf->render();
            $m = measure((string) $dompdf->output());
            $n++;
            ok(
                sprintf('A%02d %s %s, %d sheet%s: exactly %d page%s, nothing past the right or bottom margin', $n, $paper, $way, $sheets, $sheets === 1 ? '' : 's', $sheets, $sheets === 1 ? '' : 's'),
                $m['pages'] === $sheets && $m['rightGapMm'] >= 7.5 && $m['bottomGapMm'] >= 7.5,
                sprintf('%d pages, right gap %.1fmm, bottom gap %.1fmm (the margin is 8mm)', $m['pages'], $m['rightGapMm'], $m['bottomGapMm'])
            );
            unset($dompdf);
        }
    }
}

// 📜 The data licence's credit line under the footer (#1272): the rows give it
// room, so the busiest year still keeps its days 30 and 31 on the sheet. Every
// paper, with the longest credit there is.
require_once dirname(__DIR__) . '/web/_core/HolidaySources.php';
$withCredit = $words + ['credit' => \Portal\Core\HolidaySources::GENERAL_CREDIT_SHORT];
foreach (array_keys(YearPlanner::PAPERS) as $paper) {
    foreach ([1, 2] as $sheets) {
        foreach (['landscape', 'portrait'] as $way) {
            $options = YearPlanner::options(['year' => '2027', 'paper' => $paper, 'sheets' => (string) $sheets, 'way' => $way], 2027)['options'];
            $html    = YearPlanner::html($options, $busy, $cats, $themes, $withCredit);
            $dompdf  = new \Dompdf\Dompdf();
            $dompdf->loadHtml('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
            $dompdf->setPaper($paper, $way);
            $dompdf->render();
            $m = measure((string) $dompdf->output());
            $n++;
            ok(
                sprintf('A%02d with a credit line, %s %s, %d sheet%s: the same pages, nothing past the margins', $n, $paper, $way, $sheets, $sheets === 1 ? '' : 's'),
                str_contains($html, 'yp-credit') === true && $m['pages'] === $sheets && $m['rightGapMm'] >= 7.5 && $m['bottomGapMm'] >= 7.5,
                sprintf('%d pages, right gap %.1fmm, bottom gap %.1fmm (the margin is 8mm)', $m['pages'], $m['rightGapMm'], $m['bottomGapMm'])
            );
            unset($dompdf);
        }
    }
}

// A very full day, named in capitals and wide letters (#1219). The room for a
// line used to be counted in characters alone, so names like these came out
// wider than their column and pushed the last months off the right of the
// sheet, by as much as 68mm.
foreach (['capitals' => "WOMEN\u{2019}S MINISTRY MORNING MEETING", 'the widest letters' => 'MMMMMMMMMMMMMMMMMMMMMMMM'] as $what => $name) {
    $full = [];
    for ($month = 1; $month <= 12; $month++) {
        for ($k = 0; $k < 15; $k++) {
            $full[] = ['eventID' => ++$id, 'eventName' => $name, 'startDateTime' => sprintf('2027-%02d-15 10:30:00', $month), 'endDateTime' => null, 'isAllDay' => 0, 'status' => 'published', 'categoryColor' => '#3366cc', 'categoryDisplayStyle' => 'background', 'isPublicRow' => 0];
        }
    }
    foreach ([['A4', 1], ['A4', 2], ['A3', 1]] as [$paper, $sheets]) {
        $options = YearPlanner::options(['year' => '2027', 'paper' => $paper, 'sheets' => (string) $sheets, 'way' => 'landscape'], 2027)['options'];
        $html    = YearPlanner::html($options, $full, $cats, [], $words);
        $dompdf  = new \Dompdf\Dompdf();
        $dompdf->loadHtml('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
        $dompdf->setPaper($paper, 'landscape');
        $dompdf->render();
        $m = measure((string) $dompdf->output());
        $n++;
        ok(
            sprintf('A%02d a day with fifteen events named in %s stays in its box: %s, %d sheet%s', $n, $what, $paper, $sheets, $sheets === 1 ? '' : 's'),
            $m['pages'] === $sheets && $m['rightGapMm'] >= 7.5 && $m['bottomGapMm'] >= 7.5 && preg_match('/\+\d+/', $html) === 1,
            sprintf('%d pages, right gap %.1fmm, bottom gap %.1fmm (the margin is 8mm)', $m['pages'], $m['rightGapMm'], $m['bottomGapMm'])
        );
        unset($dompdf);
    }
}

$state = ['proc' => null, 'child' => '', 'token' => bin2hex(random_bytes(16)), 'settings' => [], 'started' => false, 'cleaned' => false];
$child = $parent . $sep . 'yp-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.yp-selftest-owner', $state['token']);

function portAnswers(int $port): bool
{
    $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
    if (is_resource($socket) === true) {
        fclose($socket);

        return true;
    }

    return false;
}

function stopServer(): void
{
    global $state, $port;
    if (is_resource($state['proc']) === false) {
        return;
    }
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
    $until         = microtime(true) + 5;
    while (portAnswers($port) === true && microtime(true) < $until) {
        usleep(50000);
    }
}

/** Remove this test's rows: only its own account and event numbers. */
function removeWorld(): void
{
    q('DELETE FROM `tblEvents` WHERE `eventID` BETWEEN 941101 AND 941199');
    q('DELETE FROM `tblActivityLogs` WHERE `userID` BETWEEN 941001 AND 941099');
    q('DELETE FROM `tblUserSites` WHERE `userID` BETWEEN 941001 AND 941099');
    q('DELETE FROM `tblLocalAccounts` WHERE `userID` BETWEEN 941001 AND 941099');
    q('DELETE FROM `tblUsers` WHERE `userID` BETWEEN 941001 AND 941099');
}
function cleanup(): void
{
    global $state;
    if ($state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    stopServer();
    if ($state['started'] === true) {
        try {
            foreach ($state['settings'] as $key => $before) {
                q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ?', 'si', [$before['settingValue'], (int) $before['settingID']]);
            }
            removeWorld();
        } catch (Throwable $e) {
            echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
        }
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_link($child) === false && @file_get_contents($child . DIRECTORY_SEPARATOR . '.yp-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}
register_shutdown_function('cleanup');

if (portAnswers($port) === true) {
    refuse("something already answers on port {$port}; this test never drives a server it did not start");
}
$wanted = ['multisite.enabled' => 'false', 'portal.maintenance.active' => '0'];
foreach ($wanted as $key => $value) {
    $rows = q('SELECT `settingID`, `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
    if (count($rows) !== 1) {
        refuse("the database must hold exactly one portal-wide row for the setting {$key} (found " . count($rows) . ')');
    }
    $state['settings'][$key] = $rows[0];
}
$state['started'] = true;
removeWorld();
foreach ($wanted as $key => $value) {
    q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ?', 'si', [$value, (int) $state['settings'][$key]['settingID']]);
}

$people = [
    'member'   => [U_MEMBER, 0, true],
    'orgadm'   => [U_ORGADM, 1, true],
    'outsider' => [U_OUTSIDER, 0, false],
];
$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
foreach ($people as $who => [$id, $siteAdmin, $isMember]) {
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, 0, 0)', 'iss', [$id, 'Selftest YearPlanner ' . $who, $who . '.yp@selftest.invalid']);
    if ($isMember === true) {
        q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, 1, 1, ?, 0)', 'ii', [$id, $siteAdmin]);
    }
    q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'selftest-yp-' . $who, $hash]);
}
foreach ([
    // One a day, so none is folded into another day's "+1 more", and each name
    // starts with its animal, so it survives the line being cut to fit.
    [941101, 'Zebra public picnic', 'published', 1, '10'],
    [941102, 'Walrus members supper', 'published', 0, '11'],
    [941103, 'Penguin draft outing', 'draft', 1, '12'],
    [941104, 'Giraffe called-off walk', 'cancelled', 1, '13'],
] as [$eventId, $name, $status, $isPublic, $dom]) {
    q('INSERT INTO `tblEvents` (`eventID`, `siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `isAllDay`, `timezone`, `status`, `isPublic`) VALUES (?, 1, ?, ?, ?, ?, 1, ?, ?, ?)', 'issssssi', [$eventId, $name, 'selftest-yp-' . $eventId, '2027-03-' . $dom . ' 00:00:00', '2027-03-' . $dom . ' 23:59:00', 'Europe/London', $status, $isPublic]);
}

// The scratch copy of web/, with a throwaway connection file and key.
mkdir($child . $sep . 'web', 0700);
$copied = 0;
$tree   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webSrc, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($tree as $path => $info) {
    $rel = substr((string) $path, strlen($webSrc) + 1);
    if (in_array(explode($sep, $rel)[0], ['_auth_keys', '_uploads', '_backups', '_libraries', '.channel'], true) === true) {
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
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/api-description-access-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

$router = <<<'ROUTER'
<?php
// Written by tools/api-description-access-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Yp-Selftest: __TOKEN__');
$root = (string) realpath((string) $_SERVER['DOCUMENT_ROOT']);
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (preg_match('#(^|/)\.(?!well-known)#', $uri) === 1) { http_response_code(403); exit('403'); }
if (preg_match('#\.(php\d?|phtml|phar)$#i', $uri) === 1 && in_array($uri, ['/index.php', '/api-docs/index.php', '/error.php'], true) === false) { http_response_code(404); exit('404'); }
// Apache answers /api-docs/ with that folder's OWN index.php and never hands it to the portal's index.php.
// Any other spelling, /api-docs// for one, falls through to index.php: the way a server that hands every
// address to the front controller reaches the same page.
if ($uri === '/api-docs' || $uri === '/api-docs/') { $uri = '/api-docs/index.php'; }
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
// The scratch copy gets dompdf, so the PDF address can really make one.
function copyTree(string $from, string $to): void
{
    mkdir($to, 0700, true);
    $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($tree as $path => $info) {
        $target = $to . DIRECTORY_SEPARATOR . substr((string) $path, strlen($from) + 1);
        $info->isDir() === true ? mkdir($target, 0700, true) : copy((string) $path, $target);
    }
}
$library = $child . $sep . 'web' . $sep . '_libraries' . $sep . 'dompdf';
copyTree(rtrim($dompdfDir, $sep), $library);

$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS'], $env['PORTAL_ENV']);
$state['proc'] = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log', '-d', 'log_errors=1',
        '-d', 'display_errors=1', '-d', 'html_errors=0', '-d', 'opcache.enable=0', '-d', 'memory_limit=512M', '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server-output.log', 'a'], 2 => ['file', $child . $sep . 'server-output.log', 'a']],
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
echo 'server on port ' . $port . ', PHP ' . PHP_VERSION . ', database ' . (string) q('SELECT VERSION() AS v')[0]['v'] . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";

/**
 * One real HTTP request. Redirects are never followed. An answer without this run's header came from
 * somewhere else and is returned as status -1.
 *
 * @param list<string> $headers
 * @return array{status:int, location:string, body:string, head:string}
 */
function req(string $jar, string $method, string $path, ?array $post = null, array $headers = []): array
{
    global $port, $state;
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => array_merge(['Expect:', 'Accept-Language: en'], $headers),
    ]);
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
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle), 'head' => ''];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $head     = substr((string) $raw, 0, $headSize);
    if (preg_match('/^X-Yp-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer without this run\'s header', 'head' => ''];
    }

    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S+)\s*$/mi', $head, $l) === 1 ? $l[1] : '',
        'body'     => substr((string) $raw, $headSize),
        'head'     => $head,
    ];
}

function said(array $answer): string
{
    return 'HTTP ' . $answer['status'] . ($answer['location'] === '' ? '' : ' to ' . $answer['location']) . '; first bytes ' . json_encode(substr(trim($answer['body']), 0, 80));
}

function signIn(string $who): array
{
    global $child, $sep, $password;
    $jar  = $child . $sep . 'jar-' . $who . '.txt';
    $form = req($jar, 'GET', '/login');
    $tok  = preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $form['body'], $m) === 1 ? $m[1] : '';
    $in   = req($jar, 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-yp-' . $who, 'password' => $password]);

    return ['jar' => $jar, 'answer' => $in, 'in' => $in['status'] === 302 && str_contains($in['location'], 'login') === false];
}
$jars = ['visitor' => ''];
foreach (array_keys($people) as $who) {
    $in = signIn($who);
    if ($in['in'] === false) {
        refuse('could not sign in the made-up ' . $who . ': ' . said($in['answer']));
    }
    $jars[$who] = $in['jar'];
}

$form  = '/calendar/year-planner';
$print = '/calendar/year-planner?format=print&year=2027';
$pdf   = '/calendar/year-planner?format=pdf&year=2027';
$has   = static fn (array $a, string $words): bool => str_contains($a['body'], $words);
$isPdf = static fn (array $a): bool => $a['status'] === 200 && str_starts_with($a['body'], '%PDF-');

head('B. Members only, on the server');
foreach (['form' => $form, 'print page' => $print, 'PDF' => $pdf] as $what => $address) {
    $a = req('', 'GET', $address);
    ok("B visitor: the {$what} is refused (sent to sign in, no planner)", $a['status'] === 302 && str_contains($a['location'], 'login') === true && $has($a, 'yp-grid') === false && str_contains($a['body'], '%PDF-') === false, said($a));
    $a = req($jars['outsider'], 'GET', $address);
    ok("B signed in but not a member: the {$what} is refused", in_array($a['status'], [302, 403], true) === true && $has($a, 'yp-grid') === false && $has($a, 'Walrus') === false && str_contains($a['body'], '%PDF-') === false, said($a));
}

head('B. The form and the button');
$a = req($jars['member'], 'GET', $form);
ok('B a member gets the form, with A4, A3, A2, A1 and one sheet on offer', $a['status'] === 200 && $has($a, 'value="A1"') === true && $has($a, 'value="A2"') === true && $has($a, 'value="A3"') === true && $has($a, 'value="A4"') === true && $has($a, 'One sheet (the whole year)') === true, said($a));
$a = req($jars['member'], 'GET', '/calendar?view=year&date=2027-03-01');
ok('B a member sees "Print or PDF" on the year view', $a['status'] === 200 && $has($a, 'data-year-planner-link') === true, said($a));
$a = req('', 'GET', '/calendar?view=year&date=2027-03-01');
ok('B a visitor does not see "Print or PDF" on the year view', $has($a, 'data-year-planner-link') === false, said($a));
foreach (['day', 'week', 'weekdays', 'weekend', 'month', 'list'] as $otherView) {
    $a = req($jars['member'], 'GET', '/calendar?view=' . $otherView . '&date=2027-03-01');
    ok("B a member sees \"Print or PDF\" on the {$otherView} view too", $a['status'] === 200 && $has($a, 'data-year-planner-link') === true, said($a));
    $a = req('', 'GET', '/calendar?view=' . $otherView . '&date=2027-03-01');
    ok("B a visitor does not see it on the {$otherView} view", $a['status'] === 200 && $has($a, 'data-year-planner-link') === false, said($a));
}
$a = req($jars['member'], 'GET', '/calendar/year-planner?format=pdf&year=2027&paper=B5');
ok('B paper that is not on the list is refused with 400, and no PDF is made', $a['status'] === 400 && $has($a, 'The paper can be A4, A3, A2 or A1.') === true, said($a));

head('B. What is on the planner');
$a = req($jars['member'], 'GET', $print);
ok('B a member sees the public event', $a['status'] === 200 && $has($a, 'Zebra') === true, said($a));
ok('B a member sees the members-only event', $has($a, 'Walrus') === true);
$ypNonce = preg_match('/<script nonce="([^"]+)"/', $a['body'], $nm) === 1 ? $nm[1] : '';
ok('B the print page sends a Content-Security-Policy, and its Print script carries that policy\'s nonce', $ypNonce !== '' && preg_match('/^Content-Security-Policy: default-src \'none\'; script-src \'nonce-' . preg_quote($ypNonce, '/') . '\';/mi', $a['head']) === 1, $a['head']);
ok('B the print page tells the browser not to guess its type', preg_match('/^X-Content-Type-Options:\s*nosniff/mi', $a['head']) === 1, $a['head']);
ok('B a draft is not on it', $has($a, 'Penguin') === false);
ok('B a cancelled event is not on it unless asked for', $has($a, 'Giraffe') === false);
ok('B a copy with members-only events says so', $has($a, 'Includes members-only events.') === true);
$a = req($jars['orgadm'], 'GET', $print);
ok('B an administrator sees the members-only event too', $a['status'] === 200 && $has($a, 'Walrus') === true, said($a));
$a = req($jars['member'], 'GET', $print . '&public=1');
ok('B "only events everyone can see" keeps the public event', $a['status'] === 200 && $has($a, 'Zebra') === true, said($a));
ok('B "only events everyone can see" leaves out the members-only event', $has($a, 'Walrus') === false);
ok('B "only events everyone can see" carries no members-only warning', $has($a, 'Includes members-only events.') === false);
$a = req($jars['orgadm'], 'GET', $print . '&public=1');
ok('B "only events everyone can see" leaves it out for an administrator too', $a['status'] === 200 && $has($a, 'Walrus') === false && $has($a, 'Penguin') === false, said($a));
$a = req($jars['member'], 'GET', $print . '&sent=1&cancelled=1');
ok('B ticked, a cancelled event is shown crossed out', preg_match('/yp-off[^>]*>[^<]*Giraffe/', $a['body']) === 1, said($a));

// An event with no end is on its start day only. One from years ago used to
// be fetched for every later planner, and its footer warning came with it.
$db->query("INSERT INTO `tblEvents` (`siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `timezone`, `status`, `isPublic`) "
    . "SELECT `siteID`, 'Narwhal members evening', 'narwhal-members-evening', '2015-06-01 19:00:00', NULL, `timezone`, 'published', 0 "
    . "FROM `tblEvents` WHERE `eventName` LIKE 'Walrus%' LIMIT 1");
ok('B the made-up old event with no end was added', $db->affected_rows === 1);
$a = req($jars['member'], 'GET', '/calendar/year-planner?format=print&year=2031');
ok('B a members-only event with no end, years ago, is not on a later planner and brings no warning', $a['status'] === 200 && $has($a, 'Narwhal') === false && $has($a, 'Includes members-only events.') === false, said($a));
$db->query("DELETE FROM `tblEvents` WHERE `eventSlug` = 'narwhal-members-evening'");

head('B. The PDF');
foreach ([['A4', '1'], ['A3', '1'], ['A2', '1'], ['A1', '1'], ['A4', '2'], ['A4', '6']] as [$paper, $sheets]) {
    $a = req($jars['member'], 'GET', $pdf . '&paper=' . $paper . '&sheets=' . $sheets);
    $m = $isPdf($a) === true ? measure($a['body']) : ['pages' => 0];
    ok("B {$paper} over {$sheets} sheet(s) downloads as a PDF of {$sheets} page(s)", $isPdf($a) === true && $m['pages'] === (int) $sheets, said($a) . ', pages ' . $m['pages']);
}
ok('B it is sent as a download called year-planner-2027.pdf', preg_match('/^Content-Disposition:\s*attachment; filename="year-planner-2027.pdf"/mi', $a['head']) === 1, $a['head']);

head('B. Without the PDF tool');
rename($library, $library . '-away');
$a = req($jars['member'], 'GET', $pdf);
ok('B with dompdf missing, the PDF address answers with the print page and says why', $a['status'] === 200 && $has($a, 'data-year-planner-fallback') === true && $has($a, 'yp-grid') === true, said($a));
$a = req('', 'GET', $pdf);
ok('B with dompdf missing, a visitor is still refused', $a['status'] === 302 && $has($a, 'yp-grid') === false, said($a));

stopServer();
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
