<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-b4-alerts-fixes-selftest.php
 *
 * Fixes found by the independent check of noticeboard batch B4 (#1257), in the alert sweep, against a real database:
 *   3  a board with more notices than one sweep looks at still has EVERY notice marked and pushed over several sweeps
 *      (newest first; what is already done never crowds out what is not);
 *   5  a notice the upgrade marked as "already announced" while it was scheduled to appear LATER is announced when it appears,
 *      and an ordinary notice is not announced twice;
 *   6  more than five new notices at once: each person is counted only the notices THEY may see (none = no push).
 *
 * Usage: SELFTEST_DB_NAME=selftest_x php tools/noticeboard-b4-alerts-fixes-selftest.php   Refuses, never skips.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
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
$sweepsOf = static function (string $now, int $times): array { $last = []; for ($i = 0; $i < $times; $i++) { $last = al_sweep($now); } return $last; };

/** Opt a member in through the real writer, then set their baseline to a fixed past moment. */
$optIn = static function (int $user, bool $mail, bool $push, mixed $day = null) use ($mysqli, $siteA, $board): void {
    $r = N::saveOne($mysqli, $user, $siteA, $board, $mail, $push, $day);
    al_check("opt-in saved for user {$user}", $r['ok']);
    al_exec("UPDATE `tblNoticeboardAlerts` SET `createdAtUtc` = '2026-05-01 00:00:00', `lastDigestAtUtc` = NULL WHERE `userID` = ? AND `boardID` = ?", 'ii', [$user, $board]);
};


$marked = static function (array $ids) use ($mysqli): int {
    $in = implode(',', array_map('intval', $ids));
    return (int) $mysqli->query("SELECT COUNT(*) AS n FROM `tblNoticeboardPosters` WHERE `posterID` IN ({$in}) AND `alertedAt` IS NOT NULL AND `pushedAt` IS NOT NULL")->fetch_assoc()['n'];
};
al_setting($siteA, N::KEY_MODE, 'B');   // never held overnight, so the clock does not matter
$optIn($mem, true, true);

al_section('3 — more notices than one sweep looks at: all are reached, newest first');
N::$rowLimit = 3;
$old = [];
for ($i = 1; $i <= 5; $i++) {
    $old[] = al_notice($siteA, $board, "Done {$i}", $future);
}
al_exec("UPDATE `tblNoticeboardPosters` SET `alertedAt` = '2026-05-01 00:00:00', `pushedAt` = '2026-05-01 00:00:00' WHERE `posterID` IN (" . implode(',', $old) . ')');
$new = [];
for ($i = 1; $i <= 8; $i++) {
    $new[] = al_notice($siteA, $board, "Fresh {$i}", $future);
}
al_sweep('2026-06-08 12:00:00');
al_check('the first sweep reaches the NEWEST three of the eight unmarked ones', $marked($new), 3);
al_check('...and it is the newest', $marked(array_slice($new, -3)), 3);
al_sweep('2026-06-08 12:05:00');
al_sweep('2026-06-08 12:10:00');
al_check('after three sweeps every one of the eight is marked and pushed', $marked($new), 8);
$r = al_sweep('2026-06-08 12:15:00');
al_check('a further sweep has nothing left to push', count($r['pushes']), 0);
N::$rowLimit = 500;

al_section('5 — a notice marked by the upgrade before its show-from day is announced when it appears');
al_exec('DELETE FROM `tblNoticeboardPosters` WHERE `siteID` = ?', 'i', [$siteA]);
$sched = al_notice($siteA, $board, 'Scheduled later', $future);
al_exec("UPDATE `tblNoticeboardPosters` SET `showFrom` = '2026-06-20', `alertedAt` = '2026-05-01 00:00:00', `pushedAt` = '2026-05-01 00:00:00' WHERE `posterID` = ?", 'i', [$sched]);
$r = al_sweep('2026-06-10 12:00:00');
al_check('before its day: not live, nothing is sent', count($r['pushes']), 0);
$r = al_sweep('2026-06-20 12:00:00');
al_check('on its day: one push, with its title', [count($r['pushes']), $r['pushes'][0]['payload']['title'] ?? ''], [1, 'Scheduled later']);
$r = al_sweep('2026-06-20 12:05:00');
al_check('...and only once', count($r['pushes']), 0);
$plain = al_notice($siteA, $board, 'Shown from today', $future);
al_exec("UPDATE `tblNoticeboardPosters` SET `showFrom` = '2026-06-21' WHERE `posterID` = ?", 'i', [$plain]);
$r = al_sweep('2026-06-21 12:00:00');
al_check('an ordinary notice first seen on its show-from day is pushed once', count($r['pushes']), 1);
$r = al_sweep('2026-06-21 12:05:00');
al_check('...and NOT announced a second time (its mark is not older than its day)', count($r['pushes']), 0);

al_section('6 — more than five at once: each person is told only what they may see');
al_exec('DELETE FROM `tblNoticeboardPosters` WHERE `siteID` = ?', 'i', [$siteA]);
$optIn($memB, true, true);
al_exec("INSERT INTO `tblEvents` (`siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `timezone`, `isAllDay`, `status`, `isPublic`, `isDeleted`) VALUES (?, ?, ?, '2030-06-01 19:00:00', '2030-06-01 21:00:00', 'Europe/London', 0, 'published', 0, 1)", 'iss', [$siteA, "Hidden {$tag}", "hid-{$tag}"]);
$hiddenEvent = (int) $mysqli->insert_id;
al_check('premise: a removed event is not visible to an ordinary member', Portal\Core\NoticeboardEvents::mayViewEvent($mysqli, $memB, $siteA, $hiddenEvent), false);
$ids = [];
for ($i = 1; $i <= 7; $i++) {
    $ids[] = al_notice($siteA, $board, "Many {$i}", $future);
}
// two of the seven are built from the hidden event: BOTH members cannot see them (so each sees five), and neither gets a "7 new notices".
al_exec('UPDATE `tblNoticeboardPosters` SET `eventID` = ? WHERE `posterID` IN (?, ?)', 'iii', [$hiddenEvent, $ids[0], $ids[1]]);
$r = al_sweep('2026-06-22 12:00:00');
$titles = array_map(static fn (array $p): string => (string) ($p['payload']['title'] ?? ''), $r['pushes']);
al_check('nobody is told "7 new notices": a count says only what they can see', array_values(array_filter($titles, static fn (string $t): bool => str_contains($t, 'new notices'))), []);
al_check('the five visible notices are pushed one by one, and the two hidden ones not at all', count($r['pushes']), 5);
al_check('...no hidden notice title was sent', array_values(array_filter($titles, static fn (string $t): bool => $t === 'Many 1' || $t === 'Many 2')), []);

al_exec('DELETE FROM `tblNoticeboardPosters` WHERE `siteID` = ?', 'i', [$siteA]);
$ids = [];
for ($i = 1; $i <= 7; $i++) {
    $ids[] = al_notice($siteA, $board, "Lots {$i}", $future);
}
$r = al_sweep('2026-06-23 12:00:00');
al_check('seven visible notices go as ONE message that says seven, to both people', [count($r['pushes']), $r['pushes'][0]['payload']['title'] ?? '', count($r['pushes'][0]['only'] ?? [])], [1, '7 new notices on Noticeboard', 2]);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
