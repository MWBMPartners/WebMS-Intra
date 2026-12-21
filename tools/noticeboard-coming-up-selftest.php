<?php
// Path: tools/noticeboard-coming-up-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard "coming up" strip for the Dashboard (#1257, item 8), against a
 * real database. Drives Portal\Core\NoticeboardComingUp::forMember().
 *
 * WHAT IT PROVES, for one member of organisation A (clock fixed at 10 Jun 2026, 09:00):
 *   A  the next dated notices, soonest first, three at most;
 *   B  a board the member may not open (managers-only) shows nothing;
 *   C  an ended notice, a draft, a removed one, one not yet inside its show days,
 *      and a FALLBACK (filler) notice are never shown;
 *   D  another organisation's notices are never shown, even on a board number
 *      that belongs to it;
 *   E  a combined board's notices appear under their own board only (the strip
 *      reads source boards only), and an undated notice is not "coming up";
 *   F  a person who belongs to no organisation, or an unusable number, gets none.
 *
 * WHAT IT CANNOT DO: it does not draw the Dashboard (the page only prints what
 * this returns, behind the Noticeboard app switch).
 *
 * Usage: SELFTEST_DB_NAME=selftest_nbsoon SELFTEST_DB_PASS=... php tools/noticeboard-coming-up-selftest.php
 * The database must already hold web/_sql/full_schema.sql. Refuses, never skips.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    echo "REFUSED — set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows.\n";
    exit(2);
}
$coreDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
if (defined('PORTAL_CORE') === false) {
    define('PORTAL_CORE', rtrim($coreDir, DIRECTORY_SEPARATOR));
}
spl_autoload_register(static function (string $class) use ($coreDir): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $coreDir . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require_once $file;
        }
    }
});

use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardComingUp;
use Portal\Core\Roles;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$mysqli->set_charset('utf8mb4');
\Portal\Core\Site::init($mysqli, ['site' => ['timezoneKeptAt' => '']], 1);

$pass = 0;
$fail = 0;
function cu_check(string $what, mixed $got, mixed $want = true): void
{
    global $pass, $fail;
    if ($got === $want) {
        $pass++;
        echo "  ✓ {$what}\n";
        return;
    }
    $fail++;
    echo "  ✗ {$what}\n      wanted: " . var_export($want, true) . "\n      got:    " . var_export($got, true) . "\n";
}
function cu_exec(string $sql, string $types = '', array $params = []): int
{
    global $mysqli;
    $stmt = $mysqli->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

$tag = bin2hex(random_bytes(3));
$NOW = '2026-06-10 09:00:00';

cu_exec("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('CU A {$tag}', 'cu-a-{$tag}')");
$siteA = (int) $mysqli->insert_id;
cu_exec("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('CU B {$tag}', 'cu-b-{$tag}')");
$siteB = (int) $mysqli->insert_id;
Roles::seedStandardSet($mysqli, $siteA);
Roles::seedStandardSet($mysqli, $siteB);
$member = cu_exec("INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES ('CU Member', 'cu-m-{$tag}@example.invalid', 1)");
$loner  = cu_exec("INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES ('CU Loner', 'cu-l-{$tag}@example.invalid', 1)");
cu_exec('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`) VALUES (?, ?, 1)', 'ii', [$member, $siteA]);

$defA   = (int) NoticeboardBoards::defaultBoardId($mysqli, $siteA);
$defB   = (int) NoticeboardBoards::defaultBoardId($mysqli, $siteB);
$youth  = cu_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `isDefault`, `audience`) VALUES (?, 'Youth', 0, 'members')", 'i', [$siteA]);
$staff  = cu_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `isDefault`, `audience`) VALUES (?, 'Staff only', 0, 'managers')", 'i', [$siteA]);
$combo  = cu_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `kind`, `isDefault`, `audience`) VALUES (?, 'Everything', 'aggregate', 0, 'members')", 'i', [$siteA]);

/** One notice; `$o` overrides the defaults. Returns its number. */
function cu_notice(int $site, ?int $board, string $title, array $o = []): int
{
    $d = ['scheduleType' => 'once', 'eventDate' => null, 'eventTime' => '19:00:00', 'isDraft' => 0, 'isFallback' => 0,
        'isDeleted' => 0, 'showFrom' => null, 'showUntil' => null, 'sharedOut' => 0];
    $o = array_merge($d, $o);
    return cu_exec(
        'INSERT INTO `tblNoticeboardPosters` (`siteID`, `boardID`, `title`, `scheduleType`, `eventDate`, `eventTime`, `isDraft`, `isFallback`, `isDeleted`, `showFrom`, `showUntil`, `sharedOut`) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        'iissssiiissi',
        [$site, $board, $title, $o['scheduleType'], $o['eventDate'], $o['eventTime'], $o['isDraft'], $o['isFallback'], $o['isDeleted'], $o['showFrom'], $o['showUntil'], $o['sharedOut']]
    );
}

echo "\n── A — soonest first, three at most\n";
$n1 = cu_notice($siteA, null, 'Fourth', ['eventDate' => '2026-06-14']);       // default board by NULL
$n2 = cu_notice($siteA, $defA, 'Second', ['eventDate' => '2026-06-12']);
$n3 = cu_notice($siteA, $youth, 'First', ['eventDate' => '2026-06-10', 'eventTime' => '19:00:00']);
$n4 = cu_notice($siteA, $youth, 'Third', ['eventDate' => '2026-06-13']);
$r = NoticeboardComingUp::forMember($mysqli, $member, $siteA, $NOW);
cu_check('A1 three, soonest first', array_column($r, 'title'), ['First', 'Second', 'Third']);
cu_check('A2 each says which board it is on', array_column($r, 'boardName'), ['Youth', 'Noticeboard', 'Youth']);
cu_check('A3 and carries words for when', $r[0]['when'] !== '', true);
cu_check('A4 at most LIMIT', count($r) <= NoticeboardComingUp::LIMIT, true);

echo "\n── B — a board the member may not open\n";
cu_notice($siteA, $staff, 'Managers only', ['eventDate' => '2026-06-10', 'eventTime' => '08:00:00']);
cu_check('B1 not shown to an ordinary member', in_array('Managers only', array_column(NoticeboardComingUp::forMember($mysqli, $member, $siteA, $NOW), 'title'), true), false);

echo "\n── C — ended, draft, removed, not yet, fallback\n";
cu_notice($siteA, $defA, 'Ended', ['eventDate' => '2026-06-01']);
cu_notice($siteA, $defA, 'Draft', ['eventDate' => '2026-06-10', 'eventTime' => '09:30:00', 'isDraft' => 1]);
cu_notice($siteA, $defA, 'Removed', ['eventDate' => '2026-06-10', 'eventTime' => '09:31:00', 'isDeleted' => 1]);
cu_notice($siteA, $defA, 'Not yet', ['eventDate' => '2026-06-10', 'eventTime' => '09:32:00', 'showFrom' => '2026-06-11']);
cu_notice($siteA, $defA, 'Filler', ['eventDate' => '2026-06-10', 'eventTime' => '09:33:00', 'isFallback' => 1]);
// A board with NOTHING else live does show its filler to a reader; the strip must still leave it out.
$quiet = cu_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `isDefault`, `audience`) VALUES (?, 'Quiet', 0, 'members')", 'i', [$siteA]);
cu_notice($siteA, $quiet, 'Filler on a quiet board', ['eventDate' => '2026-06-10', 'eventTime' => '10:00:00', 'isFallback' => 1]);
$titles = array_column(NoticeboardComingUp::forMember($mysqli, $member, $siteA, $NOW), 'title');
cu_check('C0 a filler on a board with nothing else live is not shown', in_array('Filler on a quiet board', $titles, true), false);
foreach (['Ended', 'Draft', 'Removed', 'Not yet', 'Filler'] as $t) {
    cu_check("C {$t} is not shown", in_array($t, $titles, true), false);
}
cu_check('C6 the real ones are untouched', $titles, ['First', 'Second', 'Third']);

echo "\n── D — another organisation\n";
cu_notice($siteB, $defB, 'Other org', ['eventDate' => '2026-06-10', 'eventTime' => '08:30:00']);
cu_notice($siteB, null, 'Other org, no board number', ['eventDate' => '2026-06-10', 'eventTime' => '08:31:00']);
// (The database itself refuses a notice of B on one of A's boards, so that shape cannot be made.)
$titles = array_column(NoticeboardComingUp::forMember($mysqli, $member, $siteA, $NOW), 'title');
cu_check('D1 neither is shown', array_intersect($titles, ['Other org', 'Other org, no board number']), []);
cu_check('D2 asking as the member for the OTHER organisation gives nothing (not a member there)', NoticeboardComingUp::forMember($mysqli, $member, $siteB, $NOW), []);

echo "\n── E — combined board and undated notices\n";
cu_exec('DELETE FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `title` IN (\'Fourth\', \'Third\', \'Second\', \'First\')', 'i', [$siteA]);
cu_notice($siteA, $youth, 'Shared', ['eventDate' => '2026-06-11', 'sharedOut' => 1]);
cu_notice($siteA, $defA, 'No date', ['scheduleType' => 'once', 'eventDate' => null]);
$r = NoticeboardComingUp::forMember($mysqli, $member, $siteA, $NOW);
cu_check('E1 a shared notice appears once, under its own board', [array_column($r, 'title'), array_column($r, 'boardID')], [['Shared'], [$youth]]);
cu_check('E2 never under the combined board', in_array($combo, array_column($r, 'boardID'), true), false);
cu_check('E3 an undated notice is not coming up', in_array('No date', array_column($r, 'title'), true), false);

echo "\n── F — people who should get nothing\n";
cu_check('F1 a person in no organisation', NoticeboardComingUp::forMember($mysqli, $loner, $siteA, $NOW), []);
cu_check('F2 no person', NoticeboardComingUp::forMember($mysqli, 0, $siteA, $NOW), []);
cu_check('F3 no organisation', NoticeboardComingUp::forMember($mysqli, $member, 0, $NOW), []);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
