<?php
// Path: tools/noticeboard-originals-selftest.php
/**
 * Self-test: the private originals of noticeboard pictures (#1257; D-279, D-282). Real database, real files in a
 * scratch folder (never the portal's own).
 *
 * What it proves:
 *   A. Erasing the person who uploaded a picture deletes THEIR private originals (`GdprEraser`'s
 *      `eraseNoticeboardOriginals()`, run before the walk), leaves the cleaned poster file and the upload row,
 *      and leaves another person's original untouched. The audit line says how many, and names no file.
 *   B. The step finds nothing to do for a person with no uploads (an honest "none found").
 *   C. The orphan clean-up (`NoticeboardMedia::cleanupOrphans()`) deletes the original with the served file; when the
 *      original CANNOT be deleted (made immutable with chattr) the upload row is KEPT, so the next pass tries again,
 *      and the log line names no file.
 *
 * What it cannot prove: the whole erasure request end to end (tools/gdpr-eraser-selftest.php drives that, but stops
 * early on a MariaDB without performance_schema lock tables); C needs `chattr +i` (root on a Linux file system) and
 * REFUSES, never skips, without it.
 *
 * Run: SELFTEST_DB_NAME=selftest_x php tools/noticeboard-originals-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    echo "REFUSED — set SELFTEST_DB_NAME to a database starting selftest_ (got '{$dbName}').\n";
    exit(2);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nbo_' . bin2hex(random_bytes(5));
$up   = $root . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard';
$orig = $root . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard-originals';
mkdir($up, 0777, true);
mkdir($orig, 0777, true);
define('PORTAL_ROOT', $root);

$core = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
if (class_exists('Portal\Core\ErrorMonitor') === false && is_file($core . 'ErrorMonitor.php') === true) { require_once $core . 'ErrorMonitor.php'; }
foreach (['App', 'Site', 'Logger', 'ImageClean', 'NoticeboardMedia', 'GdprEraser'] as $c) {
    require_once $core . $c . '.php';
}

use Portal\Core\GdprEraser;
use Portal\Core\NoticeboardMedia;

$pass = 0;
$fail = 0;
function nbo_check(string $what, mixed $got, mixed $want = true): void
{
    global $pass, $fail;
    if ($got === $want) {
        $pass++;
        echo "  ok   {$what}\n";
    } else {
        $fail++;
        echo "  FAIL {$what} (got " . var_export($got, true) . ', wanted ' . var_export($want, true) . ")\n";
    }
}
function nbo_rm(string $dir): void
{
    foreach (glob($dir . '/*') ?: [] as $f) {
        is_dir($f) === true ? nbo_rm($f) : (function () use ($f): void { @exec('chattr -i ' . escapeshellarg($f) . ' 2>/dev/null'); @unlink($f); })();
    }
    @rmdir($dir);
}
register_shutdown_function(static function () use ($root): void { nbo_rm($root); });

// 🧪 The made-up world: one organisation, two uploaders.
$mysqli->query("INSERT INTO tblSites (siteKey, siteName) VALUES ('nbo-test', 'nbo-test')");
$siteId = (int) $mysqli->insert_id;
foreach ([[950001, 'Erased Person', 'nbo-a@example.invalid'], [950002, 'Other Person', 'nbo-b@example.invalid']] as [$id, $name, $mail]) {
    $mysqli->query("INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin) VALUES ({$id}, '{$name}', '{$mail}', 1, 0, 0)");
}
$mkUpload = static function (string $stored, int $by, bool $withOriginal) use ($mysqli, $siteId, $up, $orig): void {
    file_put_contents($up . DIRECTORY_SEPARATOR . $stored, 'cleaned');
    if ($withOriginal === true) {
        file_put_contents($orig . DIRECTORY_SEPARATOR . $stored, 'ORIGINAL-WITH-GPS');
    }
    $mysqli->query("INSERT INTO tblNoticeboardUploads (siteID, storedName, mimeType, fileSize, createdByID) VALUES ({$siteId}, '{$stored}', 'image/jpeg', 7, {$by})");
};
$A1 = str_repeat('a', 32) . '.jpg';
$A2 = str_repeat('b', 32) . '.jpg';
$B1 = str_repeat('c', 32) . '.jpg';
$mkUpload($A1, 950001, true);
$mkUpload($A2, 950001, false);   // stored as sent: no separate original (a GIF, a video)
$mkUpload($B1, 950002, true);

$mysqli->query("INSERT INTO tblErasureRequest (siteID, userID, subjectEmail, subjectName, confirmToken, status, dueBy) VALUES ({$siteId}, 950001, 'nbo-a@example.invalid', 'Erased Person', 'tok', 'processing', DATE_ADD(NOW(), INTERVAL 1 MONTH))");
$requestId = (int) $mysqli->insert_id;
$step = new ReflectionMethod(GdprEraser::class, 'eraseNoticeboardOriginals');

echo "A. The uploader's originals go; the poster, the row and another person's original stay\n";
$outcome = $step->invoke(null, $mysqli, $requestId, [950001]);
nbo_check('A1 their original is deleted', is_file($orig . DIRECTORY_SEPARATOR . $A1), false);
nbo_check('A2 the cleaned (served) file stays', is_file($up . DIRECTORY_SEPARATOR . $A1), true);
nbo_check('A3 another person\'s original is untouched', file_get_contents($orig . DIRECTORY_SEPARATOR . $B1), 'ORIGINAL-WITH-GPS');
nbo_check('A4 the upload row stays', (int) $mysqli->query("SELECT COUNT(*) FROM tblNoticeboardUploads WHERE storedName = '{$A1}'")->fetch_row()[0], 1);
$audit = (string) $mysqli->query("SELECT details FROM tblErasureAudit WHERE requestID = {$requestId} AND tableName = 'NoticeboardPictureOriginals'")->fetch_row()[0];
nbo_check('A5 the audit line says 1 deleted and names no file', [str_contains($audit, '1 deleted'), str_contains($audit, 'aaaa')], [true, false]);
nbo_check('A6 the step reports a change', $outcome, 'changed');

echo "B. Nothing to delete\n";
$again = $step->invoke(null, $mysqli, $requestId, [950001]);
nbo_check('B1 a second run finds none, and says so', $again, 'unchanged');

echo "C. The orphan clean-up deletes the original, and keeps the row when it cannot\n";
$mysqli->query("UPDATE tblNoticeboardUploads SET createdAt = DATE_SUB(NOW(), INTERVAL 3 DAY) WHERE siteID = {$siteId}");
@exec('chattr +i ' . escapeshellarg($orig . DIRECTORY_SEPARATOR . $B1) . ' 2>&1', $o, $code);
if ($code !== 0) {
    echo "REFUSED — chattr +i is not available here, so the failing-delete case cannot be made.\n";
    exit(2);
}
NoticeboardMedia::cleanupOrphans($siteId);
nbo_check('C1 an original that cannot be deleted keeps its upload row for the next pass', (int) $mysqli->query("SELECT COUNT(*) FROM tblNoticeboardUploads WHERE storedName = '{$B1}'")->fetch_row()[0], 1);
nbo_check('C2 and the file is still there', is_file($orig . DIRECTORY_SEPARATOR . $B1), true);
nbo_check('C3 an upload whose original deletes cleanly loses its row', (int) $mysqli->query("SELECT COUNT(*) FROM tblNoticeboardUploads WHERE storedName = '{$A1}'")->fetch_row()[0], 0);
// Row by row: MySQL cuts GROUP_CONCAT at 1,024 bytes, which could hide what is looked for.
$logged = implode("\n", array_column($mysqli->query("SELECT CONCAT(IFNULL(errorCode,''), ' ', IFNULL(errorTitle,''), ' ', IFNULL(errorDetail,'')) AS line FROM tblErrors WHERE errorCode = 'CLEANUP_ORIGINAL_UNLINK_FAIL'")->fetch_all(MYSQLI_ASSOC), 'line'));
nbo_check('C4 a log line was written for it, naming no file', [str_contains($logged, 'CLEANUP_ORIGINAL_UNLINK_FAIL'), str_contains($logged, 'cccc')], [true, false]);
@exec('chattr -i ' . escapeshellarg($orig . DIRECTORY_SEPARATOR . $B1));
NoticeboardMedia::cleanupOrphans($siteId);
nbo_check('C5 once it can be deleted the next pass removes file and row', [is_file($orig . DIRECTORY_SEPARATOR . $B1), (int) $mysqli->query("SELECT COUNT(*) FROM tblNoticeboardUploads WHERE storedName = '{$B1}'")->fetch_row()[0]], [false, 0]);

$mysqli->query("DELETE FROM tblErasureAudit WHERE requestID = {$requestId}");
$mysqli->query("DELETE FROM tblErasureRequest WHERE requestID = {$requestId}");
$mysqli->query("DELETE FROM tblNoticeboardUploads WHERE siteID = {$siteId}");
$mysqli->query("DELETE FROM tblUsers WHERE userID IN (950001, 950002)");
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
