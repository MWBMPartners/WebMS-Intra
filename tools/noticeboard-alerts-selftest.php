<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-alerts-selftest.php
 *
 * Opt-in noticeboard alerts (#1257, batch B4; D-275), against a real database.
 * Drives Portal\Core\NoticeboardAlerts::sweep() with a fixed "now" and stand-ins
 * for the push and the e-mail, so nothing is sent anywhere.
 *
 * WHAT IT PROVES
 *   A  no opt-in row = nothing sent; a notice is still marked as first seen live.
 *   B  one push per notice, once; a member who may not see the board is told nothing.
 *   C  quiet hours (21:00 to 08:00) on the ORGANISATION's clock in modes A and C,
 *      including the morning the clocks go forward; mode B is never held.
 *   D  the weekly e-mail goes once a week, only when something is new, and only to
 *      opted-in members; the push carries the notice's title and nothing else.
 *   E  the three modes pick their own round-up moment; mode C uses each member's day.
 *   F  a draft, a suggestion and an ended notice are never alerted.
 *
 * WHAT IT CANNOT DO: send a real push or e-mail, or run the scheduled job over HTTP.
 *
 * Usage: SELFTEST_DB_NAME=selftest_x php tools/noticeboard-alerts-selftest.php
 * Refuses, never skips.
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
define('PORTAL_CORE', rtrim($coreDir, DIRECTORY_SEPARATOR));
define('PORTAL_ROOT', sys_get_temp_dir());
spl_autoload_register(static function (string $class) use ($coreDir): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $coreDir . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require_once $file;
        }
    }
});

use Portal\Core\NoticeboardAlerts as N;
use Portal\Core\NoticeboardBoards;
use Portal\Core\Roles;
use Portal\Core\Site;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$mysqli->set_charset('utf8mb4');
Site::init($mysqli, ['site' => ['timezoneKeptAt' => Site::ZONE_MARK_VALUE]], 1);

$pass = 0;
$fail = 0;
function al_check(string $what, mixed $got, mixed $want = true): void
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
function al_section(string $s): void
{
    echo "\n── {$s}\n";
}
function al_exec(string $sql, string $types = '', array $params = []): int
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
function al_setting(?int $site, string $key, string $value): void
{
    al_exec('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` <=> ?', 'si', [$key, $site]);
    al_exec('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0)', 'isss', [$site, $key, $value, $value]);
}
function al_at(string $utc): DateTimeImmutable
{
    return new DateTimeImmutable($utc, new DateTimeZone('UTC'));
}
/** Run one sweep with stand-ins; @return array{counts:array<string,int>, mails:list<array<string,mixed>>, pushes:list<array<string,mixed>>} */
function al_sweep(string $nowUtc): array
{
    global $mysqli;
    $mails = [];
    $pushes = [];
    $counts = N::sweep(
        $mysqli,
        al_at($nowUtc),
        static function (string $to, string $subject, string $body, array $options) use (&$mails): void {
            $mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'options' => $options];
        },
        static function (int $site, string $channel, array $payload, int $ttl, string $urgency, string $topic, mixed $key, array $only) use (&$pushes): array {
            $pushes[] = ['site' => $site, 'payload' => $payload, 'only' => $only];
            return ['sent' => count($only)];
        }
    );
    return ['counts' => $counts, 'mails' => $mails, 'pushes' => $pushes];
}
function al_notice(int $site, int $board, string $title, string $date, int $draft = 0, ?string $suggest = null): int
{
    return al_exec(
        "INSERT INTO `tblNoticeboardPosters` (`siteID`, `boardID`, `title`, `category`, `scheduleType`, `eventDate`, `isDraft`, `suggestState`) VALUES (?, ?, ?, 'Events', 'once', ?, ?, ?)",
        'iissis',
        [$site, $board, $title, $date, $draft, $suggest]
    );
}

$tag = bin2hex(random_bytes(3));
al_exec("INSERT INTO `tblSites` (`siteName`, `siteKey`, `timezone`) VALUES ('AL A {$tag}', 'al-a-{$tag}', 'Europe/London')");
$siteA = (int) $mysqli->insert_id;
al_exec("INSERT INTO `tblSites` (`siteName`, `siteKey`, `timezone`) VALUES ('AL B {$tag}', 'al-b-{$tag}', 'Europe/London')");
$siteB = (int) $mysqli->insert_id;
Roles::seedStandardSet($mysqli, $siteA);
$newUser = static function (string $name) use ($tag): int {
    return al_exec('INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES (?, ?, 1)', 'ss', [$name, strtolower(str_replace(' ', '-', $name)) . "-{$tag}@example.invalid"]);
};
$join = static function (int $u, int $site): void {
    al_exec('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`) VALUES (?, ?, 1)', 'ii', [$u, $site]);
};
$mem  = $newUser('AL Member');
$memB = $newUser('AL Member Two');
$out  = $newUser('AL Outsider');
$join($mem, $siteA);
$join($memB, $siteA);
$join($out, $siteB);
$board = (int) NoticeboardBoards::defaultBoardId($mysqli, $siteA);
al_check('the alert storage is in place', N::ready($mysqli));
$future = '2026-12-31';

/** Opt a member in through the real writer, then set their baseline to a fixed past moment. */
$optIn = static function (int $user, bool $mail, bool $push, mixed $day = null) use ($mysqli, $siteA, $board): void {
    $r = N::saveOne($mysqli, $user, $siteA, $board, $mail, $push, $day);
    al_check("opt-in saved for user {$user}", $r['ok']);
    al_exec("UPDATE `tblNoticeboardAlerts` SET `createdAtUtc` = '2026-05-01 00:00:00', `lastDigestAtUtc` = NULL WHERE `userID` = ? AND `boardID` = ?", 'ii', [$user, $board]);
};

// =============================================================================
al_section('A — no opt-in row, nothing is sent');
// =============================================================================
al_setting($siteA, N::KEY_MODE, 'A');
$n1 = al_notice($siteA, $board, 'Quiz night', $future);
$r = al_sweep('2026-06-08 08:00:00');
al_check('nobody opted in: no push and no e-mail', [count($r['pushes']), count($r['mails'])], [0, 0]);
al_check('...but the notice is marked as first seen live', (int) $r['counts']['marked'], 1);
al_check('...and counted as pushed so it is not announced later to someone who joins', $r['counts']['pushed'], 1);

// =============================================================================
al_section('B — one push per notice, only to those who may see the board');
// =============================================================================
$optIn($mem, true, true);
$n2 = al_notice($siteA, $board, 'Harvest supper', $future);
$r = al_sweep('2026-06-08 12:00:00');
al_check('one push, to the opted-in member only', [count($r['pushes']), $r['pushes'][0]['only'] ?? []], [1, [$mem]]);
al_check('...it carries the title and nothing else of the notice', [$r['pushes'][0]['payload']['title'] ?? '', $r['pushes'][0]['payload']['body'] ?? 'x'], ['Harvest supper', '']);
$r = al_sweep('2026-06-08 12:05:00');
al_check('a second sweep sends no second push for the same notice', count($r['pushes']), 0);
// a member who could see the board when they opted in, but may not now, is told nothing (asked at SEND time)
$optIn($memB, true, true);
al_exec("UPDATE `tblNoticeboards` SET `audience` = 'managers' WHERE `boardID` = ?", 'i', [$board]);
$n3 = al_notice($siteA, $board, 'Closed door', $future);
$r = al_sweep('2026-06-08 12:10:00');
al_check('the board is now managers-only: nobody opted in is pushed', count($r['pushes']), 0);
al_check('...and no e-mail goes to somebody who may not see the board', count($r['mails']), 0);
al_exec("UPDATE `tblNoticeboards` SET `audience` = 'members' WHERE `boardID` = ?", 'i', [$board]);

// =============================================================================
al_section('C — quiet hours follow the ORGANISATION\'s clock');
// =============================================================================
$q1 = al_notice($siteA, $board, 'Night one', $future);
$r = al_sweep('2026-06-06 22:00:00');   // 23:00 BST: quiet
al_check('23:00 local in mode A: the push is held', [count($r['pushes']), $r['counts']['pushHeld'] >= 1], [0, true]);
$r = al_sweep('2026-06-07 06:30:00');   // 07:30 BST: still quiet
al_check('07:30 local: still held', count($r['pushes']), 0);
$r = al_sweep('2026-06-07 07:30:00');   // 08:30 BST: open
al_check('08:30 local: the held push goes, once', count($r['pushes']), 1);
// the morning the clocks go forward (29 March 2026, London): 07:30 UTC is 08:30 BST, not 07:30
$c1 = al_notice($siteA, $board, 'Clock change', $future);
$r = al_sweep('2026-03-29 07:30:00');
al_check('07:30 UTC on the clock-change morning is 08:30 BST: NOT quiet, the push goes', count($r['pushes']), 1);
$c2 = al_notice($siteA, $board, 'Day before', $future);
$r = al_sweep('2026-03-28 07:30:00');
al_check('07:30 UTC the day before is 07:30 GMT: quiet, held', [count($r['pushes']), $r['counts']['pushHeld'] >= 1], [0, true]);
al_setting($siteA, N::KEY_MODE, 'B');
$r = al_sweep('2026-06-06 22:00:00');
al_check('mode B is never held: the held push goes at 23:00 local', count($r['pushes']) >= 1, true);
al_setting($siteA, N::KEY_MODE, 'A');

// =============================================================================
al_section('D — the weekly e-mail');
// =============================================================================
al_exec("DELETE FROM `tblNoticeboardPosters` WHERE `siteID` = ?", 'i', [$siteA]);
// the baseline sits just after the previous Monday round-up, so the 8 June one is the next that falls due
al_exec("UPDATE `tblNoticeboardAlerts` SET `createdAtUtc` = '2026-06-02 00:00:00', `lastDigestAtUtc` = NULL WHERE `boardID` = ?", 'i', [$board]);
al_exec('UPDATE `tblNoticeboardAlerts` SET `weeklyEmail` = 0 WHERE `userID` = ?', 'i', [$memB]);
al_notice($siteA, $board, 'Fresh one', $future);
$r = al_sweep('2026-06-08 05:00:00');   // Monday 06:00 BST: before 07:00
al_check('before Monday 07:00 local: no e-mail yet', count($r['mails']), 0);
$r = al_sweep('2026-06-08 07:00:00');   // 08:00 BST
al_check('after Monday 07:00 local: one e-mail, to the opted-in member only', [count($r['mails']), $r['mails'][0]['to'] ?? ''], [1, strtolower('al-member') . "-{$tag}@example.invalid"]);
al_check('...as plain text for the mail service', $r['mails'][0]['options']['bodyIsText'] ?? false);
al_check('...and it lists the new notice', str_contains((string) ($r['mails'][0]['body'] ?? ''), 'Fresh one'));
al_notice($siteA, $board, 'Later one', $future);
$r = al_sweep('2026-06-10 09:00:00');
al_check('a new notice mid-week does not send a second e-mail inside the week', count($r['mails']), 0);
$r = al_sweep('2026-06-15 07:00:00');
al_check('the next Monday round-up goes, because something is new', count($r['mails']), 1);
$r = al_sweep('2026-06-22 07:00:00');
al_check('a Monday with nothing new sends nothing', count($r['mails']), 0);

// =============================================================================
al_section('E — the three modes');
// =============================================================================
al_setting($siteA, N::KEY_MODE, 'B');
al_exec("UPDATE `tblNoticeboardAlerts` SET `lastDigestAtUtc` = NULL, `createdAtUtc` = '2026-06-20 00:00:00' WHERE `userID` = ?", 'i', [$mem]);
al_notice($siteA, $board, 'Friday notice', $future);
$r = al_sweep('2026-06-26 13:00:00');   // Friday 14:00 BST, before 15:00
al_check('mode B: Friday before 15:00 local: no e-mail', count($r['mails']), 0);
$r = al_sweep('2026-06-26 14:30:00');   // 15:30 BST
al_check('mode B: Friday after 15:00 local: the e-mail goes', count($r['mails']), 1);
al_setting($siteA, N::KEY_MODE, 'C');
al_exec("UPDATE `tblNoticeboardAlerts` SET `roundupDay` = 3, `lastDigestAtUtc` = NULL, `createdAtUtc` = '2026-07-02 00:00:00' WHERE `userID` = ?", 'i', [$mem]);
al_notice($siteA, $board, 'Wednesday notice', $future);
$r = al_sweep('2026-07-06 08:00:00');   // a Monday
al_check('mode C: a member who chose Wednesday gets nothing on Monday', count($r['mails']), 0);
$r = al_sweep('2026-07-08 08:00:00');   // Wednesday 09:00 BST
al_check('mode C: ...and gets the round-up on Wednesday', count($r['mails']), 1);
al_setting($siteA, N::KEY_MODE, 'A');

// =============================================================================
al_section('F — what is never alerted');
// =============================================================================
al_exec("DELETE FROM `tblNoticeboardPosters` WHERE `siteID` = ?", 'i', [$siteA]);
$d = al_notice($siteA, $board, 'A draft', $future, 1);
$s = al_notice($siteA, $board, 'A suggestion', $future, 1, 'waiting');
$e = al_notice($siteA, $board, 'Ended', '2026-01-01');
$r = al_sweep('2026-07-08 12:00:00');
al_check('a draft, a suggestion and an ended notice are not marked, pushed or mailed', [$r['counts']['marked'], count($r['pushes']), count($r['mails'])], [0, 0, 0]);
$marks = $mysqli->query('SELECT COUNT(*) AS n FROM `tblNoticeboardPosters` WHERE `siteID` = ' . $siteA . ' AND (`alertedAt` IS NOT NULL OR `pushedAt` IS NOT NULL)')->fetch_assoc();
al_check('...and none carries an alerted or pushed mark', (int) $marks['n'], 0);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
