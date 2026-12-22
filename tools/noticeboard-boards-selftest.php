<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-boards-selftest.php
 *
 * Noticeboards: boards, their managers, and who sees what (#1257, D-268),
 * against a real database. Drives Portal\Core\NoticeboardBoards directly.
 *
 * WHAT IT PROVES
 *   A  the storage: ready(), one default board per organisation, made on first
 *      use where missing, and never two (the unique key is the backstop).
 *   B  boardFor(): a missing name is the default; another organisation's
 *      board, an archived one and every malformed value are the SAME null.
 *   C  who may manage: an administrator, a holder of `noticeboard.manage`, a
 *      person named for THIS board; and NOT one named for another board, one
 *      whose membership or account is switched off, a stranger, or a board's
 *      manager asked about boards in general (D-268: managers cannot choose
 *      managers).
 *   D  who may see: members / managers / chosen roles.
 *   E  boardWhere(): notices of two boards and of two organisations stay apart,
 *      and a notice with no board number reads as the default board's.
 *   F  aggregateWhere() and readerWhere(): the combined board's rule.
 *   G  boardForWrite() and judge() with a board's own categories.
 *
 * WHAT IT CANNOT DO: it does not drive the HTTP handlers (that is section L of
 * tools/noticeboard-save-selftest.php) nor the board's JavaScript.
 *
 * Usage: SELFTEST_DB_NAME=selftest_nbboards SELFTEST_DB_PASS=... php tools/noticeboard-boards-selftest.php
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

use Portal\Core\Capabilities;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardFoyer;
use Portal\Core\NoticeboardManage;
use Portal\Core\NoticeboardPosters;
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
function nb_check(string $what, mixed $got, mixed $want = true): void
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
function nb_section(string $s): void
{
    echo "\n── {$s}\n";
}
function nb_exec(string $sql, string $types = '', array $params = []): int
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
function nb_rows(string $sql, string $types = '', array $params = []): array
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
/** Run a where fragment against the posters table and give the titles. @param array{sql:string,types:string,params:list<mixed>} $w */
function nb_titles(array $w, int $siteId): array
{
    $rows = nb_rows(
        'SELECT p.`title` FROM `tblNoticeboardPosters` p WHERE p.`siteID` = ? AND p.`isDeleted` = 0' . $w['sql'] . ' ORDER BY p.`title`',
        'i' . $w['types'],
        array_merge([$siteId], $w['params'])
    );
    return array_column($rows, 'title');
}

$tag = bin2hex(random_bytes(3));

// =============================================================================
// 🌍 The made-up world: two organisations, one person per ground
// =============================================================================
nb_exec("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('NB A {$tag}', 'nb-a-{$tag}')");
$siteA = (int) $mysqli->insert_id;
nb_exec("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('NB B {$tag}', 'nb-b-{$tag}')");
$siteB = (int) $mysqli->insert_id;
Roles::seedStandardSet($mysqli, $siteA);
Roles::seedStandardSet($mysqli, $siteB);

$newUser = static function (string $name, bool $root = false) use ($tag): int {
    return nb_exec(
        'INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`, `isRootAdmin`) VALUES (?, ?, 1, ?)',
        'ssi',
        [$name, strtolower(str_replace(' ', '-', $name)) . "-{$tag}@example.invalid", $root === true ? 1 : 0]
    );
};
$join = static function (int $user, int $site, bool $active = true, bool $admin = false): void {
    nb_exec(
        'INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`) VALUES (?, ?, ?, ?)',
        'iiii',
        [$user, $site, $active === true ? 1 : 0, $admin === true ? 1 : 0]
    );
};
$roleId = static function (int $site, string $key): int {
    return (int) (nb_rows('SELECT `roleID` FROM `tblRoles` WHERE `siteID` = ? AND `roleKey` = ?', 'is', [$site, $key])[0]['roleID'] ?? 0);
};
$grantRole = static function (int $user, int $site, string $key) use ($roleId): void {
    nb_exec('INSERT INTO `tblUserRoles` (`userID`, `roleID`, `siteID`) VALUES (?, ?, ?)', 'iii', [$user, $roleId($site, $key), $site]);
};

$admin    = $newUser('NB Admin');            // administrator of A only
$holder   = $newUser('NB Holder');           // holds a role that noticeboard.manage points at, A
$mgr1     = $newUser('NB Manager One');      // named manager of board 1 only
$mgr2     = $newUser('NB Manager Two');      // named manager of board 2 only
$lapsed   = $newUser('NB Lapsed');           // named manager of board 1, membership switched OFF
$closed   = $newUser('NB Closed');           // named manager of board 1, ACCOUNT switched off
$member   = $newUser('NB Member');           // an ordinary member of A
$stranger = $newUser('NB Stranger');         // a member of B only
$volun    = $newUser('NB Volunteer');        // a member of A holding the volunteer role
$root     = $newUser('NB Root', true);       // a global administrator, member of A

$join($admin, $siteA, true, true);
foreach ([$holder, $mgr1, $mgr2, $lapsed, $member, $volun, $root] as $u) {
    $join($u, $siteA);
}
$join($closed, $siteA);
$join($stranger, $siteB);
nb_exec('UPDATE `tblUserSites` SET `isActive` = 0 WHERE `userID` = ? AND `siteID` = ?', 'ii', [$lapsed, $siteA]);
nb_exec('UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = ?', 'i', [$closed]);
$grantRole($holder, $siteA, 'staff');
$grantRole($volun, $siteA, 'volunteer');
nb_check('the capability is pointed at the staff role for organisation A', Capabilities::save($mysqli, $siteA, Capabilities::NOTICEBOARD_MANAGE, ['staff'], $admin, []), 'ok');

// =============================================================================
nb_section('A — the storage and the default board');
// =============================================================================
nb_check('ready() sees the tables and the poster column', NoticeboardBoards::ready($mysqli));
nb_check('an organisation made after the upgrade has no board yet', nb_rows('SELECT 1 FROM `tblNoticeboards` WHERE `siteID` = ?', 'i', [$siteA]), []);
$defA = NoticeboardBoards::defaultBoardId($mysqli, $siteA);
nb_check('asking makes its default board', is_int($defA) && $defA > 0);
nb_check('asking again gives the same one', NoticeboardBoards::defaultBoardId($mysqli, $siteA), $defA);
nb_check('and there is exactly one', (int) nb_rows('SELECT COUNT(*) AS n FROM `tblNoticeboards` WHERE `siteID` = ? AND `isDefault` = 1', 'i', [$siteA])[0]['n'], 1);
nb_check('it carries the nine words the board has always offered', NoticeboardBoards::categoryNames($mysqli, (int) $defA, $siteA), NoticeboardPosters::CATEGORIES);
$defB = NoticeboardBoards::defaultBoardId($mysqli, $siteB);
nb_check('the other organisation gets its own, a different number', is_int($defB) && $defB !== $defA);
nb_check('no default board for an organisation that does not exist', NoticeboardBoards::defaultBoardId($mysqli, 987654321), null);
// The unique key is the backstop: a second default for the same organisation is refused by the database.
$refused = false;
try {
    nb_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `isDefault`) VALUES (?, 'Second default', 1)", 'i', [$siteA]);
} catch (\mysqli_sql_exception $e) {
    $refused = $e->getCode() === 1062;
}
nb_check('the database itself refuses a second default board for one organisation', $refused);
$extra = nb_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `isDefault`) VALUES (?, 'Youth', 0)", 'i', [$siteA]);
$extra2 = nb_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `isDefault`) VALUES (?, 'Hall', 0)", 'i', [$siteA]);
nb_check('but any number of ordinary boards are fine', $extra > 0 && $extra2 > 0);

// =============================================================================
nb_section('B — which board a request names');
// =============================================================================
$bDef = NoticeboardBoards::boardFor($mysqli, $siteA, null);
nb_check('no name is the default board', $bDef['boardID'] ?? null, $defA);
nb_check('an empty name is the default board', NoticeboardBoards::boardFor($mysqli, $siteA, '')['boardID'] ?? null, $defA);
nb_check('a number names that board', NoticeboardBoards::boardFor($mysqli, $siteA, (string) $extra)['boardID'] ?? null, $extra);
nb_check('an integer works too', NoticeboardBoards::boardFor($mysqli, $siteA, $extra)['boardID'] ?? null, $extra);
nb_check('ANOTHER ORGANISATION\'S board is null', NoticeboardBoards::boardFor($mysqli, $siteA, (string) $defB), null);
nb_check('and a number that does not exist is the same null', NoticeboardBoards::boardFor($mysqli, $siteA, '999999999'), null);
foreach (['abc', '1 OR 1=1', '-1', '1.5', '0', '12345678901', ' 1', '1 ', '1e3', '0x10'] as $bad) {
    nb_check('"' . $bad . '" is null', NoticeboardBoards::boardFor($mysqli, $siteA, $bad), null);
}
nb_check('an array is null', NoticeboardBoards::boardFor($mysqli, $siteA, ['1']), null);
nb_check('true is null', NoticeboardBoards::boardFor($mysqli, $siteA, true), null);
nb_exec('UPDATE `tblNoticeboards` SET `isArchived` = 1 WHERE `boardID` = ?', 'i', [$extra2]);
nb_check('an archived board is null, like one that does not exist', NoticeboardBoards::boardFor($mysqli, $siteA, (string) $extra2), null);
nb_exec('UPDATE `tblNoticeboards` SET `isArchived` = 0 WHERE `boardID` = ?', 'i', [$extra2]);

$board1 = NoticeboardBoards::boardFor($mysqli, $siteA, null);          // the default
$board2 = NoticeboardBoards::boardFor($mysqli, $siteA, (string) $extra); // Youth
$boardB = NoticeboardBoards::boardFor($mysqli, $siteB, null);

// =============================================================================
nb_section('C — who may manage');
// =============================================================================
nb_exec('INSERT INTO `tblNoticeboardManagers` (`boardID`, `siteID`, `userID`, `grantedByID`, `grantedAtUtc`) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())', 'iiii', [$defA, $siteA, $mgr1, $admin]);
nb_exec('INSERT INTO `tblNoticeboardManagers` (`boardID`, `siteID`, `userID`, `grantedByID`, `grantedAtUtc`) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())', 'iiii', [$extra, $siteA, $mgr2, $admin]);
nb_exec('INSERT INTO `tblNoticeboardManagers` (`boardID`, `siteID`, `userID`, `grantedByID`, `grantedAtUtc`) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())', 'iiii', [$defA, $siteA, $lapsed, $admin]);
nb_exec('INSERT INTO `tblNoticeboardManagers` (`boardID`, `siteID`, `userID`, `grantedByID`, `grantedAtUtc`) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())', 'iiii', [$defA, $siteA, $closed, $admin]);

$may = static fn (int $u, ?array $b, int $site = 0): bool => NoticeboardBoards::mayManage($mysqli, $u, $site === 0 ? $siteA : $site, $b);
nb_check('an administrator of the organisation manages every board', $may($admin, $board1) && $may($admin, $board2));
nb_check('a holder of noticeboard.manage manages every board', $may($holder, $board1) && $may($holder, $board2));
nb_check('a global administrator (member) manages every board', $may($root, $board1) && $may($root, $board2));
nb_check('a person named for board 1 manages board 1', $may($mgr1, $board1));
nb_check('and NOT board 2', $may($mgr1, $board2), false);
nb_check('a person named for board 2 manages board 2 and not board 1', $may($mgr2, $board2) && $may($mgr2, $board1) === false);
nb_check('a named manager whose MEMBERSHIP is switched off does not', $may($lapsed, $board1), false);
nb_check('a named manager whose ACCOUNT is switched off does not', $may($closed, $board1), false);
nb_check('an ordinary member does not', $may($member, $board1), false);
nb_check('a volunteer does not', $may($volun, $board1), false);
nb_check('a member of another organisation does not', $may($stranger, $board1), false);
nb_check('nobody (account 0) does not', $may(0, $board1), false);
nb_check('no board, no management', $may($admin, null), false);
nb_check('an administrator of A does not manage B\'s board', NoticeboardBoards::mayManage($mysqli, $admin, $siteB, $boardB), false);
nb_check('and asked with B\'s board against A it is not this organisation\'s', NoticeboardBoards::mayManage($mysqli, $admin, $siteA, $boardB), false);
nb_check('board 1\'s manager asked about B\'s board against B: no', NoticeboardBoards::mayManage($mysqli, $mgr1, $siteB, $boardB), false);
nb_check('may add boards and choose managers: an administrator', NoticeboardBoards::mayManageBoards($mysqli, $admin, $siteA));
nb_check('may add boards and choose managers: a holder of the capability', NoticeboardBoards::mayManageBoards($mysqli, $holder, $siteA));
nb_check('may add boards and choose managers: a global administrator', NoticeboardBoards::mayManageBoards($mysqli, $root, $siteA));
nb_check('a board\'s own manager may NOT choose managers (D-268)', NoticeboardBoards::mayManageBoards($mysqli, $mgr1, $siteA), false);
nb_check('an ordinary member may not', NoticeboardBoards::mayManageBoards($mysqli, $member, $siteA), false);
// Archiving the board takes its managers' power with it.
nb_exec('UPDATE `tblNoticeboards` SET `isArchived` = 1 WHERE `boardID` = ?', 'i', [$extra]);
nb_check('a manager of an ARCHIVED board no longer manages it', NoticeboardBoards::mayManage($mysqli, $mgr2, $siteA, $board2), false);
nb_check('an administrator still does', NoticeboardBoards::mayManage($mysqli, $admin, $siteA, $board2));
nb_exec('UPDATE `tblNoticeboards` SET `isArchived` = 0 WHERE `boardID` = ?', 'i', [$extra]);
$combined = nb_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `kind`) VALUES (?, 'Everything', 'aggregate')", 'i', [$siteA]);
$boardAgg = NoticeboardBoards::boardFor($mysqli, $siteA, (string) $combined);
nb_check('a combined board takes no notices of its own, even from an administrator', NoticeboardBoards::mayEditNotices($mysqli, $admin, $siteA, $boardAgg), false);
nb_check('an ordinary board takes them from its manager', NoticeboardBoards::mayEditNotices($mysqli, $mgr1, $siteA, $board1));
nb_check('manageableBy lists exactly board 2 for its manager', array_column(NoticeboardBoards::manageableBy($mysqli, $mgr2, $siteA), 'boardID'), [$extra]);
nb_check('manageableBy lists every board for an administrator, the default first', array_column(NoticeboardBoards::manageableBy($mysqli, $admin, $siteA), 'boardID')[0] ?? null, $defA);
nb_check('the reasons: a refusal says so, a pass says nothing',
    [NoticeboardBoards::whyNotManage($mysqli, $member, $siteA, $board1) !== '', NoticeboardBoards::whyNotManage($mysqli, $admin, $siteA, $board1)],
    [true, '']);

// =============================================================================
nb_section('D — who may see');
// =============================================================================
$see = static fn (int $u, ?array $b, int $site = 0): bool => NoticeboardBoards::maySee($mysqli, $u, $site === 0 ? $siteA : $site, $b);
nb_check('members: an ordinary member sees it', $see($member, $board1));
nb_check('members: a member of another organisation does not', $see($stranger, $board1), false);
nb_check('another organisation\'s board is never seen, by an ordinary member of this one', $see($member, $boardB), false);
nb_check('members: nobody does not', $see(0, $board1), false);
nb_exec("UPDATE `tblNoticeboards` SET `audience` = 'managers' WHERE `boardID` = ?", 'i', [$extra]);
$board2 = NoticeboardBoards::boardFor($mysqli, $siteA, (string) $extra);
nb_check('managers only: an ordinary member does not', $see($member, $board2), false);
nb_check('managers only: its manager does', $see($mgr2, $board2));
nb_check('managers only: an administrator does', $see($admin, $board2));
nb_check('managers only: another board\'s manager does not', $see($mgr1, $board2), false);
nb_exec("UPDATE `tblNoticeboards` SET `audience` = 'roles' WHERE `boardID` = ?", 'i', [$extra]);
nb_exec('INSERT INTO `tblNoticeboardAudienceRoles` (`boardID`, `siteID`, `roleKey`) VALUES (?, ?, ?)', 'iis', [$extra, $siteA, 'volunteer']);
$board2 = NoticeboardBoards::boardFor($mysqli, $siteA, (string) $extra);
nb_check('roles: a holder of a chosen role sees it', $see($volun, $board2));
nb_check('roles: an ordinary member without it does not', $see($member, $board2), false);
nb_check('roles: its manager sees it whatever roles they hold', $see($mgr2, $board2));
nb_check('roles: a stranger holding no role does not', $see($stranger, $board2), false);
nb_check('seeableBy for the volunteer: the default board and Youth, not the others', array_column(NoticeboardBoards::seeableBy($mysqli, $volun, $siteA), 'boardID'), [$defA, $extra, $extra2, $combined]);
nb_check('seeableBy for the member: no Youth', in_array($extra, array_column(NoticeboardBoards::seeableBy($mysqli, $member, $siteA), 'boardID'), true), false);
nb_exec("UPDATE `tblNoticeboards` SET `audience` = 'members' WHERE `boardID` = ?", 'i', [$extra]);
$board2 = NoticeboardBoards::boardFor($mysqli, $siteA, (string) $extra);

// =============================================================================
nb_section('E — which notices belong to a board');
// =============================================================================
$poster = static function (int $site, string $title, ?int $boardId, array $more = []) use ($tag): int {
    return nb_exec(
        'INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `boardID`, `sharedOut`, `isDraft`, `isFallback`, `showFrom`, `showUntil`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        'isiiiiss',
        [$site, $title . ' ' . $tag, $boardId, $more['shared'] ?? 0, $more['draft'] ?? 0, $more['fallback'] ?? 0, $more['from'] ?? null, $more['until'] ?? null]
    );
};
$poster($siteA, 'Old, no board', null);                 // empty number: the default board's
$poster($siteA, 'Default, numbered', $defA);
$poster($siteA, 'Youth one', $extra);
$poster($siteB, 'B default', $defB);
$poster($siteB, 'B old', null);
$t = static fn (array $list): array => array_map(static fn (string $x): string => str_replace(' ' . $tag, '', $x), $list);
nb_check('the default board reads the numbered AND the empty-numbered notices', $t(nb_titles(NoticeboardBoards::boardWhere('p', $board1), $siteA)), ['Default, numbered', 'Old, no board']);
nb_check('board 2 reads only its own', $t(nb_titles(NoticeboardBoards::boardWhere('p', $board2), $siteA)), ['Youth one']);
nb_check('organisation B\'s default board reads B\'s two', $t(nb_titles(NoticeboardBoards::boardWhere('p', $boardB), $siteB)), ['B default', 'B old']);
nb_check('and board 2\'s clause, pointed at B, finds nothing of B\'s', nb_titles(NoticeboardBoards::boardWhere('p', $board2), $siteB), []);
$threw = false;
try {
    NoticeboardBoards::boardWhere('p; DROP TABLE x', $board1);
} catch (\InvalidArgumentException $e) {
    $threw = true;
}
nb_check('an alias that is not a plain word is refused', $threw);

// =============================================================================
nb_section('F — the combined board and the reader rule');
// =============================================================================
$today = '2026-12-21';
$poster($siteA, 'Shared live', $defA, ['shared' => 1]);
$poster($siteA, 'Shared but not ticked', $defA, ['shared' => 0]);
$poster($siteA, 'Shared draft', $defA, ['shared' => 1, 'draft' => 1]);
$poster($siteA, 'Shared fallback', $defA, ['shared' => 1, 'fallback' => 1]);
$poster($siteA, 'Shared ended', $defA, ['shared' => 1, 'until' => '2026-12-20']);
$poster($siteA, 'Shared future', $defA, ['shared' => 1, 'from' => '2026-12-22']);
$poster($siteA, 'Shared on Youth', $extra, ['shared' => 1]);
$poster($siteA, 'Shared empty board', null, ['shared' => 1]);
$poster($siteB, 'Shared in B', $defB, ['shared' => 1]);
$ids = nb_titles(NoticeboardBoards::aggregateWhere('p', $boardAgg ?? ['boardID' => $combined], $siteA, $today), $siteA);
nb_check('with no sources listed it shows every eligible shared notice, live only, same organisation',
    $t($ids), ['Shared empty board', 'Shared live', 'Shared on Youth']);
nb_exec('INSERT INTO `tblNoticeboardAggregateSources` (`aggregateBoardID`, `sourceBoardID`, `siteID`) VALUES (?, ?, ?)', 'iii', [$combined, $extra, $siteA]);
nb_check('with a source listed, only that board\'s', $t(nb_titles(NoticeboardBoards::aggregateWhere('p', ['boardID' => $combined], $siteA, $today), $siteA)), ['Shared on Youth']);
nb_exec('DELETE FROM `tblNoticeboardAggregateSources` WHERE `aggregateBoardID` = ?', 'i', [$combined]);
nb_exec("UPDATE `tblNoticeboards` SET `audience` = 'managers' WHERE `boardID` = ?", 'i', [$extra]);
nb_check('a source board that is not open to every member is left out', $t(nb_titles(NoticeboardBoards::aggregateWhere('p', ['boardID' => $combined], $siteA, $today), $siteA)), ['Shared empty board', 'Shared live']);
nb_exec("UPDATE `tblNoticeboards` SET `audience` = 'members', `isArchived` = 1 WHERE `boardID` = ?", 'i', [$extra]);
nb_check('an archived source board is left out', $t(nb_titles(NoticeboardBoards::aggregateWhere('p', ['boardID' => $combined], $siteA, $today), $siteA)), ['Shared empty board', 'Shared live']);
nb_exec('UPDATE `tblNoticeboards` SET `isArchived` = 0 WHERE `boardID` = ?', 'i', [$extra]);
$readers = $t(nb_titles(NoticeboardBoards::readerWhere('p', $today), $siteA));
nb_check('a reader never sees a draft, an ended notice or one not yet showing',
    [in_array('Shared draft', $readers, true), in_array('Shared ended', $readers, true), in_array('Shared future', $readers, true), in_array('Shared live', $readers, true)],
    [false, false, false, true]);

// =============================================================================
nb_section('G — writes and a board\'s own categories');
// =============================================================================
$w = static fn (int $u, mixed $raw, bool $session = true): array => NoticeboardBoards::boardForWrite($mysqli, $siteA, $raw, $session, $u);
nb_check('a manager writing with no board name gets the default board', $w($admin, null)['board']['boardID'] ?? null, $defA);
nb_check('a person who cannot manage it is 403', [$w($member, null)['status'], $w($member, null)['error']], [403, 'Admin access required']);
nb_check('board 2\'s manager writing to board 1 is 403', $w($mgr2, (string) $defA)['status'], 403);
nb_check('and to their own board is allowed', $w($mgr2, (string) $extra)['board']['boardID'] ?? null, $extra);
nb_check('another organisation\'s board is 404', $w($admin, (string) $defB)['status'], 404);
nb_check('a board number that does not exist is 404', $w($admin, '999999999')['status'], 404);
nb_check('a combined board is 422 for an administrator', $w($admin, (string) $combined)['status'], 422);
nb_check('an API key (not a session) is judged by its scope: no manager test, but still the right organisation', [$w(0, (string) $extra, false)['status'], $w(0, (string) $defB, false)['status']], [200, 404]);
nb_exec('UPDATE `tblNoticeboardCategories` SET `isArchived` = 1 WHERE `boardID` = ? AND `name` = ?', 'is', [$defA, 'Sport']);
nb_exec("INSERT INTO `tblNoticeboardCategories` (`boardID`, `siteID`, `name`, `sortOrder`) VALUES (?, ?, 'Youth club', 50)", 'ii', [$defA, $siteA]);
$offered = NoticeboardBoards::categoryNames($mysqli, $defA, $siteA);
nb_check('categoryNames leaves out an archived word and adds a new one', [in_array('Sport', $offered, true), in_array('Youth club', $offered, true)], [false, true]);
$base = ['title' => 'T', 'category' => 'Youth club'];
nb_check('judge accepts the board\'s own word', isset(NoticeboardPosters::judge($base, $offered)['values']));
nb_check('judge refuses a word the board does not offer, naming the board\'s list', str_contains((string) (NoticeboardPosters::judge(['title' => 'T', 'category' => 'Sport'], $offered)['error'] ?? ''), 'Youth club'));
nb_check('judge with no list is as it always was: the nine', isset(NoticeboardPosters::judge(['title' => 'T', 'category' => 'Sport'])['values']) && isset(NoticeboardPosters::judge($base)['values']) === false);
nb_check('an empty category becomes Other where offered', NoticeboardPosters::judge(['title' => 'T'], $offered)['values']['category'] ?? null, 'Other');
nb_check('and the first word where the board has no Other', NoticeboardPosters::judge(['title' => 'T'], ['Youth club', 'Rota'])['values']['category'] ?? null, 'Youth club');

// =============================================================================
nb_section('I — the public door and the foyer, board by board (P5), colours (P6), combined boards (P7)');
// =============================================================================
$doorToday = '2026-12-21';
$web = static function (bool $boardOnDoor) use ($doorToday, $siteA, $t): array {
    return $t(nb_titles(\Portal\Core\PublicWebsite::posterWhere('p', $doorToday, true, $boardOnDoor), $siteA));
};
$webPoster = static function (string $title, ?int $boardId) use ($mysqli, $siteA, $tag): int {
    return nb_exec(
        'INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `boardID`, `showOnWebsite`) VALUES (?, ?, ?, 1)',
        'isi',
        [$siteA, $title . ' ' . $tag, $boardId]
    );
};
// Three boards: the default (members), "Door" (members, on the door), "Private" (managers only, on the door).
$doorBoard = nb_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `audience`, `onPublicDoor`) VALUES (?, 'Door', 'members', 1)", 'i', [$siteA]);
$privBoard = nb_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `audience`, `onPublicDoor`) VALUES (?, 'Private', 'managers', 1)", 'i', [$siteA]);
$goneBoard = nb_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `audience`, `onPublicDoor`, `isArchived`) VALUES (?, 'Gone', 'members', 1, 1)", 'i', [$siteA]);
nb_exec('UPDATE `tblNoticeboards` SET `onPublicDoor` = 0 WHERE `boardID` = ?', 'i', [$defA]);
$webPoster('W default empty', null);
$webPoster('W default numbered', $defA);
$webPoster('W on the door', $doorBoard);
$webPoster('W private', $privBoard);
$webPoster('W archived', $goneBoard);
nb_check('before the per-board rule (ready() false) every ticked notice is on the website, as it always was',
    array_values(array_intersect($web(false), ['W archived', 'W default empty', 'W default numbered', 'W on the door', 'W private'])),
    ['W archived', 'W default empty', 'W default numbered', 'W on the door', 'W private']);
nb_check('with the rule: only the board that is on the door, open to every member and not archived',
    array_values(array_intersect($web(true), ['W archived', 'W default empty', 'W default numbered', 'W on the door', 'W private'])), ['W on the door']);
nb_exec('UPDATE `tblNoticeboards` SET `onPublicDoor` = 1 WHERE `boardID` = ?', 'i', [$defA]);
nb_check('switching the default board onto the door brings in its numbered AND its empty-numbered notices',
    array_values(array_intersect($web(true), ['W default empty', 'W default numbered'])), ['W default empty', 'W default numbered']);
nb_check('a managers-only board stays out even though it is "on the door" (coordinator finding)', in_array('W private', $web(true), true), false);
nb_check('an archived board stays out', in_array('W archived', $web(true), true), false);
$threw = false;
try {
    \Portal\Core\PublicWebsite::posterWhere('nbd', $doorToday, true, true);
} catch (\InvalidArgumentException $e) {
    $threw = true;
}
nb_check('the alias the rule uses inside is refused for a caller', $threw);

// The foyer's "every notice" mode: the same board rule, without "on the door".
$membersOnly = static function () use ($siteA, $t): array {
    return $t(array_column(nb_rows(
        'SELECT p.`title` FROM `tblNoticeboardPosters` p WHERE p.`siteID` = ? AND p.`isDeleted` = 0' . NoticeboardBoards::membersBoardSql('p') . ' ORDER BY p.`title`',
        'i',
        [$siteA]
    ), 'title'));
};
$seen = $membersOnly();
nb_check('foyer "every notice": a private-board notice is never on it', in_array('W private', $seen, true), false);
nb_check('foyer "every notice": an archived-board notice is never on it', in_array('W archived', $seen, true), false);
nb_check('foyer "every notice": notices of members boards are', [in_array('W on the door', $seen, true), in_array('W default empty', $seen, true)], [true, true]);

// forDoor: one refusal for every way of not being a door board.
$refuse = [];
foreach ([['Private', (string) $privBoard], ['Gone', (string) $goneBoard], ['another organisation', (string) $defB], ['not a number', 'abc'], ['a combined board', (string) $combined], ['unknown', '999999999']] as [$label, $raw]) {
    $refuse[$label] = NoticeboardBoards::forDoor($mysqli, $siteA, $raw);
}
nb_check('forDoor refuses all six the same way', array_values(array_unique(array_map(static fn (array $r): string => json_encode($r), $refuse))), [json_encode(['ok' => false, 'board' => null])]);
nb_exec('UPDATE `tblNoticeboards` SET `onPublicDoor` = 0 WHERE `boardID` = ?', 'i', [$doorBoard]);
nb_check('a members board switched OFF the door is refused too', NoticeboardBoards::forDoor($mysqli, $siteA, (string) $doorBoard)['ok'], false);
nb_exec('UPDATE `tblNoticeboards` SET `onPublicDoor` = 1 WHERE `boardID` = ?', 'i', [$doorBoard]);
$ok = NoticeboardBoards::forDoor($mysqli, $siteA, (string) $doorBoard);
nb_check('and the door board is allowed', [$ok['ok'], (int) ($ok['board']['boardID'] ?? 0)], [true, $doorBoard]);
nb_check('a missing board number is the default board (pasted snippets keep working)', (int) (NoticeboardBoards::forDoor($mysqli, $siteA, null)['board']['boardID'] ?? 0), $defA);

// setWebsite: a notice of a managers board cannot be put on the website, server-side.
$privNotice = (int) nb_rows('SELECT `posterID` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `title` = ?', 'is', [$siteA, 'W private ' . $tag])[0]['posterID'];
nb_exec('UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = 0 WHERE `posterID` = ?', 'i', [$privNotice]);
$r = NoticeboardManage::setWebsite($mysqli, $admin, $siteA, $privBoard, $privNotice, true);
nb_check('setWebsite on a managers-only board is refused', $r['ok'], false);
nb_check('and nothing was ticked', (int) nb_rows('SELECT `showOnWebsite` AS s FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$privNotice])[0]['s'], 0);
$doorNotice = (int) nb_rows('SELECT `posterID` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `title` = ?', 'is', [$siteA, 'W on the door ' . $tag])[0]['posterID'];
nb_exec('UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = 0 WHERE `posterID` = ?', 'i', [$doorNotice]);
nb_check('setWebsite on a members board still works', NoticeboardManage::setWebsite($mysqli, $admin, $siteA, $doorBoard, $doorNotice, true)['ok'], true);
nb_check('switching OFF on a managers-only board is still allowed', NoticeboardManage::setWebsite($mysqli, $admin, $siteA, $privBoard, $privNotice, false)['ok'], true);

// The foyer's own links, board by board.
$fa = NoticeboardFoyer::replaceToken($mysqli, $siteA, $doorBoard);
$fd = NoticeboardFoyer::replaceToken($mysqli, $siteA, null);
nb_check('two boards have two different foyer links', $fa !== $fd && strlen($fa) > 10);
nb_check('the link names its board', (int) (NoticeboardFoyer::boardForToken($mysqli, $fa)['board']['boardID'] ?? 0), $doorBoard);
nb_check('the default link names the default board', (int) (NoticeboardFoyer::boardForToken($mysqli, $fd)['board']['boardID'] ?? 0), $defA);
nb_check('replacing one board\'s link leaves the other\'s alone', [NoticeboardFoyer::replaceToken($mysqli, $siteA, $doorBoard) !== $fa, NoticeboardFoyer::tokenFor($mysqli, $siteA, null)], [true, $fd]);
nb_check('the old link no longer answers', NoticeboardFoyer::boardForToken($mysqli, $fa), null);
nb_exec('UPDATE `tblNoticeboards` SET `onPublicDoor` = 0 WHERE `boardID` = ?', 'i', [$doorBoard]);
nb_check('a link for a board taken off the door answers nothing', NoticeboardFoyer::boardForToken($mysqli, (string) NoticeboardFoyer::tokenFor($mysqli, $siteA, $doorBoard)), null);
nb_exec("UPDATE `tblNoticeboards` SET `onPublicDoor` = 1, `audience` = 'managers' WHERE `boardID` = ?", 'i', [$doorBoard]);
nb_check('a link for a board narrowed to managers answers nothing', NoticeboardFoyer::boardForToken($mysqli, (string) NoticeboardFoyer::tokenFor($mysqli, $siteA, $doorBoard)), null);
nb_exec("UPDATE `tblNoticeboards` SET `audience` = 'members' WHERE `boardID` = ?", 'i', [$doorBoard]);
nb_check('and answers again when put back', (int) (NoticeboardFoyer::boardForToken($mysqli, (string) NoticeboardFoyer::tokenFor($mysqli, $siteA, $doorBoard))['board']['boardID'] ?? 0), $doorBoard);

// The REAL foyer reader, in "every notice" mode (the installation permits the choice; this organisation chose it).
nb_exec("DELETE FROM `tblSettings` WHERE `settingKey` IN ('noticeboard.foyer.permitted', 'noticeboard.foyer.shows') AND (`siteID` IS NULL OR `siteID` = ?)", 'i', [$siteA]);
nb_exec("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `siteID`) VALUES ('noticeboard.foyer.permitted', 'either', NULL)");
nb_exec("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `siteID`) VALUES ('noticeboard.foyer.shows', 'all', ?)", 'i', [$siteA]);
$foyerTitles = static fn (?array $b): array => $t(array_column(NoticeboardFoyer::posters($mysqli, $siteA, $b), 'title'));
$allShown = $foyerTitles(null);
nb_check('the foyer in every-notice mode never shows a managers-board notice', in_array('W private', $allShown, true), false);
nb_check('nor an archived board\'s notice', in_array('W archived', $allShown, true), false);
nb_check('but does show a members board\'s', in_array('W default empty', $allShown, true), true);
nb_check('one board\'s foyer shows only that board\'s', $foyerTitles(NoticeboardBoards::boardFor($mysqli, $siteA, (string) $doorBoard)), ['W on the door']);
// 🚪 P7: a notice shared onto a combined board that is on the door shows at the foyer ("every notice") only if its OWN board is on the door.
$p7Off  = nb_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `audience`, `onPublicDoor`) VALUES (?, 'P7 off door', 'members', 0)", 'i', [$siteA]);
$p7On   = nb_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `audience`, `onPublicDoor`) VALUES (?, 'P7 on door', 'members', 1)", 'i', [$siteA]);
$p7Comb = nb_exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `kind`, `audience`, `onPublicDoor`) VALUES (?, 'P7 combined', 'aggregate', 'members', 1)", 'i', [$siteA]);
nb_exec("INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `boardID`, `sharedOut`) VALUES (?, 'P7 shared off door', ?, 1)", 'ii', [$siteA, $p7Off]);
nb_exec("INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `boardID`, `sharedOut`) VALUES (?, 'P7 shared on door', ?, 1)", 'ii', [$siteA, $p7On]);
$p7Shown = $foyerTitles(NoticeboardBoards::boardFor($mysqli, $siteA, (string) $p7Comb));
nb_check('foyer "every notice" for a combined board on the door: a shared notice of a board that is OFF the door is not shown, one of an on-door board is',
    [in_array('P7 shared off door', $p7Shown, true), in_array('P7 shared on door', $p7Shown, true)], [false, true]);
nb_exec('DELETE FROM `tblNoticeboardPosters` WHERE `boardID` IN (?, ?)', 'ii', [$p7Off, $p7On]);
nb_exec('DELETE FROM `tblNoticeboards` WHERE `boardID` IN (?, ?, ?)', 'iii', [$p7Off, $p7On, $p7Comb]);
nb_exec("DELETE FROM `tblSettings` WHERE `settingKey` IN ('noticeboard.foyer.permitted', 'noticeboard.foyer.shows') AND (`siteID` IS NULL OR `siteID` = ?)", 'i', [$siteA]);

// updateSettings asks again, under the lock, whether this person may choose what is on the public website.
nb_check('a holder of "Manage every noticeboard" who may not publish cannot put a board on the door',
    [\Portal\Core\PublicWebsite::mayPublish($mysqli, $holder, $siteA), NoticeboardManage::updateSettings($mysqli, $holder, $siteA, $extra2, 'Hall', 'members', [], true)['ok']], [false, false]);
nb_check('and the board is still off the door', (int) nb_rows('SELECT `onPublicDoor` AS d FROM `tblNoticeboards` WHERE `boardID` = ?', 'i', [$extra2])[0]['d'], 0);
nb_check('an administrator can', NoticeboardManage::updateSettings($mysqli, $admin, $siteA, $extra2, 'Hall', 'members', [], true)['ok'], true);
nb_exec('UPDATE `tblNoticeboards` SET `onPublicDoor` = 0 WHERE `boardID` = ?', 'i', [$extra2]);

// P7: a combined board is made by an administrator, takes no notices of its own, and stop-sharing is one step.
$made = NoticeboardManage::createBoard($mysqli, $admin, $siteA, 'Combined P7', 'members', 'aggregate');
nb_check('an administrator can make a combined board', [$made['ok'] ?: $made['message'], (string) (NoticeboardBoards::boardFor($mysqli, $siteA, (string) ($made['data'] ?? 0))['kind'] ?? '')], [true, 'aggregate']);
nb_check('a combined board starts with no sort words of its own', NoticeboardBoards::categoryNames($mysqli, (int) $made['data'], $siteA), []);
$odd = NoticeboardManage::createBoard($mysqli, $admin, $siteA, 'Odd', 'members', 'weird');
nb_check('an unknown kind makes an ordinary board, never a combined one', (string) (NoticeboardBoards::boardFor($mysqli, $siteA, (string) ($odd['data'] ?? 0))['kind'] ?? ''), 'board');
nb_check('a board\'s manager cannot make a board at all', NoticeboardManage::createBoard($mysqli, $mgr2, $siteA, 'Nope', 'members', 'aggregate')['ok'], false);
$shared = nb_exec("INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `boardID`, `sharedOut`) VALUES (?, 'S one', ?, 1)", 'ii', [$siteA, $doorBoard]);
nb_exec("INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `boardID`, `sharedOut`) VALUES (?, 'S two', ?, 1)", 'ii', [$siteA, $defA]);
$r = NoticeboardManage::stopSharingAll($mysqli, $admin, $siteA, $doorBoard);
nb_check('stop sharing takes every shared notice of THAT board back', [$r['ok'], (int) ($r['data'] ?? -1)], [true, 1]);
nb_check('and leaves the other board\'s alone', (int) nb_rows('SELECT `sharedOut` AS s FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `title` = ?', 'is', [$siteA, 'S two'])[0]['s'], 1);
nb_check('stop sharing is refused to a person who may not manage that board', NoticeboardManage::stopSharingAll($mysqli, $member, $siteA, $doorBoard)['ok'], false);
// A combined board takes no notices: the write path says 422.
nb_check('a notice cannot be saved on a combined board', NoticeboardBoards::boardForWrite($mysqli, $siteA, (string) $made['data'], true, $admin)['status'] ?? 0, 422);

// P6: colours, judged as a set and re-asked under the lock.
$r = NoticeboardManage::setColours($mysqli, $admin, $siteA, $doorBoard, ['wall' => '#fff;}body{', 'heading' => '', 'accent' => '', 'text' => ''], false, false);
nb_check('a hostile colour is refused and nothing is stored', [$r['ok'], nb_rows('SELECT `colourWall` AS c FROM `tblNoticeboards` WHERE `boardID` = ?', 'i', [$doorBoard])[0]['c']], [false, null]);
$r = NoticeboardManage::setColours($mysqli, $admin, $siteA, $doorBoard, ['wall' => '#241c14', 'heading' => '#2a2018', 'accent' => '', 'text' => ''], true, false);
nb_check('a heading below 3 to 1 on the wall is refused even with the tick', $r['ok'], false);
$r = NoticeboardManage::setColours($mysqli, $admin, $siteA, $doorBoard, ['wall' => '#ffffff', 'heading' => '#1a1a1a', 'accent' => '#1a4fa0', 'text' => '#333333'], false, false);
nb_check('a good set is stored, in lower case', [$r['ok'], nb_rows('SELECT `colourWall` AS c FROM `tblNoticeboards` WHERE `boardID` = ?', 'i', [$doorBoard])[0]['c']], [true, '#ffffff']);
nb_check('and a person who may not manage the board cannot change it', NoticeboardManage::setColours($mysqli, $member, $siteA, $doorBoard, ['wall' => '#000000'], true, false)['ok'], false);
$r = NoticeboardManage::setColours($mysqli, $admin, $siteA, $doorBoard, [], false, true);
nb_check('reset puts today\'s colours back (all four empty)', [$r['ok'], count(array_filter(nb_rows('SELECT `colourWall`, `colourHeading`, `colourAccent`, `colourText` FROM `tblNoticeboards` WHERE `boardID` = ?', 'i', [$doorBoard])[0], static fn ($v): bool => $v !== null))], [true, 0]);

// =============================================================================
nb_section('H — the board follows its organisation and its people');
// =============================================================================
nb_exec('DELETE FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ?', 'ii', [$mgr1, $siteA]);
nb_check('removing a person\'s membership removes them from the managers table by the database itself',
    (int) nb_rows('SELECT COUNT(*) AS n FROM `tblNoticeboardManagers` WHERE `userID` = ?', 'i', [$mgr1])[0]['n'], 0);
nb_exec('DELETE FROM `tblActivityLogs` WHERE `userID` = ?', 'i', [$admin]);
nb_exec('DELETE FROM `tblUsers` WHERE `userID` = ?', 'i', [$admin]);
nb_check('erasing the person who named a manager keeps the manager and forgets who named them',
    (function () use ($mgr2): string {
        $r = nb_rows('SELECT `grantedByID` FROM `tblNoticeboardManagers` WHERE `userID` = ?', 'i', [$mgr2]);
        return count($r) === 1 ? ($r[0]['grantedByID'] === null ? 'kept, unnamed' : 'still named') : 'missing';
    })(), 'kept, unnamed');

// 🧹 Put the database back as it was.
foreach ([$siteA, $siteB] as $s) {
    nb_exec('DELETE FROM `tblNoticeboardPosters` WHERE `siteID` = ?', 'i', [$s]);
    nb_exec('DELETE FROM `tblNoticeboards` WHERE `siteID` = ?', 'i', [$s]);
    nb_exec('DELETE FROM `tblUserRoles` WHERE `siteID` = ?', 'i', [$s]);
    nb_exec('DELETE FROM `tblUserSites` WHERE `siteID` = ?', 'i', [$s]);
    nb_exec('DELETE FROM `tblCapabilityMap` WHERE `siteID` = ?', 'i', [$s]);
}

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
