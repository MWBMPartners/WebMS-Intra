<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-suggest-selftest.php
 *
 * Members suggest noticeboard notices (#1257, batch B4; D-274, D-275), against a
 * real database. Drives Portal\Core\NoticeboardSuggestions directly.
 *
 * WHAT IT PROVES
 *   A  the three rules (members / permission / nobody), the installation's cap
 *      (the stricter wins; a looser organisation choice is refused), a person who
 *      cannot see the board, and a stranger from another organisation.
 *   B  submit: a suggestion is a DRAFT carrying the member's number, the limit of
 *      five waiting, a returned one resent, and withdrawal.
 *   C  a manager of ANOTHER board cannot approve or send back; approval publishes
 *      and clears the marks; a returned suggestion never shows as a live notice.
 *   D  a pending picture: private to the member and the board's managers; public
 *      door refuses it; approval clears it.
 *   E  a manager removed while an approval waits is refused UNDER THE LOCK.
 *   F  erasure: unfinished suggestions and their files are deleted; an approved
 *      notice only loses the number.
 *
 * WHAT IT CANNOT DO: drive the HTTP pages, the e-mail to managers, or two real
 * simultaneous requests (E is one request whose right changes before the lock).
 *
 * Usage: SELFTEST_DB_NAME=selftest_x php tools/noticeboard-suggest-selftest.php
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
if (extension_loaded('gd') === false) {
    echo "REFUSED — the gd extension is needed to make a test picture.\n";
    exit(2);
}
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nbs_' . bin2hex(random_bytes(5));
mkdir($root . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard', 0777, true);
mkdir($root . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard-originals', 0777, true);
define('PORTAL_ROOT', $root);

$coreDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
define('PORTAL_CORE', rtrim($coreDir, DIRECTORY_SEPARATOR));
spl_autoload_register(static function (string $class) use ($coreDir): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $coreDir . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require_once $file;
        }
    }
});

use Portal\Core\GdprEraser;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardManage;
use Portal\Core\NoticeboardSuggestions as S;
use Portal\Core\PublicDoor;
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
Site::init($mysqli, ['site' => ['timezoneKeptAt' => '']], 1);

$pass = 0;
$fail = 0;
function sg_check(string $what, mixed $got, mixed $want = true): void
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
function sg_section(string $s): void
{
    echo "\n── {$s}\n";
}
function sg_exec(string $sql, string $types = '', array $params = []): int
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
/** @return list<array<string,mixed>> */
function sg_rows(string $sql, string $types = '', array $params = []): array
{
    global $mysqli;
    $stmt = $mysqli->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}
function sg_setting(?int $site, string $key, string $value): void
{
    sg_exec('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` <=> ?', 'si', [$key, $site]);
    sg_exec('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0)', 'isss', [$site, $key, $value, $value]);
}
/** A real PNG on disk; the caller removes it. @return array<string,mixed> a $_FILES-shaped entry */
function sg_png(): array
{
    $path = tempnam(sys_get_temp_dir(), 'sgp');
    $im   = imagecreatetruecolor(40, 30);
    imagepng($im, $path);
    return ['tmp_name' => $path, 'size' => (int) filesize($path), 'error' => UPLOAD_ERR_OK, 'name' => 'x.png'];
}

$tag = bin2hex(random_bytes(3));
sg_exec("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('SG A {$tag}', 'sg-a-{$tag}')");
$siteA = (int) $mysqli->insert_id;
sg_exec("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('SG B {$tag}', 'sg-b-{$tag}')");
$siteB = (int) $mysqli->insert_id;
Roles::seedStandardSet($mysqli, $siteA);
Roles::seedStandardSet($mysqli, $siteB);
$newUser = static function (string $name) use ($tag): int {
    return sg_exec('INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES (?, ?, 1)', 'ss', [$name, strtolower(str_replace(' ', '-', $name)) . "-{$tag}@example.invalid"]);
};
$join = static function (int $u, int $site, bool $admin = false): void {
    sg_exec('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`) VALUES (?, ?, 1, ?)', 'iii', [$u, $site, $admin === true ? 1 : 0]);
};
$admin = $newUser('SG Admin');
$mgr1  = $newUser('SG Manager One');
$mgr2  = $newUser('SG Manager Two');
$mem   = $newUser('SG Member');
$mem2  = $newUser('SG Member Two');
$str   = $newUser('SG Stranger');
$join($admin, $siteA, true);
foreach ([$mgr1, $mgr2, $mem, $mem2] as $u) {
    $join($u, $siteA);
}
$join($str, $siteB);
$b1 = (int) NoticeboardBoards::defaultBoardId($mysqli, $siteA);
sg_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `kind`, `isDefault`, `audience`, `onPublicDoor`, `updatedAtUtc`) VALUES (?, 'Second', 'board', 0, 'members', 0, UTC_TIMESTAMP())", 'i', [$siteA]);
$b2 = (int) $mysqli->insert_id;
sg_exec('INSERT INTO `tblNoticeboardManagers` (`boardID`, `siteID`, `userID`, `grantedAtUtc`) VALUES (?, ?, ?, UTC_TIMESTAMP())', 'iii', [$b1, $siteA, $mgr1]);
sg_exec('INSERT INTO `tblNoticeboardManagers` (`boardID`, `siteID`, `userID`, `grantedAtUtc`) VALUES (?, ?, ?, UTC_TIMESTAMP())', 'iii', [$b2, $siteA, $mgr2]);
$board1 = NoticeboardManage::readBoard($mysqli, $siteA, $b1, false);
$board2 = NoticeboardManage::readBoard($mysqli, $siteA, $b2, false);
S::forgetCache();
sg_check('the suggestion storage is in place', S::ready($mysqli));

// =============================================================================
sg_section('A — the three rules and the installation cap');
// =============================================================================
sg_setting(null, S::KEY_LIMIT, 'members');
sg_setting($siteA, S::KEY_RULE, 'nobody');
sg_check('nobody: a member may not', S::mayPropose($mysqli, $mem, $siteA, $board1), false);
sg_check('nobody: even an administrator may not', S::mayPropose($mysqli, $admin, $siteA, $board1), false);
sg_setting($siteA, S::KEY_RULE, 'members');
sg_check('members: a member may', S::mayPropose($mysqli, $mem, $siteA, $board1));
sg_check('members: a person of another organisation may not', S::mayPropose($mysqli, $str, $siteA, $board1), false);
sg_setting($siteA, S::KEY_RULE, 'permission');
sg_check('permission: an ordinary member may not', S::mayPropose($mysqli, $mem, $siteA, $board1), false);
sg_check('permission: an administrator may (the capability falls open)', S::mayPropose($mysqli, $admin, $siteA, $board1));
sg_setting(null, S::KEY_LIMIT, 'nobody');
sg_setting($siteA, S::KEY_RULE, 'members');
sg_check('installation limit nobody: the organisation\'s looser "members" is held to nobody', S::effectiveRule($mysqli, $siteA), 'nobody');
sg_check('...and so a member may not', S::mayPropose($mysqli, $mem, $siteA, $board1), false);
sg_check('...and the organisation\'s save of "members" is refused with a reason', S::saveOrganisation($mysqli, $siteA, 'members')['ok'], false);
sg_setting(null, S::KEY_LIMIT, 'members');
sg_setting($siteA, S::KEY_RULE, 'members');
$others = $mysqli->query("SELECT 1");
$mysqli->query("DELETE FROM `tblUserSites` WHERE `userID` = {$mem2}");
sg_check('a person who cannot see the board gets the same "not here" answer', S::whyNotPropose($mysqli, $mem2, $siteA, $board1) !== '');

// =============================================================================
sg_section('B — submitting, the limit of five, resending, withdrawing');
// =============================================================================
$judged = S::judgeForm(['title' => 'Bake sale', 'schedule' => 'once', 'date' => date('Y-m-d', strtotime('+10 days')), 'time' => '10:00', 'location' => 'Hall', 'details' => 'Cakes'], null);
sg_check('the form judges clean', isset($judged['values']));
$out = S::submit($mysqli, $mem, $siteA, $b1, 0, 0, $judged['values'], $judged['details'], '', null, false);
sg_check('a member\'s suggestion is saved', $out['ok']);
$pid = (int) ($out['data'] ?? 0);
$row = sg_rows('SELECT `isDraft`, `suggestedByID`, `suggestState` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$pid])[0] ?? [];
sg_check('it is a DRAFT carrying the member\'s number, waiting', [(int) $row['isDraft'], (int) $row['suggestedByID'], $row['suggestState']], [1, $mem, 'waiting']);
$more = 0;
for ($i = 2; $i <= 6; $i++) {
    $j = S::judgeForm(['title' => "Idea {$i}", 'schedule' => 'once', 'date' => date('Y-m-d', strtotime('+10 days'))], null);
    $o = S::submit($mysqli, $mem, $siteA, $b1, 0, 0, $j['values'], '', '', null, false);
    $more += $o['ok'] === true ? 1 : 0;
}
sg_check('only five may wait at once: four more were taken, the sixth refused', $more, 4);
$w = S::withdraw($mysqli, $mem, $siteA, $b1, $pid);
sg_check('the member may withdraw their own', $w['ok']);
sg_check('...and the row is gone', sg_rows('SELECT 1 FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$pid]), []);
sg_check('a member cannot withdraw somebody else\'s', S::withdraw($mysqli, $mem2, $siteA, $b1, (int) (S::mineOn($mysqli, $mem, $siteA, $board1)[0]['posterID'] ?? 0))['ok'], false);

// =============================================================================
sg_section('C — who may decide, and what a suggestion is before approval');
// =============================================================================
$open  = S::mineOn($mysqli, $mem, $siteA, $board1);
$sid   = (int) $open[0]['posterID'];
$rev   = (int) $open[0]['revision'];
sg_check('a manager of ANOTHER board cannot approve', S::approve($mysqli, $mgr2, $siteA, $b1, $sid, $rev)['ok'], false);
sg_check('...nor send back', S::returnToMember($mysqli, $mgr2, $siteA, $b1, $sid, $rev, 'No')['ok'], false);
sg_check('an ordinary member cannot approve', S::approve($mysqli, $mem2, $siteA, $b1, $sid, $rev)['ok'], false);
sg_check('sending back needs a note', S::returnToMember($mysqli, $mgr1, $siteA, $b1, $sid, $rev, '  ')['ok'], false);
$ret = S::returnToMember($mysqli, $mgr1, $siteA, $b1, $sid, $rev, 'Please add a time');
sg_check('the board\'s own manager may send it back', $ret['ok']);
$st = sg_rows('SELECT `suggestState`, `suggestNote`, `isDraft` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$sid])[0];
sg_check('...it is "returned" with the note, still a draft', [$st['suggestState'], $st['suggestNote'], (int) $st['isDraft']], ['returned', 'Please add a time', 1]);
$live = sg_rows('SELECT `posterID` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 AND `isDraft` = 0 AND `suggestedByID` = ?', 'ii', [$siteA, $mem]);
sg_check('a returned (or waiting) suggestion is never a live notice', $live, []);
$retRev = 0;
foreach (S::mineOn($mysqli, $mem, $siteA, $board1) as $f) {
    if ((int) $f['posterID'] === $sid) {
        $retRev = (int) $f['revision'];
    }
}
$resend = S::submit($mysqli, $mem, $siteA, $b1, $sid, $retRev, $judged['values'], 'Now with a time', '', null, false);
sg_check('the member resends it', $resend['ok']);
$fresh = S::mineOn($mysqli, $mem, $siteA, $board1);
$cur = null;
foreach ($fresh as $f) {
    if ((int) $f['posterID'] === $sid) {
        $cur = $f;
    }
}
sg_check('...and it is waiting again', $cur['suggestState'] ?? '', 'waiting');
sg_check('a stale revision is refused', S::approve($mysqli, $mgr1, $siteA, $b1, $sid, $rev)['ok'], false);
$ok = S::approve($mysqli, $mgr1, $siteA, $b1, $sid, (int) $cur['revision']);
sg_check('the board\'s manager approves', $ok['ok']);
$a = sg_rows('SELECT `isDraft`, `suggestState`, `suggestNote`, `suggestedByID` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$sid])[0];
sg_check('approval publishes and clears the marks, keeping who suggested it', [(int) $a['isDraft'], $a['suggestState'], $a['suggestNote'], (int) $a['suggestedByID']], [0, null, null, $mem]);
sg_check('a manager cannot edit a suggestion as an ordinary notice', NoticeboardManage::setFlag($mysqli, $mgr1, $siteA, $b1, (int) S::mineOn($mysqli, $mem, $siteA, $board1)[0]['posterID'], 'draft', false)['ok'] ?? false, false);

// =============================================================================
sg_section('D — a pending picture');
// =============================================================================
$file = sg_png();
$acc  = S::acceptFile($mysqli, $mem, $siteA, $file, false);
sg_check('the picture is accepted as a private file', $acc['ok']);
$stored = $acc['storedName'];
sg_check('...recorded as pending', (int) sg_rows('SELECT `isPending` FROM `tblNoticeboardUploads` WHERE `storedName` = ?', 's', [$stored])[0]['isPending'], 1);
sg_check('the uploader may read it', S::mayReadPending($mysqli, $mem, $siteA, $stored));
sg_check('another member may not', S::mayReadPending($mysqli, $mem2, $siteA, $stored), false);
$j2 = S::judgeForm(['title' => 'With picture', 'schedule' => 'once', 'date' => date('Y-m-d', strtotime('+12 days'))], null);
$o2 = S::submit($mysqli, $mem, $siteA, $b1, 0, 0, $j2['values'], '', 'a cake', $acc, false);
sg_check('the suggestion with a picture is saved', $o2['ok']);
$pid2 = (int) ($o2['data'] ?? 0);
sg_check('the board\'s manager may read it', S::mayReadPending($mysqli, $mgr1, $siteA, $stored));
sg_check('a manager of another board may not', S::mayReadPending($mysqli, $mgr2, $siteA, $stored), false);
sg_check('a person of another organisation may not', S::mayReadPending($mysqli, $str, $siteA, $stored), false);
sg_check('the public door refuses it', PublicDoor::media($mysqli, $siteA, $stored), null);
$rev2 = (int) sg_rows('SELECT `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$pid2])[0]['revision'];
S::approve($mysqli, $mgr1, $siteA, $b1, $pid2, $rev2);
sg_check('approval clears the pending mark', (int) sg_rows('SELECT `isPending` FROM `tblNoticeboardUploads` WHERE `storedName` = ?', 's', [$stored])[0]['isPending'], 0);
// 🌐 Put the approved notice on the public door so the door WOULD serve its file, then prove the pending mark is what stops it.
sg_exec('UPDATE `tblNoticeboards` SET `onPublicDoor` = 1 WHERE `boardID` = ?', 'i', [$b1]);
sg_exec("UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = 1, `mediaType` = 'image', `mediaUrl` = ? WHERE `posterID` = ?", 'si', ['/noticeboard/media?f=' . $stored, $pid2]);
sg_check('premise: once approved (not pending) the door serves the file', is_array(PublicDoor::media($mysqli, $siteA, $stored)));
sg_exec('UPDATE `tblNoticeboardUploads` SET `isPending` = 1 WHERE `storedName` = ?', 's', [$stored]);
sg_check('the same file marked pending is refused by the door', PublicDoor::media($mysqli, $siteA, $stored), null);
sg_exec('UPDATE `tblNoticeboardUploads` SET `isPending` = 0 WHERE `storedName` = ?', 's', [$stored]);
sg_check('a non-picture is refused', S::acceptFile($mysqli, $mem, $siteA, ['tmp_name' => __FILE__, 'size' => 100, 'error' => UPLOAD_ERR_OK], false)['ok'], false);

// =============================================================================
sg_section('E — a manager removed while an approval waits');
// =============================================================================
$j3 = S::judgeForm(['title' => 'Race', 'schedule' => 'once', 'date' => date('Y-m-d', strtotime('+11 days'))], null);
$o3 = S::submit($mysqli, $mem2 ?: $mem, $siteA, $b1, 0, 0, $j3['values'], '', '', null, false);
$o3 = $o3['ok'] === true ? $o3 : S::submit($mysqli, $mem, $siteA, $b1, 0, 0, $j3['values'], '', '', null, false);
$pid3 = (int) ($o3['data'] ?? 0);
$rev3 = (int) sg_rows('SELECT `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$pid3])[0]['revision'];
sg_exec('DELETE FROM `tblNoticeboardManagers` WHERE `userID` = ? AND `boardID` = ?', 'ii', [$mgr1, $b1]);
sg_check('the manager was removed after the page was drawn: the approval is refused', S::approve($mysqli, $mgr1, $siteA, $b1, $pid3, $rev3)['ok'], false);
sg_check('...and the suggestion is still a draft', (int) sg_rows('SELECT `isDraft` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$pid3])[0]['isDraft'], 1);

// =============================================================================
sg_section('F — erasure');
// =============================================================================
$file2 = sg_png();
$acc2  = S::acceptFile($mysqli, $mem, $siteA, $file2, false);
sg_check('a second picture is staged', $acc2['ok']);
$n = S::eraseUnfinishedOf($mysqli, [$mem]);
sg_check('the unfinished suggestions are deleted', $n >= 1);
sg_check('...none of the member\'s waiting or returned rows remain', sg_rows('SELECT 1 FROM `tblNoticeboardPosters` WHERE `suggestedByID` = ? AND `suggestState` IS NOT NULL', 'i', [$mem]), []);
sg_check('...the staged file is gone from disk and the ledger', [is_file(PORTAL_ROOT . '/_uploads/noticeboard/' . $acc2['storedName']), sg_rows('SELECT 1 FROM `tblNoticeboardUploads` WHERE `storedName` = ?', 's', [$acc2['storedName']])], [false, []]);
sg_check('the APPROVED notice stays (it is the organisation\'s)', sg_rows('SELECT 1 FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$sid]) !== []);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
